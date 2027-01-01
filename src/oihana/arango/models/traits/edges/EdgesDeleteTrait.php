<?php

namespace oihana\arango\models\traits\edges;

use oihana\arango\models\traits\aql\BindTrait;
use ReflectionException;
use InvalidArgumentException;

use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Clause;
use oihana\arango\db\enums\Logic;
use oihana\arango\models\Documents;
use oihana\arango\models\traits\ArangoTrait;
use oihana\arango\models\traits\documents\DocumentsDeleteTrait;
use oihana\arango\models\traits\VerticesTrait;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;

use oihana\models\notices\AfterDelete;
use oihana\models\notices\BeforeDelete;

use org\schema\constants\Schema;

use function oihana\arango\db\operations\aqlFilter;
use function oihana\arango\db\operations\aqlFor;
use function oihana\arango\db\operations\aqlRemove;
use function oihana\arango\db\operations\aqlReturn;
use function oihana\arango\db\operators\in;
use function oihana\arango\models\helpers\vertexID;
use function oihana\core\arrays\toArray;
use function oihana\core\strings\compile;
use function oihana\core\strings\key;
use function oihana\core\strings\predicates;

/**
 * Provides deletion utilities for ArangoDB edge collections.
 *
 * This trait simplifies deleting edge documents by:
 * - Handling vertex ID resolution (`_from` and `_to`) automatically.
 * - Constructing dynamic AQL queries with optional filter conditions.
 * - Supporting deletion of single edges, edges from a specific vertex, edges to a specific vertex,
 * or all edges connected to a vertex.
 *
 * It is intended to be used with models extending {@see Documents} and leveraging:
 * - {@see DocumentsDeleteTrait} for generic document deletion logic.
 * - {@see EdgesExistTrait} to optionally check for existing edges (e.g., uniqueness enforcement).
 * - {@see VerticesTrait} for `vertexID()` helper and `$from` / `$to` model contexts.
 * - {@see ArangoTrait} for executing ArangoDB queries.
 *
 * @author  Marc Alcaraz (eKameleon)
 * @package oihana\arango\models
 * @version 1.0.0
 */
trait EdgesDeleteTrait
{
    use ArangoTrait ,
        BindTrait ,
        VerticesTrait ;

    /**
     * Delete the edges connecting two vertices, or the edges of one of them.
     *
     * It reads the options of {@see EdgesExistTrait::existEdge()} : with the same `$init`, what the probe finds is what
     * is deleted.
     *
     * The `afterDelete` signal carries the list of every removed edge, like {@see deleteEdges()}, whatever `AQL::FIRST` returns.
     *
     * @param string|null $from The `_key` or full `_id` of the source vertex.
     *                          If only a key is given, it will be resolved using `$this->from` context.
     * @param string|null $to   The `_key` or full `_id` of the target vertex.
     *                          If only a key is given, it will be resolved using `$this->to` context.
     * @param array       $init Optional array for query options:
     *                          - `AQL::BINDS`    (array)  : the binds of the conditions.
     *                          - `AQL::DOC_REF`  (string) : the name of the edge in the query (default `doc`).
     *                          - `AQL::FILTER`   (array)  : the conditions an edge must also meet.
     *                          - `AQL::FIRST`    (bool)   : return the first removed edge (default), or all of them.
     *                          - `AQL::OPERATOR` (string) : {@see Logic::AND} (default) or {@see Logic::OR}, between the two ends.
     *
     * @return array|object|null The first removed edge, or null if none ; all of them with `AQL::FIRST => false`.
     *
     * @throws InvalidArgumentException       Without any end nor condition : `truncate()` empties a collection.
     * @throws ArangoException                On query execution failure.
     * @throws BindException                  On binding failure.
     * @throws ContainerExceptionInterface    On container-related errors.
     * @throws DependencyException            On dependency resolution failure.
     * @throws NotFoundException              On missing dependencies.
     * @throws NotFoundExceptionInterface     On missing container entries.
     * @throws ReflectionException            On reflection errors.
     * @throws UnsupportedOperationException  If operation is not supported.
     */
    public function deleteEdge
    (
        ?string $from = null ,
        ?string $to   = null ,
          array $init = []
    )
    : null|array|object
    {
        $binds  = $init[ AQL::BINDS  ] ?? [] ;
        $filter = $init[ AQL::FILTER ] ?? [] ;
        $first  = $init[ AQL::FIRST  ] ?? true ;

        $condition = aqlFilter( [ ...$filter , $this->prepareVertices( $from , $to , $binds , $init ) ] ) ;

        if ( $condition === null )
        {
            throw new InvalidArgumentException( 'No vertex nor condition provided : every edge would be deleted. Use truncate() to empty the collection.' ) ;
        }

        $this->beforeDelete?->emit( new BeforeDelete
        (
            target  : $this ,
            context : $init
        )) ;

        $collection = $this->bindCollection( $binds , $init ) ;

        $query = compile
        ([
            aqlFor    ( [ ...$init   , AQL::IN => $collection ] ) ,
            $condition ,
            aqlRemove ( [ AQL::COLLECTION => $collection , AQL::PREFIX => $init[ AQL::DOC_REF ] ?? AQL::DOC ] ) ,
            aqlReturn ( Clause::OLD )
        ]);

        $documents = $this->getDocuments( $query , $binds ) ;

        $this->afterDelete?->emit( new AfterDelete
        (
            data    : $documents ,
            target  : $this      ,
            context : $init
        )) ;

        return $first ? ( $documents[0] ?? null ) : $documents ;
    }

    /**
     * Delete all edges where the `_from` vertex matches the given identifier.
     *
     * @param string $from Vertex identifier for the `_from` field.
     * @param array  $init Optional query options (bind variables, filters, etc.).
     *
     * @return array|object|null Removed edge(s), or null if none found.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     */
    public function deleteEdgeFrom( string $from , array  $init = [] ) :array|object|null
    {
        return $this->deleteEdge( from: $from , init: $init ) ;
    }

    /**
     * Delete all edges connected to a specific vertex, either `_from` or `_to`.
     *
     * Constructs a dynamic AQL query to remove any edge documents
     * where the given vertex is present in `_from` or `_to`.
     *
     * @param string|array $vertex The vertex key(s) or full `_id`(s) to remove from the edge collection.
     * @param array        $init   Optional query options:
     *                              - `AQL::CONTEXT` (Documents|string|AQL::FROM|AQL::TO) : base context for vertex resolution.
     *                              - `AQL::BINDS`, `AQL::FILTER`, `AQL::DOC_REF` etc.
     *
     * @return array|object|null List of removed edge documents, or null if none found.
     *
     * @throws InvalidArgumentException If the vertex ID is invalid or empty.
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     */
    public function deleteEdges( string|array $vertex , array $init = [] ) :array|object|null
    {
        $bindVars = $init[ AQL::BINDS   ] ?? [] ;
        $context  = $init[ AQL::CONTEXT ] ?? AQL::FROM ;
        $docRef   = $init[ AQL::DOC_REF ] ?? AQL::DOC ;
        $filter   = $init[ AQL::FILTER  ] ?? [] ;

        $this->beforeDelete?->emit( new BeforeDelete
        (
            target  : $this ,
            context : $init
        )) ;

        $context = match ( true )
        {
            $context instanceof Documents ,
            is_string( $context ) && $context != AQL::TO && $context != AQL::FROM => $context,
            $context === AQL::TO                                                  => $this->to ,
            default                                                               => $this->from ,
        };

        $vertices = array_map( fn( $v ) => vertexID( $v , $context ) , toArray( $vertex ) ) ;

        $vertices = array_filter( $vertices , fn($v) => !empty($v) && str_contains( $v , Char::SLASH ) );

        if ( !$vertices )
        {
            throw new InvalidArgumentException('No valid vertex IDs provided. Must be full _id(s) like "collection/key".');
        }

        $in = [] ;
        foreach ( $vertices as $value )
        {
            $in[] = $this->bind( $value , $bindVars ) ;
        }

        $inList = Char::LEFT_BRACKET . implode(Char::COMMA , $in ) . Char::RIGHT_BRACKET ;

        $conditions = predicates
        ([
            in( key(Schema::_FROM , $docRef ) , $inList ) ,
            in( key(Schema::_TO   , $docRef ) , $inList )
        ]
        , Logic::OR , true ) ;

        $collection = $this->bindCollection( $bindVars ) ;

        $query = compile
        ([
            aqlFor    ( [ ...$init   , AQL::IN => $collection ] ) ,
            aqlFilter ( [ $conditions , ...$filter ] ),
            aqlRemove ( [ AQL::COLLECTION => $collection , AQL::PREFIX => $docRef ] ) ,
            aqlReturn ( Clause::OLD )
        ]);

        $result = $this->getDocuments( $query , $bindVars ) ;

        $this->afterDelete?->emit( new AfterDelete
        (
            data    : $result ,
            target  : $this   ,
            context : $init
        )) ;

        return $result ;
    }

    /**
     * Delete all edges where the `_to` vertex matches the given identifier.
     *
     * @param string $to Vertex identifier for the `_to` field.
     * @param array  $init Optional query options (bind variables, filters, etc.).
     *
     * @return array|object|null Removed edge(s), or null if none found.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     */
    public function deleteEdgeTo( string $to , array  $init = [] ) :array|object|null
    {
        return $this->deleteEdge( to: $to , init: $init ) ;
    }
}