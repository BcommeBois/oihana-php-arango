<?php

namespace oihana\arango\migrations ;

use ReflectionException;

use oihana\arango\clients\Database ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\ConflictException ;
use oihana\arango\clients\exceptions\enums\ErrorCode ;
use oihana\arango\db\options\QueryOptions ;
use oihana\arango\migrations\enums\MigrationKind ;
use oihana\arango\migrations\enums\MigrationStatus ;

use org\schema\constants\Schema ;

/**
 * The persistence of the tracking collection — the bookkeeping half of the
 * migration engine.
 *
 * One collection per database (default `migrations`) holds two families of
 * {@see MigrationAction} rows, told apart by their `additionalType`
 * ({@see MigrationKind}): the versioned migrations applied by the `migrate`
 * command ({@see MigrationKind::MIGRATE}), and the `doctor --apply` audit
 * entries ({@see MigrationKind::DOCTOR}). Only the former drive the pending
 * computation — the latter are an append-only audit trail.
 *
 * A row says that a migration was started, not that it is done : only a
 * {@see MigrationStatus::COMPLETED} one is ({@see applied()}).
 *
 * @package oihana\arango\migrations
 * @author  Marc Alcaraz (ekameleon)
 * @since   1.2.0
 */
readonly class MigrationStore
{
    /**
     * @param Database $database   The low-level client (from `ArangoDB::database()`).
     * @param string   $collection The tracking collection name.
     */
    public function __construct
    (
        public Database $database ,
        public string   $collection = 'migrations' ,
    )
    {
    }

    /**
     * Appends a `doctor --apply` audit row — a {@see MigrationKind::DOCTOR}
     * event with a server-generated key, never replayed.
     *
     * @param MigrationAction $action The audit document (no `_key` — the server assigns one).
     *
     * @return void
     *
     * @throws ArangoException When the request fails.
     * @throws ReflectionException
     */
    public function append( MigrationAction $action ) : void
    {
        $this->ensureCollection() ;

        $this->database->collection( $this->collection )->insert( $action->jsonSerialize() ) ;
    }

    /**
     * Returns the migrations already applied on this database — the
     * {@see MigrationStatus::COMPLETED} rows of {@see tracked()}, used to
     * compute what is pending. A failed or an unfinished migration is not
     * applied.
     *
     * @return array<string, MigrationAction> The applied migrations, keyed by version (`_key`).
     *
     * @throws ArangoException When the request fails for a reason other than a missing collection.
     * @throws ReflectionException
     */
    public function applied() : array
    {
        return array_filter
        (
            $this->tracked() ,
            static fn( MigrationAction $action ) : bool => ( $action->actionStatus ?? null ) === MigrationStatus::COMPLETED
        ) ;
    }

    /**
     * Creates the tracking collection if it does not exist yet — called
     * before the first write of a run. Another run may create it in the
     * meantime : that is not an error.
     *
     * @return void
     *
     * @throws ArangoException When the request fails.
     */
    public function ensureCollection() : void
    {
        $collection = $this->database->collection( $this->collection ) ;

        if ( $collection->exists() )
        {
            return ;
        }

        try
        {
            $collection->create() ;
        }
        catch ( ArangoException $exception )
        {
            if ( $exception->errorNum !== ErrorCode::ARANGO_DUPLICATE_NAME )
            {
                throw $exception ;
            }
        }
    }

    /**
     * Removes a versioned migration row by version — used by the rollback
     * (`--down`, after running `down()`) and the rescue (`--forget`).
     *
     * @param string $version The migration version (`_key`).
     *
     * @return void
     *
     * @throws ArangoException When the request fails.
     */
    public function remove( string $version ) : void
    {
        $this->database->query
        (
            'REMOVE @key IN @@c OPTIONS { ignoreErrors: true }' ,
            [ '@c' => $this->collection , 'key' => $version ] ,
        ) ;
    }

    /**
     * Takes a version for the run that calls it, by writing its row. The
     * server settles it : of two runs, one gets the version.
     *
     * Only a new version, or a {@see MigrationStatus::FAILED} one, can be
     * taken. An unfinished one is refused : nothing tells a migration that
     * was cut short from one that is still running.
     *
     * @param MigrationAction $action The tracking document (its `_key` is the version).
     *
     * @return bool `true` when the version is taken, `false` when it belongs to another run or is completed.
     *
     * @throws ArangoException When the request fails for another reason.
     * @throws ReflectionException
     */
    public function reserve( MigrationAction $action ) : bool
    {
        $this->ensureCollection() ;

        $collection = $this->database->collection( $this->collection ) ;
        $version    = (string) $action->_key ;

        try
        {
            $collection->insert( $action->jsonSerialize() ) ;
            return true ;
        }
        catch ( ArangoException $exception )
        {
            if ( $exception->errorNum !== ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED && !$exception instanceof ConflictException )
            {
                throw $exception ;
            }
        }

        $row = $collection->document( $version ) ;

        if ( $row->get( Schema::ACTION_STATUS ) !== MigrationStatus::FAILED )
        {
            return false ;
        }

        try
        {
            // On the revision just read : a run that took the version in between keeps it.
            $collection->replace( $version , [ ...$action->jsonSerialize() , Schema::_REV => $row->getRev() ] , [ QueryOptions::IGNORE_REVS => false ] ) ;
            return true ;
        }
        catch ( ConflictException )
        {
            return false ;
        }
    }

    /**
     * Inserts or replaces a versioned migration row (`UPSERT` on `_key`) —
     * used to record how a run ended, `completed` or `failed`. The row is
     * replaced whole : the error of a former run does not stay on it.
     *
     * @param MigrationAction $action The tracking document (its `_key` is the version).
     *
     * @return void
     *
     * @throws ArangoException When the request fails.
     * @throws ReflectionException
     */
    public function save( MigrationAction $action ) : void
    {
        $this->ensureCollection() ;

        $document = $action->jsonSerialize() ;

        $this->database->query
        (
            'UPSERT { _key: @key } INSERT @doc REPLACE @doc IN @@c' ,
            [ '@c' => $this->collection , 'key' => (string) $action->_key , 'doc' => $document ] ,
        ) ;
    }

    /**
     * Returns every migration started on this database, whatever its
     * status — the {@see MigrationKind::MIGRATE} rows keyed by version. An
     * absent collection means "nothing started yet" (empty map), not an error.
     *
     * @return array<string, MigrationAction> The tracked migrations, keyed by version (`_key`).
     *
     * @throws ArangoException When the request fails for a reason other than a missing collection.
     * @throws ReflectionException
     */
    public function tracked() : array
    {
        if ( !$this->database->collection( $this->collection )->exists() )
        {
            return [] ;
        }

        $cursor = $this->database->query
        (
            'FOR m IN @@c FILTER m.additionalType == @kind SORT m._key ASC RETURN m' ,
            [ '@c' => $this->collection , 'kind' => MigrationKind::MIGRATE ] ,
        ) ;

        $tracked = [] ;
        foreach ( $cursor as $document )
        {
            $action = new MigrationAction( $document ) ;
            $tracked[ (string) $action->_key ] = $action ;
        }

        return $tracked ;
    }
}
