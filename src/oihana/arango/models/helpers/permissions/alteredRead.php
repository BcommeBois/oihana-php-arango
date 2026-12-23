<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\db\helpers\AltChain;
use oihana\arango\models\enums\filters\FilterFunction;
use oihana\enums\Char;

use function oihana\arango\db\helpers\resolveAltSides;
use function oihana\core\arrays\isCallableWithParams;

/**
 * Says which stored path is read once an `alt` chain is applied to it, and whether its value is.
 *
 * Only the first function of the chain counts, the next ones work on its answer :
 * - `length` and `count` read a size, not the value ;
 * - `pluck` reads one field of each element, and nothing else of them ;
 * - any other function works on the value.
 *
 * @param string $path The stored path the chain is applied to.
 * @param mixed  $alt  The chain, in any of the `alt` notations ; the side of the value is left out.
 *
 * @return array{0:string,1:bool} The path, and whether its value is read.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\alteredRead;
 *
 * alteredRead( 'offers' , null ) ;                             // [ 'offers'       , true  ]
 * alteredRead( 'offers' , 'length' ) ;                         // [ 'offers'       , false ]
 * alteredRead( 'offers' , [ [ 'pluck' , 'price' ] , 'max' ] ) ; // [ 'offers.price' , true  ]
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function alteredRead( string $path , mixed $alt ) :array
{
    [ $chain ] = resolveAltSides( $alt ) ;

    if ( $chain instanceof AltChain )
    {
        $chain = $chain->chain ;
    }

    $chain = is_array( $chain ) ? array_values( $chain ) : [ $chain ] ;
    $first = match( true )
    {
        is_array( $chain[ 0 ] ?? null )                              => $chain[ 0 ] ,
        isCallableWithParams( $chain , FilterFunction::enums() )     => $chain ,
        default                                                      => [ $chain[ 0 ] ?? null ] ,
    } ;

    $field = $first[ 1 ] ?? null ;

    return match( $first[ 0 ] ?? null )
    {
        FilterFunction::COUNT , FilterFunction::LENGTH => [ $path , false ] ,
        FilterFunction::PLUCK                          => [ is_string( $field ) ? $path . Char::DOT . $field : $path , true ] ,
        default                                        => [ $path , true ] ,
    } ;
}
