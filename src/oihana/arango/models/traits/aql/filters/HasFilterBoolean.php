<?php

namespace oihana\arango\models\traits\aql\filters;

use oihana\arango\db\enums\AQL;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use function oihana\arango\models\helpers\buildComparison;

/**
 * This trait defines the boolean filter helpers.
 * ### Configure
 * Defines the 'filters' property in the model (Documents) definition.
 * ```
 * Models::PLACES => fn( ContainerInterface $container ) => new Documents
 * (
 *     $container ,
 *     Collections::PLACES ,
 *     [
 *         ...
 *         AQL::FILTERS =>
 *         [
 *              Prop::ACTIVE => FilterType::BOOL ,
 *         ]
 *         ...
 * ```
 * @example
 * ```
 * ?filter={ "key":"flag" , "val":true  }
 * ?filter={ "key":"flag" , "val":false }
 * ?filter={ "key":"flag" , "val":null  } // the documents without a value
 * ```
 */
trait HasFilterBoolean
{
    /**
     * Prepares the filter clause with a boolean attribute.
     *
     * @param array $init
     * @param array|null $binds
     * @param string $doc
     *
     * @return string
     *
     * @throws BindException
     * @throws RequestValidationException
     * @throws UnsupportedOperationException
     */
    protected function prepareFilterBoolean( array $init = [] , ?array &$binds = null , string $doc = AQL::DOC ):string
    {
        return buildComparison
        (
            $this->prepareFilterKey( $init , $doc , $binds ) ,
            $this->prepareFilterComparator( $init ) ,
            $this->prepareFilterBooleanValue( $init , $binds ) ,
        ) ;
    }

    /**
     * Prepare the filter clause with a specific boolean value to evaluates.
     *
     * `true` and `false` are the only two booleans of JSON ; `null` finds the documents without a value. Anything else
     * is refused, `"true"` and `1` included : they used to be read as `false`, and the answer was the opposite one.
     *
     * @param array|null $init
     * @param array|null $binds
     *
     * @return string
     *
     * @throws BindException
     * @throws RequestValidationException When the value is missing, or is neither a boolean nor `null`.
     */
    protected function prepareFilterBooleanValue( ?array $init = [] , ?array &$binds = null ):string
    {
        $value = $init[ FilterParam::VAL ] ?? null ;

        if ( !is_bool( $value ) && ( $value !== null || !array_key_exists( FilterParam::VAL , $init ?? [] ) ) )
        {
            throw new RequestValidationException( sprintf
            (
                'The filter "%s" takes true, false or null : %s given.' ,
                $init[ FilterParam::KEY ] ?? Char::EMPTY ,
                $value === null ? 'no value' : get_debug_type( $value )
            )) ;
        }

        return $this->bind( $value , $binds ) ;
    }
}