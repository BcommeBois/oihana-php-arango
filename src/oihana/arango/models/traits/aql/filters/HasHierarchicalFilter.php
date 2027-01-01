<?php

namespace oihana\arango\models\traits\aql\filters;

use Exception;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;
use org\schema\constants\Schema;
use ReflectionException;
use RuntimeException;

use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\db\enums\Operator;
use oihana\arango\models\enums\filters\FilterType;
use oihana\arango\models\utils\FilterPath;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Comparator;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Filter;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\exceptions\RequestValidationException;
use oihana\enums\Boolean;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\reflect\exceptions\ConstantException;
use oihana\traits\ContainerTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerAwareTrait;

use function oihana\arango\db\binds\aqlBindCollection;
use function oihana\arango\db\functions\arrays\flatten;
use function oihana\arango\db\functions\isArray;
use function oihana\arango\db\functions\length;
use function oihana\arango\db\operators\in;
use function oihana\arango\db\operators\logicalNot;
use function oihana\arango\db\operators\ternary;
use function oihana\arango\db\helpers\aqlArray;
use function oihana\arango\db\operations\aqlFilter;
use function oihana\arango\db\operations\aqlFor;
use function oihana\arango\db\operations\aqlLimit;
use function oihana\arango\db\operations\aqlReturn;
use function oihana\arango\db\operations\aqlTraversal;
use function oihana\arango\db\helpers\requestAlt;
use function oihana\arango\db\helpers\resolveTraversalQuantifier;
use function oihana\arango\models\helpers\buildComparison;
use function oihana\arango\models\helpers\edges\edgeTraversalOptions;
use function oihana\arango\models\helpers\edges\filterVertexExists;
use function oihana\arango\models\helpers\edges\getEdges;
use function oihana\arango\models\helpers\edges\resolveEdgeDepthRange;
use function oihana\arango\models\helpers\edges\resolveEdgeDirection;
use function oihana\arango\models\helpers\edges\resolveEdgeTarget;
use function oihana\arango\models\helpers\edges\resolveEdgeVertexScope;
use function oihana\arango\models\helpers\edges\resolveEdgeWhere;
use function oihana\arango\models\helpers\extractNestedRelations;
use function oihana\arango\models\helpers\joins\joinKeyPaths;
use function oihana\arango\models\helpers\joins\resolveJoinConditions;
use function oihana\arango\models\helpers\isAuthorized;
use function oihana\arango\models\helpers\permissions\filterRead;
use function oihana\arango\models\helpers\permissions\isReadAuthorized;
use function oihana\arango\models\helpers\permissions\modelProjections;
use function oihana\arango\models\helpers\unknownFilterKey;
use function oihana\arango\models\helpers\parseFilterSegment;
use function oihana\arango\models\helpers\writeCustomFilter;
use function oihana\core\callables\resolveCallable;
use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\compile;
use function oihana\core\strings\key;
use function oihana\core\strings\predicate;

trait HasHierarchicalFilter
{
    use ContainerTrait   ,
        LoggerAwareTrait ;

    /**
     * Prepare a hierarchical filter from the declarative `AQL::FILTERS` configuration.
     *
     * Entry point of the dotted-key grammar: the caller's `key` is split on `.` and each
     * segment is walked against the configuration of the level it belongs to, crossing
     * nested objects, array expansions, edges and joins until a leaf is reached.
     *
     * ```php
     * // ?filter={ "key":"address.city" , "val":"Paris" }
     * // -> doc.address.city == @value
     * ```
     *
     * @param array  $init   The filter parameters (`key`, `val`, `op`, `alt`, `quant`, …).
     * @param array  &$binds The bind variables, populated by reference.
     * @param string $docRef The document reference the condition is written against.
     * @param array  $auth   The caller's permission context, consulted by the leaf gate so a
     *                       locked field is neutralised to `false` rather than dropped.
     *
     * @return string|null The AQL condition, or `null` when the key is empty or the path is
     *                     not declared filterable.
     *
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws RequestValidationException When the request itself is refused (unknown operator,
     *                                    unusable quantifier).
     * @throws RuntimeException When the configuration names a relation or a model that cannot
     *                          be resolved.
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function prepareHierarchicalFilter
    (
        array  $init   ,
        array  &$binds ,
        string $docRef = AQL::DOC ,
        array  $auth   = []
    )
    : ?string
    {
        $filterKey = $init[ FilterParam::KEY ] ?? null ;

        if ( !$filterKey )
        {
            return null;
        }

        $segments = explode(Char::DOT , $filterKey ) ;

        return $this->buildFilterRecursive
        (
            segments      : $segments            ,
            filters       : $this->filters ?? [] ,
            init          : $init                ,
            binds         : $binds               ,
            docRef        : $docRef              ,
            auth          : $auth                ,
            projections   : $this->filterProjections( $auth ) ,
        );
    }

    /**
     * Build filter condition recursively through path segments.
     *
     * @param array      $segments      Remaining segments to process; the first is consumed here.
     * @param array      $filters       The `AQL::FILTERS` configuration of the current level.
     * @param array      $init          The original filter parameters.
     * @param array      &$binds        The bind variables, populated by reference.
     * @param string     $docRef        The document reference of the current level.
     * @param array      $parentPath    The accumulated path from parent segments, used for
     *                                  error reporting and for the full leaf key.
     * @param array      $currentEdges  The edges definitions in scope, empty to fall back to
     *                                  the model's own.
     * @param array      $currentJoins  The joins definitions in scope, empty to fall back to
     *                                  the model's own.
     * @param array      $auth          The caller's permission context.
     * @param array      $projections   The projections of the model being walked — it follows the
     *                                  relations, so a leaf is always gated against the fields
     *                                  of the model that actually holds it. Empty when the
     *                                  model declares no projection.
     * @param array      $fieldPath     The path relative to `$projections`, extended by each
     *                                  nested object and reset whenever a relation is crossed.
     *
     * @return string|null The AQL condition, or `null` when the segment is not declared
     *                     filterable or no handler could be found for the leaf.
     *
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws RequestValidationException When the request itself is refused.
     * @throws RuntimeException When a relation reference cannot be resolved.
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function buildFilterRecursive
    (
        array  $segments          ,
        array  $filters           ,
        array  $init              ,
        array  &$binds            ,
        string $docRef            ,
        array  $parentPath    = []   ,
        array  $currentEdges  = []   ,
        array  $currentJoins  = []   ,
        array  $auth          = []   ,
        array  $projections   = []   ,
        array  $fieldPath     = []   ,
    )
    : ?string
    {
        // Unreachable via the public path: the entry splits a non-empty key and
        // every recursive call only happens for a non-last (non-empty) segment.
        // @codeCoverageIgnoreStart
        if ( empty( $segments ) )
        {
            return null ;
        }
        // @codeCoverageIgnoreEnd

        $currentSegment = array_shift( $segments ) ;
        $isLast         = empty( $segments ) ;

        // Use current edges/joins or fall back to model's edges/joins
        $availableEdges = !empty( $currentEdges ) ? $currentEdges : ( $this->edges ?? [] ) ;
        $availableJoins = !empty( $currentJoins ) ? $currentJoins : ( $this->joins ?? [] ) ;

        // Parse current segment
        $segmentInfo = parseFilterSegment
        (
            segment    : $currentSegment  ,
            filters    : $filters         ,
            edges      : $availableEdges  ,
            joins      : $availableJoins  ,
            parentPath : $parentPath      ,
            container  : $this->container ,
        );

        // If it's the last segment, delegate to the leaf logic — unless the
        // segment is itself a relation (edge/join), in which case there is no
        // leaf field: it is a pure existence/absence check on the relation
        // (e.g. `members[*]` with `quant`), routed to the traversal builders.
        if ( $isLast )
        {
            return match( $segmentInfo->type )
            {
                Filter::EDGE, Filter::EDGES => $this->buildEdgeTraversal
                (
                    remainingSegments : []              ,
                    segmentInfo       : $segmentInfo    ,
                    init              : $init           ,
                    binds             : $binds          ,
                    docRef            : $docRef         ,
                    availableEdges    : $availableEdges ,
                    auth              : $auth           ,
                ),
                Filter::JOIN, Filter::JOINS => $this->buildJoinTraversal
                (
                    remainingSegments : []              ,
                    segmentInfo       : $segmentInfo    ,
                    init              : $init           ,
                    binds             : $binds          ,
                    docRef            : $docRef         ,
                    availableJoins    : $availableJoins ,
                    auth              : $auth           ,
                ),
                default => $this->buildLeafCondition( $segmentInfo , $init , $binds , $docRef , $projections , $fieldPath , $auth ),
            };
        }

        // Not last - must traverse structure
        return match( $segmentInfo->type )
        {
            Filter::DOCUMENT => $this->buildDocumentTraversal
            (
                $segments      ,
                $segmentInfo   ,
                $init          ,
                $binds         ,
                $docRef        ,
                $auth          ,
                $projections   ,
                $fieldPath     ,
            ),
            Filter::ARRAY_EXPANSION => $this->buildArrayTraversal
            (
                $segments      ,
                $segmentInfo   ,
                $init          ,
                $binds         ,
                $docRef        ,
                $auth          ,
                $projections   ,
                $fieldPath     ,
            ),
            Filter::EDGE, Filter::EDGES => $this->buildEdgeTraversal
            (
                remainingSegments : $segments       ,
                segmentInfo       : $segmentInfo    ,
                init              : $init           ,
                binds             : $binds          ,
                docRef            : $docRef         ,
                availableEdges    : $availableEdges ,
                auth              : $auth           ,
            ),
            Filter::JOIN, Filter::JOINS => $this->buildJoinTraversal
            (
                remainingSegments : $segments       ,
                segmentInfo       : $segmentInfo    ,
                init              : $init           ,
                binds             : $binds          ,
                docRef            : $docRef         ,
                availableJoins    : $availableJoins ,
                auth              : $auth           ,
            ),
            // A path that goes on under a LEAF : the key exists, declared as a scalar,
            // and the request treats it as an object (`assignedSeller.id` where
            // `assignedSeller` is a code). There is nothing to traverse, and `null`
            // here used to drop the whole filter — the collection came back whole.
            // Refused, and the refusal says the spelling that would work.
            default => throw new RequestValidationException( sprintf
            (
                'The filter key "%s"%s is not an object : write it "%s".' ,
                $currentSegment ,
                $parentPath === [] ? Char::EMPTY : sprintf( ' at "%s"' , implode( Char::DOT , $parentPath ) ) ,
                implode( Char::DOT , [ ...$parentPath , $currentSegment ] )
            ))
        };
    }

    /**
     * Build an array expansion traversal (`contactPoint[*].email`).
     *
     * The remaining segments are folded back into a single flat key so the array filter
     * can emit the inline expansion in one predicate.
     *
     * @param array      $remainingSegments The segments below the array, addressing the element
     *                                      sub-field.
     * @param FilterPath $segmentInfo       The parsed array segment.
     * @param array      $init              The original filter parameters.
     * @param array      &$binds            The bind variables, populated by reference.
     * @param string     $docRef            The document reference holding the array.
     * @param array      $auth              The caller's permission context.
     * @param array      $projections       The projections of the model holding the array.
     * @param array      $fieldPath         The path relative to `$projections`.
     *
     * @return string|null The AQL condition, or `false` when the sub-field is refused by the
     *                     permission gate.
     *
     * @throws BindException
     * @throws RequestValidationException When the request itself is refused.
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function buildArrayTraversal
    (
        array      $remainingSegments   ,
        FilterPath $segmentInfo         ,
        array      $init                ,
        array      &$binds              ,
        string     $docRef              ,
        array      $auth          = []   ,
        array      $projections   = []   ,
        array      $fieldPath     = []   ,
    )
    : ?string
    {
        $currentKey = end($segmentInfo->path ) ;
        $cleanKey   = str_replace( Operator::ARRAY_EXPANSION , '' , $currentKey ) ;

        // Permission gate (Option B): the object-array leaf (`contactPoint[*].email`)
        // inherits the Field::REQUIRES of its exact sub-field in the current model's
        // projection. A refused sub-field neutralises the whole predicate to `false`
        // (never dropped) — the edge/join short-circuit then sinks the traversal.
        $leafRelative = implode( Char::DOT , [ ...$fieldPath , $cleanKey , ...$remainingSegments ] ) ;

        // A list named last asks for its elements, gated on their own below : only its own lock counts here.
        $isInnerList       = str_ends_with( (string) end( $remainingSegments ) , Operator::ARRAY_EXPANSION ) ;
        [ $path , $whole ] = $isInnerList ? [ $leafRelative , false ] : filterRead( $leafRelative , $init ) ;

        if ( !isReadAuthorized( $path , $projections , $auth , $whole ) )
        {
            return Boolean::FALSE ;
        }

        // The element sub-field is held to the declared sub-filters, as a `match` is :
        // `inventoryLevel[*].foo` used to compile `CURRENT.foo == @v` unchecked and
        // answer an empty page in `200` — a plausible answer to a question nobody
        // could have asked. A list declaring no sub-filters stays free, as it is for
        // a `match`.
        $this->refuseUndeclaredArrayLeaf( $segmentInfo->nestedFilters ?? [] , $remainingSegments , $segmentInfo->path ) ;

        $nestedPath = implode(Char::DOT , $remainingSegments ) ;
        $fullPath   = $cleanKey . Operator::ARRAY_EXPANSION . Char::DOT . $nestedPath ;

        // 🚨 A LIST named last, inside this list (`stops[*].scans[*]`) : its elements
        // are the question — a `match` on them, or how many there are. Handed to the
        // array filter as a plain key, the `match` was left behind and the list was
        // compared to nothing ; it is answered here, as a list of the first level is,
        // on the elements flattened across the outer list.
        if ( $isInnerList )
        {
            $visible = $this->visibleList( substr( $fullPath , 0 , -strlen( Operator::ARRAY_EXPANSION ) ) , $docRef , $init , $projections , $auth , implode( Char::DOT , $fieldPath ) ) ;

            if ( $visible === null )
            {
                return Boolean::FALSE ;
            }

            return $this->buildInnerListCondition
            (
                $visible ,
                $this->innerListFilters( $segmentInfo->nestedFilters ?? [] , $remainingSegments ) ,
                $init ,
                $binds ,
                str_replace( Operator::ARRAY_EXPANSION , Char::EMPTY , $leafRelative ) ,
                $projections   ,
                $auth ,
                implode( Char::DOT , [ ...$segmentInfo->path , ...$remainingSegments ] ) ,
            ) ;
        }

        // Create init for array field — forward `alt` so the inline expansion
        // condition (CURRENT.<field>) is wrapped like the flat filters.
        $arrayInit =
        [
            FilterParam::KEY => $fullPath ,
            FilterParam::VAL => $init[ FilterParam::VAL ] ?? null,
            FilterParam::OP  => $init[ FilterParam::OP  ] ?? null,
            FilterParam::ALT => $init[ FilterParam::ALT ] ?? null,
        ];

        // Forward the `quant` element-axis quantifier only on a single-level
        // object array (one `[*]`). Multi-level traversal is out of scope: the
        // level the quantifier binds to would be ambiguous, so it keeps the
        // legacy ANY behaviour (existential LENGTH(...) > 0).
        if ( isset( $init[ FilterParam::QUANT ] ) && substr_count( $fullPath , Operator::ARRAY_EXPANSION ) === 1 )
        {
            $arrayInit[ FilterParam::QUANT ] = $init[ FilterParam::QUANT ] ;
        }

        $source = $this->visibleSource( FilterType::ARRAY , $arrayInit , $docRef , $projections , $auth , implode( Char::DOT , $fieldPath ) ) ;

        return $source === null ? Boolean::FALSE : $this->prepareFilterArray( $source[ 0 ] , $binds , $source[ 1 ] , $source[ 2 ] ) ;
    }

    /**
     * Build a nested object traversal (`address.city`).
     *
     * A nested document stays inside the SAME model, so the projection is carried over
     * unchanged and only the relative field path is extended.
     *
     * @param array      $remainingSegments The segments below the object.
     * @param FilterPath $segmentInfo       The parsed object segment.
     * @param array      $init              The original filter parameters.
     * @param array      &$binds            The bind variables, populated by reference.
     * @param string     $docRef            The document reference holding the object.
     * @param array      $auth              The caller's permission context.
     * @param array      $projections       The projections of the model holding the object.
     * @param array      $fieldPath         The path relative to `$projections`, extended with
     *                                      this object's key before recursing.
     *
     * @return string|null The AQL condition built from the segments below, or `null` when none
     *                     could be resolved.
     *
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws RequestValidationException When the request itself is refused.
     * @throws RuntimeException When a relation reference below cannot be resolved.
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    /**
     * The condition on a list named last inside another list (`stops[*].scans[*]`) :
     * a `match` on its elements, or how many of them there are.
     *
     * Both read the elements **flattened across the outer list** — every scan of every
     * stop. Unflattened, `doc.stops[*].scans[*]` is one list per stop, and its length is
     * the number of stops.
     *
     * - **A `match`** keeps its guards : the sub-fields it names are held to the
     *   permissions of the projection and to the sub-filters the inner list declares,
     *   then the condition is built by the array filter, which flattens a nested list
     *   before counting. A `quant` is not applied : the level it would count is
     *   ambiguous.
     * - **Without one**, the question is the cardinality, in the vocabulary of a list of
     *   the first level : nothing or `any` for « at least one », `none` for « not
     *   one », an integer for « at least n ». `all` is refused, there being no
     *   condition to satisfy.
     *
     * @param string                 $listKey       The fully qualified key of the inner list, without its marker (`doc.stops[*].scans`).
     * @param array<array-key,mixed> $declared      The sub-filters the inner list declares.
     * @param array                  $init          The filter parameters.
     * @param array|null             &$binds        The bind variables, populated by reference.
     * @param string                 $relativeBase  The path of the inner list in the projection (`stops.scans`).
     * @param array                  $projections   The projections the path is resolved against.
     * @param array                  $auth          The caller's permission context.
     * @param string                 $at            The list as the request spelled it, named by a refusal.
     *
     * @return string
     *
     * @throws BindException
     * @throws RequestValidationException When the `match` or the quantifier is refused.
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function buildInnerListCondition
    (
        string  $listKey       ,
        array   $declared      ,
        array   $init          ,
        ?array  &$binds        ,
        string  $relativeBase  ,
        array   $projections   ,
        array   $auth          ,
        string  $at            ,
    )
    : string
    {
        $match = $init[ FilterParam::MATCH ] ?? null ;

        if ( is_array( $match ) )
        {
            if ( !$this->matchFieldsAuthorized( $match , $relativeBase , $projections , $auth , requestAlt( $init[ FilterParam::ALT ] ?? null ) ) )
            {
                return Boolean::FALSE ;
            }

            return $this->buildMatchCondition
            (
                $match ,
                $binds ,
                $listKey ,
                $declared ,
                requestAlt( $init[ FilterParam::ALT ] ?? null ) ,
                null ,
                $at ,
            ) ;
        }

        $quantifier = resolveTraversalQuantifier( $init[ FilterParam::QUANT ] ?? null ) ;

        if ( $quantifier->negate )
        {
            throw new RequestValidationException( sprintf
            (
                "The 'all' quantifier requires a condition to satisfy at path: %s. " .
                "Use 'none' to match documents holding no element." ,
                $at
            ) ) ;
        }

        return predicate
        (
            leftOperand  : length( flatten( $listKey . Operator::ARRAY_EXPANSION , substr_count( $listKey , Operator::ARRAY_EXPANSION ) ) ) ,
            operator     : $quantifier->comparator ,
            rightOperand : (string) $quantifier->threshold ,
        ) ;
    }

    /**
     * The sub-filters the last list of a path declares, walked from the sub-filters of
     * the list the path starts under — empty when a level declares none.
     *
     * @param array<array-key,mixed> $declared The sub-filters of the outer list.
     * @param array<string>          $segments The segments below it, down to the inner list.
     *
     * @return array<array-key,mixed>
     */
    private function innerListFilters( array $declared , array $segments ) : array
    {
        foreach ( $segments as $segment )
        {
            $definition = $declared[ str_replace( Operator::ARRAY_EXPANSION , Char::EMPTY , $segment ) ] ?? null ;
            $declared   = is_array( $definition ) && is_array( $definition[ AQL::FILTERS ] ?? null ) ? $definition[ AQL::FILTERS ] : [] ;
        }

        return $declared ;
    }

    /**
     * Refuses an element sub-field the list does not declare, following the path when
     * it goes on under a declared object (`offers[*].seller.id`).
     *
     * A list declared without sub-filters is free : nothing to check against, the
     * same rule the `match` form applies. A path that goes on under a declared scalar
     * is refused like any path under a leaf, with the spelling that would work.
     *
     * @param array<array-key,mixed> $declared The nested `AQL::FILTERS` of the list.
     * @param array<string>          $segments The segments below the list.
     * @param array<string>          $path     The path of the list, as the request spelled it.
     *
     * @return void
     *
     * @throws RequestValidationException When a segment is unknown, or goes on under a scalar.
     */
    private function refuseUndeclaredArrayLeaf( array $declared , array $segments , array $path ) : void
    {
        foreach ( $segments as $index => $segment )
        {
            if ( $declared === [] )
            {
                return ;
            }

            $clean = str_replace( Operator::ARRAY_EXPANSION , Char::EMPTY , $segment ) ;

            // 🚨 The rest of the path may be declared flat at this level
            // (`'seller.id' => …`) : the `match` spelling reads that declaration, and
            // both spellings read the same rule ({@see isDeclaredFilterPath()}).
            $rest = array_slice( $segments , $index ) ;

            if ( count( $rest ) > 1 && array_key_exists( implode( Char::DOT , $rest ) , $declared ) )
            {
                return ;
            }

            if ( !array_key_exists( $clean , $declared ) )
            {
                throw unknownFilterKey( $clean , $path ) ;
            }

            if ( $index === count( $segments ) - 1 )
            {
                return ;
            }

            $definition = $declared[ $clean ] ;

            if ( !is_array( $definition ) || !is_array( $definition[ AQL::FILTERS ] ?? null ) )
            {
                throw new RequestValidationException( sprintf
                (
                    'The filter key "%s" at "%s" is not an object : write it "%s".' ,
                    $clean ,
                    implode( Char::DOT , $path ) ,
                    implode( Char::DOT , [ ...$path , $segment ] )
                )) ;
            }

            $declared = $definition[ AQL::FILTERS ] ;
            $path[]   = $segment ;
        }
    }

    private function buildDocumentTraversal
    (
        array      $remainingSegments   ,
        FilterPath $segmentInfo         ,
        array      $init                ,
        array      &$binds              ,
        string     $docRef              ,
        array      $auth          = []   ,
        array      $projections   = []   ,
        array      $fieldPath     = []   ,
    )
    : ?string
    {
        $currentKey   = end($segmentInfo->path );
        $nestedDocRef = key( $currentKey , $docRef ) ;

        // A nested document stays in the SAME model: keep $projections and extend
        // the relative field path so the leaf gate sees the exact sub-field
        // (e.g. `address.city`) — not only the root segment.
        $fieldPath[] = str_replace( Operator::ARRAY_EXPANSION , Char::EMPTY , (string) $currentKey ) ;

        return $this->buildFilterRecursive
        (
            segments      : $remainingSegments ,
            filters       : $segmentInfo->nestedFilters ?? [] ,
            init          : $init,
            binds         : $binds ,
            docRef        : $nestedDocRef ,
            parentPath    : $segmentInfo->path , // Pass accumulated path
            auth          : $auth ,
            projections   : $projections   ,
            fieldPath     : $fieldPath ,
        );
    }

    /**
     * Build edge traversal
     *
     * @param array $remainingSegments The remaining path segments to process.
     * @param FilterPath $segmentInfo The current segment information with nested relations.
     * @param array $init The original filter parameters.
     * @param array $binds The bind variables array.
     * @param string $docRef The current document reference.
     * @param array $availableEdges The edges definitions in scope at this level.
     * @param array $auth The caller's permission context. The relation itself is gated here;
     *                    the target model's own projection then gates the leaf below.
     *
     * @return string|null The AQL condition for the edge traversal, `false` when the relation is
     *                     refused, or `null` when the inner condition could not be resolved.
     *
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException If edge configuration is invalid or not found.
     * @throws RequestValidationException When the request itself is refused — an unusable
     *                                    `quant`, or an operator this leaf cannot honour.
     * @throws RuntimeException When the edge or its model cannot be resolved.
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function buildEdgeTraversal
    (
        array      $remainingSegments ,
        FilterPath $segmentInfo       ,
        array      $init              ,
        array      &$binds            ,
        string     $docRef            ,
        array      $availableEdges    = [] ,
        array      $auth              = [] ,
    )
    : ?string
    {
        $relationRef = $segmentInfo->relationRef ;

        $edgeConfig = $availableEdges[ $relationRef ] ?? null ;

        // Unreachable: parseFilterSegment already validated that $relationRef
        // exists in this same edges map (it throws otherwise) before the segment
        // is classified as an edge and routed here.
        // @codeCoverageIgnoreStart
        if ( !$edgeConfig )
        {
            $pathStr = implode( '.' , $segmentInfo->path ) ;
            throw new RuntimeException( "Edge '$relationRef' not found for path: $pathStr");
        }
        // @codeCoverageIgnoreEnd

        // Permission gate (relation level): a relation locked at its definition
        // (AQL::REQUIRES on the edge config, the same subject read by the projection
        // gate) cannot be filtered through — the whole traversal is neutralised to
        // `false`, so a relation hidden from the response stays unfilterable.
        if ( !isAuthorized( $edgeConfig , $auth ) )
        {
            return Boolean::FALSE ;
        }

        $edges = getEdges($edgeConfig[ AQL::MODEL ] ?? null , $this->container ) ;
        if ( !( $edges instanceof Edges ) )
        {
            $pathStr = implode( '.' , $segmentInfo->path ) ;
            throw new RuntimeException( "Invalid edge model '$relationRef' at path: $pathStr" ) ;
        }

        $edgeCollection = $edges->collection;
        $direction      = resolveEdgeDirection( $edgeConfig ) ;
        $vertexID       = uniqid( 'v_' ) ;

        // Get the target model to extract its edges/joins for next level
        $targetModel = resolveEdgeTarget( $edges , $direction ) ;
        $nextLevel   = extractNestedRelations
        (
            config      : $edgeConfig   ,
            targetModel : $targetModel  ,
        ) ;

        // The `quant` quantifier shapes the existence check: any (> 0, default),
        // none (== 0), or « at least n » (>= n, counted without LIMIT).
        $quantifier = resolveTraversalQuantifier( $init[ FilterParam::QUANT ] ?? null ) ;

        // Build the leaf condition for the remaining path, if any. With no
        // remaining segment the traversal is a pure existence/absence check
        // (no FILTER clause on the vertex).
        $innerCondition = null ;

        if ( !empty( $remainingSegments ) )
        {
            $innerCondition = $this->buildFilterRecursive
            (
                segments      : $remainingSegments                ,
                filters       : $segmentInfo->nestedFilters ?? [] ,
                init          : $init                             ,
                binds         : $binds                            ,
                docRef        : $vertexID                         ,
                parentPath    : $segmentInfo->path                ,
                currentEdges  : $nextLevel[ AQL::EDGES ]          ,
                currentJoins  : $nextLevel[ AQL::JOINS ]          ,
                auth          : $auth                             ,
                projections   : modelProjections( $targetModel ) , // switch to the target model's projection
                fieldPath     : []                               , // relative path resets across the relation
            );

            // Permission gate (Option B): a leaf refused inside the traversal
            // neutralises the WHOLE traversal to `false` — returned BEFORE the
            // quantifier negation below, so a refused leaf under `all`/`none` can
            // never become `NOT(false) = true` (an existence oracle).
            if ( $innerCondition === Boolean::FALSE )
            {
                return Boolean::FALSE ;
            }

            if ( !$innerCondition )
            {
                $pathStr = implode( '.' , $segmentInfo->path ) ;
                $this->logger->warning( "Failed to build inner condition for edge at path: $pathStr" ) ;
                return null ;
            }
        }

        // `all` → keep documents whose every linked vertex satisfies the leaf,
        // i.e. none violates it: negate the leaf and require zero matches. A leaf
        // condition is mandatory — there is nothing to satisfy otherwise.
        if ( $quantifier->negate )
        {
            if ( $innerCondition === null )
            {
                $pathStr = implode( '.' , $segmentInfo->path ) ;
                throw new RequestValidationException
                (
                    "The 'all' quantifier requires a condition to satisfy at path: $pathStr. " .
                    "Use 'none' to match documents with no related match."
                ) ;
            }

            $innerCondition = logicalNot( $innerCondition , true ) ;
        }

        // 🚨 The traversal walks the relation the PROJECTION walks : the same depth
        // (AQL::MIN_DEPTH / AQL::MAX_DEPTH), the same row scope (AQL::WHERE keeps the
        // vertices the relation yields, AQL::PRUNE stops the walk), the same start
        // (Arango::SOURCE) and the same traversal options — read through the helpers
        // the projection and the count read. A filter that walked one level, or ignored
        // the scope, retained a document by a vertex the response does not show.
        //
        // The scope is POSITIVE whatever the quantifier : it says which vertices the
        // relation holds ; only the leaf is negated under `all`.
        [ $minDepth , $maxDepth ] = resolveEdgeDepthRange ( $edgeConfig ) ;
        [ $where    , $prune    ] = resolveEdgeVertexScope( $edgeConfig , $vertexID ) ;

        // AQL::EDGE_WHERE keeps the edges of the relation's own kind : the edge is
        // named only when the condition reads it.
        $edgeID    = $vertexID . '_e' ;
        $edgeWhere = resolveEdgeWhere( $edgeConfig , $edgeID ) ;

        $source = $edgeConfig[ Arango::SOURCE ] ?? null ;
        $start  = $source !== null ? key( $source , $docRef ) : $docRef ;

        $predicates = array_values( array_filter( [ $where , $edgeWhere , $innerCondition ] , fn( ?string $condition ) => $condition !== null ) ) ;

        $filter = $predicates !== []    ? aqlFilter( $predicates )  : '' ;
        $limit  = $quantifier->useLimit ? aqlLimit ( limit : 1 )    : '' ;

        return betweenParentheses( predicate
        (
            leftOperand : length( compile
            ([
                aqlTraversal
                (
                    [
                        AQL::VERTEX_REF      => $vertexID,
                        AQL::EDGE_REF        => $edgeWhere !== null ? $edgeID : null ,
                        AQL::EDGE_COLLECTION => $edgeCollection,
                        AQL::DIRECTION       => $direction,
                        AQL::START_VERTEX    => $start ,
                        AQL::MIN_DEPTH       => $minDepth ,
                        AQL::MAX_DEPTH       => $maxDepth ,
                        AQL::PRUNE           => $prune ,
                        AQL::OPTIONS         => edgeTraversalOptions( $edgeWhere !== null ) ,
                    ] ,
                    $binds
                ),
                filterVertexExists( $vertexID ) ,
                $filter ,
                $limit  ,
                aqlReturn ( expression : 1 )
            ])),
            operator     : $quantifier->comparator ,
            rightOperand : $quantifier->threshold
        ));
    }

    /**
     * Build join traversal
     *
     * @param array $remainingSegments The remaining path segments to process.
     * @param FilterPath $segmentInfo The current segment information with nested relations.
     * @param array $init The original filter parameters.
     * @param array $binds The bind variables array.
     * @param string $docRef The current document reference.
     * @param array $availableJoins The joins definitions in scope at this level.
     * @param array $auth The caller's permission context. The relation itself is gated here;
     *                    the target model's own projection then gates the leaf below.
     *
     * @return string|null The AQL condition for the join traversal, `false` when the relation is
     *                     refused, or `null` when the inner condition could not be resolved.
     *
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws RequestValidationException When the request itself is refused — an unusable
     *                                    `quant`, or an operator this leaf cannot honour.
     * @throws RuntimeException When the join, its model or its collection cannot be resolved.
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function buildJoinTraversal
    (
        array      $remainingSegments ,
        FilterPath $segmentInfo       ,
        array      $init              ,
        array      &$binds            ,
        string     $docRef            ,
        array      $availableJoins    = [] ,
        array      $auth              = [] ,
    )
    : ?string
    {
        $relationRef = $segmentInfo->relationRef;
        $joinConfig = $availableJoins[ $relationRef ] ?? null ;

        // Unreachable: parseFilterSegment already validated that $relationRef
        // exists in this same joins map (it throws otherwise) before the segment
        // is classified as a join and routed here.
        // @codeCoverageIgnoreStart
        if ( !$joinConfig )
        {
            $pathStr = implode( '.' , $segmentInfo->path ) ;
            throw new RuntimeException("Join '$relationRef' not found for path: $pathStr");
        }
        // @codeCoverageIgnoreEnd

        // Permission gate (relation level): a join locked at its definition
        // (AQL::REQUIRES) cannot be filtered through — neutralised to `false`.
        if ( !isAuthorized( $joinConfig , $auth ) )
        {
            return Boolean::FALSE ;
        }

        $joinKey = $joinConfig[ AQL::KEY   ] ?? Schema::_KEY ;
        $model   = $joinConfig[ AQL::MODEL ] ?? null ;

        if ( !$model )
        {
            $pathStr = implode( '.' , $segmentInfo->path ) ;
            throw new RuntimeException("No model for join: $relationRef at path: $pathStr" ) ;
        }

        $documents  = $model instanceof Documents ? $model : $this->container->get( $model ) ;
        $collection = $documents?->collection;

        if ( !$collection )
        {
            $pathStr = implode( '.' , $segmentInfo->path ) ;
            throw new RuntimeException("Cannot resolve collection: $model at path: $pathStr");
        }

        $joinDocRef = uniqid('join_' ) ;
        $currentKey = end( $segmentInfo->path ) ;

        // 🚨 The key is read where the PROJECTION reads it : Arango::SOURCE anchors it,
        // Arango::PROPERTY is appended (an expansion `[*]` glued to its list), exactly
        // as buildJoinSubquery() does. A filter that read `doc.<field>` compared the
        // wrong value the moment either was declared.
        // The segment of a list join is written with its expansion (`tracks[*]`) : the
        // field it names is the part before it.
        $field   = str_ends_with( $currentKey , Operator::ARRAY_EXPANSION ) ? substr( $currentKey , 0 , -strlen( Operator::ARRAY_EXPANSION ) ) : $currentKey ;
        $anchor  = key( $joinConfig[ Arango::SOURCE ] ?? $field , $docRef ) ;
        $isList  = $segmentInfo->type === Filter::JOINS ;
        $keyPath = $isList
                 ? joinKeyPaths( $anchor , $joinConfig[ AQL::PROPERTY ] ?? null )[ 0 ]
                 : ( isset( $joinConfig[ AQL::PROPERTY ] ) ? key( $joinConfig[ AQL::PROPERTY ] , $anchor ) : $anchor ) ;

        // Get the target model to extract its edges/joins for next level
        $nextLevel = extractNestedRelations
        (
            config      : $joinConfig  ,
            targetModel : $documents   ,
        ) ;

        // The `quant` quantifier shapes the existence check: any (> 0, default),
        // none (== 0), or « at least n » (>= n, counted without LIMIT).
        $quantifier = resolveTraversalQuantifier( $init[ FilterParam::QUANT ] ?? null ) ;

        // Build the leaf condition for the remaining path, if any. With no
        // remaining segment the join is a pure existence/absence check — only
        // the structural key condition constrains the joined document.
        $innerCondition = null ;

        if ( !empty( $remainingSegments ) )
        {
            $innerCondition = $this->buildFilterRecursive
            (
                segments      : $remainingSegments                ,
                filters       : $segmentInfo->nestedFilters ?? [] ,
                init          : $init                             ,
                binds         : $binds                            ,
                docRef        : $joinDocRef                       ,
                parentPath    : $segmentInfo->path                ,
                currentEdges  : $nextLevel[ AQL::EDGES ]          ,
                currentJoins  : $nextLevel[ AQL::JOINS ]          ,
                auth          : $auth                             ,
                projections   : modelProjections( $documents )   , // switch to the joined model's projection
                fieldPath     : []                               , // relative path resets across the relation
            );

            // Permission gate (Option B): a leaf refused inside the join
            // neutralises the WHOLE join to `false` — returned BEFORE the quantifier
            // negation below (same rationale as the edge traversal).
            if ( $innerCondition === Boolean::FALSE )
            {
                return Boolean::FALSE ;
            }

            if ( !$innerCondition )
            {
                return null;
            }
        }

        // `all` → keep documents whose every joined match satisfies the leaf,
        // i.e. none violates it: negate the leaf (the structural key condition
        // stays positive). A leaf condition is mandatory.
        if ( $quantifier->negate )
        {
            if ( $innerCondition === null )
            {
                $pathStr = implode( '.' , $segmentInfo->path ) ;
                throw new RequestValidationException
                (
                    "The 'all' quantifier requires a condition to satisfy at path: $pathStr. " .
                    "Use 'none' to match documents with no related match."
                ) ;
            }

            $innerCondition = logicalNot( $innerCondition , true ) ;
        }

        // 🚨 A LIST join holds several keys : the joined document matches when its key
        // is IN the list. `==` compared a key with a list, which is never true — the
        // filter found nothing, without an error.
        $keyCondition = $isList
                      ? in( key( $joinKey , $joinDocRef ) , betweenParentheses( ternary( isArray( $keyPath ) , $keyPath , aqlArray() ) ) )
                      : predicate( key( $joinKey , $joinDocRef ) , Comparator::EQUAL , $keyPath ) ;

        // 🚨 And the documents the definition masks stay masked : its Arango::CONDITIONS
        // join the key match, POSITIVE whatever the quantifier — like the key itself,
        // they say which documents the relation holds, not what the leaf asks of them.
        // They receive the caller, as they do in the projection : `$init` is the filter here.
        $conditions = [ $keyCondition , ...resolveJoinConditions( $joinConfig , $joinDocRef , $docRef , $auth ) ] ;

        if ( $innerCondition !== null )
        {
            $conditions[] = $innerCondition ;
        }
        $limit        = $quantifier->useLimit ? aqlLimit( limit : 1 ) : '' ;

        return betweenParentheses( predicate
        (
            leftOperand : length(compile
            ([
                aqlFor
                ([
                    AQL::DOC_REF => $joinDocRef,
                    AQL::IN      => aqlBindCollection( $collection , $binds )
                ]),
                aqlFilter ( $conditions ) ,
                $limit ,
                aqlReturn ( expression : 1 )
            ])),
            operator     : $quantifier->comparator ,
            rightOperand : $quantifier->threshold
        ));
    }

    /**
     * Build the leaf condition by delegating to the flat filter helpers.
     *
     * The last segment of the path names an actual field: its declared type selects the
     * helper that knows how to compare it, and a custom callable is honoured as-is.
     *
     * @param FilterPath $segmentInfo   The parsed leaf segment, carrying its declared type and
     *                                  its full path.
     * @param array      $init          The original filter parameters.
     * @param array      &$binds        The bind variables, populated by reference.
     * @param string     $docRef        The document reference the leaf belongs to.
     * @param array      $projections   The projections of the model holding the leaf.
     * @param array      $fieldPath     The path relative to `$projections`, completed here
     *                                  with the leaf key to form the gated path.
     * @param array      $auth          The caller's permission context.
     *
     * @return string|null The AQL condition, `false` when the field is refused by the permission
     *                     gate, or `null` when no handler matches the declared type.
     *
     * @throws RequestValidationException When the caller's own request is refused — the refusal
     *                                    is relayed to them, never swallowed into a dropped
     *                                    filter.
     */
    private function buildLeafCondition
    (
        FilterPath $segmentInfo         ,
        array      $init                ,
        array      &$binds              ,
        string     $docRef              ,
        array      $projections   = []   ,
        array      $fieldPath     = []   ,
        array      $auth          = []   ,
    )
    : ?string
    {
        // Get the current segment key (last element of path)
        $fieldKey = end( $segmentInfo->path ) ;

        // Remove array notation if present (e.g., "email[*]" -> "email")
        $fieldKey = str_replace( Operator::ARRAY_EXPANSION , '' , $fieldKey ) ;

        // Permission gate (Option B): the leaf inherits the Field::REQUIRES of the
        // exact sub-field in the CURRENT model's projection (the target model when a
        // relation was crossed). A refused leaf is neutralised to `false` — never
        // dropped — and, through the edge/join short-circuit, sinks the whole
        // traversal. The relative path (reset across each relation) lets a locked
        // sub-field be seen in depth (`address.city`, `employee[*].salary`).
        $relativePath = implode( Char::DOT , [ ...$fieldPath , $fieldKey ] ) ;

        // What a list holds is gated below, sub-field by sub-field ; a custom filter knows
        // what it reads. Every other leaf reads the value, and so what the value holds.
        $readsValue        = $segmentInfo->type === Filter::DOCUMENT || $this->isValueFilter( $segmentInfo->type ) ;
        [ $path , $whole ] = $readsValue ? filterRead( $relativePath , $init ) : [ $relativePath , false ] ;

        if ( !isReadAuthorized( $path , $projections , $auth , $whole ) )
        {
            return Boolean::FALSE ;
        }

        // Create filter init for this field
        $fieldInit =
        [
            ...$init ,
            FilterParam::KEY => $fieldKey ,
        ];

        // ⚠ Deliberately ABOVE the try below.
        //
        // That catch exists for a consumer's own leaf callable: a fault no URL will
        // ever fix, logged and dropped so the surface keeps answering. Nothing here is
        // a consumer callable. A `match` naming a sub-field the model never declared is
        // the CALLER's mistake, refused by name at the root — and swallowing it here
        // would drop the filter instead, which is the very shape this block was added
        // to close.
        // Case 0b: an ARRAY named last has no terminal field either — the
        // question is how many elements it holds.
        //
        // This is the sentence relations already say through `quant`, on a list
        // stored in the document instead of one reached across an edge, so it
        // borrows their vocabulary unchanged: nothing means « at least one »,
        // `none` means « not one », an integer means « at least n ». There is no
        // `val` and no `op` — a cardinality is not compared to a payload.
        //
        // ⚠ The count is taken on the EXPANSION, `doc.tags[*]`, never on the bare
        // attribute. `LENGTH()` of a string is its character count, so a document
        // storing `"oops"` under a list-declared key answers 4 to `LENGTH(doc.x)`
        // and is selected by « at least 3 elements ». Through the expansion a
        // non-array yields an empty list and counts 0, which is the honest
        // answer. Measured on a server, both ways.
        //
        // `all` is refused, as it is on a relation: it means « every element
        // satisfies the condition » and there is no condition here to satisfy.
        if ( $segmentInfo->type === Filter::ARRAY_EXPANSION )
        {
            $match  = $init[ FilterParam::MATCH ] ?? null ;
            $stored = key( $fieldKey , $docRef ) ;
            $list   = $this->visibleList( $fieldKey , $docRef , $init , $projections , $auth , implode( Char::DOT , $fieldPath ) ) ;

            if ( $list === null )
            {
                return Boolean::FALSE ;
            }

            // ⚠ A `match` is NOT the cardinality question.
            //
            // It is a multi-field test on the ELEMENTS, and the flat lookup has
            // stepped around this block for it since the cardinality shipped —
            // "routing it here would answer a bare count instead, a plausible page
            // for another question, and one of the sub-field permission gates along
            // with it". That guard was written at one seat only. Here, a `match`
            // behind an object was replaced by `LENGTH(doc.a.b[*]) > 0`: not
            // refused, answered — with someone else's question.
            //
            // The sub-field gate comes first, and neutralises rather than drops: a
            // `match` dropped under `quant: none` turns into an existence oracle on
            // a locked path. `$relativePath` is the one the leaf gate above already
            // built — reset at each relation crossed, which is exactly what the
            // sub-fields must be resolved against.
            if ( is_array( $match ) )
            {
                if ( !$this->matchFieldsAuthorized( $match , $relativePath , $projections , $auth , requestAlt( $init[ FilterParam::ALT ] ?? null ) ) )
                {
                    return Boolean::FALSE ;
                }

                // `$docRef` is NOT `doc` here: the object traversal has already moved
                // it, so `resolution.steps[*]` arrives as key `steps` over
                // `doc.resolution`. Naming the array from `$fieldKey` alone would aim
                // at `doc.steps`, which exists nowhere and answers zero rows quietly.
                //
                // The declared sub-fields travel too. They are what refuses a `match`
                // naming a field the model never declared, and the array filter cannot
                // find them from here: it looks them up under a flat key, which only
                // resolves at the root.
                return $this->buildMatchCondition
                (
                    $match ,
                    $binds ,
                    $list ,
                    $segmentInfo->nestedFilters ?? [] ,
                    requestAlt( $init[ FilterParam::ALT ] ?? null ) ,
                    $init[ FilterParam::QUANT ] ?? null ,
                    implode( Char::DOT , $segmentInfo->path ) ,
                    $list === $stored ? null : $stored ,
                ) ;
            }

            $quantifier = resolveTraversalQuantifier( $init[ FilterParam::QUANT ] ?? null ) ;

            if ( $quantifier->negate )
            {
                throw new RequestValidationException( sprintf
                (
                    "The 'all' quantifier requires a condition to satisfy at path: %s. " .
                    "Use 'none' to match documents holding no element." ,
                    implode( Char::DOT , $segmentInfo->path )
                ) ) ;
            }

            return predicate
            (
                leftOperand  : length( $list . Operator::ARRAY_EXPANSION ) ,
                operator     : $quantifier->comparator ,
                rightOperand : (string) $quantifier->threshold ,
            ) ;
        }

        $stored = null ;

        if ( $readsValue )
        {
            $source = $this->visibleSource( $segmentInfo->type , $fieldInit , $docRef , $projections , $auth , implode( Char::DOT , $fieldPath ) ) ;

            if ( $source === null )
            {
                return Boolean::FALSE ;
            }

            [ $fieldInit , $docRef , $stored ] = $source ;
        }

        try
        {
            // Case 0: an OBJECT named last has no terminal field.
            //
            // The walk below looks for a field *inside* the segment, finds none and
            // used to log "no handler" and drop the filter — so `?filter={"key":
            // "resolution","val":null}` answered the whole collection, in `200`.
            // "Which tickets have no resolution yet?" had no writable form at all.
            //
            // There is nothing to look for inside: the comparison bears on the
            // location itself, `doc.resolution`, which is byte for byte what the same
            // key would produce if it held a scalar. AQL reads a missing attribute as
            // `null`, so `== null` answers absent-or-null and `!= null` answers
            // present — the presence test the relations already answer through their
            // quantifier, and the one an object could not express.
            //
            // The operator is resolved by the shared comparator, so a form this
            // comparison cannot honour (`sw`, `between`, …) is refused with a `400`
            // rather than quietly mistranslated — no whitelist to keep in step here.
            //
            // ⚠ Reached only AFTER the permission gate above, deliberately: a presence
            // test is an answer about a locked field like any other, and a refused
            // path must keep neutralising to `false`.
            if ( $segmentInfo->type === Filter::DOCUMENT )
            {
                return buildComparison
                (
                    $this->prepareFilterKey        ( $fieldInit , $docRef , $binds ) ,
                    $this->prepareFilterComparator ( $fieldInit ) ,
                    $this->prepareFilterValue      ( $fieldInit , $binds )
                ) ;
            }

            // Case 1: Simple FilterType (string, number, date, bool, array)
            if ( is_string( $segmentInfo->type ) && FilterType::includes( $segmentInfo->type ) )
            {
                return match( $segmentInfo->type )
                {
                    FilterType::ARRAY  => $this->prepareFilterArray   ( $fieldInit , $binds , $docRef , $stored ) ,
                    FilterType::BOOL   => $this->prepareFilterBoolean ( $fieldInit , $binds , $docRef ) ,
                    FilterType::DATE   => $this->prepareFilterDate    ( $fieldInit , $binds , $docRef ) ,
                    FilterType::GEO    => $this->prepareFilterGeo     ( $fieldInit , $binds , $docRef ) ,
                    FilterType::NUMBER => $this->prepareFilterNumber  ( $fieldInit , $binds , $docRef ) ,
                    FilterType::STRING => $this->prepareFilterString  ( $fieldInit , $binds , $docRef ) ,
                    default            => null
                };
            }

            // Case 2: Custom filter (callable)
            // The callable is stored in segmentInfo->type
            $customFilter = resolveCallable( $segmentInfo->type ) ;

            if ( $customFilter !== null )
            {
                return writeCustomFilter( $customFilter , $fieldInit , $binds , $docRef ) ;
            }

            // Declared, but under a type nothing here can compile : the model's fault,
            // told apart from the caller's by its exception — `500`, never `400`.
            throw new ValidationException( sprintf
            (
                'The filter "%s" is misdeclared : no handler compiles the type %s.' ,
                implode( Char::DOT , $segmentInfo->path ) ,
                is_string( $segmentInfo->type ) ? sprintf( '"%s"' , $segmentInfo->type ) : get_debug_type( $segmentInfo->type )
            )) ;
        }
        catch ( RequestValidationException $e )
        {
            // 🚨 A refusal addressed to the CALLER, not a failure to build.
            //
            // The catch below turns anything escaping a leaf into `null`, and a `null`
            // leaf drops the whole filter: the query leaves without it and the surface
            // answers the entire collection, in `200`. That is the right treatment for
            // a consumer's broken callable — no URL will ever fix it — and the exact
            // wrong one for a mistyped operator, which answered `400 Bad Request` at
            // the root and vanished in depth:
            //
            //   {"key":"name",         "op":"zzz"}  ->  400, naming the accepted codes
            //   {"key":"address.city", "op":"zzz"}  ->  the whole collection
            //
            // Same mistake, opposite answers, told apart by nothing but a dot. The
            // refusal is relayed so both depths answer alike.
            throw $e ;
        }
        catch ( ValidationException $e )
        {
            // The declaration's fault, raised just above or by a nested segment : it
            // is relayed for the same reason, so that a misdeclared leaf answers the
            // same at the root and in depth, and never a page.
            throw $e ;
        }
        catch ( Exception $e )
        {
            $pathStr = implode('.' , $segmentInfo->path ) ;
            $this->logger->error( sprintf( "Failed to build filter for path: %s" , $pathStr ) ,
            [
                'error' => $e->getMessage() ,
                'type'  => $segmentInfo->type ,
                'field' => $fieldKey ,
            ]);
            return null ;
        }
    }
}