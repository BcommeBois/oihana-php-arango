<?php

namespace tests\oihana\arango\models\traits\documents\mocks;

use Closure;
use Generator;

use DI\Container;

use oihana\arango\models\Documents;

use org\schema\helpers\SchemaResolver;

/**
 * Reusable test double for the document traits.
 *
 * It extends {@see Documents} but bypasses the DI container / ArangoDB driver
 * (same approach as EdgesDeleteTraitTest): the constructor only sets the few
 * properties the build/orchestration logic needs, and the four result-fetching
 * seams of ArangoTrait — getObject(), getDocuments(), getFirstResult(),
 * streamDocuments() — are overridden to capture the executed query, binds and
 * cursor options, and return canned results.
 *
 * This exercises the real trait logic (query building, the count==1 vs N
 * branching, debug/mock short-circuits, return shaping) without any HTTP I/O.
 */
class MockDocuments extends Documents
{
    public function __construct( string $collection = 'users' )
    {
        $this->collection = $collection ;
        $this->container  = new Container() ;
        $this->queryId    = 'q' ;
        $this->debug      = false ;
        $this->mock       = false ;
    }

    /** The last AQL query passed to a fetch seam. */
    public string $lastQuery = '' ;

    /** The last bind variables passed to a fetch seam. */
    public array $lastBinds = [] ;

    /** The last cursor options passed to a fetch seam. */
    public array $lastOptions = [] ;

    /** The last `raw` flag passed to a fetch seam. */
    public bool $lastRaw = false ;

    /** The last alteration context (the originating `$init`) passed to a fetch seam. */
    public array $lastContext = [] ;

    /** Canned value returned by {@see getObject()}. */
    public ?object $objectResult = null ;

    /** Canned value returned by {@see getFirstResult()}. */
    public mixed $firstResult = null ;

    /** Canned value returned by {@see getDocuments()}. When it is empty, an update or a replacement answers {@see $objectResult} alone. */
    public array $documentsResult = [] ;

    /** The collection name passed to the last {@see collectionTruncate()} call. */
    public ?string $lastTruncatedCollection = null ;

    /** Canned value yielded by {@see streamDocuments()}. */
    public array $streamResult = [] ;

    /** Canned value returned by {@see collectionTruncate()}. */
    public bool $truncateResult = true ;

    /** Canned value returned by {@see foundRows()}. */
    public int $foundRowsResult = 0 ;

    /**
     * Captures the truncated collection name and returns the canned {@see $truncateResult}.
     *
     * @param string $name The collection name to truncate.
     *
     * @return bool The canned truncate result.
     */
    public function collectionTruncate( string $name ) :bool
    {
        $this->lastTruncatedCollection = $name ;
        return $this->truncateResult ;
    }

    /**
     * Returns the canned {@see $foundRowsResult} (no cursor stats needed).
     *
     * @return int The canned full-count value.
     */
    public function foundRows() :int
    {
        return $this->foundRowsResult ;
    }

    /**
     * Public proxy over the protected executeWriteOperation() so tests can reach
     * its validation guard directly.
     *
     * @param array  $init      The write configuration.
     * @param string $operation The write operation (UPDATE or REPLACE).
     *
     * @return ?object The canned object result.
     */
    public function callExecuteWriteOperation( array $init , string $operation ) :?object
    {
        return $this->executeWriteOperation( $init , $operation ) ;
    }

    /**
     * Captures the executed query/binds and returns the canned {@see $firstResult}.
     *
     * @param string                             $query    The AQL query the trait built.
     * @param array                              $bindVars The bind variables the trait built.
     * @param array                              $options  Cursor options — captured in {@see $lastOptions}.
     * @param bool                               $raw      Whether to skip hydration (ignored).
     * @param null|SchemaResolver|Closure|string $schema   Hydration schema (ignored).
     *
     * @return mixed The canned first result.
     */
    public function getFirstResult
    (
        string                             $query    ,
        array                              $bindVars = [] ,
        array                              $options  = [] ,
        bool                               $raw      = false ,
        null|SchemaResolver|Closure|string $schema   = null ,
        array                              $context  = [] ,
    )
    :mixed
    {
        $this->lastQuery   = $query ;
        $this->lastBinds   = $bindVars ;
        $this->lastOptions = $options ;
        return $this->firstResult ;
    }

    /**
     * Captures the executed query/binds and returns the canned {@see $objectResult}.
     *
     * @param string                             $query    The AQL query the trait built.
     * @param array                              $bindVars The bind variables the trait built.
     * @param array                              $options  Cursor options — captured in {@see $lastOptions}.
     * @param bool                               $raw      Whether to skip hydration (ignored).
     * @param null|SchemaResolver|Closure|string $schema   Hydration schema (ignored).
     *
     * @return ?object The canned object result.
     */
    public function getObject
    (
        string                             $query    ,
        array                              $bindVars = [] ,
        array                              $options  = [] ,
        bool                               $raw      = false ,
        null|SchemaResolver|Closure|string $schema   = null ,
        array                              $context  = [] ,
    )
    :?object
    {
        $this->lastQuery   = $query ;
        $this->lastBinds   = $bindVars ;
        $this->lastOptions = $options ;
        $this->lastContext = $context ;
        return $this->objectResult ;
    }

    /**
     * Captures the executed query/binds and returns the canned {@see $documentsResult}.
     *
     * @param string                             $query    The AQL query the trait built.
     * @param array                              $bindVars The bind variables the trait built.
     * @param array                              $options  Cursor options — captured in {@see $lastOptions}.
     * @param bool                               $raw      Whether to skip hydration — captured in {@see $lastRaw}.
     * @param null|SchemaResolver|Closure|string $schema   Hydration schema (ignored).
     *
     * @return array The canned documents result.
     */
    public function getDocuments
    (
        string                             $query    ,
        array                              $bindVars = [] ,
        array                              $options  = [] ,
        bool                               $raw      = false ,
        null|SchemaResolver|Closure|string $schema   = null ,
        array                              $context  = [] ,
    )
    :array
    {
        $this->lastQuery   = $query ;
        $this->lastBinds   = $bindVars ;
        $this->lastOptions = $options ;
        $this->lastContext = $context ;
        $this->lastRaw     = $raw ;

        if( $this->documentsResult === [] && $this->objectResult !== null && preg_match( '/ (UPDATE|REPLACE) doc WITH /' , $query ) )
        {
            return [ $this->objectResult ] ;
        }

        return $this->documentsResult ;
    }

    /**
     * Captures the executed query/binds and yields the canned {@see $streamResult}.
     *
     * @param string                             $query    The AQL query the trait built.
     * @param array                              $bindVars The bind variables the trait built.
     * @param array                              $options  Cursor options — captured in {@see $lastOptions}.
     * @param bool                               $raw      Whether to skip hydration — captured in {@see $lastRaw}.
     * @param null|SchemaResolver|Closure|string $schema   Hydration schema (ignored).
     *
     * @return Generator The canned documents, yielded one by one.
     */
    public function streamDocuments
    (
        string                             $query    ,
        array                              $bindVars = [] ,
        array                              $options  = [] ,
        bool                               $raw      = false ,
        null|SchemaResolver|Closure|string $schema   = null ,
        array                              $context  = [] ,
    )
    :Generator
    {
        $this->lastQuery   = $query ;
        $this->lastBinds   = $bindVars ;
        $this->lastOptions = $options ;
        $this->lastContext = $context ;
        $this->lastRaw     = $raw ;
        yield from $this->streamResult ;
    }
}
