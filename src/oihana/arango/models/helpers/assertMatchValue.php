<?php

namespace oihana\arango\models\helpers;

use InvalidArgumentException;

use oihana\arango\enums\Arango;

use org\schema\constants\Schema;

/**
 * Refuses a call that names an attribute to compare (`Arango::KEY`) without the value to look for (`Arango::VALUE`).
 *
 * A missing attribute is `null` in AQL. Compared with a value that is missing too, it matches **every document that does not have
 * it** : a write would change them all.
 *
 * `_key`, `_id` and `_rev` exist in every document. Without a value they match none, and the call answers `null` as it does for a
 * document that is not found : it is not refused.
 *
 * @param array<string,mixed> $init   The options of the call.
 * @param string              $method The name of the method, for the message.
 *
 * @return void
 *
 * @throws InvalidArgumentException When `Arango::KEY` names another attribute and `Arango::VALUE` is missing or `null`.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\assertMatchValue;
 *
 * assertMatchValue( [ Arango::KEY => 'email' , Arango::VALUE => 'alice@example.com' ] , 'update' ) ; // ok
 * assertMatchValue( [ Arango::KEY => '_key' ] , 'update' ) ;                                         // ok : matches no document
 * assertMatchValue( [ Arango::KEY => 'email' ] , 'update' ) ;                                        // InvalidArgumentException
 * ```
 *
 * @package oihana\arango\models\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function assertMatchValue( array $init , string $method ) :void
{
    $key = $init[ Arango::KEY ] ?? Schema::_KEY ;

    if( isset( $init[ Arango::VALUE ] ) || in_array( $key , [ Schema::_KEY , Schema::_ID , Schema::_REV ] , true ) )
    {
        return ;
    }

    throw new InvalidArgumentException( sprintf
    (
        '%s() failed, the attribute "%s" is given without a value (Arango::VALUE) : every document that does not have it would match.' ,
        $method ,
        is_string( $key ) ? $key : get_debug_type( $key )
    )) ;
}
