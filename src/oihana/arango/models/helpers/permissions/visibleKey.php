<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Clause;
use oihana\arango\db\enums\Logic;
use oihana\arango\db\enums\Operator;
use oihana\enums\Char;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use function oihana\arango\db\functions\arrays\arrayFilter;
use function oihana\arango\db\functions\arrays\flatten;
use function oihana\arango\db\functions\isArray;
use function oihana\arango\db\functions\noOpt;
use function oihana\arango\db\operators\ternary;
use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\key;
use function oihana\core\strings\predicates;

/**
 * Writes the key of a stored path so that it reads only the list elements the response shows (`Field::WHERE`).
 *
 * Each list of the path that the response restricts is replaced by its visible elements. A path without such a list gives the plain
 * key, as {@see key()} writes it.
 *
 * - **A list** (`addresses`, `addresses[*].city`) : `(IS_ARRAY(doc.addresses) ? NOOPT(doc.addresses[* FILTER …]) : null)`, followed by
 *   the rest of the path. A document without a list keeps `null` : « no element matches » is false there, and true of an empty list.
 * - **A list inside a list** (`orders[*].lines[*]`) : its elements are gathered in one list, then filtered.
 *
 * `NOOPT()` is required : without it, an index on the list answers for the elements the condition leaves out ({@see noOpt()}).
 *
 * @param string                            $path        The path to read, with its `[*]` markers.
 * @param string                            $docRef      The reference the path starts from.
 * @param array<int,array<array-key,mixed>> $projections The projections of the model (see {@see modelProjections()}).
 * @param array                             $init        The request-level init, which carries the authorizer.
 * @param string|array<int,string>          $leaves      What is read below the path, when the path does not say it : the sub-fields of a
 *                                                       `match`, the attribute a `pluck` takes.
 * @param string                            $parent      The path of `$docRef` in the projections (`company`).
 * @param bool                              $whole       `true` if the value is read, `false` if only its presence or its length is.
 *
 * @return string|null The key, or `null` when the value holds a restricted list whose elements cannot be left out : nothing of it may
 *                     be read, as for a locked field.
 *
 * @throws UnsupportedOperationException When a `Field::WHERE` is malformed.
 * @throws ValidationException           When a `Field::WHERE` is malformed.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\visibleKey;
 *
 * // 'addresses' => [ Field::FILTER => Filter::MAP , Field::WHERE => [ 'public' , true ] , … ]
 * visibleKey( 'addresses[*].city' , 'doc' , modelProjections( $users ) ) ;
 * // (IS_ARRAY(doc.addresses) ? NOOPT(doc.addresses[* FILTER CURRENT.public == true]) : null)[*].city
 *
 * visibleKey( 'name' , 'doc' , modelProjections( $users ) ) ; // doc.name
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function visibleKey
(
    string       $path ,
    string       $docRef ,
    array        $projections ,
    array        $init   = [] ,
    string|array $leaves = Char::EMPTY ,
    string       $parent = Char::EMPTY ,
    bool         $whole  = true
)
:?string
{
    $leaves = (array) $leaves ?: [ Char::EMPTY ] ;

    // 'a[*].b[0].c' → ['a', '*', '.b', '0', '.c'] : a name, a marker, a name, …
    $parts  = preg_split( '/\[([^]]*)]/' , $path , -1 , PREG_SPLIT_DELIM_CAPTURE ) ;
    $names  = array_map( static fn( string $part ) :string => trim( $part , Char::DOT ) , $parts ) ;
    $last   = count( $parts ) - 1 ;
    $plain  = static fn( string ...$names ) :string => implode( Char::DOT , array_filter( $names , static fn( string $name ) :bool => $name !== Char::EMPTY ) ) ;

    $condition = static function( string $list , string $below ) use ( $leaves , $plain , $projections , $init ) :string
    {
        $conditions = [] ;

        foreach ( $leaves as $leaf )
        {
            $conditions[] = visibleItems( $list , $plain( $below , $leaf ) , $projections , Clause::CURRENT , $init ) ?? Char::EMPTY ;
        }

        return predicates( array_values( array_unique( array_filter( $conditions ) ) ) , Logic::AND ) ?? Char::EMPTY ;
    } ;

    $restrict = static fn( string $list , string $filter ) :string => betweenParentheses( ternary( isArray( $list ) , noOpt( arrayFilter( $list , $filter ) ) , AQL::NULL ) ) ;

    $reference = $docRef ;
    $stored    = (string) preg_replace( '/\[[^]]*]/' , Char::EMPTY , $parent ) ;
    $depth     = 0 ; // the lists open around the reference
    $isPart    = false ;

    for ( $i = 0 ; $i <= $last ; $i += 2 )
    {
        if ( $names[ $i ] !== Char::EMPTY )
        {
            $reference = key( $names[ $i ] , $reference ) ;
            $stored    = $plain( $stored , $names[ $i ] ) ;
        }

        if ( $i === $last )
        {
            break ;
        }

        $below  = $plain( ...array_map( static fn( int $at ) :string => $names[ $at ] , range( $i + 2 , $last , 2 ) ) ) ;
        $filter = $condition( $stored , $below ) ;
        $marker = $parts[ $i + 1 ] ;
        $opens  = $marker === Char::ASTERISK ;

        if ( $filter !== Char::EMPTY )
        {
            // One element per outer element : its place among the visible ones cannot be written.
            if ( !$opens && $depth > 0 )
            {
                return null ;
            }

            $reference = $depth === 0
                       ? $restrict( $reference , $filter )
                       : noOpt( arrayFilter( flatten( $reference . Operator::ARRAY_EXPANSION , $depth ) , $filter ) ) ;
            $depth     = 0 ;
            $isPart    = true ;
        }

        $reference .= Char::LEFT_BRACKET . $marker . Char::RIGHT_BRACKET ;
        $depth     += $opens ? 1 : 0 ;
    }

    // A value read whole, at the end of the path.
    if ( $last === 0 )
    {
        $filter = $condition( $stored , Char::EMPTY ) ;

        if ( $filter !== Char::EMPTY )
        {
            $reference = $restrict( $reference , $filter ) ;
            $isPart    = true ;
        }
    }

    if ( $whole )
    {
        // The elements of a list are chosen above ; what an element holds is not.
        $chosen = $last === 0 || $names[ $last ] === Char::EMPTY ;

        foreach ( $leaves as $leaf )
        {
            $read = match( true )
            {
                !$chosen              => $stored ,
                $leaf === Char::EMPTY => $stored . Operator::ARRAY_EXPANSION ,
                default               => $plain( $stored , $leaf ) ,
            } ;

            if ( holdsRestrictedList( $read , $projections ) )
            {
                return null ;
            }
        }
    }

    return $isPart ? $reference : key( $path , $docRef ) ;
}
