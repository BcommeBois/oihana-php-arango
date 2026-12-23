<?php

namespace oihana\arango\models\helpers\facets ;

use oihana\arango\exceptions\RequestValidationException ;
use oihana\exceptions\ValidationException ;

/**
 * Refuses an operator the facet does not support.
 *
 * It used to fall back to the default operator of the facet : the answer was the one of another question. The refusal
 * reaches whoever wrote the operator : a `400` for the request, a plain {@see ValidationException} for a declaration.
 *
 * @param string            $facet       The name of the facet.
 * @param mixed             $operator    The operator to check.
 * @param array<int,string> $supported   The operators the facet supports.
 * @param bool              $fromRequest Whether the request gave the operator, rather than the declaration.
 *
 * @return void
 *
 * @throws RequestValidationException When the operator of the request is not supported.
 * @throws ValidationException        When the operator of the declaration is not supported.
 *
 * @example
 * ```php
 * assertFacetOperator( 'price' , 'ge'    , [ 'eq' , 'ge' ] , true ) ; // passes
 * assertFacetOperator( 'price' , 'bogus' , [ 'eq' , 'ge' ] , true ) ; // The facet "price" does not support the operator "bogus". Supported here: eq, ge.
 * ```
 *
 * @package oihana\arango\models\helpers\facets
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function assertFacetOperator( string $facet , mixed $operator , array $supported , bool $fromRequest ) :void
{
    if( in_array( $operator , $supported , true ) )
    {
        return ;
    }

    $message = sprintf
    (
        'The facet "%s" does not support the operator "%s". Supported here: %s.' ,
        $facet ,
        is_string( $operator ) ? $operator : get_debug_type( $operator ) ,
        implode( ', ' , $supported )
    ) ;

    throw $fromRequest ? new RequestValidationException( $message ) : new ValidationException( $message ) ;
}
