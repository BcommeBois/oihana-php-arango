<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\db\enums\Operator;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\enums\Char;

/**
 * Whether the value of a stored path holds a list the response restricts (`Field::WHERE`), at any depth.
 *
 * Such a value cannot be given as a whole : it would show the elements the response leaves out. A path that ends with `[*]` is read
 * one element at a time, and {@see visibleItems()} chooses them : only the lists inside an element count then.
 *
 * @param string                            $path        The stored path (`addresses`, `company`, `orders[*]`).
 * @param array<int,array<array-key,mixed>> $projections The projections of the model (see {@see modelProjections()}).
 *
 * @return bool
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\holdsRestrictedList;
 *
 * // 'addresses' => [ Field::FILTER => Filter::MAP , Field::WHERE => [ 'public' , true ] , … ]
 * holdsRestrictedList( 'addresses'         , modelProjections( $users ) ) ; // true
 * holdsRestrictedList( 'addresses[*]'      , modelProjections( $users ) ) ; // false
 * holdsRestrictedList( 'addresses[*].city' , modelProjections( $users ) ) ; // false
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function holdsRestrictedList( string $path , array $projections ) :bool
{
    $inside   = str_ends_with( $path , Operator::ARRAY_EXPANSION ) ;
    $path     = str_replace( [ Operator::ARRAY_EXPANSION , Char::GRAVE_ACCENT ] , Char::EMPTY , $path ) ;
    $segments = $path === Char::EMPTY ? [] : explode( Char::DOT , $path ) ;
    $depth    = count( $segments ) ;

    foreach ( $projections as $projection )
    {
        foreach ( $projection as $key => $definition )
        {
            [ $source , $filter , $definition ] = fieldSource( $key , $definition ) ;

            $below = subFieldMaps( $definition ) ;

            if ( $filter === Filter::WRAP )
            {
                if ( holdsRestrictedList( $path . ( $inside ? Operator::ARRAY_EXPANSION : Char::EMPTY ) , $below ) )
                {
                    return true ;
                }
                continue ;
            }

            $length = count( $source ) ;
            $common = min( $length , $depth ) ;

            if ( array_slice( $source , 0 , $common ) !== array_slice( $segments , 0 , $common ) || isRelationFilter( $filter ) )
            {
                continue ;
            }

            if ( $length >= $depth && $filter === Filter::MAP && isset( $definition[ Field::WHERE ] ) && !( $inside && $length === $depth ) )
            {
                return true ;
            }

            $rest = implode( Char::DOT , array_slice( $segments , $length ) ) . ( $inside && $length < $depth ? Operator::ARRAY_EXPANSION : Char::EMPTY ) ;

            if ( holdsRestrictedList( $rest , $below ) )
            {
                return true ;
            }
        }
    }

    return false ;
}
