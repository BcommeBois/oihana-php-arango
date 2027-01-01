<?php

namespace oihana\arango\models\traits\aql\filters;

use DateTimeInterface;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterDate;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use function oihana\arango\db\functions\dates\dateISO8601;
use function oihana\arango\db\functions\dates\dateLocalToUTC;
use function oihana\arango\db\functions\dates\dateNow;
use function oihana\arango\db\functions\dates\tomorrow;
use function oihana\arango\db\functions\dates\yesterday;
use function oihana\arango\db\helpers\alterExpression;
use function oihana\arango\db\helpers\requestAlt;
use function oihana\arango\db\helpers\resolveAltSides;
use function oihana\arango\models\helpers\assertTimezone;
use function oihana\arango\models\helpers\buildComparison;
use function oihana\core\date\formatDates;

/**
 * This trait defines the date filter helpers.
 *
 * ### Configure
 *
 * Defines the 'filters' property in the model (Documents) definition.
 *
 * ```
 * Models::PLACES => fn( ContainerInterface $container ) => new Documents
 * (
 *     $container ,
 *     Collections::PLACES ,
 *     [
 *         ...
 *         AQL::FILTERS =>
 *         [
 *              Prop::CREATED => FilterType::DATE ,
 *         ]
 *         ...
 * ```
 *
 * ### Usage
 *
 * Use a date time strings in ISO 8601 format value to filter the query result.
 *
 * ```
 * ?filter={ "key":"created" , "val":"2024-12-21T10:00:00" }
 * // FILTER doc.created == "2024-12-21T10:00:00"
 * ```
 *
 * Use the **"now"** attribute to use the current date value.
 * ```
 * ?filter={ "key":"created" , "op":"le" , "val":"now" }
 * // FILTER (doc.created > null && doc.created <= DATE_ISO8601(DATE_NOW()))
 * ```
 *
 * Use the "cts" attribute to use the current timestamp value.
 * ```
 * ?filter={ "key":"created" , "val":"cts" }
 * // FILTER doc.created == DATE_NOW() (current timestamp)
 * ```
 *
 * Use the **"tz"** attribute to specify the local timezone of the value and convert it in the Zulu time (UTC).
 * ```
 * ?filter={ "key":"created" , "op":"gt" , "val":"2024-12-21T10:00:00" , "tz":"Europe/Paris" }
 * // FILTER doc.created <= DATE_LOCALTOUTC("2024-12-21T10:00:00","Europe/Paris")
 * ```
 **Functions**
 *
 * Alters the document attribute with the AQL DATE_DAY() method and use the day part of date as number.
 * ```
 * ?filter={ "key":"date" , "val":12 , "alt":"d" }
 * // FILTER DATE_DAY(doc.date) == 12
 * ```
 *
 * Use the "dw" alter attribute to transform the document property with the DATE_DAYOFWEEK() method and use the weekday number of date :
 * 0 – Sunday / 1 – Monday / 2 – Tuesday / 3 – Wednesday / 4 – Thursday / 5 – Friday / 6 – Saturday
 * ```
 * ?filter={ "key":"date" , "val":2 , "alt":"dw" }
 * // FILTER DATE_DAYOFWEEK(doc.date) == 2
 * ```
 *
 * Use the "dy" alter attribute to transform the document property with the DATE_DAYOFYEAR() method and use the day of year number of date :
 * The return values range from 1 to 365, or 366 in a leap year respectively.
 * ```
 * ?filter={ "key":"date" , "val":242 , "alt":"dy" }
 * // FILTER DATE_DAYOFYEAR(doc.date) == 242
 * ```
 */
trait HasFilterDate
{
    /**
     * Prepares the filter clause with a Date attribute.
     *
     * @param array $init
     * @param array|null $binds
     * @param string $doc
     *
     * @return string
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function prepareFilterDate( array $init = [] , ?array &$binds = null , string $doc = AQL::DOC ):?string
    {
        if ( ( $init[ FilterParam::OP ] ?? null ) === FilterComparator::BETWEEN )
        {
            // Each bound flows through the date machinery; an omitted bound (null
            // value) resolves to "now", so a date range is always two-sided.
            return $this->prepareFilterBetween
            (
                $init , $binds , $doc ,
                fn( $value , &$binds ) => $this->prepareFilterDateBound( $value , $init , $binds ) ,
                true
            ) ;
        }

        return buildComparison
        (
            $this->prepareFilterKey        ( $init , $doc , $binds )  ,
            $this->prepareFilterComparator ( $init ) ,
            $this->prepareFilterDateValue  ( $init , $binds )
        ) ;
    }

    /**
     * Prepares the value of a date attribute in a filter clause.
     *
     * @param string|array|null $init
     * @param array|null $binds
     * @return string
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function prepareFilterDateValue( string|array|null $init = [] , ?array &$binds = null ):string
    {
        $expr = $this->prepareFilterDateBound( $init[ FilterParam::VAL ] ?? null , $init , $binds ) ;

        // Apply the value-side (right) `alt` chain when one is set (object form
        // alt:{ key:.. , val:.. } or val:true mirror); string/list `alt` only
        // touches the key side, so extractor forms leave the value untouched.
        // `$init[FilterParam::ALT]` is a request slot: presume the chain came from the
        // wire unless the caller signed it, and hand the binder down with it.
        [ , $valChain ] = resolveAltSides( requestAlt( $init[ FilterParam::ALT ] ?? null ) ) ;

        if ( $valChain === null )
        {
            return $expr ;
        }

        $init[ Arango::BINDER ] = $this->binder( $binds ) ;

        return alterExpression( $expr , $valChain , $init ) ;
    }

    /**
     * Resolves a single date bound (value or `between` min/max) to AQL.
     *
     * The magic values resolve to AQL date functions (`now`/null → DATE_ISO8601(DATE_NOW()),
     * `cts` → DATE_NOW(), `tomorrow`/`yesterday`); any other value is bound, and
     * converted from the request timezone (`tz`) to UTC when one is supplied.
     * A timezone nobody knows is refused, whatever the value.
     *
     * A `DateTime` object is written as text, in UTC ({@see formatDates()}). It carries its own timezone : `tz`, which
     * says how to read a text, does not move it, nor a list made of such objects.
     *
     * @param mixed      $value The bound value (null means "now").
     * @param array      $init  The filter init (reads `tz`).
     * @param array|null $binds The bind variables, populated by reference.
     *
     * @return string
     *
     * @throws BindException
     * @throws RequestValidationException When the timezone is unknown.
     */
    protected function prepareFilterDateBound( mixed $value , array $init , ?array &$binds = null ):string
    {
        $timezone = $init[ FilterParam::TZ ] ?? null ;
        $timezone = $timezone === Char::EMPTY ? null : $timezone ; // an unfilled widget

        if ( $timezone !== null )
        {
            assertTimezone( $timezone ) ;
        }

        $result = match( $value )
        {
            FilterDate::CURRENT_TIMESTAMP => dateNow()     ,
            FilterDate::TOMORROW          => tomorrow()    ,
            FilterDate::YESTERDAY         => yesterday()   ,
            FilterDate::NOW , null        => dateISO8601() ,
            default                       => null,
        };

        if ( $result !== null )
        {
            return $result ;
        }

        // A date object already says which moment it is : only a text is read in the timezone of the request.
        $dated = is_array( $value )
               ? $value !== [] && array_all( $value , static fn( mixed $item ) :bool => $item instanceof DateTimeInterface )
               : $value instanceof DateTimeInterface ;

        $bound = $this->bind( formatDates( $value ) , $binds ) ;

        // The literal timezone is already validated by assertTimezone() above;
        // dateLocalToUTC receives bind placeholders (@tz), so its own re-validation
        // is disabled ($throwable = false) — otherwise it would reject the @bind.
        return $timezone !== null && !$dated
             ? dateLocalToUTC( $bound , $this->bind( $timezone , $binds ) , false )
             : $bound ;
    }
}