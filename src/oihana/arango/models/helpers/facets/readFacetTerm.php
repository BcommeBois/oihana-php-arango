<?php

namespace oihana\arango\models\helpers\facets ;

use oihana\enums\Char ;

/**
 * Reads one value of a facet : what it is, and whether the request wants it or excludes it.
 *
 * A leading hyphen excludes a value. Only the first one is read, so `--5` excludes the text `-5`. A lone hyphen is an
 * ordinary text.
 *
 * @param mixed $value   The value, as the request sent it.
 * @param bool  $numbers Whether a negative number excludes its absolute value, instead of being a value of its own.
 *
 * @return array{0:mixed,1:bool} The value, and `true` when the request excludes it.
 *
 * @example
 * ```php
 * readFacetTerm( 'dev' )      ; // [ 'dev' , false ]
 * readFacetTerm( '-dev' )     ; // [ 'dev' , true  ]
 * readFacetTerm( -5 )         ; // [ -5    , false ]
 * readFacetTerm( -5 , true )  ; // [ 5     , true  ]
 * ```
 *
 * @package oihana\arango\models\helpers\facets
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function readFacetTerm( mixed $value , bool $numbers = false ) :array
{
    if( is_string( $value ) && strlen( $value ) > 1 && $value[ 0 ] === Char::HYPHEN )
    {
        return [ substr( $value , 1 ) , true ] ;
    }

    if( $numbers && is_int( $value ) && $value < 0 )
    {
        return [ abs( $value ) , true ] ;
    }

    return [ $value , false ] ;
}
