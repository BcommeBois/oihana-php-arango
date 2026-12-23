<?php

namespace oihana\arango\models\helpers\permissions;

use function oihana\arango\models\helpers\isAuthorized;

/**
 * Whether the caller is refused one of the fields of these maps, at any depth.
 *
 * @param array<int,array<array-key,mixed>> $maps The field maps.
 * @param array<array-key,mixed>            $init The request-level init. Reads `Arango::AUTHORIZER`.
 *
 * @return bool
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\hasLockedField;
 *
 * $address = [ 'zip' => [] , 'city' => [ Field::REQUIRES => 'geo:read' ] ] ;
 *
 * hasLockedField( [ $address ] , [ Arango::AUTHORIZER => fn() => false ] ) ; // true
 * hasLockedField( [ $address ] ) ;                                           // false
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function hasLockedField( array $maps , array $init = [] ) :bool
{
    return array_any
    (
        array_merge( ...array_map( array_values( ... ) , $maps ) ) ,
        static fn( mixed $definition ) :bool => is_array( $definition )
                                             && ( !isAuthorized( $definition , $init ) || hasLockedField( subFieldMaps( $definition ) , $init ) )
    ) ;
}
