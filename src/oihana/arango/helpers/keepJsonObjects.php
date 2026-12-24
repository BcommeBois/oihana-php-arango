<?php

namespace oihana\arango\helpers ;

/**
 * Gives back their objects to the values read from a JSON text as arrays.
 *
 * An array tells an object from a list by its keys only : `{}` and `{"0":"a"}` would be written
 * `[]` and `["a"]`. The original text says which ones are objects.
 *
 * The values may have changed since they were read, not their place. A text without any such
 * object costs one search.
 *
 * @param array<mixed> $values The values, read with `json_decode( $json , true )`.
 * @param string       $json   The text they were read from.
 *
 * @return mixed The values, ready to be written with `json_encode()`.
 *
 * @example
 * ```php
 * $json   = '{"name":"Ann","meta":{},"tags":[]}' ;
 * $values = json_decode( $json , true ) ;
 *
 * $values[ 'name' ] = 'xxx' ;
 *
 * json_encode( $values ) ;                             // {"name":"xxx","meta":[],"tags":[]}
 * json_encode( keepJsonObjects( $values , $json ) ) ;  // {"name":"xxx","meta":{},"tags":[]}
 * ```
 *
 * @package oihana\arango\helpers
 * @author  Marc Alcaraz (ekameleon)
 * @since   1.12.0
 */
function keepJsonObjects( array $values , string $json ) :mixed
{
    if ( preg_match( '/\{\s*(?:\}|"0"\s*:)/' , $json ) !== 1 )
    {
        return $values ;
    }

    $restore = static function( mixed $value , mixed $source ) use ( &$restore ) :mixed
    {
        if ( !is_array( $value ) || ( !is_array( $source ) && !is_object( $source ) ) )
        {
            return $value ;
        }

        $members = (array) $source ;

        foreach ( $value as $key => $item )
        {
            $value[ $key ] = $restore( $item , $members[ $key ] ?? null ) ;
        }

        return is_object( $source ) ? (object) $value : $value ;
    } ;

    return $restore( $values , json_decode( $json ) ) ;
}
