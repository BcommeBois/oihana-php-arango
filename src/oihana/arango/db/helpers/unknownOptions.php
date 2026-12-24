<?php

namespace oihana\arango\db\helpers;

use oihana\arango\db\options\QueryOptions;

/**
 * Lists the options an operation does not know, and which never reach its query.
 *
 * `aqlOptions()` keeps the options its class declares, and drops the others without a word. Only an array is sorted
 * out that way : an object or a text goes to the server as it is.
 *
 * @param mixed                      $options The options given to the operation.
 * @param class-string<QueryOptions> $schema  The class that declares the options of the operation.
 *
 * @return array<int, string> The names of the unknown options.
 *
 * @example
 * ```php
 * use oihana\arango\db\options\UpdateOptions;
 * use function oihana\arango\db\helpers\unknownOptions;
 *
 * unknownOptions( [ 'keepNul' => false , 'waitForSync' => true ] , UpdateOptions::class ) ; // [ 'keepNul' ]
 * ```
 *
 * @package oihana\arango\db\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function unknownOptions( mixed $options , string $schema ) :array
{
    if ( !is_array( $options ) )
    {
        return [] ;
    }

    return array_values( array_filter
    (
        array_map( strval( ... ) , array_keys( $options ) ) ,
        static fn( string $name ) :bool => !property_exists( $schema , $name )
    )) ;
}
