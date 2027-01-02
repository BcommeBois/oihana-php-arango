<?php

namespace oihana\arango\models\traits\documents;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use InvalidArgumentException;
use ReflectionException;
use Throwable;

use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Operation;
use oihana\arango\db\enums\OverwriteMode;
use oihana\arango\db\options\InsertOptions;
use oihana\arango\enums\Arango;
use oihana\arango\models\traits\aql\PrepareDocumentTrait;
use oihana\arango\models\traits\ArangoTrait;

use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\http\Error409;
use oihana\exceptions\UnsupportedOperationException;

use oihana\models\notices\AfterInsert;
use oihana\models\notices\BeforeInsert;
use oihana\models\traits\signals\HasInsertSignals;

use function oihana\arango\db\operations\aqlInsert;
use function oihana\arango\db\operations\aqlLet;
use function oihana\arango\db\operations\aqlOptions;
use function oihana\core\strings\compile;

trait DocumentsInsertTrait
{
    use ArangoTrait   ,
        HasInsertSignals ,
        PrepareDocumentTrait ;

    /**
     * The AQL variable holding a document given as an AQL text, when the query also reads its `_key`.
     */
    protected const string DOCUMENT_VAR = '__doc' ;

    /**
     * Insert a new document into the collection.
     *
     * With the `overwriteMode` `update` or `replace` in `Arango::OPTIONS`, a document already stored under the same key is written instead. It
     * keeps its `created` unless the document gives one, and `update` keeps the arrays of `AQL::ARRAYS` the document does not give.
     *
     * With `Arango::TOUCH => false`, no date is written : the document carries its own `created` and `modified`. Then `replace` keeps no date of
     * the document already stored.
     *
     * @param array{
     *     binds?      :array|null ,
     *     conditions? :array|null ,
     *     debug?      :bool|null ,
     *     doc?        :null|array|object|string ,
     *     excludes?   :array|null ,
     *     touch?      :bool|null ,
     * } $init
     * The parameters to passed-in the function.
     * <ul>
     *      <li>doc : The document to insert in the collection.</li>
     *      <li>excludes : The list of all attributes to excludes in the new document</li>
     *      <li>binds The default variables to binds.</li>
     *      <li>relations The edges relations definitions to link after the insertion</li>
     *      <li>touch : False, neither `created` nor `modified` is stamped ({@see Arango::TOUCH}) ; true by default.</li>
     * </ul>
     * @return ?object
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws InvalidArgumentException If `Arango::DOC` is missing.
     * @throws Error409
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws Throwable
     */
    public function insert( array $init = [] ) :?object
    {
        $this->assertWritableDocument( $init[ Arango::DOC ] ?? null , Operation::INSERT ) ;

        $this->beforeInsert?->emit( new BeforeInsert
        (
            target  : $this ,
            context : $init
        )) ;

        // INSERT document INTO @@collection RETURN NEW
        $bindVars   = $init[ Arango::BINDS       ] ?? [] ;
        $conditions = $this->resolveOmitWhen( $init ) ; // default null: the null-compression applies
        $debug      = $init[ Arango::DEBUG       ] ?? false ;
        $doc        = $init[ Arango::DOC         ] ?? null ;
        $removeKeys = $init[ Arango::REMOVE_KEYS ] ?? null ;

        // Seed the declared embedded array fields to [] (and their counters to 0)
        // on creation, composed with any user-supplied Arango::ENSURE closure.
        $ensure = $init[ Arango::ENSURE ] ?? null ;
        if ( method_exists( $this , 'ensureArrayDefaults' ) )
        {
            $ensure = $this->ensureArrayDefaults( $ensure ) ;
        }

        $options       = $this->writeOptions( $init , InsertOptions::class , Operation::INSERT ) ;
        $overwriteMode = $this->resolveOverwriteMode( $options ) ;
        $variable      = null ;

        if ( $overwriteMode !== null && is_string( $doc ) && $doc !== Char::EMPTY )
        {
            $variable = aqlLet( self::DOCUMENT_VAR , $doc ) ; // read twice, evaluated once
            $doc      = self::DOCUMENT_VAR ;
        }

        $docClause = $this->prepareDocumentClause
        (
            doc           : $doc ,
            operation     : Operation::INSERT ,
            binds         : $bindVars ,
            removeKeys    : $removeKeys ,
            conditions    : $conditions ,
            ensure        : $ensure ,
            touch         : ( $init[ Arango::TOUCH ] ?? true ) !== false ,
            overwriteMode : $overwriteMode ,
        ) ;

        $insert = aqlInsert
        ([
            AQL::BIND_COLLECTION => AQL::COLLECTION  ,
            AQL::COLLECTION      => $this->collection ,
            AQL::DOC             => $docClause ,
            AQL::OPTIONS         => $options ,
        ]
        , $bindVars , $this->getQueryID() ) ;

        $query = compile( [ $variable , $insert ] ) ;

        if( $debug === true )
        {
            $this->debugQuery( __METHOD__ , $query , $bindVars ) ;
        }

        $document = $this->getObject( $query , $bindVars ) ;

        $this->afterInsert?->emit( new AfterInsert
        (
            data    : $document ,
            target  : $this     ,
            context : $init
        )) ;

        return $document ;
    }

    /**
     * Returns the mode of an `INSERT` that may write a document already stored, whatever the form of its options.
     *
     * @param mixed $options The options of the write : an array, an {@see InsertOptions}, or an AQL text.
     *
     * @return string|null {@see OverwriteMode::UPDATE}, {@see OverwriteMode::REPLACE}, or null when a stored document is never written.
     */
    private function resolveOverwriteMode( mixed $options ) :?string
    {
        $pattern = sprintf( '/\boverwriteMode\b["\'`]?\s*:\s*["\'](%s|%s)["\']/' , OverwriteMode::UPDATE , OverwriteMode::REPLACE ) ;

        return preg_match( $pattern , aqlOptions( [ AQL::OPTIONS => $options ] , InsertOptions::class ) , $matches ) === 1 ? $matches[ 1 ] : null ;
    }
}
