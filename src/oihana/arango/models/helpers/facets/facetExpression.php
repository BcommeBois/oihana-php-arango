<?php

namespace oihana\arango\models\helpers\facets;

use oihana\arango\models\enums\Facet;
use oihana\exceptions\ValidationException;

use function oihana\core\callables\resolveCallable;

/**
 * Gives the function that writes the value of a computed facet, declared under `Facet::EXPRESSION`.
 *
 * The declaration is checked and the function is not called : it binds values, and ArangoDB refuses a value that is bound
 * and never read. {@see writeFacetExpression()} calls it, where its expression is written.
 *
 * Such a facet reads no attribute of its own. `Facet::PROPERTY` beside it, or a type that is not `Facet::FIELD`, would be
 * left out without a word : both are refused.
 *
 * @param string $key   The name of the facet.
 * @param array  $facet The declaration of the facet.
 *
 * @return callable|null The function, or `null` when the facet reads an attribute.
 *
 * @throws ValidationException When the declaration cannot be read : the fault of the model, never of the request.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\facets\facetExpression;
 *
 * facetExpression( 'state' , [ Facet::EXPRESSION => fn( array &$binds , string $docRef ) :string => … ] ) ; // the function
 * facetExpression( 'state' , [ Facet::TYPE => Facet::FIELD ] ) ;                                            // null
 * ```
 *
 * @package oihana\arango\models\helpers\facets
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function facetExpression( string $key , array $facet ) :?callable
{
    if ( !array_key_exists( Facet::EXPRESSION , $facet ) )
    {
        return null ;
    }

    if ( ( $facet[ Facet::TYPE ] ?? Facet::FIELD ) !== Facet::FIELD )
    {
        throw new ValidationException( sprintf( 'The facet "%s" is misdeclared : only a Facet::FIELD takes a Facet::EXPRESSION.' , $key ) ) ;
    }

    if ( array_key_exists( Facet::PROPERTY , $facet ) )
    {
        throw new ValidationException( sprintf( 'The facet "%s" is misdeclared : it takes a Facet::PROPERTY or a Facet::EXPRESSION, not both.' , $key ) ) ;
    }

    $expression = $facet[ Facet::EXPRESSION ] ;

    return resolveCallable( $expression ) ?? throw new ValidationException( sprintf
    (
        'The facet "%s" is misdeclared : Facet::EXPRESSION expects a function, got %s.' ,
        $key ,
        is_string( $expression ) ? sprintf( '"%s"' , $expression ) : get_debug_type( $expression )
    )) ;
}
