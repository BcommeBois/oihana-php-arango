<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\db\enums\Logic;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\enums\ReadAccess;
use oihana\enums\Boolean;
use oihana\enums\Char;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use function oihana\arango\db\helpers\fields\buildWhenCondition;
use function oihana\arango\db\helpers\fields\conditionReadsDeniedField;
use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\predicates;

/**
 * Writes the condition an element of an embedded list must meet to be shown by the response : the `Field::WHERE` of its
 * `Filter::MAP`. What the response leaves out is not counted nor measured either.
 *
 * - **Every projection counts.** A `Field::WHERE` declared for one skin holds for all of them, as a lock does.
 * - **Inside one projection, one field is enough.** When two fields read the same list, an element is visible as soon as one
 *   of them shows it. A field that gives the whole list lifts the condition, provided it gives the attribute that is read.
 * - **A condition on a locked attribute hides the whole list**, as it does in the response.
 *
 * @param string                            $list        The stored path of the list, without `[*]` (`orders`, `orders.lines`).
 * @param string                            $leaf        The attribute read in each element (`price`, `offers.price`), empty for
 *                                                       the element itself.
 * @param array<int,array<array-key,mixed>> $projections The projections of the model (see {@see modelProjections()}).
 * @param string                            $item        The name of the variable that holds the element.
 * @param array<array-key,mixed>            $init        The request-level init. Reads `Arango::AUTHORIZER`.
 *
 * @return string|null The condition, an empty string when every element is shown, `null` when no projection gives the list.
 *
 * @throws UnsupportedOperationException When a `Field::WHERE` cannot be read.
 * @throws ValidationException           When a `Field::WHERE` names an unsafe attribute.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\visibleItems;
 *
 * // 'addresses' => [ Field::FILTER => Filter::MAP , Field::WHERE => [ 'region' , 'in' , aqlBindRef( 'regions' ) ] , … ]
 * visibleItems( 'addresses' , 'city' , modelProjections( $users ) , 'item' ) ; // 'item.region IN @regions'
 * visibleItems( 'phones'    , ''     , modelProjections( $users ) , 'item' ) ; // null
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function visibleItems( string $list , string $leaf , array $projections , string $item , array $init = [] ) :?string
{
    $segments = explode( Char::DOT , str_replace( Char::GRAVE_ACCENT , Char::EMPTY , $list ) ) ;
    $depth    = count( $segments ) ;
    $known    = false ;
    $required = [] ;

    foreach ( $projections as $projection )
    {
        $shown  = [] ; // the fields that give the attribute
        $others = [] ; // the fields that restrict the list without giving the attribute

        foreach ( $projection as $key => $definition )
        {
            [ $source , $filter , $definition ] = fieldSource( $key , $definition ) ;

            $below = subFieldMaps( $definition ) ;

            if ( $filter === Filter::WRAP )
            {
                $shown[] = visibleItems( $list , $leaf , $below , $item , $init ) ;
                continue ;
            }

            $length = count( $source ) ;

            if ( $length > $depth || $source !== array_slice( $segments , 0 , $length ) || isRelationFilter( $filter ) )
            {
                continue ;
            }

            // The stored value, as it is : a count or a transformation shows no element.
            $whole = $below === [] && !isset( $definition[ Field::ALTERS ] ) && in_array( $filter , [ null , Filter::ARRAY , Filter::DEFAULT , Filter::DOCUMENT ] , true ) ;

            if ( $length < $depth )
            {
                $shown[] = $whole
                         ? Char::EMPTY
                         : visibleItems( implode( Char::DOT , array_slice( $segments , $length ) ) , $leaf , $below , $item , $init ) ;
                continue ;
            }

            $where = $filter === Filter::MAP ? ( $definition[ Field::WHERE ] ?? null ) : null ;
            $gives = $whole
                  || ( $leaf !== Char::EMPTY && readAccess( explode( Char::DOT , $leaf ) , $below , $init , true ) === ReadAccess::SERVED ) ;

            if ( $where !== null )
            {
                $condition = conditionReadsDeniedField( [ Field::WHERE => $where , Field::FIELDS => array_merge( ...$below ) ] , null , $init )
                           ? Boolean::FALSE
                           : buildWhenCondition( $where , $item ) ;

                if ( $gives )
                {
                    $shown[] = $condition ;
                }
                else
                {
                    $others[] = $condition ;
                }
            }
            elseif ( $gives )
            {
                $shown[] = Char::EMPTY ;
            }
        }

        $shown      = array_filter( $shown , static fn( ?string $condition ) :bool => $condition !== null ) ;
        $conditions = array_values( array_unique( $shown ?: $others ) ) ;

        if ( $conditions === [] )
        {
            continue ;
        }

        $known = true ;

        if ( !in_array( Char::EMPTY , $conditions , true ) )
        {
            $required[] = count( $conditions ) === 1 ? $conditions[ 0 ] : betweenParentheses( predicates( $conditions , Logic::OR ) ) ;
        }
    }

    $required = array_values( array_unique( $required ) ) ;

    return match( count( $required ) )
    {
        0       => $known ? Char::EMPTY : null ,
        1       => $required[ 0 ] ,
        default => betweenParentheses( predicates( $required , Logic::AND ) ) ,
    } ;
}
