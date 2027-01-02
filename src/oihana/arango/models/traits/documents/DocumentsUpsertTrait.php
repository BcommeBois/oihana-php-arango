<?php

namespace oihana\arango\models\traits\documents;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use InvalidArgumentException;
use ReflectionException;
use Throwable;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\models\traits\queries\UpsertQueryTrait;

use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;

use oihana\models\notices\AfterUpsert;
use oihana\models\notices\BeforeUpsert;
use oihana\models\traits\signals\HasUpsertSignals;

trait DocumentsUpsertTrait
{
    use HasUpsertSignals ,
        UpsertQueryTrait ;

    // UPSERT searchExpression
    // INSERT insertExpression
    // UPDATE|REPLACE updateExpression
    // IN collection
    // OPTIONS { ... }
    // RETURN NEW

    /**
     * Upsert a document into the collection (update or insert).
     *
     * Emits `beforeUpsert`, then `afterUpsert` with the document written.
     *
     * @param array<string, mixed> $init The optional parameters to passed-in the function.
     *
     * Detail of the options :
     * - binds : The binding variables to use in the aql connector.
     * - collection : The name of the collection or use the collection property of the model.
     * - filter : The alternative filterExpression, this syntax for UPSERT operations allows you to use more flexible filter conditions beyond equality matches to look up documents.
     * - search : The 'searchExpression' contains the document to be looked for. It must be an object literal (UPSERT { <key>: <value>, ... } ...) without dynamic attribute names. In case no such document can be found in collection, a new document is inserted into the collection as specified in the insertExpression.
     * - insert : The document to insert in the collection if the document not exist.
     * - update : The document to update or replace in the collection.
     * - overwrite : The overwriting mode "REPLACE" or "UPDATE" (default)
     * - options : The optional upsert options definition array or object.
     * - relations : The edges to write once the document is written, as `insert()` and `update()` do.
     *
     * @return array<string, mixed>|object|null
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws InvalidArgumentException If a part is missing : what to look for, `Arango::INSERT` or `Arango::UPDATE`.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws Throwable Whatever a listener throws.
     */
    public function upsert( array $init = [] ) : mixed
    {
        $this->assertUpsert( AQL::UPDATE , $init ) ;

        $this->beforeUpsert?->emit( new BeforeUpsert
        (
            target  : $this ,
            context : $init
        )) ;

        $bindVars = $init[ Arango::BINDS ] ?? [] ;
        $raw      = $init[ Arango::RAW   ] ?? false ;
        $query    = $this->buildUpsertQuery( AQL::UPDATE , $init , $bindVars ) ;
        $document = $this->getObject( query: $query , bindVars: $bindVars , raw: $raw ) ;

        $this->afterUpsert?->emit( new AfterUpsert
        (
            data    : $document ,
            target  : $this ,
            context : $init
        )) ;

        return $document ;
    }
}