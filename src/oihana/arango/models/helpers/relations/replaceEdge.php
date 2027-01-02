<?php

namespace oihana\arango\models\helpers\relations;

use ReflectionException;
use Throwable;

use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\clients\exceptions\enums\ErrorCode;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\models\Edges;
use oihana\exceptions\BindException;
use oihana\exceptions\http\Error409;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use function oihana\arango\db\operations\aqlFilter;
use function oihana\arango\db\operations\aqlFor;
use function oihana\arango\db\operations\aqlReturn;
use function oihana\arango\models\helpers\vertexID;
use function oihana\core\strings\compile;

/**
 * Replaces all the edges of a document by a single one : a write that fails leaves the former edges, or the new one, never none.
 *
 * - The new edge is written first, the former ones are removed next. An edge that already links the two documents is kept as it is.
 * - A collection whose unique index allows a single edge refuses the new one while the former one is there : the former one is then
 *   removed first, and written back when the new one is refused again. The listeners of `beforeInsert` are told of both attempts.
 * - When a listener refuses the removal, the new edge is removed.
 * - When a listener fails after the new edge is written, the former ones are still removed.
 *
 * The error always reaches the caller. This is not a transaction : a server that stops between two queries can leave both edges, or none
 * with such a unique index.
 *
 * @param Edges  $edges     The model of the edges.
 * @param string $from      The `_key` or the `_id` of the document the edge starts from.
 * @param string $to        The `_key` or the `_id` of the document the edge arrives at.
 * @param string $direction {@see Traversal::OUTBOUND} replaces the edges that start from `$from`, {@see Traversal::INBOUND} those that arrive at `$to`.
 *
 * @return void
 *
 * @throws ArangoException
 * @throws BindException
 * @throws ContainerExceptionInterface
 * @throws DependencyException
 * @throws Error409
 * @throws NotFoundException
 * @throws NotFoundExceptionInterface
 * @throws ReflectionException
 * @throws Throwable
 *
 * @example
 * ```php
 * // alice ──> editor
 * replaceEdge( $userHasRoles , 'alice' , 'admin' ) ;
 * // alice ──> admin
 * ```
 *
 * @package oihana\arango\models\helpers\relations
 * @author  Marc Alcaraz (ekameleon)
 */
function replaceEdge( Edges $edges , string $from , string $to , string $direction = Traversal::OUTBOUND ) :void
{
    $inbound = $direction === Traversal::INBOUND ;
    $other   = $inbound ? vertexID( $from , $edges->from ) : vertexID( $to , $edges->to ) ;
    $end     = $inbound ? Schema::_FROM : Schema::_TO ;

    // The stored edges, raw : one that is written back keeps all its attributes, even those the schema of the model does not know.
    $read = function() use ( $edges , $from , $to , $inbound ) :array
    {
        $binds = [] ;
        $query = compile
        ([
            aqlFor    ( [ AQL::IN => $edges->bindCollection( $binds ) ] ) ,
            aqlFilter ( [ $inbound ? $edges->prepareVertices( null , $to , $binds ) : $edges->prepareVertices( $from , null , $binds ) ] ) ,
            aqlReturn ( AQL::DOC ) ,
        ]) ;

        return array_map( fn( array|object $edge ) :array => (array) $edge , $edges->getDocuments( $query , $binds , raw: true ) ) ;
    } ;

    $kept   = null ;
    $former = [] ;

    foreach ( $read() as $edge )
    {
        if ( $kept === null && $edge[ $end ] === $other )
        {
            $kept = $edge ;
            continue ;
        }

        $former[] = $edge ;
    }

    $keys     = array_column( $former , Schema::_KEY ) ;
    $isStored = fn() :bool  => $edges->existEdge( $from , $to ) ;
    $missing  = fn() :array => array_diff( $keys , array_column( $read() , Schema::_KEY ) ) ;

    $remove = function() use ( $edges , $from , $to , $inbound , $keys ) :void
    {
        if ( $keys === [] )
        {
            return ;
        }

        $init = [ AQL::BINDS => [ 'former' => $keys ] , AQL::FILTER => [ 'doc._key IN @former' ] ] ;

        $inbound ? $edges->deleteEdgeTo( $to , $init ) : $edges->deleteEdgeFrom( $from , $init ) ;
    } ;

    $restore = function() use ( $edges , $former , $missing ) :void
    {
        $missing = $missing() ;

        foreach ( $former as $edge )
        {
            if ( in_array( $edge[ Schema::_KEY ] , $missing , true ) )
            {
                $edges->insertEdge
                (
                    $edge[ Schema::_FROM ] ,
                    $edge[ Schema::_TO   ] ,
                    array_diff_key( $edge , [ Schema::_ID => true , Schema::_REV => true ] ) ,
                    [ Arango::TOUCH => false , AQL::UNIQUE => false ]
                ) ;
            }
        }
    } ;

    // The caller is told of the write that failed, even when the repair fails too.
    $repair = function( Throwable $error , callable $repair ) :never
    {
        try
        {
            $repair() ;
        }
        finally
        {
            throw $error ;
        }
    } ;

    if ( $kept === null )
    {
        try
        {
            $edges->insertEdge( $from , $to ) ;
        }
        catch ( Throwable $error )
        {
            if ( $isStored() ) // a listener failed, once the edge was written
            {
                $repair( $error , $remove ) ;
            }

            $isUnique = $error instanceof ArangoException && $error->errorNum === ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED ;

            if ( !$isUnique || $former === [] )
            {
                throw $error ;
            }

            try
            {
                $remove() ;
                $edges->insertEdge( $from , $to ) ;
            }
            catch ( Throwable $error )
            {
                $repair( $error , fn() => $isStored() ? null : $restore() ) ;
            }

            return ;
        }
    }

    try
    {
        $remove() ;
    }
    catch ( Throwable $error )
    {
        $repair( $error , fn() => $kept === null && $missing() === [] ? $edges->deleteEdge( $from , $to ) : null ) ;
    }
}
