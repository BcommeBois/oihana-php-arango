<?php

namespace oihana\arango\models\traits;

use InvalidArgumentException;
use Closure;
use ReflectionException;
use Throwable;

use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Clause;
use oihana\arango\db\enums\EmptyObject;
use oihana\arango\db\enums\Operation;
use oihana\arango\db\options\UpdateOptions;
use oihana\arango\enums\Arango;
use oihana\arango\models\enums\ArrayMode;
use oihana\arango\models\enums\Side;
use oihana\arango\models\traits\aql\AqlConditionsTrait;
use oihana\arango\models\traits\aql\BindTrait;

use oihana\enums\Char;

use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use oihana\models\notices\AfterUpdate;
use oihana\models\notices\BeforeUpdate;
use oihana\models\traits\signals\HasUpdateSignals;

use org\schema\constants\Schema;

use function oihana\arango\db\functions\arrays\append;
use function oihana\arango\db\functions\arrays\arrayContains;
use function oihana\arango\db\functions\arrays\arrayFilter;
use function oihana\arango\db\functions\arrays\arrayMap;
use function oihana\arango\db\functions\arrays\first;
use function oihana\arango\db\functions\arrays\length;
use function oihana\arango\db\functions\arrays\nth;
use function oihana\arango\db\functions\arrays\position;
use function oihana\arango\db\functions\arrays\push;
use function oihana\arango\db\functions\arrays\removeValue;
use function oihana\arango\db\functions\arrays\removeValues;
use function oihana\arango\db\functions\arrays\slice;
use function oihana\arango\db\functions\arrays\sortedUnique;
use function oihana\arango\db\functions\arrays\unique;
use function oihana\arango\db\functions\dates\dateISO8601;
use function oihana\arango\db\functions\dates\dateNow;
use function oihana\arango\db\functions\documents\merge;
use function oihana\arango\db\functions\documents\unsetAttributes;
use function oihana\arango\db\helpers\assertAttributeName;
use function oihana\arango\db\operations\aqlFilter;
use function oihana\arango\db\operations\aqlFor;
use function oihana\arango\db\operations\aqlLet;
use function oihana\arango\db\operations\aqlReturn;
use function oihana\arango\db\operations\aqlUpdate;
use function oihana\arango\db\operators\equal;
use function oihana\arango\db\operators\greaterThan;
use function oihana\arango\db\operators\notEqual;
use function oihana\arango\db\operators\notIn;
use function oihana\arango\db\operators\rangeOperator;
use function oihana\arango\db\operators\ternary;
use function oihana\arango\models\helpers\assertMatchValue;
use function oihana\arango\models\helpers\documentAlias;

use function oihana\core\accessors\ensureKeyValue;
use function oihana\core\accessors\getKeyValue;
use function oihana\core\accessors\hasKeyValue;
use function oihana\core\accessors\setKeyValue;
use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\compile;
use function oihana\core\strings\key;

/**
 * Manage an **embedded array field** of an ArangoDB document — add, remove, move,
 * reorder, edit in place, test membership — server-side, atomically, in a single
 * AQL `UPDATE`.
 *
 * This replaces the legacy `ListItemTrait` / `MultiFieldTrait`. The behaviour of a
 * field (ordering, uniqueness, optional length counter) is declared **once** on the
 * model through the `arrays` option ({@see static::initializeArrays()}), so callers
 * never repeat `unique`/`counter`/`sorted` flags:
 *
 * ```php
 * new Documents( $container,
 * [
 *     AQL::COLLECTION => 'Playlist',
 *     AQL::ARRAYS     =>
 *     [
 *         'tracks' => [ ArrayMode::LIST , Arango::COUNTER => 'numberOfTracks' , Arango::ITEM_KEY => 'id' ],
 *         'tags'   => ArrayMode::SET ,
 *         'genres' => ArrayMode::SORTED_SET ,
 *     ],
 * ]);
 * ```
 *
 * Document identification follows the model convention: `Arango::OWNER` is the value
 * that identifies the document, matched against the `Arango::KEY` attribute (default
 * `_key`); `Arango::VALUE` is the array element(s) being added/removed/moved.
 *
 * A field may additionally declare an `Arango::ITEM_KEY` — the attribute carried by
 * each element that identifies it (`'id'` above). It makes `Arango::VALUE` the *key*
 * of the element rather than the element itself, so an object can be targeted without
 * resending it in full. Fields without an item key keep their by-value behaviour, and
 * are the only ones {@see arrayUpdate()} refuses: an in-place edit needs a key.
 *
 * An `Arango::KEY` other than `_key`, `_id` and `_rev` needs its owner : without it, the call is refused
 * ({@see assertMatchValue()}). When several documents hold that value, they are all written, returned and announced.
 *
 * The five writes of a single document — {@see arrayInsert()}, {@see arrayMove()}, {@see arrayRemove()},
 * {@see arrayReorder()} and {@see arrayUpdate()} — accept `Arango::CONDITIONS` and `Arango::BINDS`, like `update()` and
 * `delete()` : the document is written only if it meets them at the very moment of the write, and the method returns
 * null otherwise.
 *
 * A counter also follows the writes of a whole document — `insert()`, `update()`, `replace()`, `upsert()`, `repsert()`
 * and `updateMany()` : when one of them gives the array, the counter is its length ({@see countArrays()}).
 *
 * All write methods emit the {@see HasUpdateSignals} `beforeUpdate` / `afterUpdate`
 * signals, like the other write operations of the model.
 *
 * @package oihana\arango\models\traits
 *
 * @see ArrayMode
 * @see Side
 * @see ArangoTrait
 */
trait DocumentsArrayTrait
{
    use AqlConditionsTrait ,
        ArangoTrait        ,
        BindTrait          ,
        HasUpdateSignals   ;

    /**
     * The AQL variable holding the new array value written back by the `UPDATE`.
     *
     * Double-underscored to stay out of the way of any user-supplied bind or alias.
     */
    protected const string ARRAY_VAR = '__arr' ;

    /**
     * The AQL variable holding the element targeted by an item key, looked up by
     * {@see arrayMove()} before it rebuilds the final order.
     *
     * It is `null` when no element carries the requested key, which the move guards
     * against so an unknown key is a no-op rather than a phantom insertion.
     */
    protected const string ELEMENT_VAR = '__el' ;

    /**
     * The AQL variable holding the index of the element being renumbered, bound by the
     * loop {@see arrayRank()} runs over the final array.
     */
    protected const string INDEX_VAR = '__i' ;

    /**
     * The AQL variable holding the item key currently looked up by {@see arrayReorder()},
     * bound by the loop it runs over the requested order.
     */
    protected const string KEY_VAR = '__k' ;

    /**
     * The AQL variable holding the elements {@see arrayReorder()} resolved from the
     * requested order, before the ones it did not mention are appended back.
     */
    protected const string ORDERED_VAR = '__ord' ;

    /**
     * The AQL variable holding the renumbered array — the one written back when the field
     * declares an {@see Arango::POSITION_KEY}, in place of {@see self::ARRAY_VAR}.
     */
    protected const string RANKED_VAR = '__pos' ;

    /**
     * The AQL variable holding the array **minus** the element being moved, from which
     * {@see arrayMove()} rebuilds the final order.
     */
    protected const string REMAINDER_VAR = '__rm' ;

    /**
     * The per-field embedded-array configuration, normalised to
     * `[ field => [ Arango::MODE => ArrayMode::*, Arango::COUNTER => ?string, Arango::ITEM_KEY => ?string, Arango::POSITION_KEY => ?string ] ]`.
     *
     * @var array
     */
    public array $arrays = [] ;

    /**
     * Checks whether the array `field` of a single document (identified by `owner`)
     * contains `value`.
     *
     * Generated AQL:
     * `RETURN LENGTH( FOR doc IN @@collection FILTER doc._key == @key && POSITION(doc.field, @value) RETURN 1 ) > 0`
     *
     * When the field declares an {@see Arango::ITEM_KEY}, `value` is the **key** of the
     * element rather than the element itself and the membership test becomes
     * `doc.field[? FILTER CURRENT.<itemKey> == @value]`.
     *
     * @param array{
     *     owner?   : mixed,   // The value identifying the document.
     *     field?   : string,  // The embedded array attribute to inspect.
     *     value?   : mixed,   // The element to look for, or its item key.
     *     key?     : string,  // The attribute used to locate the document (default '_key').
     *     itemKey? : string,  // Optional per-call item-key override.
     *     prefix?  : string,  // The AQL document alias (default 'doc').
     *     debug?   : bool
     * } $init
     *
     * @return bool True if the value is present.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If `Arango::KEY` names an attribute without its `Arango::OWNER`.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    public function arrayContains( array $init = [] ) : bool
    {
        assertMatchValue( $init , __FUNCTION__ , Arango::OWNER ) ;

        $field   = $init[ Arango::FIELD  ] ?? null ;
        $prefix  = $init[ Arango::PREFIX ] ?? AQL::DOC ;
        $itemKey = $this->arrayItemKey( $field , $init ) ;

        $binds  = [] ;
        $owner  = $this->bind( $init[ Arango::OWNER ] ?? null , $binds ) ;
        $value  = $this->bind( $init[ Arango::VALUE ] ?? null , $binds ) ;

        $fieldExpr = key( $field , $prefix ) ;

        // By value: POSITION(); by item key: the boolean array-contains operator.
        $contains = $itemKey === null
                  ? position     ( $fieldExpr , $value )
                  : arrayContains( $fieldExpr , equal( key( $itemKey , Clause::CURRENT ) , $value ) ) ;

        $for    = aqlFor( [ AQL::IN => [ AQL::IN => $this->bindCollection( $binds ) ] ] ) ;
        $filter = aqlFilter
        ([
            equal( key( $init[ Arango::KEY ] ?? Schema::_KEY , $prefix ) , $owner ) ,
            $contains ,
        ]) ;

        $subQuery = compile( [ $for , documentAlias( $prefix ) , $filter , aqlReturn( '1' ) ] ) ;
        $query    = aqlReturn( greaterThan( length( $subQuery ) , 0 ) ) ;

        if ( $init[ Arango::DEBUG ] ?? false )
        {
            $this->debugQuery( __METHOD__ , $query , $binds ) ;
        }

        return (bool) $this->getFirstResult( $query , $binds ) ;
    }

    /**
     * Returns the default seed for the declared embedded array fields: each array
     * field defaults to `[]`, and each declared counter to `0`.
     *
     * Used to initialize a freshly created document so that every declared array
     * field is always a real (possibly empty) array — see {@see ensureArrayDefaults()}.
     *
     * @return array<string,array|int> e.g. `[ 'tracks' => [], 'numberOfTracks' => 0, 'tags' => [] ]`.
     */
    public function arrayDefaults() : array
    {
        $defaults = [] ;

        foreach ( $this->arrays as $field => $config )
        {
            $defaults[ $field ] = [] ;

            $counter = $config[ Arango::COUNTER ] ?? null ;
            if ( $counter !== null )
            {
                $defaults[ $counter ] = 0 ;
            }
        }

        return $defaults ;
    }

    /**
     * Adds one or several values to the array `field` of a single document.
     *
     * The uniqueness and sorting are driven by the field's {@see ArrayMode}; `value`
     * may be a scalar or an array (its elements are appended, never nested).
     *
     * Generated AQL (LIST/SET, side RIGHT):
     * `... UPDATE doc WITH { field: APPEND(doc.field, @value [, true]) [, counter: LENGTH(...)] [, modified: ...] } ...`
     *
     * @param array{
     *     owner?      : mixed,    // The value identifying the document.
     *     field?      : string,   // The embedded array attribute.
     *     value?      : mixed,    // The element(s) to add (scalar or array).
     *     side?       : string,   // Side::LEFT (prepend) or Side::RIGHT (append, default).
     *     mode?       : string,   // Optional per-call ArrayMode override.
     *     key?        : string,   // The attribute used to locate the document (default '_key').
     *     prefix?     : string,   // The AQL document alias (default 'doc').
     *     touch?      : bool,     // Update the `modified` timestamp (default true).
     *     conditions? : string[], // AQL predicates the document must meet to be written.
     *     binds?      : array,    // The values of the variables of those predicates.
     *     options?    : array|object|string|null,
     *     debug?      : bool
     * } $init
     *
     * @return null|array|object The updated document, null if it does not exist or does not meet the `conditions`, or the list of them when several
     *                           documents hold the value of the owner.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If `Arango::KEY` names an attribute without its `Arango::OWNER`.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function arrayInsert( array $init = [] ) : null|array|object
    {
        assertMatchValue( $init , __FUNCTION__ , Arango::OWNER ) ;

        $field  = $init[ Arango::FIELD  ] ?? null ;
        $prefix = $init[ Arango::PREFIX ] ?? AQL::DOC ;
        $side   = $init[ Arango::SIDE   ] ?? Side::RIGHT ;
        $mode   = $this->arrayMode( $field , $init ) ;

        // A list of values is appended as several elements; a scalar or an object
        // (associative array) is appended as a single element.
        $raw    = $init[ Arango::VALUE ] ?? [] ;
        $values = is_array( $raw ) && array_is_list( $raw ) ? $raw : [ $raw ] ;

        $binds     = [] ;
        $owner     = $this->bind( $init[ Arango::OWNER ] ?? null , $binds ) ;
        $value     = $this->bind( $values , $binds ) ;
        $fieldExpr = key( $field , $prefix ) ;

        $unique  = $mode !== ArrayMode::LIST ;
        $arrExpr = $side === Side::LEFT
                 ? append( $value , $fieldExpr , $unique )
                 : append( $fieldExpr , $value , $unique ) ;

        if ( $mode === ArrayMode::SORTED_SET )
        {
            $arrExpr = sortedUnique( $arrExpr ) ;
        }

        $filter = equal( key( $init[ Arango::KEY ] ?? Schema::_KEY , $prefix ) , $owner ) ;

        return $this->runArrayUpdate( $field , [ aqlLet( self::ARRAY_VAR , $arrExpr ) ] , $filter , $binds , $init ) ;
    }

    /**
     * Moves an existing `value` to the given zero-based `position` inside the array `field`.
     *
     * Unsupported on a {@see ArrayMode::SORTED_SET} field (the sort order overrides any
     * manual position): an {@see UnsupportedOperationException} is thrown.
     *
     * Generated AQL:
     * ```
     * LET __rm  = REMOVE_VALUE(doc.field, @value, 1)
     * LET __arr = APPEND( PUSH( SLICE(__rm, 0, <pos>), @value ), SLICE(__rm, <pos>) )
     * UPDATE doc WITH ( POSITION(doc.field, @value) ? { field: __arr [, counter: LENGTH(__arr)] [, modified: ...] } : {} ) ...
     * ```
     *
     * When the field declares an {@see Arango::ITEM_KEY}, `value` is the **key** of the
     * element to move; it is looked up first and the write is guarded on it:
     * ```
     * LET __el  = FIRST(doc.field[* FILTER CURRENT.<itemKey> == @value])
     * LET __rm  = REMOVE_VALUE(doc.field, __el, 1)
     * LET __arr = APPEND( PUSH( SLICE(__rm, 0, <pos>), __el ), SLICE(__rm, <pos>) )
     * UPDATE doc WITH ( __el != null ? { field: __arr [, counter: LENGTH(__arr)] [, modified: ...] } : {} ) ...
     * ```
     *
     * When the array holds the element several times, the first one moves and the others
     * stay. A value, or a key, that the array does not hold leaves the document untouched,
     * its `modified` date included.
     *
     * @param array{
     *     owner?      : mixed,    // The value identifying the document.
     *     field?      : string,   // The embedded array attribute.
     *     value?      : mixed,    // The element to move, or its item key.
     *     position?   : int,      // The target zero-based index (default 0).
     *     key?        : string,   // The attribute used to locate the document (default '_key').
     *     itemKey?    : string,   // Optional per-call item-key override.
     *     prefix?     : string,   // The AQL document alias (default 'doc').
     *     touch?      : bool,     // Update the `modified` timestamp (default true).
     *     conditions? : string[], // AQL predicates the document must meet to be written.
     *     binds?      : array,    // The values of the variables of those predicates.
     *     options?    : array|object|string|null,
     *     debug?      : bool
     * } $init
     *
     * @return null|array|object The updated document, null if it does not exist or does not meet the `conditions`, or the list of them when several
     *                           documents hold the value of the owner.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If `Arango::KEY` names an attribute without its `Arango::OWNER`.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function arrayMove( array $init = [] ) : null|array|object
    {
        assertMatchValue( $init , __FUNCTION__ , Arango::OWNER ) ;

        $field = $init[ Arango::FIELD ] ?? null ;

        if ( $this->arrayMode( $field , $init ) === ArrayMode::SORTED_SET )
        {
            throw new UnsupportedOperationException
            (
                'arrayMove is not supported on the sortedSet field "' . $field . '" (the sort order overrides positions).'
            ) ;
        }

        $prefix   = $init[ Arango::PREFIX   ] ?? AQL::DOC ;
        $position = (int) ( $init[ Arango::POSITION ] ?? 0 ) ;
        $itemKey  = $this->arrayItemKey( $field , $init ) ;

        $binds     = [] ;
        $owner     = $this->bind( $init[ Arango::OWNER ] ?? null , $binds ) ;
        $value     = $this->bind( $init[ Arango::VALUE ] ?? null , $binds ) ;
        $fieldExpr = key( $field , $prefix ) ;

        if ( $itemKey === null )
        {
            // By value: the element re-inserted is the bound value itself.
            $element = $value ;
            $found   = position( $fieldExpr , $value ) ;
            $lets    = [] ;
        }
        else
        {
            // By item key: the element has to be resolved before it can be re-inserted.
            $element = self::ELEMENT_VAR ;
            $found   = notEqual( $element , AQL::NULL ) ;
            $lets    = [ aqlLet( $element , first( arrayFilter( $fieldExpr , equal( key( $itemKey , Clause::CURRENT ) , $value ) ) ) ) ] ;
        }

        // Only the first occurrence leaves its place : a list keeps its duplicates.
        $lets[] = aqlLet( self::REMAINDER_VAR , removeValue( $fieldExpr , $element , 1 ) ) ;

        $reordered = append( push( slice( self::REMAINDER_VAR , 0 , $position ) , $element ) , slice( self::REMAINDER_VAR , $position , null ) ) ;

        $lets[] = aqlLet( self::ARRAY_VAR , $reordered ) ;

        $filter = equal( key( $init[ Arango::KEY ] ?? Schema::_KEY , $prefix ) , $owner ) ;

        return $this->runArrayUpdate( $field , $lets , $filter , $binds , $init , $found ) ;
    }

    /**
     * Removes a `value` from the array `field` of **every** document of the collection
     * that contains it — typically to purge a now-deleted reference.
     *
     * Generated AQL:
     * `FOR doc IN @@collection FILTER POSITION(doc.field, @value) LET __arr = REMOVE_VALUE(doc.field, @value) UPDATE doc WITH { ... } ... RETURN NEW`
     *
     * Unlike the single-document operations, this one is **by value only**: it ignores any
     * declared {@see Arango::ITEM_KEY} and matches the reference structurally.
     *
     * @param array{
     *     field?  : string,  // The embedded array attribute.
     *     value?  : mixed,   // The reference to purge everywhere.
     *     prefix? : string,  // The AQL document alias (default 'doc').
     *     touch?  : bool,    // Update the `modified` timestamp (default true).
     *     count?  : bool,    // Return the number of affected documents instead of the documents.
     *     options?: array|object|string|null,
     *     debug?  : bool
     * } $init
     *
     * @return object[]|int The list of modified documents, or their count when `count` is true.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function arrayPurgeRef( array $init = [] ) : array|int
    {
        $field  = $init[ Arango::FIELD  ] ?? null ;
        $prefix = $init[ Arango::PREFIX ] ?? AQL::DOC ;
        $count  = (bool) ( $init[ Arango::COUNT ] ?? false ) ;

        $binds     = [] ;
        $value     = $this->bind( $init[ Arango::VALUE ] ?? null , $binds ) ;
        $fieldExpr = key( $field , $prefix ) ;

        // No before/afterUpdate signals here: arrayPurgeRef is a collection-wide
        // operation returning a list/count, which does not fit the single-document
        // update-relations contract (see OnUpdateRelations).
        [ $lets , $arrayVar ] = $this->arrayRank( $field , [ aqlLet( self::ARRAY_VAR , removeValue( $fieldExpr , $value ) ) ] , $init ) ;

        $for    = aqlFor( [ AQL::IN => [ AQL::IN => $this->bindCollection( $binds ) ] ] ) ;
        $filter = aqlFilter( position( $fieldExpr , $value ) ) ;
        $write  = aqlUpdate( [ AQL::WITH => $this->arrayWith( $field , $arrayVar , $init ) , AQL::OPTIONS => $this->writeOptions( $init , UpdateOptions::class , Operation::UPDATE ) ] ) ;

        // count mode returns lightweight `1` rows (no document is materialised) and counts them.
        $query  = compile( [ $for , documentAlias( $prefix ) , $filter , ...$lets , $write , aqlReturn( $count ? '1' : Clause::NEW ) ] ) ;

        if ( $init[ Arango::DEBUG ] ?? false )
        {
            $this->debugQuery( __METHOD__ , $query , $binds ) ;
        }

        return $count ? count( $this->getResult( $query , $binds , raw : true ) ?? [] )
                      : ( $this->getResult( $query , $binds ) ?? [] ) ;
    }

    /**
     * Removes one or several values from the array `field` of a single document.
     *
     * Generated AQL (scalar value):
     * `... UPDATE doc WITH { field: REMOVE_VALUE(doc.field, @value) [, counter: LENGTH(...)] [, modified: ...] } ...`
     * (an array `value` uses `REMOVE_VALUES` instead).
     *
     * When the field declares an {@see Arango::ITEM_KEY}, `value` holds the **key(s)** of
     * the element(s) to drop and the new array is the inline filter
     * `doc.field[* FILTER CURRENT.<itemKey> != @value]` (`NOT IN` for a list of keys).
     *
     * @param array{
     *     owner?      : mixed,    // The value identifying the document.
     *     field?      : string,   // The embedded array attribute.
     *     value?      : mixed,    // The element(s) to remove, or their item key(s) (scalar or array).
     *     key?        : string,   // The attribute used to locate the document (default '_key').
     *     itemKey?    : string,   // Optional per-call item-key override.
     *     prefix?     : string,   // The AQL document alias (default 'doc').
     *     touch?      : bool,     // Update the `modified` timestamp (default true).
     *     conditions? : string[], // AQL predicates the document must meet to be written.
     *     binds?      : array,    // The values of the variables of those predicates.
     *     options?    : array|object|string|null,
     *     debug?      : bool
     * } $init
     *
     * @return null|array|object The updated document, null if it does not exist or does not meet the `conditions`, or the list of them when several
     *                           documents hold the value of the owner.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If `Arango::KEY` names an attribute without its `Arango::OWNER`.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws ValidationException
     */
    public function arrayRemove( array $init = [] ) : null|array|object
    {
        assertMatchValue( $init , __FUNCTION__ , Arango::OWNER ) ;

        $field   = $init[ Arango::FIELD  ] ?? null ;
        $prefix  = $init[ Arango::PREFIX ] ?? AQL::DOC ;
        $raw     = $init[ Arango::VALUE  ] ?? null ;
        $itemKey = $this->arrayItemKey( $field , $init ) ;

        $binds     = [] ;
        $owner     = $this->bind( $init[ Arango::OWNER ] ?? null , $binds ) ;
        $value     = $this->bind( $raw , $binds ) ;
        $fieldExpr = key( $field , $prefix ) ;

        // A list of values removes them all; a scalar or an object (associative
        // array) removes that single element.
        $isList = is_array( $raw ) && array_is_list( $raw ) ;

        if ( $itemKey === null )
        {
            $arrExpr = $isList ? removeValues( $fieldExpr , $value )
                               : removeValue ( $fieldExpr , $value ) ;
        }
        else
        {
            // Keeping everything that does *not* carry the targeted key(s).
            $itemRef = key( $itemKey , Clause::CURRENT ) ;
            $arrExpr = arrayFilter( $fieldExpr , $isList ? notIn   ( $itemRef , $value )
                                                         : notEqual( $itemRef , $value ) ) ;
        }

        $filter = equal( key( $init[ Arango::KEY ] ?? Schema::_KEY , $prefix ) , $owner ) ;

        return $this->runArrayUpdate( $field , [ aqlLet( self::ARRAY_VAR , $arrExpr ) ] , $filter , $binds , $init ) ;
    }

    /**
     * Reorders the array `field` from a list of item keys — the whole new order in a
     * single call, where {@see arrayMove()} moves one element at a time.
     *
     * Generated AQL:
     * ```
     * LET __ord = (FOR __k IN @value LET __el = FIRST(doc.field[* FILTER CURRENT.<itemKey> == __k]) FILTER __el != null RETURN __el)
     * LET __arr = APPEND(__ord, doc.field[* FILTER CURRENT.<itemKey> NOT IN @value])
     * UPDATE doc WITH { field: __arr [, counter: LENGTH(__arr)] [, modified: ...] } ...
     * ```
     * The elements the list does **not** mention are kept and appended after it: a partial
     * list reorders what it names instead of deleting the rest. A key matching no element
     * is skipped, and an empty list leaves the array as it is.
     *
     * Duplicate keys are collapsed (first occurrence wins) before the query is built —
     * resolving the same key twice would otherwise duplicate its element.
     *
     * Requires an item key, like {@see arrayUpdate()}: without an attribute identifying
     * the elements there is nothing to order them by. Unsupported on a
     * {@see ArrayMode::SORTED_SET} field, like {@see arrayMove()}.
     *
     * Being a permutation of the existing elements, it does not re-apply the field
     * invariant — it cannot introduce a duplicate that was not already there.
     *
     * @param array{
     *     owner?      : mixed,    // The value identifying the document.
     *     field?      : string,   // The embedded array attribute.
     *     value?      : mixed,    // The item keys, in the wanted order.
     *     key?        : string,   // The attribute used to locate the document (default '_key').
     *     itemKey?    : string,   // Optional per-call item-key override.
     *     prefix?     : string,   // The AQL document alias (default 'doc').
     *     touch?      : bool,     // Update the `modified` timestamp (default true).
     *     conditions? : string[], // AQL predicates the document must meet to be written.
     *     binds?      : array,    // The values of the variables of those predicates.
     *     options?    : array|object|string|null,
     *     debug?      : bool
     * } $init
     *
     * @return null|array|object The updated document, null if it does not exist or does not meet the `conditions`, or the list of them when several
     *                           documents hold the value of the owner.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If `Arango::KEY` names an attribute without its `Arango::OWNER`.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function arrayReorder( array $init = [] ) : null|array|object
    {
        assertMatchValue( $init , __FUNCTION__ , Arango::OWNER ) ;

        $field   = $init[ Arango::FIELD ] ?? null ;
        $itemKey = $this->arrayItemKey( $field , $init ) ;

        if ( $itemKey === null )
        {
            throw new UnsupportedOperationException
            (
                'arrayReorder requires an item key on the field "' . $field . '" (elements cannot be ordered without an attribute identifying them).'
            ) ;
        }

        if ( $this->arrayMode( $field , $init ) === ArrayMode::SORTED_SET )
        {
            throw new UnsupportedOperationException
            (
                'arrayReorder is not supported on the sortedSet field "' . $field . '" (the sort order overrides any requested order).'
            ) ;
        }

        $prefix = $init[ Arango::PREFIX ] ?? AQL::DOC ;

        // A scalar key reorders that single element; duplicates would resolve the same
        // element twice, so only the first occurrence is kept.
        $raw   = $init[ Arango::VALUE ] ?? [] ;
        $order = array_values( array_unique( is_array( $raw ) && array_is_list( $raw ) ? $raw : [ $raw ] , SORT_REGULAR ) ) ;

        $binds = [] ;
        $owner = $this->bind( $init[ Arango::OWNER ] ?? null , $binds ) ;
        $value = $this->bind( $order , $binds ) ;

        $fieldExpr = key( $field , $prefix ) ;
        $itemRef   = key( $itemKey , Clause::CURRENT ) ;

        // Each requested key is resolved to its element, unknown ones are skipped.
        $ordered = compile
        ([
            aqlFor( [ AQL::DOC_REF => self::KEY_VAR , AQL::IN => $value ] ) ,
            aqlLet( self::ELEMENT_VAR , first( arrayFilter( $fieldExpr , equal( $itemRef , self::KEY_VAR ) ) ) ) ,
            aqlFilter( notEqual( self::ELEMENT_VAR , AQL::NULL ) ) ,
            aqlReturn( self::ELEMENT_VAR ) ,
        ]) ;

        $lets =
        [
            aqlLet( self::ORDERED_VAR , $ordered , true ) ,
            // The elements the list did not mention keep their relative order, at the end.
            aqlLet( self::ARRAY_VAR , append( self::ORDERED_VAR , arrayFilter( $fieldExpr , notIn( $itemRef , $value ) ) ) ) ,
        ] ;

        $filter = equal( key( $init[ Arango::KEY ] ?? Schema::_KEY , $prefix ) , $owner ) ;

        return $this->runArrayUpdate( $field , $lets , $filter , $binds , $init ) ;
    }

    /**
     * Merges a partial `patch` into the element of the array `field` carrying the given
     * item key — an **in-place edit**, where the other operations only add, remove or
     * reorder whole elements.
     *
     * Generated AQL:
     * ```
     * LET __arr = doc.field[* RETURN CURRENT.<itemKey> == @value ? MERGE(CURRENT, @patch) : CURRENT]
     * UPDATE doc WITH ( doc.field[? FILTER CURRENT.<itemKey> == @value] ? { field: __arr [, counter: LENGTH(__arr)] [, modified: ...] } : {} ) ...
     * ```
     * A `value` matching no element leaves the document untouched, its `modified` date
     * included. The merge is **partial**: the patch attributes overwrite theirs,
     * the others are kept.
     *
     * 🔑 **A null does not erase, unless asked to.** `MERGE()` keeps it: a patch saying
     * `{ "reason": null }` writes the attribute back *as null* rather than taking it
     * away, so an element rebuilt in place can never lose an attribute it once carried.
     * Pass {@see Arango::ERASE_NULL} to read those nulls as erasures instead — the
     * merged element is then wrapped in an `UNSET()` of their keys:
     * ```
     * LET __arr = doc.field[* RETURN CURRENT.<itemKey> == @value ? UNSET(MERGE(CURRENT, @patch), "reason") : CURRENT]
     * ```
     * Top-level attributes only, like `UNSET()` itself: a null sitting inside a
     * sub-object of the patch stays a value. The flag is opt-in, so an existing caller
     * keeps its nulls.
     *
     * Requires an item key — declared on the field or passed per call. A field targeted
     * **by value** cannot be edited in place: designating its element would mean holding
     * a byte-for-byte copy of it, which the very patch being applied invalidates, so an
     * {@see UnsupportedOperationException} is thrown rather than emitting an operation
     * that only works once.
     *
     * The field invariant is re-applied afterwards, since a patch can make two elements
     * equal: {@see ArrayMode::SET} wraps the result in `UNIQUE()`, {@see ArrayMode::SORTED_SET}
     * in `SORTED_UNIQUE()`.
     *
     * @param array{
     *     owner?      : mixed,        // The value identifying the document.
     *     field?      : string,       // The embedded array attribute.
     *     value?      : mixed,        // The item key of the element to edit.
     *     patch?      : array|object, // The partial object merged into that element.
     *     eraseNull?  : bool,         // Read the nulls of the patch as erasures (default false).
     *     key?        : string,       // The attribute used to locate the document (default '_key').
     *     itemKey?    : string,       // Optional per-call item-key override.
     *     prefix?     : string,       // The AQL document alias (default 'doc').
     *     touch?      : bool,         // Update the `modified` timestamp (default true).
     *     conditions? : string[],     // AQL predicates the document must meet to be written.
     *     binds?      : array,        // The values of the variables of those predicates.
     *     options?    : array|object|string|null,
     *     debug?      : bool
     * } $init
     *
     * @return null|array|object The updated document, null if it does not exist or does not meet the `conditions`, or the list of them when several
     *                           documents hold the value of the owner.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidArgumentException If `Arango::KEY` names an attribute without its `Arango::OWNER`.
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function arrayUpdate( array $init = [] ) : null|array|object
    {
        assertMatchValue( $init , __FUNCTION__ , Arango::OWNER ) ;

        $field   = $init[ Arango::FIELD ] ?? null ;
        $itemKey = $this->arrayItemKey( $field , $init ) ;

        if ( $itemKey === null )
        {
            throw new UnsupportedOperationException
            (
                'arrayUpdate requires an item key on the field "' . $field . '" (an element cannot be edited in place without an attribute identifying it).'
            ) ;
        }

        $prefix = $init[ Arango::PREFIX ] ?? AQL::DOC ;
        $mode   = $this->arrayMode( $field , $init ) ;

        $binds = [] ;
        $owner = $this->bind( $init[ Arango::OWNER ] ?? null , $binds ) ;
        $value = $this->bind( $init[ Arango::VALUE ] ?? null , $binds ) ;

        // Cast: MERGE() takes objects, and an empty patch would otherwise reach AQL as `[]`.
        $patch = $this->bind( (object) ( $init[ Arango::PATCH ] ?? [] ) , $binds ) ;

        $fieldExpr = key( $field , $prefix ) ;
        $isTarget  = equal( key( $itemKey , Clause::CURRENT ) , $value ) ;

        // 🔑 MERGE() KEEPS a null, it does not read it as an erasure — so an element
        // rebuilt in place could never lose an attribute it once carried. The opt-in
        // flag turns those nulls into an UNSET() of their keys, which is what lets a
        // caller recomputing a whole element say « this one is gone ».
        $merged = merge( [ Clause::CURRENT , $patch ] ) ;
        $erased = ( $init[ Arango::ERASE_NULL ] ?? false ) ? $this->arrayErasedKeys( $init[ Arango::PATCH ] ?? [] ) : [] ;

        if ( $erased !== [] )
        {
            $merged = unsetAttributes( $merged , ...$erased ) ;
        }

        // Every element is projected back; only the one carrying the key is merged.
        $arrExpr = arrayMap
        (
            $fieldExpr ,
            ternary
            (
                $isTarget ,
                $merged ,
                Clause::CURRENT ,
            )
        ) ;

        // An in-place edit can break the field invariant: a patch may duplicate a sibling.
        $arrExpr = match ( $mode )
        {
            ArrayMode::SET        => unique      ( $arrExpr ) ,
            ArrayMode::SORTED_SET => sortedUnique( $arrExpr ) ,
            default               => $arrExpr ,
        } ;

        $filter = equal( key( $init[ Arango::KEY ] ?? Schema::_KEY , $prefix ) , $owner ) ;

        return $this->runArrayUpdate( $field , [ aqlLet( self::ARRAY_VAR , $arrExpr ) ] , $filter , $binds , $init , arrayContains( $fieldExpr , $isTarget ) ) ;
    }

    /**
     * Initialize the per-field embedded-array configuration from the `arrays` option.
     *
     * Each entry is either an {@see ArrayMode} shorthand (`'tags' => ArrayMode::SET`) or
     * a richer definition (`'tracks' => [ ArrayMode::LIST , Arango::COUNTER => 'numberOfTracks' ]`).
     *
     * @param array $init
     *
     * @return static
     */
    public function initializeArrays( array $init = [] ) : static
    {
        $config = $init[ AQL::ARRAYS ] ?? null ;

        if ( is_array( $config ) )
        {
            $normalized = [] ;

            foreach ( $config as $field => $definition )
            {
                if ( is_string( $definition ) )
                {
                    $normalized[ $field ] = [ Arango::MODE => $definition , Arango::COUNTER => null , Arango::ITEM_KEY => null , Arango::POSITION_KEY => null ] ;
                }
                else if ( is_array( $definition ) )
                {
                    $normalized[ $field ] =
                    [
                        Arango::MODE         => $definition[ Arango::MODE ] ?? $definition[ 0 ] ?? ArrayMode::LIST ,
                        Arango::COUNTER      => $definition[ Arango::COUNTER      ] ?? null ,
                        Arango::ITEM_KEY     => $definition[ Arango::ITEM_KEY     ] ?? null ,
                        Arango::POSITION_KEY => $definition[ Arango::POSITION_KEY ] ?? null ,
                    ] ;
                }
            }

            $this->arrays = $normalized ;
        }

        return $this ;
    }

    /**
     * Returns the configured length-counter attribute of an array field, or null.
     *
     * @param string|null $field
     *
     * @return string|null
     */
    protected function arrayCounter( ?string $field ) : ?string
    {
        return $this->arrays[ $field ][ Arango::COUNTER ] ?? null ;
    }

    /**
     * Resolves the item-key attribute of an array field — the attribute carried by each
     * element that identifies it — honouring an optional per-call `itemKey` override,
     * then the declared configuration, then defaulting to null.
     *
     * A null result means the field is targeted **by value** (the historical behaviour);
     * a non-null one switches the element-level operations to a key match.
     *
     * The resolved name is interpolated verbatim into the generated AQL (the array
     * expansion helpers do no escaping), so it is validated here — whatever its origin —
     * against {@see assertAttributeName()}.
     *
     * @param string|null $field
     * @param array       $init
     *
     * @return string|null The validated item-key attribute, or null when the field is targeted by value.
     *
     * @throws ValidationException When the configured item key is not a safe attribute name.
     */
    protected function arrayItemKey( ?string $field , array $init = [] ) : ?string
    {
        $itemKey = $init[ Arango::ITEM_KEY ] ?? $this->arrays[ $field ][ Arango::ITEM_KEY ] ?? null ;

        if ( $itemKey !== null )
        {
            assertAttributeName( $itemKey ) ; // interpolated verbatim → guard against AQL injection
        }

        return $itemKey ;
    }

    /**
     * Resolves the {@see ArrayMode} of an array field, honouring an optional per-call
     * `mode` override, then the declared configuration, then defaulting to LIST.
     *
     * @param string|null $field
     * @param array       $init
     *
     * @return string
     */
    protected function arrayMode( ?string $field , array $init = [] ) : string
    {
        return $init[ Arango::MODE ] ?? $this->arrays[ $field ][ Arango::MODE ] ?? ArrayMode::LIST ;
    }

    /**
     * Resolves the position-key attribute of an array field — the attribute of each
     * element carrying its rank — honouring an optional per-call `positionKey` override,
     * then the declared configuration, then defaulting to null.
     *
     * A null result means the field is never renumbered (the historical behaviour); a
     * non-null one makes every write rewrite that attribute from the element indices.
     *
     * The resolved name is interpolated verbatim into the generated AQL, so it is
     * validated here — whatever its origin — against {@see assertAttributeName()}. It is
     * additionally required to be a **flat** name: unlike an item key, which is only ever
     * read, a position key is *written back*, and a dotted path would produce a single
     * attribute literally named `meta.position` instead of a nested one.
     *
     * @param string|null $field
     * @param array       $init
     *
     * @return string|null The validated position-key attribute, or null when the field is not renumbered.
     *
     * @throws ValidationException When the configured position key is not a safe flat attribute name.
     */
    protected function arrayPositionKey( ?string $field , array $init = [] ) : ?string
    {
        $positionKey = $init[ Arango::POSITION_KEY ] ?? $this->arrays[ $field ][ Arango::POSITION_KEY ] ?? null ;

        if ( $positionKey !== null )
        {
            assertAttributeName( $positionKey ) ; // interpolated verbatim → guard against AQL injection

            if ( str_contains( $positionKey , Char::DOT ) ) // a safe name, but possibly a nested path
            {
                throw new ValidationException( 'The position key "' . $positionKey . '" must be a flat attribute name (a nested path cannot be written back).' ) ;
            }
        }

        return $positionKey ;
    }

    /**
     * Builds the `WITH { ... }` object clause: the array field, its optional length
     * counter, and the `modified` timestamp unless `touch` is disabled.
     *
     * @param string|null $field      The array attribute name.
     * @param string      $arrayVar   The AQL variable holding the new array (see {@see self::ARRAY_VAR}).
     * @param array       $init
     *
     * @return string
     */
    protected function arrayWith( ?string $field , string $arrayVar , array $init = [] ) : string
    {
        $fields = [ $field . ': ' . $arrayVar ] ;

        $counter = $this->arrayCounter( $field ) ;
        if ( $counter !== null )
        {
            $fields[] = $counter . ': ' . length( $arrayVar ) ;
        }

        if ( $init[ Arango::TOUCH ] ?? true )
        {
            $fields[] = Schema::MODIFIED . ': ' . dateISO8601( dateNow() ) ;
        }

        return '{ ' . compile( $fields , ', ' ) . ' }' ;
    }

    /**
     * Returns the defaults a document received only because it is new : the empty arrays it does not give itself, with their counters.
     *
     * An `insert()` that updates a document already stored must not write them, or the arrays of that document would be emptied.
     *
     * @param array $given The attributes the document gives.
     * @param array $doc   The document about to be written, once completed.
     *
     * @return array<string,array|int> e.g. `[ 'tracks' => [] , 'numberOfTracks' => 0 ]`.
     */
    protected function addedArrayDefaults( array $given , array $doc ) : array
    {
        $added = [] ;

        foreach ( $this->arrays as $field => $config )
        {
            if ( array_key_exists( $field , $given ) || ( $doc[ $field ] ?? null ) !== [] )
            {
                continue ;
            }

            $added[ $field ] = [] ;

            $counter = $config[ Arango::COUNTER ] ?? null ;
            if ( $counter !== null )
            {
                $added[ $counter ] = 0 ;
            }
        }

        return $added ;
    }

    /**
     * Sets the counter of every declared array field the document gives to the number of its elements.
     *
     * It serves the writes of a whole document. A number given by hand is replaced : the counter says the length of the
     * array, and nothing else. A field the document does not give leaves its counter alone ; one it gives at null, or
     * with a value that is not an array, counts `0`.
     *
     * @param array|object $doc The document about to be written, or the change of an update.
     *
     * @return array|object The document, with its counters.
     */
    protected function countArrays( array|object $doc ) : array|object
    {
        foreach ( $this->arrays as $field => $config )
        {
            $counter = $config[ Arango::COUNTER ] ?? null ;

            if ( $counter !== null && hasKeyValue( $doc , $field ) )
            {
                $value = getKeyValue( $doc , $field ) ;
                $doc   = setKeyValue( $doc , $counter , is_array( $value ) ? count( $value ) : 0 ) ;
            }
        }

        return $doc ;
    }

    /**
     * Builds an `ensure` closure that seeds the declared array fields to `[]` (and
     * their counters to `0`) for any missing key of a document being created, then
     * applies the optional user-supplied `ensure`. Returns the user closure unchanged
     * when no array field is declared (so models without `AQL::ARRAYS` are untouched).
     *
     * @param Closure|null $ensure An optional user ensure closure to compose with.
     *
     * @return Closure|null
     */
    protected function ensureArrayDefaults( ?Closure $ensure = null ) : ?Closure
    {
        $defaults = $this->arrayDefaults() ;

        if ( empty( $defaults ) )
        {
            return $ensure ;
        }

        return static function ( array|object $doc ) use ( $defaults , $ensure )
        {
            $doc = ensureKeyValue( $doc , $defaults ) ;
            return $ensure !== null ? $ensure( $doc ) : $doc ;
        } ;
    }

    /**
     * The attributes a patch asks to be taken away — the keys it carries at null.
     *
     * Only the **top level** is read, like AQL `UNSET()` itself: a null sitting inside
     * a sub-object of the patch is a value, not an erasure. An element loses one whole
     * attribute at a time, never half of one.
     *
     * 🚨 The names are interpolated verbatim into the generated AQL — `UNSET()` takes
     * string literals, not binds — so each one goes through the same guard as every
     * other attribute name this trait emits. A patch carrying an integer key (a list
     * cast to an object) names no attribute and is skipped.
     *
     * @param mixed $patch The patch handed to {@see self::arrayUpdate()}.
     *
     * @return array<int,string> The attribute names to remove, possibly empty.
     *
     * @throws ValidationException When a key is not a safe flat attribute name.
     */
    private function arrayErasedKeys( mixed $patch ) : array
    {
        $keys = [] ;

        foreach ( (array) $patch as $name => $value )
        {
            if ( $value === null && is_string( $name ) )
            {
                assertAttributeName( $name ) ;

                $keys[] = $name ;
            }
        }

        return $keys ;
    }

    /**
     * Appends the renumbering `LET` to the given clauses when the field declares an
     * {@see Arango::POSITION_KEY}, and returns them along with the AQL variable holding
     * the array to write back.
     *
     * Generated AQL:
     * ```
     * LET __pos = LENGTH(__arr) == 0 ? [] : (FOR __i IN 0 .. LENGTH(__arr) - 1 RETURN MERGE(NTH(__arr,__i),{ position: __i }))
     * ```
     * It always runs **last**, on the array every operation has already produced: the
     * field invariant is therefore applied *before* the ranks, which matters on a
     * {@see ArrayMode::SET} — renumbering makes every element distinct, so a `UNIQUE()`
     * running after it would no longer collapse anything. For the same reason, a patch
     * carrying the position attribute loses against the renumbering.
     *
     * The empty-array branch is not cosmetic: `0 .. LENGTH(__arr) - 1` becomes `0 .. -1`
     * on an empty array, which AQL reads as a **descending** range and expands to
     * `[0, -1]` — two phantom elements would be ranked into the document.
     *
     * Shared by {@see runArrayUpdate()} and {@see arrayPurgeRef()}, which compiles its own
     * collection-wide query: a purge would otherwise leave gaps in the numbering.
     *
     * @param string|null $field The array attribute name.
     * @param array $lets The clauses produced by the operation, ending with {@see self::ARRAY_VAR}.
     * @param array $init
     *
     * @return array{0:array,1:string} The clauses, and the variable holding the array to write.
     *
     * @throws ReflectionException
     * @throws UnsupportedOperationException On a sortedSet field (the ranks would feed the sort back).
     * @throws ValidationException           When the configured position key is not a safe flat attribute name.
     */
    private function arrayRank( ?string $field , array $lets , array $init ) : array
    {
        $positionKey = $this->arrayPositionKey( $field , $init ) ;

        if ( $positionKey === null )
        {
            return [ $lets , self::ARRAY_VAR ] ;
        }

        if ( $this->arrayMode( $field , $init ) === ArrayMode::SORTED_SET )
        {
            throw new UnsupportedOperationException
            (
                'The sortedSet field "' . $field . '" cannot be renumbered (writing the rank into an element feeds the sort that decides it).'
            ) ;
        }

        $count = length( self::ARRAY_VAR ) ;

        $loop = compile
        ([
            aqlFor( [ AQL::DOC_REF => self::INDEX_VAR , AQL::IN => rangeOperator( 0 , compile( [ $count , Char::HYPHEN , 1 ] ) ) ] ) ,
            aqlReturn( merge( [ nth( self::ARRAY_VAR , self::INDEX_VAR ) , '{ ' . $positionKey . ': ' . self::INDEX_VAR . ' }' ] ) ) ,
        ]) ;

        // An empty array would make the range descend and rank two phantom elements.
        $ranked = ternary( equal( $count , 0 ) , Char::LEFT_BRACKET . Char::RIGHT_BRACKET , betweenParentheses( $loop ) ) ;

        $lets[] = aqlLet( self::RANKED_VAR , $ranked ) ;

        return [ $lets , self::RANKED_VAR ] ;
    }

    /**
     * Compiles and executes a single-document array UPDATE (`FOR ... FILTER ... LET ... UPDATE ... RETURN NEW`),
     * emitting the update signals around the write.
     *
     * The predicates of {@see Arango::CONDITIONS} join the `FILTER` : the document is checked and written by the same
     * query, so nothing can change it in between. Their {@see Arango::BINDS} are read only when there is a predicate.
     *
     * @param string|null $field The array attribute name.
     * @param array $lets The ordered LET clauses producing the {@see self::ARRAY_VAR} variable.
     * @param string $filter The FILTER predicate locating the document.
     * @param array $binds The bind variables (mutated by reference).
     * @param array $init
     * @param string|null $found The predicate telling that the targeted element exists. When it is false, nothing is
     *                           written : neither the array, nor its counter, nor `modified`. Null writes always.
     *
     * @return null|array|object
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    private function runArrayUpdate( ?string $field , array $lets , string $filter , array &$binds , array $init , ?string $found = null ) : null|array|object
    {
        $conditions = $this->resolveAqlConditions( $init ) ;

        if ( $conditions !== [] ) // the server refuses a variable that the query does not use
        {
            $binds = [ ...( $init[ Arango::BINDS ] ?? [] ) , ...$binds ] ;
        }

        $this->beforeUpdate?->emit( new BeforeUpdate( target : $this , context : $init ) ) ;

        [ $lets , $arrayVar ] = $this->arrayRank( $field , $lets , $init ) ;

        $with = $this->arrayWith( $field , $arrayVar , $init ) ;

        if ( $found !== null )
        {
            $with = betweenParentheses( ternary( $found , $with , EmptyObject::COMPACT ) ) ;
        }

        $for   = aqlFor( [ AQL::IN => [ AQL::IN => $this->bindCollection( $binds ) ] ] ) ;
        $write = aqlUpdate( [ AQL::WITH => $with , AQL::OPTIONS => $this->writeOptions( $init , UpdateOptions::class , Operation::UPDATE ) ] ) ;
        $alias = documentAlias( $init[ Arango::PREFIX ] ?? null ) ;
        $query = compile( [ $for , $alias , aqlFilter( [ $filter , ...$conditions ] ) , ...$lets , $write , aqlReturn( Clause::NEW ) ] ) ;

        if ( $init[ Arango::DEBUG ] ?? false )
        {
            $this->debugQuery( __METHOD__ , $query , $binds ) ;
        }

        $documents = $this->getDocuments( $query , $binds ) ;

        // One value can match several documents when the key is shared : every one of them is returned and announced.
        $document = count( $documents ) < 2 ? ( $documents[ 0 ] ?? null ) : $documents ;

        $this->afterUpdate?->emit( new AfterUpdate( data : $document , target : $this , context : $init ) ) ;

        return $document ;
    }
}
