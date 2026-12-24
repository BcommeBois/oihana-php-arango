<?php

namespace oihana\arango\models\helpers\facets;

use oihana\enums\Char;
use oihana\exceptions\ValidationException;

use function oihana\core\strings\betweenParentheses;

/**
 * Writes the value of a computed facet : calls its function, and puts the expression between parentheses.
 *
 * The parentheses keep a condition whole : `a ? "x" : "y" == @v` compares `"y"` alone.
 *
 * @param string   $key        The name of the facet.
 * @param callable $expression The function given by {@see facetExpression()} : `fn( array &$binds , string $docRef ) :string`.
 * @param array    $binds      The bind variables, populated by reference.
 * @param string   $docRef     The document reference the expression reads.
 *
 * @return string The expression, between parentheses.
 *
 * @throws ValidationException When the function gives no text : the fault of the model, never of the request.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\facets\writeFacetExpression;
 *
 * $state = fn( array &$binds , string $docRef ) :string => $docRef . '.closed == null ? "open" : "closed"' ;
 *
 * writeFacetExpression( 'state' , $state , $binds , 'doc' ) ; // (doc.closed == null ? "open" : "closed")
 * ```
 *
 * @package oihana\arango\models\helpers\facets
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function writeFacetExpression( string $key , callable $expression , array &$binds , string $docRef ) :string
{
    $value = $expression( $binds , $docRef ) ;

    if ( !is_string( $value ) || trim( $value ) === Char::EMPTY )
    {
        throw new ValidationException( sprintf( 'The facet "%s" is misdeclared : its Facet::EXPRESSION gives no AQL expression.' , $key ) ) ;
    }

    return betweenParentheses( $value , trim : false ) ;
}
