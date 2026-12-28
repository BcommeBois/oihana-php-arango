<?php

namespace oihana\arango\models\traits\aql;

use Exception;

use oihana\exceptions\UnsupportedOperationException;
use function oihana\arango\db\helpers\assertVariableName;
use function oihana\arango\db\helpers\matchesSkin;

use InvalidArgumentException;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\traits\ArangoTrait;
use oihana\arango\models\traits\edges\EdgesTrait;
use oihana\arango\models\traits\joins\JoinsTrait;
use oihana\core\arrays\CleanFlag;
use oihana\enums\Char;
use oihana\exceptions\ValidationException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use function oihana\arango\db\functions\documents\keep;
use function oihana\arango\db\functions\documents\merge;
use function oihana\arango\db\functions\notNull;
use function oihana\arango\db\helpers\aqlDocument;
use function oihana\arango\db\helpers\aqlFields;
use function oihana\arango\db\helpers\resolveSkinFields;
use function oihana\arango\db\operations\aqlLet;
use function oihana\arango\db\operations\aqlReturn;
use function oihana\arango\models\helpers\authorizeRelationFields;
use function oihana\arango\models\helpers\buildVariables;
use function oihana\arango\models\helpers\edges\buildEdgesVariables;
use function oihana\arango\models\helpers\isAuthorized;
use function oihana\arango\models\helpers\joins\buildJoinVariables;
use function oihana\arango\models\helpers\namedFields;
use function oihana\arango\models\helpers\permissions\authorizeServedFields;
use function oihana\arango\models\helpers\permissions\hasLockedField;
use function oihana\arango\models\helpers\permissions\isReadAuthorized;
use function oihana\arango\models\helpers\permissions\modelProjections;
use function oihana\core\arrays\clean;
use function oihana\core\strings\compile;
use function oihana\core\strings\key;
use function oihana\core\strings\keyValue;
use function oihana\core\strings\randomKey;

/**
 * Trait FieldsTrait
 *
 * Provides functionality to define, normalize, and prepare AQL query fields
 * for ArangoDB models, including support for:
 * - Skins (full/minimal/custom)
 * - Edges and joins
 * - Subfields for DOCUMENT or MAP filters
 * - Unique keys for special fields
 * - Optional filtering of fields using the $in parameter
 *
 * Usage overview:
 * ```php
 * // Initialize fields definitions
 * $model->initializeFields([
 *     FieldsTrait::FIELDS => [
 *         'name' => Filter::DEFAULT,
 *         'status' => Filter::BOOL,
 *         'permissions' => [ Field::FILTER => Filter::EDGES, Field::SKINS => ['full'] ]
 *     ]
 * ]);
 *
 * // Prepare query fields for a skin or subset
 * $queryFields = $model->prepareQueryFields(
 *     fields: null,         // use default $this->fields if null
 *     skin: 'full',         // optional skin filter
 *     parentKey: null,      // optional parent key for unique key generation
 *     in: ['name','status'] // optional list of field keys to include; string, array, or null
 * );
 *
 * // Generate an AQL query fragment with LET or RETURN
 * $aql = $model->returnFields([
 *     Arango::QUERY_FIELDS => $queryFields,
 *     Arango::DOC_REF      => 'doc',
 *     Arango::SKIN         => 'full'
 * ]);
 * ```
 *
 * Important behaviors:
 * - `$fields` in prepareQueryFields():
 *      If null, uses `$this->fields`. You can pass a custom array of field definitions.
 * - `$skin`:
 *      Filters fields based on their `Field::SKINS` property using matchesSkin().
 *      The skin is propagated to the nested sub-fields of WRAP / DOCUMENT / MAP
 *      definitions, so a `Field::SKINS` marker is honored at every depth. When
 *      the skin removes every declared sub-field of a structural field, the
 *      field itself is dropped from the projection (key absent).
 * - `$in`:
 *      If null → all fields are included.
 *      If array → only keys present in the array are included.
 *      If string → treated as a single key, or a comma-separated list of keys (split and trimmed).
 *      If empty string or empty array → no fields are returned (`prepareQueryFields()` returns null).
 *      `returnFields()` never reads more than the names asked : a field the skin does not serve is read as the model
 *      declares it, a relation or a stored attribute the fields do not declare is read alone.
 * - Normalization:
 *      Each field is converted to an array. Every declarative Field::* key is preserved as-is:
 *      - Field::FILTER, Field::ALTERS, Field::DEFAULT, Field::ELSE, Field::FORMAT, Field::NAME,
 *        Field::PATH, Field::PATHS, Field::PROPERTY, Field::QUOTED, Field::RAW, Field::REQUIRES,
 *        Field::SELF_REQUIRES, Field::SCOPE, Field::WHEN, Field::WHERE (see self::NORMALIZED_MARKERS)
 *      - Field::FIELDS for DOCUMENT or MAP subfields
 *      - Field::UNIQUE for unique key generation for edges, joins, or unique names
 * - `returnFields()`:
 *      Generates AQL document expressions with optional LET statements.
 *      Handles:
 *      - `Char::ASTERISK` for all fields if no queryFields are provided
 *      - Edges and joins automatically
 *      - Prepared query fields from `prepareQueryFields()`
 *      - Optional variable assignment (`$isVariable = true`)
 *
 * Notes:
 * - To generate AQL fragments, the trait relies on helper functions like
 *   - `aqlDocument()`
 *   - `aqlFields()`
 *   - `buildVariables()`
 *   - `buildEdgesVariables()`
 *   - `buildJoinVariables()`
 * - Edge, join, and unique field keys are suffixed automatically to prevent collisions.
 *
 * @author  Marc Alcaraz (eKameleon)
 * @package oihana\arango\models\traits
 * @since   1.0.0
 */
trait FieldsTrait
{
    use ArangoTrait ,
        EdgesTrait ,
        JoinsTrait ;

    /**
     * The fields definitions to return in get/list methods.
     * Keys are field names, values are either a Filter constant, a definition array, or null.
     *
     * @var array<string, mixed>
     * @example
     * ```
     * $model->fields =>
     * [
     *     Schema::ACTIVE                => Filter::BOOL ,
     *     Schema::WITH_STATUS           => Field::FILTER => Filter::DEFAULT ,
     *     Schema::ID                    => Filter::ID ,
     *     Schema::NAME                  => null , // Filter::DEFAULT ,
     *     Schema::URL                   => Filter::URL ,
     *     Schema::CREATED               => Filter::DATETIME ,
     *     Schema::MODIFIED              => [ Field::FILTER => Filter::DATETIME ] ,
     *     Schema::IMAGE                 => [ Field::FILTER => Filter::EDGE ] ,
     *     Schema::ALTERNATIVE_HEADLINE  => Filter::TRANSLATE ,
     *     Schema::ALTERNATE_NAME        => Filter::TRANSLATE ,
     *     Schema::DESCRIPTION           => Filter::TRANSLATE ,
     *     Schema::HEADLINE              => Filter::TRANSLATE ,
     *     Schema::SLOGAN                => Filter::TRANSLATE ,
     *     Schema::SCOPE_HAS_PERMISSION  => [ Field::FILTER => Filter::BOOL ] ,
     *     Schema::TOKEN_EXPIRATION      => [ Field::FILTER => Filter::NUMBER ] ,
     *     Schema::PERMISSIONS           => [ Field::FILTER => Filter::EDGES , Field::SKINS => [ Skin::FULL ] ]
     *     Schema::NUM_PERMISSIONS       => Field::FILTER => Filter::EDGES_COUNT
     * ] ;
     * ```
     */
    public array $fields = [] ;

    /**
     * The skins a read serves **raw** : no schema class, no alters, the document
     * exactly as the projection shaped it.
     *
     * A list read under one of these skins skips the hydration the way a grouped
     * query does, and for the same reason : the projection already gave the row
     * its shape, and the schema would only decorate it. What such a row loses is
     * what the hydration adds — the `@type` / `@context` envelope of the schema
     * class and of every nested object an alter would build. What it keeps is
     * everything the projection emitted, its permission gating included.
     *
     * An empty list (default) changes nothing : every skin hydrates.
     *
     * @var array<int, string>
     * @example
     * ```
     * $model->rawSkins = [ Skin::DASHBOARD ] ;
     * ```
     */
    public array $rawSkins = [] ;

    /**
     * Optional per-skin alternative projections for the model's own fields.
     *
     * A `skin => fields` table with the exact same semantics as the
     * `AQL::SKIN_FIELDS` key of an edge/join definition : each bucket is a
     * complete fields array (same shape as {@see $fields}), the resolution
     * order is `[$skin]` → `['*']` → `$fields` → `null`, and the selected
     * bucket fully replaces the others (no merging). An edge/join that
     * declares no projection of its own inherits the target model's buckets,
     * since it prepares the model fields with the request skin.
     *
     * An empty registry (default) keeps the legacy single-projection
     * behavior, byte-for-byte.
     *
     * @var array<string, array<string, mixed>>
     * @example
     * ```
     * $model->skinFields =
     * [
     *     Skin::DEFAULT => [ Schema::NAME => Filter::DEFAULT ] ,
     *     Skin::FULL    => [ Schema::NAME => Filter::DEFAULT , Schema::ROLES => [ Field::FILTER => Filter::EDGES ] ] ,
     * ] ;
     * ```
     */
    public array $skinFields = [] ;

    /**
     * The 'fields' key for initialization arrays.
     */
    public const string FIELDS = 'fields' ;

    /**
     * The suffix used for edge fields in queries.
     */
    public const string EDGE_SUFFIX = '_e' ;

    /**
     * The suffix used for join fields in queries.
     */
    public const string JOIN_SUFFIX = '_j' ;

    /**
     * The suffix used for unique fields in queries.
     */
    public const string UNIQUE_SUFFIX = '_u' ;

    /**
     * The scalar `Field::` markers copied **verbatim** from the raw field options
     * into the normalized definition produced by {@see normalizeFieldDefinition()}.
     *
     * ⚠️ **Single source of truth — register every new marker here.** A scalar
     * `Field::` marker absent from this list is silently stripped during projection
     * normalization, so it never reaches the query builders nor the permission gates
     * (this is exactly how `Field::SELF_REQUIRES` was first lost). The **structural**
     * markers are built separately and must NOT be added here: `Field::FILTER` (seeded
     * from the already-resolved filter), `Field::FIELDS` / `Field::EDGES` /
     * `Field::JOINS` (sub-projections attached after the recursive walk),
     * `Field::UNIQUE` (generated), and the skin buckets (`AQL::SKIN_FIELDS`).
     *
     * `Field::DEFAULT` is intentionally kept even though it resolves to `null`
     * (`Field::DEFAULT === null`), so the copy is byte-for-byte identical to the
     * historical literal table.
     *
     * @var array<int,string|null>
     */
    private const array NORMALIZED_MARKERS =
    [
        Field::ALTERS        ,
        Field::DEFAULT       ,
        Field::ELSE          ,
        Field::FORMAT        ,
        Field::NAME          ,
        Field::NULLABLE      ,
        Field::PATH          ,
        Field::PATHS         ,
        Field::PROPERTY      ,
        Field::QUOTED        ,
        Field::RAW           ,
        Field::REQUIRES      ,
        Field::SELF_REQUIRES ,
        Field::SCOPE         ,
        Field::SUFFIX        ,
        Field::WHEN          ,
        Field::WHERE         ,
    ] ;

    /**
     * Initialize fields definitions from an associative array.
     *
     * @param array<string, mixed> $init Optional initialization array containing a 'fields' key.
     *
     * @return static
     */
    public function initializeFields( array $init = [] ):static
    {
        $this->fields = $init[ static::FIELDS ] ?? $this->fields ;
        return $this;
    }

    /**
     * Initialize the list of skins served raw from an associative array.
     *
     * @param array<string, mixed> $init Optional initialization array containing an `AQL::RAW_SKINS` key.
     *
     * @return static
     */
    public function initializeRawSkins( array $init = [] ):static
    {
        $this->rawSkins = $init[ AQL::RAW_SKINS ] ?? $this->rawSkins ;
        return $this;
    }

    /**
     * Initialize the per-skin projections registry from an associative array.
     *
     * @param array<string, mixed> $init Optional initialization array containing an `AQL::SKIN_FIELDS` key.
     *
     * @return static
     */
    public function initializeSkinFields( array $init = [] ):static
    {
        $this->skinFields = $init[ AQL::SKIN_FIELDS ] ?? $this->skinFields ;
        return $this;
    }

    /**
     * Whether a read built from this init comes back raw — without the schema
     * class and the alters.
     *
     * Two independent reasons, and either one is enough : the query groups
     * ({@see GroupTrait::isGroupedQuery()}), since a `COLLECT` row is not a
     * document ; or the request skin is one the model serves raw
     * ({@see isRawSkin()}). The consumer composes both traits, as `Documents` does.
     *
     * @param array<string, mixed> $init The init array of the read.
     *
     * @return bool
     *
     * @throws ValidationException
     * @throws UnsupportedOperationException
     */
    public function isRawRead( array $init = [] ) :bool
    {
        return $this->isGroupedQuery( $init ) || $this->isRawSkin( $init ) ;
    }

    /**
     * Whether the skin of this init is one the model declared raw ({@see $rawSkins}).
     *
     * A request without a skin never is : the default skin hydrates unless the
     * model names it.
     *
     * @param array<string, mixed> $init The init array of the read, read on its `AQL::SKIN` key.
     *
     * @return bool
     */
    public function isRawSkin( array $init = [] ) :bool
    {
        $skin = $init[ AQL::SKIN ] ?? null ;
        return is_string( $skin ) && in_array( $skin , $this->rawSkins , true ) ;
    }

    /**
     * Prepares query fields based on internal definitions and optional skin filter.
     *
     * Converts string filters to array format, applies skins, and normalizes each field.
     * When `$fields` is null and the model declares a `$skinFields` registry, the
     * projection is resolved per skin first (`[$skin]` → `['*']` → `$fields` — the
     * same order as an edge/join `AQL::SKIN_FIELDS`).
     * The skin filter applies at every nesting level : the sub-fields of a WRAP,
     * DOCUMENT or MAP definition are prepared with the same skin, so a nested
     * `Field::SKINS` marker is honored in depth. A structural field whose declared
     * sub-fields are all removed by the skin — or whose own `AQL::SKIN_FIELDS`
     * table resolves to nothing for the requested skin — is dropped from the result.
     *
     * @param array|null $fields Optional custom fields to process (defaults to $this->fields).
     * @param string|null $skin Optional skin to filter applicable fields.
     * @param string|null $parentKey Optional parent key definition.
     * @param string|array|null $in Optional field or list of fields to filter the final fields definitions.
     *
     * @return array<string, array>|null Normalized fields ready for query, or null if none.
     *
     * @throws ValidationException
     *
     * @example
     * ```
     * $fields = $model->prepareQueryFields('full');
     * // Returns normalized array of fields including only those matching the 'full' skin
     * ```
     */
    public function prepareQueryFields
    (
        null|array        $fields    = null ,
        null|string       $skin      = null ,
        null|string       $parentKey = null ,
        null|array|string $in        = null ,
    )
    :?array
    {
        if ( $fields === null )
        {
            // Root-level AQL::SKIN_FIELDS : the model can declare one projection per
            // skin, resolved with the SAME helper (and order) as the edge/join
            // definitions — [$skin] → ['*'] → $this->fields → null. An empty registry
            // (default) keeps the legacy single-projection behavior. A bucket that
            // resolves to an empty array means « no projection for this skin » — the
            // caller then falls back on its no-projection behavior (whole document,
            // closed when it holds a locked field), exactly like an edge target does.
            $fields = count( $this->skinFields ) > 0
                    ? resolveSkinFields( [ AQL::SKIN_FIELDS => $this->skinFields , AQL::FIELDS => $this->fields ] , $skin )
                    : $this->fields ;
        }

        if ( empty( $fields ) )
        {
            return null ;
        }

        $fields = $this->filterFieldsBySkin( $fields , $skin ) ;

        if( $in !== null )
        {
            $fields = array_intersect_key( $fields , array_flip( $this->fieldNames( $in ) ) ) ;
        }

        if ( empty( $fields ) )
        {
            return null ;
        }

        $queryFields = [] ;

        foreach ( $fields as $key => $options )
        {
            $options ??= [] ;
            if ( is_string( $options ) )
            {
                $options = [ Field::FILTER => $options ] ;
            }

            $definition = $this->normalizeFieldDefinition( $key , $options , $parentKey , $skin ) ;

            // A structural field (MAP / DOCUMENT / WRAP) whose declared sub-fields are ALL
            // filtered out by the skin is dropped entirely — the key does not appear in the
            // projection, exactly like a field whose own Field::SKINS does not match. Keeping
            // it would leak the raw sub-document (DOCUMENT falls back to `key: doc.key`) or
            // break the query (WRAP without fields throws).
            if ( $definition === null )
            {
                continue ;
            }

            $queryFields[ $key ] = $definition ;
        }

        $this->assertUniqueVariableNames( $queryFields ) ;

        return count( $queryFields ) > 0 ? $queryFields : null ;
    }

    /**
     * Refuses two projected fields bound to the same `LET` variable name.
     *
     * Generated names cannot collide — that is what the random suffix is for —
     * but a **declared** `Field::UNIQUE` can, and the failure would be silent:
     * two `LET`s sharing a name compile to a query the server accepts and
     * answers, with one relation shadowing the other. A wrong answer in `200`
     * costs more than a refusal, so the duplicate stops here.
     *
     * @param array<string,array> $queryFields The normalized projection map.
     *
     * @return void
     *
     * @throws ValidationException When two fields declare the same variable name.
     */
    private function assertUniqueVariableNames( array $queryFields ) :void
    {
        $seen = [] ;

        foreach ( $queryFields as $key => $definition )
        {
            $name = is_array( $definition ) ? ( $definition[ Field::UNIQUE ] ?? null ) : null ;

            if ( $name === null )
            {
                continue ;
            }

            if ( isset( $seen[ $name ] ) )
            {
                throw new ValidationException( sprintf
                (
                    'Duplicate Field::UNIQUE "%s": declared on both "%s" and "%s". Two projected fields cannot share one LET variable — the second would shadow the first.' ,
                    $name ,
                    $seen[ $name ] ,
                    $key ,
                )) ;
            }

            $seen[ $name ] = $key ;
        }
    }

    /**
     * Generates an AQL document expression or LET statement with the selected fields.
     *
     * Supports edges, joins, skins, and query fields.
     *
     * @param array<string, mixed> $init Options to customize the query:
     *  - string|array $fields: comma-separated list or array of field names
     *  - ?array $queryFields: prepared query fields (overrides internal $fields)
     *  - ?string $lang: optional language key
     *  - string $docRef: document reference name
     *  - bool $isResult: whether to assign to result variable
     * @param bool $isVariable Whether to generate a LET statement instead of RETURN
     *
     * @return string Compiled AQL query fragment
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Exception
     *
     * @example
     * ```
     * $aql = $model->returnFields
     * ([
     *     Arango::QUERY_FIELDS => $queryFields,
     *     Arango::DOC_REF      => 'doc',
     *     Arango::SKIN         => 'full'
     * ]);
     * ```
     */
    public function returnFields
    (
        array $init       = [] ,
        array &$variables = [] ,
        bool  $isVariable = false
    )
    :string
    {
        $query = [] ;

        $docRef      = $init[ Arango::DOC_REF      ] ?? AQL::DOC ;
        $edges       = $init[ Arango::EDGES        ] ?? $this->edges ?? [] ;
        $fields      = $init[ Arango::FIELDS       ] ?? Char::ASTERISK ;
        $in          = $init[ Arango::IN           ] ?? null;
        $joins       = $init[ Arango::JOINS        ] ?? $this->joins ?? [] ;
        $queryFields = $init[ Arango::QUERY_FIELDS ] ?? null ;
        $skin        = $init[ Arango::SKIN         ] ?? null ;
        $varName     = $init[ Arango::VAR_NAME     ] ?? AQL::RESULT ;

        $declared    = $queryFields ;
        $queryFields = $this->prepareQueryFields( $declared , $skin , in: $in ) ;
        $hasFields   = is_array( $queryFields ) && count( $queryFields ) > 0 ;

        // Without fields to project, the stored document answers : what the caller may not read stays out of it.
        $projections = modelProjections( $this ) ;
        $readable    = static fn( string $name , bool $whole = true ) :bool => isReadAuthorized( $name , $projections , $init , $whole ) ;

        if( $fields == Char::ASTERISK && !$hasFields ) // fields === '*' onb
        {
            // Definition-level gating (`AQL::REQUIRES` on the edge/join definition):
            // the whole-document branch emits the relation `LET`s (buildJoinVariables /
            // buildEdgesVariables, which skip denied definitions) AND references them in
            // the RETURN merge below — the registries are filtered upfront so both sides
            // of the same relation stay symmetric (no unbound variable in the merge).
            // A string entry is a one-hop alias: it follows its target's authorization.
            // The field that names the relation may be locked too, in another skin.
            $filterAuthorized = function ( array $definitions ) use ( $init , $readable ) :array
            {
                return array_filter
                (
                    $definitions ,
                    function ( $definition , string $key ) use ( $definitions , $init , $readable ) :bool
                    {
                        if ( !$readable( $definition[ Arango::NAME ] ?? $key , false ) )
                        {
                            return false ;
                        }

                        if ( is_string( $definition ) )
                        {
                            $definition = $definitions[ $definition ] ?? null ;
                        }
                        return !is_array( $definition ) || isAuthorized( $definition , $init ) ;
                    } ,
                    ARRAY_FILTER_USE_BOTH
                ) ;
            } ;

            $documents = [ $docRef ] ;

            if( $in !== null )
            {
                // The names asked (Arango::IN), and nothing else. A field the skin does not serve is read as the model
                // declares it : in common (as a read without a skin does), otherwise in the first skin that holds it.
                $skins  = array_filter( $this->skinFields , is_array( ... ) ) ;
                $common = [ $skins[ Char::ASTERISK ] ?? [] , $this->fields ?? [] ] ;
                $names  = $this->fieldNames( $in ) ;
                $named  = namedFields( $names , $declared === null ? [ ...$common , ...array_values( $skins ) ] : [ $declared ] ) ;
                $names  = array_diff( $names , array_keys( $named ) ) ;

                // The skin did not choose this declaration : a lock of any other one holds too, at every depth.
                $asked = authorizeServedFields( $this->prepareQueryFields( $named ) ?? [] , $projections , $init ) ;
                $asked = authorizeRelationFields( $asked , $edges , $joins , $init ) ?? [] ;

                buildVariables( $variables , $asked , $edges , $joins , $this->container , $docRef , $init ) ;

                // No field declares the other names : they are relations, or attributes read as they are stored.
                // A relation that is refused does not leave its place to the reference the document stores.
                $stored = array_filter( array_diff( $names , array_keys( $edges ) , array_keys( $joins ) ) , $readable ) ;

                $documents =
                [
                    ...( count( $stored ) > 0 ? [ keep( $docRef , ...array_values( $stored ) ) ] : [] ) ,
                    ...( count( $asked  ) > 0 ? [ aqlDocument( aqlFields( $asked , $docRef , $this->container , $init ) ) ] : [] ) ,
                ] ;

                $edges = $this->namedRelations( $filterAuthorized( $edges ) , $names ) ;
                $joins = $this->namedRelations( $filterAuthorized( $joins ) , $names ) ;
            }
            else
            {
                $edges = $filterAuthorized( $edges ) ;
                $joins = $filterAuthorized( $joins ) ;

                // A document that holds a locked field is closed : it only gives its relations.
                if( hasLockedField( $projections , $init ) )
                {
                    $documents = [ aqlDocument() ] ;
                }
            }

            $relations = [] ;
            if( !empty( $joins ) )
            {
                buildJoinVariables( $variables , $joins , $docRef , $this->container , $init ) ;
                foreach ( $joins as $key => $options )
                {
                    $key = $options[ Arango::NAME ] ?? $key ;
                    $relations[] = keyValue( $key , notNull( $key ) ) ;
                }

            }

            if( !empty( $edges ) )
            {
                buildEdgesVariables( $variables , $edges , $docRef , $this->container , $init ) ;
                foreach( $edges as $key => $options )
                {
                    $key = $options[ Arango::NAME ] ?? $key ;
                    $relations[] = keyValue( $key , notNull( $key ) ) ;
                }
            }

            if( !empty( $relations ) )
            {
                $documents[] = aqlDocument( $relations ) ;
            }

            $query[] = aqlReturn( count( $documents ) > 1 ? merge( $documents ) : $documents[ 0 ] ?? aqlDocument() ) ;
        }
        else
        {
            if( $hasFields )
            {
                // Definition-level gating: a relation marker whose edge/join definition
                // declares a denied `AQL::REQUIRES` is purged BEFORE the two walks below,
                // so the `LET` (buildVariables) and the projected key (aqlFields) stay
                // symmetric — the same fields array feeds both.
                $queryFields = authorizeRelationFields( $queryFields , $edges , $joins , $init ) ;

                // The relation LET sub-queries (built here) and the RETURN projection
                // (aqlFields below) must anchor on the SAME document variable — the loop
                // variable of the enclosing query. We pass $docRef verbatim: in a main
                // query it is 'doc', in a vertex traversal it is the outer loop variable
                // (e.g. 'vertex'). Prefixing it with 'doc_' here would emit a start vertex
                // ('doc_vertex') that no FOR ever binds, unlike the facet helpers which
                // open their own correlated FOR for that alias. This mirrors the '*' branch
                // above, which already passes $docRef untouched.
                buildVariables( $variables , $queryFields , $edges , $joins , $this->container , $docRef , $init ) ;
                $document = aqlDocument( aqlFields( $queryFields , $docRef , $this->container , $init ) ) ;
            }
            else
            {
                $invalidType = get_debug_type( $fields ) ;

                $fields = match( true )
                {
                    is_string ( $fields ) ,
                    is_array  ( $fields ) => $this->fieldNames( $fields ) ,
                    default               => null ,
                };

                if( $fields === null )
                {
                    throw new InvalidArgumentException(sprintf('Expected $fields to be string, array or "*", got %s', $invalidType)) ;
                }

                $document = $this->storedAttributes( array_filter( $fields , $readable ) , $docRef ) ;
            }

            $query[] = $isVariable ? aqlLet( $varName , $document ) : aqlReturn( $document ) ;
        }

        return compile( $query )  ;
    }

    /**
     * Reads a list of field names, given as an array or as a comma-separated text. The empty ones are dropped.
     *
     * @param array<int,string>|string|null $names
     *
     * @return array<int,string>
     */
    private function fieldNames( array|string|null $names ) :array
    {
        $names = is_string( $names ) ? array_map( 'trim' , explode( Char::COMMA , $names ) ) : $names ?? [] ;

        return array_values( array_filter( $names , static fn( string $name ) :bool => $name !== Char::EMPTY ) ) ;
    }

    /**
     * Filters fields based on an optional skin.
     *
     * @param array<string, mixed> $fields Fields to filter
     * @param string|null          $skin   Skin to match
     *
     * @return array<string, mixed> Filtered fields
     */
    private function filterFieldsBySkin( array $fields , ?string $skin ) :array
    {
        return array_filter
        (
            $fields ,
            fn($opts, $key) => matchesSkin( $opts[ Field::SKINS ] ?? null , $skin ) ,
            ARRAY_FILTER_USE_BOTH
        ) ;
    }

    /**
     * Resolves the name of the `LET` variable a relation field is bound to: the
     * one **declared** on the field, or a generated one.
     *
     * A relation is projected through a `LET`, and that variable needs a name no
     * other field can collide with — hence the generated `author_e1626906831`,
     * random by design. The cost of that randomness is that **nothing else can
     * refer to the variable**: it is not knowable when the model is declared, so
     * a sort, a filter or any other clause wanting to reach the projected
     * relation has nothing to name.
     *
     * Declaring `Field::UNIQUE` answers that, and the option is now honoured
     * rather than overwritten. Two guards come with it, because a name that
     * reaches the query text unchecked is a name that can break it:
     *
     * - the declared value passes {@see assertAttributeName()}, so it cannot
     *   smuggle anything into the `LET`;
     * - a duplicate is refused by the caller ({@see prepareQueryFields()}), since
     *   two `LET`s sharing a name compile to a query that runs and answers the
     *   wrong thing — the silent failure this library refuses.
     *
     * Without a declaration the generated name is byte for byte the one emitted
     * before, so nothing moves for an existing model.
     *
     * @param string      $key       Base field key.
     * @param string|null $filter    Filter type.
     * @param string|null $parentKey Optional parent key.
     * @param array       $options   The raw field declaration. Reads `Field::UNIQUE`.
     *
     * @return string|null The declared or generated variable name.
     *
     * @throws ValidationException When the declared name is not a safe attribute name.
     */
    private function generateUniqueKey( string $key , ?string $filter, ?string $parentKey = null , array $options = [] ): ?string
    {
        $declared = $options[ Field::UNIQUE ] ?? null ;

        if ( $declared !== null )
        {
            assertVariableName( $declared ) ; // it lands in the query as a LET identifier, not a path.
            return $declared ;
        }

        $prefix = $parentKey ? $parentKey . Char::UNDERLINE : Char::EMPTY ;
        return match( $filter )
        {
            Filter::EDGE , Filter::EDGES , Filter::EDGES_COUNT => randomKey( $prefix . $key , self::EDGE_SUFFIX   ) ,
            Filter::JOIN , Filter::JOINS , Filter::JOINS_COUNT => randomKey( $prefix . $key , self::JOIN_SUFFIX   ) ,
            Filter::UNIQUE_NAME                                => randomKey( $prefix . $key , self::UNIQUE_SUFFIX ) ,
            default                                            => $key
        };
    }

    /**
     * Keeps the relations asked by their name.
     *
     * An alias (`'members' => 'roles'`) takes the definition of its target, which may not be asked itself.
     *
     * @param array<string,mixed> $definitions The edges or the joins of the model.
     * @param array<int,string>   $names       The names asked.
     *
     * @return array<string,mixed> The definitions of these names.
     */
    private function namedRelations( array $definitions , array $names ) :array
    {
        $named = [] ;

        foreach ( $definitions as $key => $definition )
        {
            if ( is_string( $definition ) )
            {
                $definition = $definitions[ $definition ] ?? null ;
                $name       = $key ; // the alias goes out under its own name
            }
            else
            {
                $name = $definition[ Arango::NAME ] ?? $key ;
            }

            if ( is_array( $definition ) && in_array( $name , $names , true ) )
            {
                $named[ $key ] = [ ...$definition , Arango::NAME => $name ] ;
            }
        }

        return $named ;
    }

    /**
     * Normalize a field definition into a structured array for queries.
     *
     * - Converts string filters to array
     * - Handles subfields for DOCUMENT or MAP filters
     * - Generates unique keys for special filters
     *
     * The sub-fields of a structural filter (WRAP, DOCUMENT, MAP) are prepared
     * recursively with the SAME skin, so a `Field::SKINS` marker on a nested
     * sub-field is honored at every depth — with the level-one rules: a sub-field
     * without a marker is always kept, and a `null` skin keeps everything.
     * When the skin filters out ALL the declared sub-fields, the method returns
     * `null` and the field itself is dropped from the projection (key absent).
     *
     * A structural field can also declare per-skin alternative sub-projections
     * through `AQL::SKIN_FIELDS` (same table shape and resolution order as an
     * edge/join definition). A declared table that resolves to nothing for the
     * requested skin drops the field the same way (returns `null`).
     *
     * @param string $key Field name
     * @param array $options Field options, may include:
     *  - Field::FILTER
     *  - Field::NAME
     *  - Field::QUOTED
     *  - Field::FIELDS (for DOCUMENT or MAP)
     * @param ?string $parentKey The Optional parent key
     * @param ?string $skin Optional skin propagated to the nested sub-fields.
     *
     * @return array<string, mixed>|null Normalized field definition, or `null` when the
     *                                   skin removed every declared sub-field.
     *
     * @throws ValidationException
     *
     * @example
     * ```
     * $normalized = $this->normalizeFieldDefinition( 'permissions',
     * [
     *     Field::FILTER => Filter::EDGES,
     *     Field::SKINS => [Skin::FULL]
     * ]);
     * ```
     */
    private function normalizeFieldDefinition
    (
        string  $key              ,
        array   $options   = []   ,
        ?string $parentKey = null ,
        ?string $skin      = null
    )
    : ?array
    {
        $filter = $options[ Field::FILTER ] ?? null ;

        // A structural field (WRAP / DOCUMENT / MAP) can declare per-skin alternative
        // sub-projections through AQL::SKIN_FIELDS, beside (or instead of) the single
        // Field::FIELDS. The resolution reuses the shared helper — [$skin] → ['*'] →
        // Field::FIELDS → null — so the semantics match the edge/join definitions and
        // the model root. Without a declared table, this reads Field::FIELDS verbatim.
        $hasSkinBuckets = is_array( $options[ AQL::SKIN_FIELDS ] ?? null ) ;
        $subFields      = $hasSkinBuckets ? resolveSkinFields( $options , $skin ) : ( $options[ Field::FIELDS ] ?? null ) ;

        // A declared table that resolves to nothing for the requested skin (no bucket,
        // no '*' fallback, no Field::FIELDS — or an explicitly empty bucket) reads as
        // « nothing is planned for this skin » : the field itself is dropped from the
        // projection. Keeping it would leak the raw sub-document (the DOCUMENT
        // no-fields fallback) or break the query (the WRAP no-fields guard).
        if ( $hasSkinBuckets && empty( $subFields ) && ( $filter === Filter::WRAP || $filter === Filter::DOCUMENT || $filter === Filter::MAP ) )
        {
            return null ;
        }

        // Field::FILTER is seeded from the already-resolved filter; every other
        // scalar marker is copied verbatim from self::NORMALIZED_MARKERS — the single
        // source of truth a new Field:: marker must be registered in (see the const).
        $definition = [ Field::FILTER => $filter ] ;

        foreach ( self::NORMALIZED_MARKERS as $marker )
        {
            $definition[ $marker ] = $options[ $marker ] ?? null ;
        }

        $definition = clean( $definition , CleanFlag::NULLS ) ;

        if ( $filter === Filter::WRAP )
        {
            // Filter::WRAP wraps the reference itself under the key — like DOCUMENT/MAP it is rendered inline
            // (no LET variable on the WRAP entry itself, so no Field::UNIQUE). Keep the projected sub-fields
            // (recursively prepared with the SAME skin, so a nested Field::SKINS marker is honored at every
            // depth and a nested edge/join marker gets its own generated Field::UNIQUE) ; the Field::RAW
            // opt-in is already preserved above. When the skin removes every declared sub-field, the whole
            // wrapped field is dropped (a WRAP without fields nor RAW would throw downstream).
            if ( !empty( $subFields ) )
            {
                $prepared = $this->prepareQueryFields( $subFields , $skin ) ;

                if ( $prepared === null )
                {
                    return null ;
                }

                $definition[ Field::FIELDS ] = $prepared ;
            }

            // The wrapped reference can carry its own relations : a Field::EDGES / Field::JOINS map
            // declares the sub-traversals (edges) or stored-reference resolutions (joins) that start
            // from the wrapped vertex and nest under the wrapped key. Each map is kept verbatim (the
            // same shape as a model-level edges/joins registry) — buildVariables() descends into it
            // and buildEdgeVariable() / buildJoinVariable() prepare each target later on. The matching
            // cardinality marker lives in the wrapped Field::FIELDS (Filter::EDGE / EDGES / EDGES_COUNT
            // or Filter::JOIN / JOINS), exactly like a top-level projection.
            $edges = $options[ Field::EDGES ] ?? [] ;
            if ( !empty( $edges ) )
            {
                $definition[ Field::EDGES ] = $edges ;
            }

            $joins = $options[ Field::JOINS ] ?? [] ;
            if ( !empty( $joins ) )
            {
                $definition[ Field::JOINS ] = $joins ;
            }
        }
        else if ( ( $filter === Filter::DOCUMENT || $filter === Filter::MAP ) && !empty( $subFields ) )
        {
            // Same deep-skin contract as WRAP above : the sub-fields are prepared with the
            // request skin, and a fully-filtered projection drops the parent field itself
            // (a DOCUMENT without fields would otherwise fall back to the RAW sub-document).
            $prepared = $this->prepareQueryFields( $subFields , $skin ) ;

            if ( $prepared === null )
            {
                return null ;
            }

            $definition[ Field::FIELDS ] = $prepared ;

            $joins = $options[ Field::JOINS ] ?? [] ;
            if ( !empty( $joins ) )
            {
                $definition[ Field::JOINS ] = $joins ;
            }

            $edges = $options[ Field::EDGES ] ?? [] ;
            if ( !empty( $edges ) )
            {
                $definition[ Field::EDGES ] = $edges ;
            }
        }
        else
        {
            $definition[ Field::UNIQUE ] = $this->generateUniqueKey( $key , $filter , $parentKey , $options ) ;
        }

        return array_filter( $definition , fn($v) => $v !== null ) ;
    }

    /**
     * Writes the document made of some stored attributes, read as they are.
     *
     * @param array<int,string> $names  The names of the attributes.
     * @param string            $docRef The document variable.
     *
     * @return string `{name:doc.name}`, or `{}` without any name.
     */
    private function storedAttributes( array $names , string $docRef ) :string
    {
        $attributes = array_map( static fn( string $name ) :string => keyValue( $name , key( $name , $docRef ) ) , $names ) ;

        return aqlDocument( compile( $attributes , Char::COMMA . Char::SPACE ) ) ;
    }
}
