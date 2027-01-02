<?php

namespace oihana\arango\models\traits\queries;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use InvalidArgumentException;
use oihana\arango\db\enums\Operation;
use oihana\arango\models\traits\aql\PrepareDocumentTrait;
use oihana\arango\models\traits\ArangoTrait;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use ReflectionException;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Clause;
use oihana\arango\db\options\UpsertOptions;
use oihana\arango\enums\Arango;

use function oihana\arango\db\helpers\aqlUpsertExpression;
use function oihana\arango\db\operations\aqlRepsert;
use function oihana\arango\db\operations\aqlUpsert;

/**
 * Provides an ArangoDB query for an upsert clause (upsert or repsert modes).
 *
 * @author Marc Alcaraz (eKameleon)
 * @since 1.0.0
 * @package oihana\arango\models\traits\queries
 */
trait UpsertQueryTrait
{
    use ArangoTrait   ,
        PrepareDocumentTrait ;

    /**
     * Build the AQL query for an upsert clause (upsert or repsert modes).
     *
     * @param 'update'|'replace' $mode Operation mode: 'update' for upsert, 'replace' for repsert.
     *
     * @param array $init The initialization array with optional settings:
     * - value (mixed)       : The value to search for.
     * - key (?string)       : The attribute key to target (default "_key").
     * - prefix (?string)    : Document prefix (default "doc").
     * - binds               : Bind variables array.
     * - conditions          : Extra conditions for the AQL FILTER.
     * - extraQuery          : Extra AQL snippets to inject in the FILTER.
     * - active              : Optional active flag.
     * - fields (?array)     : Specific fields to return.
     * - skin (?string)      : Skin to apply on the result document.
     *
     * @param array $bindVars The bind variables reference.
     *
     * @return string The AQL query expression.
     *
     * @throws BindException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws ReflectionException           If a reflection error occurs (e.g., during internal AQL building).
     * @throws UnsupportedOperationException
     */
    public function buildUpsertQuery
    (
        string $mode           ,
        array  $init      = [] ,
        array  &$bindVars = []
    )
    : string
    {
        $collection = $init[ Arango::COLLECTION  ] ?? $this->collection ;
        $conditions = $this->resolveOmitWhen( $init , [] ) ; // default []: the null-compression is off
        $debug      = $init[ Arango::DEBUG       ] ?? $this->debug ;
        $removeKeys = $init[ Arango::REMOVE_KEYS ] ?? null ;
        $filter     = $init[ Arango::FILTER      ] ?? null ;
        $return     = $init[ Arango::RETURN      ] ?? null ;
        $search     = $init[ Arango::SEARCH      ] ?? null ;

        if( isset( $search ) )
        {
            $search = $this->prepareDocumentClause
            (
                $init[ Arango::SEARCH ] ?? null ,
                Operation::SEARCH ,
                $bindVars ,
                $removeKeys
            ) ;
        }

        // Seed the declared embedded array fields to [] (and counters to 0) on the
        // INSERT branch of the upsert, composed with any user-supplied ensure.
        $insertEnsure = $init[ Arango::ENSURE ] ?? null ;
        if ( method_exists( $this , 'ensureArrayDefaults' ) )
        {
            $insertEnsure = $this->ensureArrayDefaults( $insertEnsure ) ;
        }

        // Whether this write refreshes the housekeeping dates. `false` makes it
        // carry its own : a replication is not a modification, and its dates
        // belong to the source system ({@see Arango::TOUCH}).
        $touch = ( $init[ Arango::TOUCH ] ?? true ) !== false ;

        $insert = $this->prepareDocumentClause
        (
            $init[ Arango::INSERT ] ?? null ,
            Operation::INSERT ,
            $bindVars ,
            $removeKeys ,
            $init[ Arango::OMIT_WHEN ] ?? null , // as insert() : the null-compression applies unless the option says otherwise
            $insertEnsure ,
            $touch
        ) ;

        $operation = $mode === AQL::REPLACE ? Operation::REPLACE : Operation::UPDATE ;
        $clauseKey = $mode === AQL::REPLACE ? AQL::REPLACE : AQL::UPDATE ;

        $updateOrReplace = $this->prepareDocumentClause
        (
            $init[ $clauseKey ] ?? null ,
            $operation ,
            $bindVars ,
            $removeKeys ,
            $conditions ,
            null ,
            $touch ,
            Clause::OLD
        );

        $init =
        [
            ...$init ,
            AQL::COLLECTION => $collection ,
            AQL::FILTER     => $filter ,
            AQL::SEARCH     => $search ,
            AQL::INSERT     => $insert ,
            AQL::OPTIONS    => $this->writeOptions( $init , UpsertOptions::class , Operation::UPSERT ) ,
            $clauseKey      => $updateOrReplace ,
            AQL::RETURN     => $return ,
        ] ;

        $query = $mode === AQL::REPLACE
            ? aqlRepsert ( $init )
            : aqlUpsert  ( $init ) ;

        // echo PHP_EOL . 'query     : ' . $query . PHP_EOL . PHP_EOL ;
        // echo PHP_EOL . 'bindsVars : ' . json_encode( $bindVars ) . PHP_EOL . PHP_EOL ;

        if( $debug === true )
        {
            $this->debugQuery( __METHOD__ , $query , $bindVars ) ;
        }

        return $query ;
    }

    /**
     * Refuses an upsert that misses a part, before its listeners are told of it : what to look for, the document to create, or the
     * change to write.
     *
     * @param 'update'|'replace' $mode Operation mode: 'update' for upsert, 'replace' for repsert.
     * @param array              $init The options of the call.
     *
     * @return void
     *
     * @throws InvalidArgumentException When a part is missing, or when both `Arango::SEARCH` and `Arango::FILTER` are given.
     * @throws UnsupportedOperationException
     */
    protected function assertUpsert( string $mode , array $init ) :void
    {
        $search = $init[ Arango::SEARCH ] ?? null ;

        if( $search !== null )
        {
            $this->assertWritableDocument( $search , Operation::SEARCH ) ;
        }

        $this->assertWritableDocument( $init[ Arango::INSERT ] ?? null , Operation::INSERT ) ;
        $this->assertWritableDocument( $init[ $mode ] ?? null , $mode === AQL::REPLACE ? Operation::REPLACE : Operation::UPDATE ) ;

        aqlUpsertExpression
        ([
            AQL::FILTER => $init[ Arango::FILTER ] ?? null ,
            AQL::SEARCH => $search !== null ? Operation::SEARCH : null , // given or not : its content is read later
        ]) ;
    }
}
