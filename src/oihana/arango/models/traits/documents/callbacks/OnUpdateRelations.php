<?php

namespace oihana\arango\models\traits\documents\callbacks;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use ReflectionException;
use Throwable;
use UnexpectedValueException;

use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Clause;
use oihana\arango\enums\Arango;
use oihana\arango\models\traits\documents\DocumentsInsertTrait;
use oihana\arango\models\traits\documents\DocumentsReplaceTrait;
use oihana\arango\models\traits\documents\DocumentsUpdateTrait;
use oihana\arango\models\traits\documents\DocumentsUpsertTrait;

use oihana\exceptions\BindException;
use oihana\exceptions\http\Error409;
use oihana\exceptions\UnsupportedOperationException;

use oihana\models\notices\AfterUpsert;

use oihana\signals\notices\Payload;

use function oihana\arango\models\helpers\relations\edgeRelations;
use function oihana\arango\models\helpers\relations\updateRelations;

trait OnUpdateRelations
{
    use DocumentsInsertTrait  ,
        DocumentsReplaceTrait ,
        DocumentsUpdateTrait  ,
        DocumentsUpsertTrait  ;

    /**
     * The 'onUpdateRelations' method name.
     */
    public const string ON_UPDATE_RELATIONS = 'onUpdateRelations' ;

    /**
     * Invoked when a document is inserted, replaced, updated or upserted in a Documents
     * to update the document's relations (edges).
     *
     * A value shared by several documents updates or replaces all of them : the relations of each one are written.
     *
     * An `upsert()` or a `repsert()` always writes a document : when its answer does not carry it, the relations cannot
     * be written, and the call throws rather than leave them out in silence.
     *
     * @param Payload $payload The payload notice.
     *
     * @return void
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws ArangoException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnexpectedValueException When an upsert gives relations and its answer does not carry the document.
     * @throws UnsupportedOperationException
     * @throws Throwable
     */
    public function onUpdateRelations( Payload $payload ):void
    {
        $data      = $payload->data ;
        $relations = edgeRelations( $payload->context[ Arango::RELATIONS ] ?? null ) ;

        if ( $payload instanceof AfterUpsert && $relations !== [] )
        {
            if ( ( $payload->context[ Arango::RETURN ] ?? null ) === Clause::WITH_STATUS )
            {
                $data = $data->{ AQL::DOC } ?? null ; // { doc , type }
            }

            if ( $data === null )
            {
                throw new UnexpectedValueException
                (
                    'The relations of an upsert failed: its answer does not carry the document written. Return Clause::NEW, or Clause::WITH_STATUS with Arango::RAW.'
                ) ;
            }
        }

        foreach ( is_array( $data ) && array_is_list( $data ) ? $data : [ $data ] as $document )
        {
            updateRelations
            (
                document  : $document ,
                relations : $relations ,
                documents : $payload->target  ,
                container : $this->container
            ) ;
        }
    }

    /**
     * Register the onUpdateRelations callbacks
     * to handles the insert/replace/update/upsert/repsert methods.
     * @return static
     */
    public function registerUpdateRelations() :static
    {
        $callback = [ $this , self::ON_UPDATE_RELATIONS ] ;
        $this->afterInsert?->connect  ( $callback ) ;
        $this->afterReplace?->connect ( $callback ) ;
        $this->afterUpdate?->connect  ( $callback ) ;
        $this->afterUpsert?->connect  ( $callback ) ;
        return $this ;
    }

    /**
     * Unregister the onUpdateRelations callbacks.
     * @return static
     */
    public function unregisterUpdateRelations() :static
    {
        $callback = [ $this , self::ON_UPDATE_RELATIONS ] ;
        $this->afterInsert?->disconnect  ( $callback ) ;
        $this->afterReplace?->disconnect ( $callback ) ;
        $this->afterUpdate?->disconnect  ( $callback ) ;
        $this->afterUpsert?->disconnect  ( $callback ) ;
        return $this ;
    }
}