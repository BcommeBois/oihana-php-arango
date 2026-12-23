<?php

namespace oihana\arango\models\helpers\facets ;

use oihana\arango\exceptions\RequestValidationException ;

/**
 * Builds the refusal answered to a request that names a facet, or a sub-field of a facet, the model does not declare.
 *
 * Such a facet used to be dropped : the whole list came back in `200`, and the caller read it as the restricted one.
 * The refusal names what the request sent and nothing else — the facets a model accepts belong to its documentation.
 *
 * @param string      $facet    The facet, as the request spelled it.
 * @param string|null $subField The sub-field asked on a complex facet, or `null` when the facet itself is unknown.
 *
 * @return RequestValidationException The `400` refusal, ready to be thrown.
 *
 * @example
 * ```php
 * throw unknownFacet( 'tagg' ) ;            // The facet "tagg" is not declared.
 * throw unknownFacet( 'author' , 'rank' ) ; // The facet "author" does not accept the sub-field "rank".
 * ```
 *
 * @package oihana\arango\models\helpers\facets
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function unknownFacet( string $facet , ?string $subField = null ) :RequestValidationException
{
    return new RequestValidationException( $subField === null
        ? sprintf( 'The facet "%s" is not declared.' , $facet )
        : sprintf( 'The facet "%s" does not accept the sub-field "%s".' , $facet , $subField )
    ) ;
}
