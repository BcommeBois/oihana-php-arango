<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\db\enums\Clause;
use oihana\arango\db\enums\Operator;
use oihana\enums\Char;

/**
 * Whether a stored path reads a list the response restricts (`Field::WHERE`) : a list it goes through, the list it ends on, or one its value holds.
 *
 * The caller is a reader that cannot leave the hidden elements out, such as the index of a View, which holds every element. Where the list
 * can be filtered, {@see visibleKey()} reads its visible elements instead.
 *
 * @param string                            $path        The stored path, with or without its `[*]` markers (`addresses[*].city`, `addresses.city`).
 * @param array<int,array<array-key,mixed>> $projections The projections of the model (see {@see modelProjections()}).
 * @param array<string,mixed>               $init        The query init, which carries the authorizer.
 *
 * @return bool `false` too when another field of the same projection shows every element.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\readsRestrictedList;
 *
 * // 'addresses' => [ Field::FILTER => Filter::MAP , Field::WHERE => [ 'public' , true ] , … ]
 * readsRestrictedList( 'addresses[*].city' , modelProjections( $users ) ) ; // true
 * readsRestrictedList( 'addresses'         , modelProjections( $users ) ) ; // true
 * readsRestrictedList( 'name'              , modelProjections( $users ) ) ; // false
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function readsRestrictedList( string $path , array $projections , array $init = [] ) :bool
{
    $path     = (string) preg_replace( '/\[[^]]*]/' , Char::EMPTY , $path ) ;
    $segments = explode( Char::DOT , $path ) ;

    foreach ( array_keys( $segments ) as $last )
    {
        $list = implode( Char::DOT , array_slice( $segments , 0 , $last + 1 ) ) ;
        $leaf = implode( Char::DOT , array_slice( $segments , $last + 1 ) ) ;

        if ( ( visibleItems( $list , $leaf , $projections , Clause::CURRENT , $init ) ?? Char::EMPTY ) !== Char::EMPTY )
        {
            return true ;
        }
    }

    return holdsRestrictedList( $path . Operator::ARRAY_EXPANSION , $projections ) ;
}
