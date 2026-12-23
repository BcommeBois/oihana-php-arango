<?php

namespace oihana\arango\models\helpers\edges;

use Exception;
use ReflectionException;
use UnexpectedValueException;

use oihana\enums\Boolean;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use Psr\Container\ContainerInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Traversal;

use org\schema\constants\Schema;

use function oihana\arango\db\functions\arrays\length;
use function oihana\arango\db\functions\documents\merge;
use function oihana\arango\db\helpers\aqlFields;
use function oihana\arango\db\operations\aqlFilter;
use function oihana\arango\db\operations\aqlReturn;
use function oihana\arango\db\operations\aqlTraversal;
use function oihana\arango\models\helpers\authorizeRelationFields;
use function oihana\arango\models\helpers\buildVariables;
use function oihana\arango\models\helpers\enterRelation;
use function oihana\arango\models\helpers\linkedFields;
use function oihana\arango\models\helpers\permissions\isReadAuthorized;
use function oihana\arango\models\helpers\permissions\isSelfAuthorized;
use function oihana\arango\models\helpers\permissions\modelProjections;
use function oihana\core\strings\betweenBraces;
use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\compile;
use function oihana\core\strings\key;
use function oihana\core\strings\keyValue;
use function oihana\core\strings\randomKey;

/**
 * Builds the inner AQL edge traversal sub-query — everything an edge `LET`
 * wraps, already enclosed in parentheses but WITHOUT the leading `LET name =`.
 *
 * The returned string is the parenthesized traversal:
 * ```
 * ( FOR vertex, edge IN OUTBOUND doc edge_collection [<nested LETs>] [FILTER …] [SORT …] RETURN … )
 * ```
 * {@see buildEdgeVariable()} prefixes it with `LET name = ` for a regular edge,
 * while {@see buildPolymorphicEdgeVariable()} wraps several such sub-queries into
 * a single `APPEND( ( … ) , ( … ) )` array so the traversed edge collection can
 * vary with a discriminator field of the start vertex.
 *
 * Extracting this body from {@see buildEdgeVariable()} lets a polymorphic edge
 * reuse the whole traversal machinery (direction, depth, path metadata, skinning,
 * nested edges / joins, definition-level gating) per branch. The only addition
 * over the historical logic is `$extraConditions`: a list of ready-made AQL
 * predicates (typically the discriminator guard on the start vertex) emitted as a
 * `FILTER`. It comes after the one every reader of a relation carries, which leaves out
 * the vertices that are gone ({@see filterVertexExists()}).
 *
 * A definition may also declare `AQL::WHERE` — a condition in the `Field::WHEN`
 * grammar, compiled against the **traversed vertex** and appended to
 * `$extraConditions`. It restricts WHICH vertices the relation projects, wherever
 * the definition is used, so a consumer masking part of a collection is not
 * contradicted by the relation of a served document:
 * ```
 * ( FOR vertex, edge IN OUTBOUND doc coll FILTER vertex.id NOT IN @hiddenTerms … )
 * ```
 * Its value may hold an `aqlBindRef()`, so the retained set is decided at query
 * time; the contract is the one `Field::WHERE` already carries on a `Filter::MAP`
 * (a bind bound to `[]` retains nothing, an absent bind fails the query — never
 * "no filter"). It **composes** with the polymorphic guard rather than replacing
 * it, and is orthogonal to `AQL::REQUIRES` / `Field::REQUIRES`, which decide
 * whether the relation is projected at all.
 *
 * A definition may also declare `AQL::EDGE_WHERE` — the same grammar, compiled against
 * the **traversed edge** ({@see resolveEdgeWhere()}) — to keep the edges of one kind when
 * an edge collection serves several relations ; it follows `AQL::WHERE` in the `FILTER`.
 *
 * `AQL::WHERE` filters the traversal's OUTPUT; on a ranged relation
 * (`AQL::MAX_DEPTH`) the walk still descends through a masked vertex, so its
 * descendants keep being projected. `AQL::PRUNE` stops the walk itself — `true`
 * reuses the `AQL::WHERE` predicate negated ("hide it and its descent"), or a
 * condition of its own when stopping is not hiding. The two are emitted together
 * because `PRUNE` stops *after* visiting: the vertex it stops on is still returned
 * unless the `FILTER` removes it.
 *
 * @param string|null            $name            The logical name of the relation (used to skin the projection).
 * @param array                  $definition      Configuration array for the traversal — same keys as
 *                                                {@see buildEdgeVariable()} (`AQL::MODEL`, `AQL::DIRECTION`,
 *                                                `AQL::EDGES`, `AQL::JOINS`, `AQL::SKIN`, `AQL::MAX_DEPTH`,
 *                                                `AQL::WITH_PATH`, `AQL::WHERE`, `AQL::EDGE_WHERE`, `AQL::PRUNE`,
 *                                                `Arango::PROPERTY`, …).
 * @param string                 $startVertex     The AQL variable name of the starting vertex (default 'doc').
 * @param ContainerInterface|null $container      The DI container used to resolve models.
 * @param array                  $init            Optional associative array used for variable initialization.
 * @param array                  $extraConditions Ready-made AQL predicate strings emitted as a `FILTER` after
 *                                                the traversal (e.g. the discriminator guard of a polymorphic
 *                                                edge). Empty → no such `FILTER`.
 *
 * @return string The parenthesized traversal sub-query (no leading `LET name =`).
 *
 * @throws Exception                     If the traversal direction is invalid.
 * @throws ContainerExceptionInterface   If the Edges model cannot be resolved from the container.
 * @throws NotFoundExceptionInterface    If the Edges model cannot be resolved from the container.
 * @throws ReflectionException
 * @throws UnexpectedValueException      If $name is empty, the model is invalid, the collection is not set,
 *                                       or `AQL::DIRECTION => Traversal::ANY` is declared on a relation whose
 *                                       two ends are different collections (no single model to project),
 *                                       or `AQL::PRUNE => true` has no `AQL::WHERE` condition to negate,
 *                                       or if the relation leads back to itself ({@see enterRelation()}).
 * @throws UnsupportedOperationException If an `AQL::WHERE` / `AQL::PRUNE` condition descriptor is malformed.
 * @throws ValidationException           If an `AQL::WHERE` / `AQL::PRUNE` condition attribute name is unsafe.
 */
function buildEdgeSubquery
(
    ?string             $name            ,
    array               $definition      = [] ,
    string              $startVertex     = AQL::DOC ,
    ?ContainerInterface $container       = null ,
    array               $init            = [] ,
    array               $extraConditions = [] ,
)
: string
{
    if( empty( $name ) )
    {
        throw new UnexpectedValueException( __FUNCTION__ . ' failed, the name of the edge variable not must be null or empty.' ) ;
    }

    [ $model , $edgeCollection , $direction ] = resolveEdgeContext( $definition , $container ) ;

    $init = enterRelation( $name , $definition , $init ) ;

    $documents = resolveEdgeTarget( $model , $direction ) ;

    $edgeRef   = randomKey( AQL::EDGE   );
    $vertexRef = randomKey( AQL::VERTEX );

    $definitionEdges = $definition[ AQL::EDGES  ] ?? [] ;
    $definitionJoins = $definition[ AQL::JOINS  ] ?? [] ;
    // The edge def can pin a fixed skin (e.g. Skin::MAIN to break a cycle) ;
    // otherwise we fall back on the request-level skin propagated through
    // $init so a sub-edge projection can vary with `?skin=...` (the
    // sub-fields opt in via Field::SKINS markers).
    $skin = $definition[ AQL::SKIN   ] ?? $init[ AQL::SKIN ] ?? null ;

    // Depth range (hierarchies): a self-referential relation (e.g. a thesaurus)
    // can project descendants/ancestors up to AQL::MAX_DEPTH in a single traversal.
    // Resolved through the shared helper the COUNT reads too — the two must not
    // interpret the same declaration differently.
    [ $minDepth , $maxDepth ] = resolveEdgeDepthRange( $definition ) ;

    $property = $definition[ AQL::PROPERTY ] ?? null ;

    // Path metadata (hierarchy reconstruction): AQL::WITH_PATH opts in to a `path`
    // traversal variable and injects, into the projected object, the immediate parent
    // key (AQL::_PARENT → `_parent`) and the traversal depth (AQL::_DEPTH →
    // `_depth`). buildTree() reconstructs a nested children[] tree from these. Off by
    // default → no path variable emitted, AQL unchanged. A scalar PROPERTY projection
    // carries no object, so it ignores AQL::WITH_PATH (and emits no path variable).
    $withPath = ( $definition[ AQL::WITH_PATH ] ?? false ) === true && $property === null ;
    $pathRef  = $withPath ? randomKey( AQL::PATH ) : null ;
    $pathMeta = $withPath
              ? compile(
                [
                    keyValue( AQL::_PARENT , key( Schema::_KEY , key( AQL::VERTICES . '[-2]' , $pathRef ) ) ) ,
                    keyValue( AQL::_DEPTH  , length( key( AQL::EDGES , $pathRef ) ) ) ,
                ] , ', ' )
              : null ;

    $subVariables = [] ;

    // The row scope over the traversed vertices — AQL::WHERE (which vertices are
    // yielded) and AQL::PRUNE (whether the walk stops there). Both are resolved
    // through the shared helper the COUNT reads too, so the two can never scope
    // the same declaration differently. See resolveEdgeVertexScope() for why the
    // FILTER and the PRUNE are emitted together rather than one replacing the other.
    [ $whereCondition , $prune ] = resolveEdgeVertexScope( $definition , $vertexRef ) ;

    // AQL::EDGE_WHERE — which edges the relation walks through — comes after the
    // vertex scope, in the same FILTER, read through the helper the count reads too ;
    // it also sets how the traversal visits the vertices (edgeTraversalOptions()).
    $edgeCondition = resolveEdgeWhere( $definition , $edgeRef ) ;

    $for = aqlTraversal
    ([
        AQL::VERTEX_REF      => $vertexRef   ,
        AQL::EDGE_REF        => $edgeRef     ,
        AQL::PATH_REF        => $pathRef     ,
        AQL::DIRECTION       => $direction   ,
        AQL::START_VERTEX    => $startVertex ,
        AQL::EDGE_COLLECTION => $edgeCollection  ,
        AQL::MIN_DEPTH       => $minDepth ,
        AQL::MAX_DEPTH       => $maxDepth ,
        AQL::PRUNE           => $prune ,
        AQL::OPTIONS         => edgeTraversalOptions( $edgeCondition !== null ) ,
    ]) ;

    // The AQL::WHERE predicate is APPENDED to the injected ones, so a polymorphic
    // branch guard keeps its head position and the two cumulate instead of
    // replacing one another.
    if ( $whereCondition !== null )
    {
        $extraConditions = [ ...$extraConditions , $whereCondition ] ;
    }

    if ( $edgeCondition !== null )
    {
        $extraConditions = [ ...$extraConditions , $edgeCondition ] ;
    }

    // A value the target model locks is not served : the relation answers nothing, unless it gives a right of its own.
    if ( $property !== null && !isSelfAuthorized( $definition , $init ) && !isReadAuthorized( $property , modelProjections( $documents ) , $init ) )
    {
        $extraConditions = [ ...$extraConditions , Boolean::FALSE ] ;
    }

    // The discriminator guard, the AQL::WHERE predicate (and any other injected
    // condition) are emitted as a single FILTER, after the one that leaves out the
    // vertices that are gone. Empty → no second FILTER.
    $filter = $extraConditions !== [] ? aqlFilter( $extraConditions ) : null ;

    $sort = sortEdgeVariable( $definition , $vertexRef , $edgeRef ) ;

    if( $property !== null )
    {
        // Scalar projection: no object to carry the path metadata → AQL::WITH_PATH ignored.
        $return = aqlReturn( key( $property , $vertexRef ) ) ;
    }
    else
    {
        // The fields of the definition for this skin, or those of the target model, without
        // what the caller may not read. An empty list is an empty object, not the whole vertex.
        $fields = linkedFields( $definition , $documents , $skin , $name , $init ) ;

        if( $fields !== null )
        {
            $targetEdges = !empty( $definitionEdges ) ? $definitionEdges : ( $documents->edges ?? [] );
            $targetJoins = !empty( $definitionJoins ) ? $definitionJoins : ( $documents->joins ?? [] );

            // Definition-level gating: purge the relation markers whose nested
            // definition is denied BEFORE the `LET` walk (buildVariables) and the
            // projection walk (aqlFields), which share this fields array.
            $fields = authorizeRelationFields( $fields , $targetEdges , $targetJoins , $init ) ;

            buildVariables( $subVariables , $fields , $targetEdges , $targetJoins , $container , $vertexRef , $init ) ;

            $object = aqlFields( $fields , $vertexRef , $container , $init , $edgeRef ) ;
            if( $pathMeta !== null )
            {
                $object = compile( [ $object , $pathMeta ] , ', ' ) ; // append _parent / _depth
            }

            $return = aqlReturn( betweenBraces( $object ) ) ;
        }
        else
        {
            // Whole vertex: graft the path metadata with MERGE so the projected
            // document gains the _parent / _depth keys.
            $return = $pathMeta !== null
                    ? aqlReturn( merge( [ $vertexRef , betweenBraces( $pathMeta ) ] ) )
                    : aqlReturn( $vertexRef ) ;
        }
    }

    // ( FOR $vertex, $edge IN OUTBOUND|INBOUND $startVertex $edgeCollection FILTER $vertex != null [...variables] [FILTER ...] [SORT ...] RETURN $vertex|$variables )
    return betweenParentheses( [ $for , filterVertexExists( $vertexRef ) , $subVariables , $filter , $sort , $return ] ) ;
}
