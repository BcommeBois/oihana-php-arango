<?php

namespace oihana\arango\models\traits\aql;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\enums\AggregatablePolicy;
use oihana\arango\models\enums\Group;
use oihana\arango\models\enums\facets\FacetAggregator;
use oihana\arango\models\interfaces\AggregateExpression;
use oihana\arango\exceptions\RequestValidationException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionException;

use oihana\enums\Char;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use function oihana\arango\db\functions\arrays\length;
use function oihana\arango\db\helpers\alterExpression;
use function oihana\arango\db\helpers\assertAttributeName;
use function oihana\arango\db\helpers\assertVariableName;
use function oihana\arango\db\operations\aqlAsc;
use function oihana\arango\db\operations\aqlDesc;
use function oihana\arango\models\helpers\edges\buildEdgeGroupExpression;
use function oihana\arango\models\helpers\edges\resolveEdgeContext;
use function oihana\arango\models\helpers\isAuthorized;
use function oihana\arango\db\helpers\requestAlt;
use function oihana\arango\models\helpers\normalizeSortable;
use function oihana\arango\models\helpers\permissions\alteredRead;
use function oihana\arango\models\helpers\permissions\edgeProjections;
use function oihana\arango\models\helpers\permissions\isReadAuthorized;
use function oihana\arango\models\helpers\permissions\modelProjections;
use function oihana\arango\models\helpers\permissions\visibleKey;
use function oihana\core\strings\compile;
use function oihana\core\strings\func;
use function oihana\core\strings\key;

/**
 * Translates the high-level {@see Arango::GROUP} spec ({@see Group}) into the raw
 * `COLLECT` spec consumed by {@see \oihana\arango\db\operations\aqlCollect()} and
 * {@see \oihana\arango\db\operations\aqlCollectReturn()} in
 * {@see \oihana\arango\models\traits\queries\ListQueryTrait::buildListQuery()}.
 *
 * It is the `COLLECT` counterpart of {@see FacetTrait}, reusing the same engines:
 * - {@see FacetAggregator} for the aggregate functions (`sum`→`SUM`, …),
 * - the `alt` engine ({@see alterExpression()}) for grouping-key transforms,
 * - the `key()` helper to prefix fields with the document reference.
 *
 * A raw {@see Arango::COLLECT} spec is passed through untouched when no
 * {@see Arango::GROUP} is supplied, so power users keep full control.
 *
 * ### One gate per half, both closed until declared
 * `by` goes through {@see GroupTrait::$groupable} and `agg` through
 * {@see GroupTrait::$aggregatable}: without a declared whitelist, nothing is
 * groupable and nothing is aggregatable. An undeclared dimension is refused ;
 * {@see GroupTrait::$aggregatablePolicy} says whether an undeclared aggregate is
 * dropped, refused outright, or let through. Both halves are permission-gated the
 * same way, on the resolved path, so a field hidden from reading is neither a
 * dimension nor an aggregate : it is dropped, without an error.
 *
 * @see GroupTrait::prepareCollect() The entry point.
 */
trait GroupTrait
{
    use BindTrait ;

    /**
     * Optional whitelist/mapping of aggregatable fields: `urlKey => fieldPath`.
     *
     * It is the `agg` counterpart of {@see GroupTrait::$groupable}, with one
     * deliberate difference: it keys on the **field token**, not on the output
     * name. In `[ 'total' => 'sum:speed' ]` the name `total` is chosen freely by
     * the client — whitelisting it would mean nothing — while `speed` is the token
     * this map resolves (to `speed.value`, say).
     *
     * The gate is **fail-closed**: `null` (no whitelist) means **nothing is
     * aggregatable**. A `MAX` returns a whole value of its field, so on the parent of
     * a locked field, or on a field no projection serves, it would hand over what
     * reading hides. {@see GroupTrait::$aggregatablePolicy} says what an undeclared
     * aggregate meets.
     *
     * A whitelisted field is further permission-gated (`Field::REQUIRES` inherited
     * from the projection), so a field hidden from reading cannot be aggregated on
     * (`MAX`/`MIN`/`AVG`/`SUM` leak a bound of its values).
     *
     * @var array<string,string|array<int,string>>|null
     */
    public ?array $aggregatable = null ;

    /**
     * What happens to an aggregate absent from {@see GroupTrait::$aggregatable}:
     * one of the {@see AggregatablePolicy} codes.
     *
     * `null` resolves to {@see AggregatablePolicy::DROP}, whether a whitelist is
     * declared or not.
     */
    public ?string $aggregatablePolicy = null ;

    /**
     * Initializes the {@see GroupTrait::$aggregatable} whitelist and its policy from
     * the model options.
     *
     * The whitelist is normalised through {@see normalizeSortable()}, so the three
     * `sortable` notations are accepted and may be mixed: the associative
     * `urlKey => fieldPath`, the indexed shorthand `fieldName` (token equals field),
     * and the indexed alias `[ urlKey => fieldPath ]`.
     *
     * @param array $init The model options (`Arango::AGGREGATABLE`, `Arango::AGGREGATABLE_POLICY`).
     *
     * @return static
     */
    public function initializeAggregatable( array $init = [] ) :static
    {
        $this->aggregatable       = normalizeSortable( $init[ Arango::AGGREGATABLE ] ?? $this->aggregatable ) ;
        $this->aggregatablePolicy = $init[ Arango::AGGREGATABLE_POLICY ] ?? $this->aggregatablePolicy ;
        return $this ;
    }

    /**
     * Optional whitelist/mapping of groupable dimensions: `urlKey => fieldPath`.
     * A plain list of fields is accepted too, see {@see GroupTrait::initializeGroupable()}.
     *
     * When set, only whitelisted {@see Group::BY} keys are allowed and each
     * resolves to its real field path (decoupling the public group key from the
     * internal attribute, like {@see SortTrait::$sortable}). The gate is
     * **fail-closed**: `null` (no whitelist) means **nothing is groupable** — a
     * client key never reaches `doc.<key>`. An undeclared key is refused, as an
     * undeclared filter or facet is. A whitelisted dimension is further
     * permission-gated (`Field::REQUIRES` inherited from the projection): a field
     * hidden from reading is dropped, without an error that would name it.
     *
     * @var array<string,string>|null
     */
    public ?array $groupable = null ;

    /**
     * Initializes the {@see GroupTrait::$groupable} whitelist from the model options.
     *
     * The whitelist is normalised through {@see normalizeSortable()}, so the three
     * `sortable` notations are accepted and may be mixed. One name differs : a path
     * given alone takes the name {@see GroupTrait::normalizeGroupFields()} gives it in
     * a request, `address.city` → `address_city`, since a dimension is an AQL variable.
     *
     * @param array $init The model options (`Arango::GROUPABLE`).
     *
     * @return static
     *
     * @example
     * ```php
     * $this->initializeGroupable( [ Arango::GROUPABLE => [ 'category' , 'address.city' , [ 'year' => 'created' ] ] ] ) ;
     * // [ 'category' => 'category' , 'address_city' => 'address.city' , 'year' => 'created' ]
     * ```
     */
    public function initializeGroupable( array $init = [] ) :static
    {
        $groupable = $init[ Arango::GROUPABLE ] ?? $this->groupable ;

        foreach ( $groupable ?? [] as $key => $field )
        {
            if ( is_int( $key ) && is_string( $field ) )
            {
                $groupable[ $key ] = [ $this->groupVariable( $field ) => $field ] ;
            }
        }

        $this->groupable = normalizeSortable( $groupable ) ;
        return $this ;
    }

    /**
     * Tells whether a list query built from `$init` carries a `COLLECT`.
     *
     * 🔑 **A grouped row is not a document.** After a `COLLECT` the projection is
     * made of the declared variables — the dimensions, the aggregates, the count —
     * and nothing of the collection's own shape survives. Hydrating such a row in
     * the model's schema keeps only the names that class happens to declare, so the
     * list and stream entry points read this to decide whether their result is taken
     * raw.
     *
     * 🚨 **The test is the emitted `COLLECT`, not the requested one.** A group spec
     * whose every dimension is closed by the permission gate, and which carries no
     * aggregate nor count, emits no `COLLECT` at all: the query still returns
     * documents, and they must still be hydrated. The emptiness test
     * below mirrors, key for key, the one of {@see \oihana\arango\db\operations\aqlCollect()}.
     *
     * The spec is resolved a second time rather than carried over from
     * {@see \oihana\arango\models\traits\queries\ListQueryTrait::buildListQuery()},
     * which already knows the answer: the reading stays self-contained, and no
     * shared signature has to grow a return channel for it. Nothing is bound along
     * the way — {@see \oihana\arango\models\traits\aql\BindTrait::binder()} builds a
     * throwaway map when it is handed none.
     *
     * @param array $init The list query options.
     *
     * @return bool True when the built query groups its rows.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function isGroupedQuery( array $init = [] ) :bool
    {
        $spec = $this->prepareCollect( $init ) ;

        return !empty( $spec[ AQL::ASSIGN     ] )
            || !empty( $spec[ AQL::AGGREGATE  ] )
            || !empty( $spec[ AQL::WITH_COUNT ] ) ;
    }

    /**
     * Names the aggregates of a {@see Arango::GROUP} spec that **add up** — the
     * `sum` and the `avg` — and nothing else.
     *
     * 🚨 **Those are the only ones that compute a figure, and a computed float carries
     * noise.** `SUM` and `AVERAGE` add binary floats, and the store hands the result
     * back as it is : `1380913.4299999992` where every sheet holds cents. A `min` and a
     * `max` return a value some document holds, a `count` an integer, a dimension a
     * stored value — none of them is touched, since none was computed.
     *
     * 🔑 **Read from the request, not from the compiled spec.** The friendly spec
     * names each aggregate with its code (`'sum:amount'`) ; a raw {@see Arango::COLLECT}
     * spec is code written by hand, whose author decides what it serves — it names
     * nothing here. The whitelist and the permission gate are not replayed : an
     * aggregate they refused is absent from the row, and a name absent from a row
     * costs nothing to {@see \oihana\arango\models\helpers\shedAggregateNoise()}.
     *
     * @param array $init The list query options.
     *
     * @return array<int,string> The variable names of the summed and averaged aggregates.
     */
    public function summedAggregates( array $init = [] ) :array
    {
        $group = $init[ Arango::GROUP ] ?? null ;
        $agg   = is_array( $group ) ? ( $group[ Group::AGG ] ?? null ) : null ;

        if ( !is_array( $agg ) )
        {
            return [] ;
        }

        $names = [] ;

        foreach ( $agg as $name => $definition )
        {
            [ $code ] = $this->normalizeAggregate( $definition ) ;

            if ( in_array( $code , [ FacetAggregator::SUM , FacetAggregator::AVG ] , true ) )
            {
                $names[] = (string) $name ;
            }
        }

        return $names ;
    }

    /**
     * Resolves the `COLLECT` spec for a list query.
     *
     * Translates a friendly {@see Arango::GROUP} spec ({@see Group::BY},
     * {@see Group::AGG}, {@see Group::COUNT}, {@see Group::ALT}) into the raw
     * {@see \oihana\arango\db\operations\aqlCollect()} keys. Falls back to the raw
     * {@see Arango::COLLECT} spec (or an empty array) when no group is requested.
     *
     * @param array  $init   The list query options.
     * @param string $docRef The document reference grouping fields are read from.
     *
     * @return array The raw COLLECT spec (`AQL::ASSIGN`, `AQL::AGGREGATE`, `AQL::WITH_COUNT`).
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function prepareCollect( array $init = [] , string $docRef = AQL::DOC , ?array &$binds = null ) :array
    {
        $group = $init[ Arango::GROUP ] ?? null ;

        if ( !is_array( $group ) || empty( $group ) )
        {
            return $init[ Arango::COLLECT ] ?? [] ;
        }

        $spec      = [] ;
        $assign    = $this->collectAssign( $group , $docRef , $init , $binds ) ;
        $aggregate = $this->collectAggregate( $group , $docRef , $init , $binds ) ;

        if ( !empty( $assign ) )
        {
            $spec[ AQL::ASSIGN ] = $assign ;
        }

        // Per-group count: WITH COUNT INTO when alone, LENGTH(1) aggregate when
        // combined with other aggregates (AGGREGATE and WITH COUNT are exclusive).
        $count    = $group[ Group::COUNT ] ?? null ;
        $countVar = match( true )
        {
            $count === true                                  => Group::COUNT_NAME ,
            is_string( $count ) && $count !== Char::EMPTY    => $count ,
            default                                          => null ,
        } ;

        if ( $countVar !== null )
        {
            assertVariableName( $countVar , fromRequest: true ) ; // the client's name, written in the query.

            if ( empty( $aggregate ) )
            {
                $spec[ AQL::WITH_COUNT ] = $countVar ;
            }
            else
            {
                $aggregate[ $countVar ] = length( 1 ) ;
            }
        }

        if ( !empty( $aggregate ) )
        {
            $spec[ AQL::AGGREGATE ] = $aggregate ;
        }

        return $spec ;
    }

    /**
     * Builds the `SORT` clause applied to a grouped result, from {@see Group::SORT}.
     *
     * The sort operates on group/aggregate variable names (never on `doc`, which
     * is out of scope after `COLLECT`): a CSV with a leading `-` for descending,
     * e.g. `'-count'` → `count DESC`, `'category,-total'` → `category ASC, total DESC`.
     *
     * @param array $init The list query options.
     *
     * @return string|null The inner sort expression, or null when none.
     */
    public function prepareGroupSort( array $init = [] , ?array $availableVars = null ) :?string
    {
        $group = $init[ Arango::GROUP ] ?? null ;
        $sort  = is_array( $group ) ? ( $group[ Group::SORT ] ?? null ) : null ;

        if ( !is_string( $sort ) || $sort === Char::EMPTY )
        {
            return null ;
        }

        $parts = [] ;
        foreach ( explode( Char::COMMA , $sort ) as $token )
        {
            $token = trim( $token ) ;
            if ( $token === Char::EMPTY )
            {
                continue ;
            }

            $desc = $token[ 0 ] === Char::HYPHEN ;
            $name = $desc ? ltrim( $token , Char::HYPHEN ) : $token ;

            // Guardrail: only sort on group/aggregate variables actually emitted.
            // A dimension dropped by the permission gate leaves no variable, so
            // sorting on it would reference an undefined name (invalid AQL).
            if ( $availableVars !== null && !in_array( $name , $availableVars , true ) )
            {
                continue ;
            }

            $parts[] = $desc ? aqlDesc( $name ) : aqlAsc( $name ) ;
        }

        return empty( $parts ) ? null : compile( $parts , Char::COMMA . Char::SPACE ) ;
    }

    /**
     * Resolves an aggregate field token against {@see GroupTrait::$aggregatable},
     * applying {@see GroupTrait::$aggregatablePolicy} when the token is undeclared.
     *
     * A declared token always resolves to its mapped path, whatever the policy — so
     * the whitelist doubles as a pure `publicKey => fieldPath` alias map. An
     * undeclared one is answered by the policy: passed through
     * ({@see AggregatablePolicy::OPEN}), dropped ({@see AggregatablePolicy::DROP}),
     * or refused ({@see AggregatablePolicy::STRICT}). An unrecognised policy code
     * drops, so a typo closes the gate rather than opening it.
     *
     * 🚨 This gate answers for the **whitelist only**, never for the permission gate
     * that follows it. A whitelisted field refused by `Field::REQUIRES` is dropped in
     * silence even under `STRICT`: an error naming a protected field would tell the
     * client that field exists — the very oracle the permission gate closes.
     *
     * A declared entry may also be an {@see AggregateExpression} rather than a path,
     * which is handed back as it is: what it reads and what it compiles is decided
     * further down, by {@see GroupTrait::aggregateExpression()}. Only a **declared**
     * entry can be one — `OPEN` answers an undeclared token with the client's own
     * token, which is a path by construction.
     *
     * @param string $field The field token written by the client (`sum:speed` → `speed`).
     * @param string $name  The aggregate output name, quoted in the strict error.
     *
     * @return string|AggregateExpression|null The resolved field path, the declared expression,
     *                                          or `null` when the aggregate is dropped.
     *
     * @throws ValidationException Under {@see AggregatablePolicy::STRICT}, naming the refused token, and
     *                             under {@see AggregatablePolicy::OPEN} when the token is not a field path.
     */
    private function aggregatableEntry( string $field , string $name ) :string|AggregateExpression|null
    {
        $aggregatable = $this->aggregatable ;

        if ( is_array( $aggregatable ) && array_key_exists( $field , $aggregatable ) )
        {
            $entry = $aggregatable[ $field ] ;

            if ( $entry instanceof AggregateExpression )
            {
                return $entry ;
            }

            $path = is_string( $entry ) || is_array( $entry ) ? key( $entry ) : Char::EMPTY ;
            return $path === Char::EMPTY ? null : $path ;
        }

        $policy = $this->aggregatablePolicy ?? AggregatablePolicy::DROP ;

        if ( $policy === AggregatablePolicy::OPEN )
        {
            assertAttributeName( $field , fromRequest: true ) ; // the client's own path, written in the query.
            return $field ;
        }

        return match( $policy )
        {
            AggregatablePolicy::STRICT => throw new RequestValidationException( sprintf( 'The aggregate "%s" targets a field that is not aggregatable: "%s".' , $name , $field ) ) ,
            default                    => null ,
        } ;
    }

    /**
     * Resolves a declared {@see AggregateExpression} into the operand the aggregate
     * function wraps, or `null` when it must be withdrawn.
     *
     * 🚨 **Every path the expression reads is gated, and one refusal is enough.** A
     * path-based aggregate has a single path to check; an expression has several —
     * that is what it is for. Checking none of them, or only the first, would make a
     * derived expression the way around `Field::REQUIRES`: a field closed to the
     * projection would come back out as a sum, in silence, without a single existing
     * essay turning red.
     *
     * ⚠ **An empty `paths()` withdraws the aggregate.** An expression that declares
     * no path declares that it reads nothing. Read as "nothing to gate", it would be
     * precisely the hole above; read as a refusal, a mis-declaration costs the
     * aggregate and shows. The refusal is silent, like every permission refusal here
     * — naming a protected field would tell the client it exists.
     *
     * The attribute-name guard does not apply: an expression is not an attribute
     * name, and its paths are never interpolated — they only feed the gate. What
     * replaces that guard is origin, not trust: an expression is always a
     * declaration of the consumer's own code, reachable only through a public key
     * already on the whitelist, and any value from the request goes through
     * {@see Arango::BINDER}.
     *
     * @param AggregateExpression $expression The declared expression.
     * @param string              $docRef     The document reference to read from.
     * @param array               $init       The query init, carrying the binder and the authorizer.
     *
     * @return string|null The per-document expression, or `null` when the aggregate is dropped.
     */
    private function aggregateExpression( AggregateExpression $expression , string $docRef , array $init ) :?string
    {
        $paths = $expression->paths() ;

        if ( empty( $paths ) )
        {
            return null ;
        }

        foreach ( $paths as $path )
        {
            if ( !isReadAuthorized( (string) $path , modelProjections( $this ) , $init ) )
            {
                return null ;
            }
        }

        return $expression->compile( $docRef , $init ) ;
    }

    /**
     * Builds the `AQL::AGGREGATE` map from {@see Group::AGG}.
     *
     * An entry of the whitelist may be an {@see AggregateExpression} instead of a
     * path, in which case the engine wraps what the expression compiles rather than
     * `doc.<path>` — one function, one **computed** operand.
     *
     * @param array  $group  The group spec.
     * @param string $docRef The document reference.
     * @param array  $init   The query init.
     * @param array|null $binds The bind map, by reference: an expression binds its values through it.
     *
     * @return array `[ outName => 'FN(doc.field)' ]`.
     *
     * @throws ValidationException
     */
    private function collectAggregate( array $group , string $docRef , array $init = [] , ?array &$binds = null ) :array
    {
        $agg = $group[ Group::AGG ] ?? null ;
        if ( !is_array( $agg ) || empty( $agg ) )
        {
            return [] ;
        }

        // An expression may carry values, and a value never reaches the query text:
        // it is bound. Same channel as the `alt` chains of collectAssign().
        $init[ Arango::BINDER ] = $this->binder( $binds ) ;

        $out = [] ;
        foreach ( $agg as $name => $definition )
        {
            // The client's name, written in the query. Checked before the gates: refused
            // only past them, it would tell a readable field from a locked one.
            assertVariableName( (string) $name , fromRequest: true ) ;

            [ $code , $field ] = $this->normalizeAggregate( $definition ) ;

            $function = FacetAggregator::getAlias( $code ) ;
            if ( $function === null || $field === null )
            {
                continue ;
            }

            // Aggregatable whitelist: the client token resolves to its real field
            // path, and an undeclared one meets the model's policy (pass, drop, or
            // fail). Runs *before* the permission gate, so the two refusals stay
            // distinguishable — see aggregatableField().
            $entry = $this->aggregatableEntry( (string) $field , (string) $name ) ;
            if ( $entry === null )
            {
                continue ;
            }

            // A declared expression carries its own guards — it reads several paths,
            // and it writes its own AQL, so neither the single-path gate nor the
            // attribute-name guard below applies to it.
            if ( $entry instanceof AggregateExpression )
            {
                $expression = $this->aggregateExpression( $entry , $docRef , $init ) ;

                if ( $expression !== null )
                {
                    $out[ $name ] = func( $function , $expression ) ;
                }

                continue ;
            }

            // Permission gate: aggregating a field hidden from the projection leaks
            // a bound of its value (MAX/MIN/AVG/SUM) — the aggregate is dropped. The
            // whole path is gated (not only its root), and so is what its value holds :
            // the biggest `address` gives its city.
            if ( !isReadAuthorized( $entry , modelProjections( $this ) , $init ) )
            {
                continue ;
            }

            assertAttributeName( $entry ) ; // guards against AQL injection through the field path.

            // A list keeps only the elements the response shows (Field::WHERE).
            $read = visibleKey( $entry , $docRef , modelProjections( $this ) , $init ) ;

            if ( $read !== null )
            {
                $out[ $name ] = func( $function , $read ) ;
            }
        }

        return $out ;
    }

    /**
     * Builds the `AQL::ASSIGN` map from {@see Group::BY} and {@see Group::ALT}.
     *
     * @param array  $group  The group spec.
     * @param string $docRef The document reference.
     *
     * @return array `[ varName => 'doc.field' | 'FN(doc.field)' ]`.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    /**
     * Resolves a grouping dimension that reads a value on the document at the
     * other end of a relation, or null when the permission refuses it.
     *
     * A grouped query never projects — `doc` is consumed by the `COLLECT`, and
     * `returnFields()` is not called — so there is no `LET` to name, unlike the
     * relational sort. The dimension carries its own traversal instead, written
     * inline in the `COLLECT` by {@see buildEdgeGroupExpression()}.
     *
     * Three declarations cannot be honoured, and each is refused rather than
     * dropped, with a `500`: an undeclared key is a fault of the request, while these
     * are faults in the model that only its author can fix.
     *
     * - the named relation is **not declared** in `AQL::EDGES`, so there is no
     *   traversal to compile;
     * - it is not a **singular** relation. Grouping on a plural one has no sound
     *   answer: kept as an array the dimension groups by the *combination*, and
     *   unwound before the `COLLECT` it counts a multi-vertex document once per
     *   vertex, **inflating every other aggregate of the same `COLLECT`**;
     * - no `Field::PATH` says which field of the related document labels the group.
     *
     * **Permission** follows the relation: an explicit `Field::REQUIRES` on the
     * dimension wins, otherwise the subject declared on the relation field is
     * inherited. The lock of the relation itself (`AQL::REQUIRES` in `AQL::EDGES`)
     * and those of the related document always count. Grouping by a field hidden
     * from reading would return its distinct values in clear.
     *
     * @param string $var   The dimension key (the URL key).
     * @param array  $entry The groupable definition (`AQL::EDGE`, `Field::PATH`, `Field::REQUIRES`).
     * @param array  $init  The request-level init. Reads `Arango::AUTHORIZER`.
     * @param mixed  $alt   The `alt` chain the request applies to the dimension.
     *
     * @return string|null The dimension expression, or null when refused by permission.
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ValidationException When the declaration cannot be honoured.
     */
    private function groupRelationDimension( string $var , array $entry , array $init , mixed $alt = null ) :?string
    {
        $relation = $entry[ AQL::EDGE ] ;
        $edges    = property_exists( $this , 'edges' ) ? $this->edges : null ;

        $definition = is_array( $edges ) ? ( $edges[ $relation ] ?? null ) : null ;

        if ( !is_array( $definition ) )
        {
            throw new ValidationException( sprintf
            (
                'Cannot group through "%s": no such relation is declared in AQL::EDGES, so there is no traversal to compile.' ,
                is_scalar( $relation ) ? $relation : get_debug_type( $relation ) ,
            )) ;
        }

        $fields = property_exists( $this , 'fields' ) ? $this->fields : null ;
        $field  = is_array( $fields ) ? ( $fields[ $relation ] ?? null ) : null ;

        if ( !is_array( $field ) || ( $field[ Field::FILTER ] ?? null ) !== Filter::EDGE )
        {
            throw new ValidationException( sprintf
            (
                'Cannot group through "%s": only a singular Filter::EDGE relation can be a dimension. A plural one has no scalar value to group by, and unwinding it would inflate every other aggregate of the same COLLECT.' ,
                $relation ,
            )) ;
        }

        $path = $entry[ Field::PATH ] ?? null ;

        if ( $path === null )
        {
            throw new ValidationException( sprintf
            (
                'Cannot group through "%s": no Field::PATH declares which field of the related document labels the group.' ,
                $relation ,
            )) ;
        }

        assertAttributeName( compile( $path , Char::DOT ) ) ; // a path INSIDE the related document.

        $requires = $entry[ Field::REQUIRES ] ?? $field[ Field::REQUIRES ] ?? null ;

        if ( !isAuthorized( $definition , $init ) || ( $requires !== null && !isAuthorized( [ Field::REQUIRES => $requires ] , $init ) ) )
        {
            return null ;
        }

        $container               = property_exists( $this , 'container' ) ? $this->container : null ;
        [ $edges , , $direction ] = resolveEdgeContext( $definition , $container ) ;
        $path                     = compile( $path , Char::DOT ) ;
        $projections              = edgeProjections( $edges , $direction ) ;
        [ $read , $whole ]        = alteredRead( $path , $alt ) ;

        if ( !isReadAuthorized( $read , $projections , $init , $whole ) )
        {
            return null ;
        }

        // A list keeps only the elements the related model shows (Field::WHERE).
        $value = visibleKey( $path , $var . '_v' , $projections , $init , substr( $read , strlen( $path ) + 1 ) , whole : $whole ) ;

        return $value === null ? null : buildEdgeGroupExpression( $var , $definition , $path , AQL::DOC , $container , $value ) ;
    }

    private function collectAssign( array $group , string $docRef , array $init = [] , ?array &$binds = null ) :array
    {
        $fields = $this->normalizeGroupFields( $group[ Group::BY ] ?? null ) ;
        if ( empty( $fields ) )
        {
            return [] ;
        }

        // `?group={"alt":…}` is a request slot: each chain is presumed to come from the
        // wire, so its parameters are bound rather than written into the query.
        $alt    = $group[ Group::ALT ] ?? [] ;
        $assign = [] ;

        $init[ Arango::BINDER ] = $this->binder( $binds ) ;
        foreach ( $fields as $var => $field )
        {
            // The variable (URL key) must be whitelisted and resolves to its field path. Without a
            // declared `$groupable`, nothing is groupable : a client key never reaches doc.<key>.
            // Dropped, it would leave one line for the whole set, which reads as a real group.
            if ( !array_key_exists( $var , $this->groupable ?? [] ) )
            {
                throw new RequestValidationException( sprintf( 'The group key "%s" is not groupable.' , $var ) ) ;
            }
            $field = $this->groupable[ $var ] ;

            // A dimension naming a relation (`AQL::EDGE`) groups by a value living
            // on the document at the other end of an edge — a different expression
            // and a different permission, so it is resolved apart.
            if ( is_array( $field ) && isset( $field[ AQL::EDGE ] ) )
            {
                $chain      = requestAlt( is_array( $alt ) ? ( $alt[ $var ] ?? null ) : null ) ;
                $expression = $this->groupRelationDimension( $var , $field , $init , $chain ) ;

                if ( $expression !== null )
                {
                    $assign[ $var ] = alterExpression( $expression , $chain , $init ) ;
                }

                continue ;
            }

            // Permission gate: grouping by a field hidden from the projection
            // (Field::REQUIRES) would leak its distinct values — the dimension is
            // dropped (an output, not a constraint, so removing it leaks nothing).
            // The whole path is gated (not only its root), and so is what its value
            // holds : a group by `address` gives each city.
            $chain            = requestAlt( is_array( $alt ) ? ( $alt[ $var ] ?? null ) : null ) ;
            [ $path , $whole ] = alteredRead( (string) $field , $chain ) ;

            if ( !isReadAuthorized( $path , modelProjections( $this ) , $init , $whole ) )
            {
                continue ;
            }

            assertAttributeName( $field ) ; // guards against AQL injection through the field path.

            // A list keeps only the elements the response shows (Field::WHERE).
            $read = visibleKey( $field , $docRef , modelProjections( $this ) , $init , substr( $path , strlen( $field ) + 1 ) , whole : $whole ) ;

            if ( $read !== null )
            {
                $assign[ $var ] = alterExpression( $read , $chain , $init ) ;
            }
        }

        return $assign ;
    }

    /**
     * Names the variable of a dimension given by its field alone : `address.city` → `address_city`.
     */
    private function groupVariable( string $field ) :string
    {
        return str_replace( Char::DOT , Char::UNDERLINE , $field ) ;
    }

    /**
     * Normalizes an aggregate definition into a `[ code, field ]` pair.
     *
     * Accepts `'sum:amount'` (string), `['sum','amount']` (list) or
     * `[ Group::FUNC => 'sum' , Group::FIELD => 'amount' ]`.
     *
     * @param mixed $definition
     *
     * @return array{0:?string,1:?string}
     */
    private function normalizeAggregate( mixed $definition ) :array
    {
        if ( is_string( $definition ) )
        {
            $definition = explode( Char::COLON , $definition , 2 ) ;
        }

        if ( is_array( $definition ) )
        {
            return [ $definition[ Group::FUNC ] ?? $definition[ 0 ] ?? null , $definition[ Group::FIELD ] ?? $definition[ 1 ] ?? null ] ;
        }

        return [ null , null ] ;
    }

    /**
     * Normalizes {@see Group::BY} into a `[ varName => field ]` map.
     *
     * - CSV string `'category,status'` → `[ 'category' => 'category', 'status' => 'status' ]`.
     * - list `['category','status']`   → same.
     * - assoc `['year' => 'created']`   → kept as-is.
     *
     * Dotted fields yield underscore variable names (`address.city` → `address_city`).
     *
     * @param mixed $by
     *
     * @return array<string,string>
     */
    private function normalizeGroupFields( mixed $by ) :array
    {
        if ( is_string( $by ) )
        {
            $by = explode( Char::COMMA , $by ) ;
        }

        if ( !is_array( $by ) || empty( $by ) )
        {
            return [] ;
        }

        $fields = [] ;
        foreach ( $by as $var => $field )
        {
            $field = is_string( $field ) ? trim( $field ) : $field ;
            if ( !is_string( $field ) || $field === Char::EMPTY )
            {
                continue ;
            }

            // List/CSV entries are keyed by position → derive the variable name
            // from the field (dots become underscores for a valid identifier).
            $name = is_int( $var ) ? $this->groupVariable( $field ) : $var ;

            $fields[ $name ] = $field ;
        }

        return $fields ;
    }
}
