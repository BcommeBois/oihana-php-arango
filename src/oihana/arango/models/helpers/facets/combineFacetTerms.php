<?php

namespace oihana\arango\models\helpers\facets ;

use oihana\arango\db\enums\Logic ;
use oihana\enums\Char ;

use function oihana\core\strings\betweenParentheses ;
use function oihana\core\strings\predicates ;

/**
 * Combines the conditions of one facet : one of the wanted values, and none of the excluded ones.
 *
 * The order of the values in the request does not matter. The result is always between parentheses, so it can be joined
 * to another condition.
 *
 * @param array<int,string> $wanted   The conditions of the wanted values, joined with `||`.
 * @param array<int,string> $excluded The conditions of the excluded values, joined with `&&`.
 *
 * @return string The combined condition, or an empty string without any value.
 *
 * @example
 * ```php
 * combineFacetTerms( [ 'd.t == @0' , 'd.t == @1' ] , [ 'd.t != @2' ] ) ;
 * // ((d.t == @0 || d.t == @1) && d.t != @2)
 * ```
 *
 * @package oihana\arango\models\helpers\facets
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function combineFacetTerms( array $wanted , array $excluded ) :string
{
    if( $wanted === [] && $excluded === [] )
    {
        return Char::EMPTY ;
    }

    // Several terms are always wrapped : `(a) || (b)` starts and ends with a parenthesis without being between them.
    if( $excluded === [] )
    {
        return betweenParentheses( predicates( $wanted , Logic::OR ) , trim : count( $wanted ) === 1 ) ;
    }

    if( count( $wanted ) > 1 )
    {
        $wanted = [ betweenParentheses( predicates( $wanted , Logic::OR ) , trim : false ) ] ;
    }

    $terms = [ ...$wanted , ...$excluded ] ;

    return betweenParentheses( predicates( $terms , Logic::AND ) , trim : count( $terms ) === 1 ) ;
}
