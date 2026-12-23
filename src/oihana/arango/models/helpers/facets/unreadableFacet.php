<?php

namespace oihana\arango\models\helpers\facets ;

use oihana\arango\exceptions\RequestValidationException ;

/**
 * Builds the refusal answered to a request whose facet is declared, but holds a value that cannot be read.
 *
 * @param string $facet    The name of the facet.
 * @param string $expected What the facet expects, written for whoever has to fix the request.
 *
 * @return RequestValidationException The `400` refusal, ready to be thrown.
 *
 * @example
 * ```php
 * throw unreadableFacet( 'price' , 'a value is expected' ) ; // The facet "price" cannot be read : a value is expected.
 * ```
 *
 * @package oihana\arango\models\helpers\facets
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function unreadableFacet( string $facet , string $expected ) :RequestValidationException
{
    return new RequestValidationException( sprintf( 'The facet "%s" cannot be read : %s.' , $facet , $expected ) ) ;
}
