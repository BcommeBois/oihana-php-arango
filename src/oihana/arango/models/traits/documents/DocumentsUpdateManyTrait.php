<?php

namespace oihana\arango\models\traits\documents;

use InvalidArgumentException;
use ReflectionException;
use Throwable;

use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Clause;
use oihana\arango\db\enums\Operation;
use oihana\arango\db\options\UpdateOptions;
use oihana\arango\enums\Arango;
use oihana\arango\models\traits\aql\BindTrait;
use oihana\arango\models\traits\ArangoTrait;

use oihana\enums\Char;
use oihana\exceptions\BindException;

use org\schema\constants\Schema;

use function oihana\arango\db\operations\aqlFor;
use function oihana\arango\db\operations\aqlReturn;
use function oihana\arango\db\operations\aqlUpdate;
use function oihana\arango\models\helpers\relations\edgeRelations;
use function oihana\core\date\now;
use function oihana\core\objects\toAssociativeArray;
use function oihana\core\strings\compile;

/**
 * Updates several documents of the collection in **one AQL query**, all or none.
 *
 * ```aql
 * FOR item IN @items
 *     UPDATE item IN @@collection [OPTIONS {...}]
 *     RETURN NEW
 * ```
 *
 * Each item is the change of one document with its `_key` : the change is merged into the stored document, as
 * {@see DocumentsUpdateTrait::update()} does. A single AQL query is a single transaction on a single server : when
 * one key matches no document, the server stops the query with « document not found », throws, and none of the
 * documents is written. In a cluster, a query spread over several shards is not atomic ; the promise holds there
 * only for a collection on one shard.
 *
 * Unlike `update()`, it emits no `beforeUpdate` / `afterUpdate` signal — they carry one document — and so updates no
 * relation (edge) of the documents : it writes their own fields, and nothing else. An edge given in
 * `Arango::RELATIONS` is refused before anything is written.
 *
 * @package oihana\arango\models\traits\documents
 */
trait DocumentsUpdateManyTrait
{
    use ArangoTrait ,
        BindTrait   ;

    /**
     * Updates several documents of the collection, all or none.
     *
     * @param array<string, mixed> $init The options :
     * - documents (array) : the change of each document, by its key — `[ key => [ field => value , … ] , … ]` ; a
     *   change may be an object. A key that matches no document makes the whole call fail.
     * - touch (bool) : stamps `modified` on each document (default `true`) ; `false` writes the fields given only.
     * - options (array) : the options of the `UPDATE` (`keepNull`, `mergeObjects`, `waitForSync`…).
     * - binds (array) : more bind variables.
     * - debug (bool) : logs the query.
     *
     * @return array<mixed> The documents as they are after the update ; empty when no change is given, without a query.
     *
     * @throws ArangoException When the server refuses the query — a key that matches no document among others.
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException When a key is empty, a change is neither an array nor an object, or an edge is given in `Arango::RELATIONS`.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     *
     * @example
     * ```php
     * $shelves->updateMany
     * ([
     *     Arango::DOCUMENTS =>
     *     [
     *         'oak'  => [ 'order' => 1 ] ,
     *         'pine' => [ 'order' => 2 ] ,
     *     ]
     * ]) ;
     * // FOR item IN @items UPDATE item IN @@collection RETURN NEW
     * ```
     */
    public function updateMany( array $init = [] ) :array
    {
        if ( edgeRelations( $init[ Arango::RELATIONS ] ?? null ) !== [] )
        {
            throw new InvalidArgumentException( 'updateMany failed, it writes no edge : use update() for each document, or the Edges model.' ) ;
        }

        $documents = $init[ Arango::DOCUMENTS ] ?? [] ;

        if ( !is_array( $documents ) || $documents === [] )
        {
            return [] ;
        }

        $binds = $init[ Arango::BINDS ] ?? [] ;
        $touch = ( $init[ Arango::TOUCH ] ?? true ) !== false ;
        $now   = now() ;
        $items = [] ;

        foreach ( $documents as $key => $change )
        {
            $key = (string) $key ;

            if ( $key === Char::EMPTY )
            {
                throw new InvalidArgumentException( 'updateMany failed, a document key cannot be empty.' ) ;
            }

            if ( !is_array( $change ) && !is_object( $change ) )
            {
                throw new InvalidArgumentException( sprintf( 'updateMany failed, the change of the document "%s" must be an array or an object.' , $key ) ) ;
            }

            $item = toAssociativeArray( $change ) ;

            if ( method_exists( $this , 'countArrays' ) )
            {
                $item = $this->countArrays( $item ) ;
            }

            if ( $touch )
            {
                $item[ Schema::MODIFIED ] = $now ;
            }

            $item[ Schema::_KEY ] = $key ;

            $items[] = $item ;
        }

        $this->bindCollection( $binds ) ;

        $query = compile
        ([
            aqlFor    ( [ AQL::DOC_REF => AQL::ITEM , AQL::IN => $this->bind( $items , $binds , AQL::ITEMS ) ] ) ,
            aqlUpdate ( [ AQL::DOC => AQL::ITEM , AQL::OPTIONS => $this->writeOptions( $init , UpdateOptions::class , Operation::UPDATE ) ] ) ,
            aqlReturn ( Clause::NEW ) ,
        ]) ;

        if ( ( $init[ Arango::DEBUG ] ?? false ) === true )
        {
            $this->debugQuery( __METHOD__ , $query , $binds ) ;
        }

        return $this->getDocuments( $query , $binds ) ;
    }
}
