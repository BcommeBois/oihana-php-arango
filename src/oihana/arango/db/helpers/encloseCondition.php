<?php

namespace oihana\arango\db\helpers;

use oihana\arango\db\enums\Logic;
use oihana\enums\Char;

use function oihana\core\strings\betweenParentheses;

/**
 * Puts a condition between parentheses when it would not stay whole next to the ones it is joined to.
 *
 * `&&` binds tighter than `||` : in `doc._key == @key && doc.x == 1 || doc.y == 1`, the key only holds for the first half,
 * and every document whose `y` is 1 is found. A choice (`a ? b : c`) binds less than both.
 *
 * Only what the condition says at its first level counts : an "or" in parentheses, in a call, in brackets or in a text
 * holds together already, and the condition is given back as it is.
 *
 * @param string $condition       The condition to join.
 * @param string $logicalOperator The operator that joins it to the others (default {@see Logic::AND}).
 *
 * @return string The condition, between parentheses if it needs them.
 *
 * @example
 * ```php
 * use function oihana\arango\db\helpers\encloseCondition;
 *
 * encloseCondition( 'doc.x == 1 || doc.y == 1'   ) ; // (doc.x == 1 || doc.y == 1)
 * encloseCondition( '(doc.x == 1 || doc.y == 1)' ) ; // (doc.x == 1 || doc.y == 1)
 * encloseCondition( 'doc.x == 1'                 ) ; // doc.x == 1
 * encloseCondition( 'doc.x || doc.y' , Logic::OR ) ; // doc.x || doc.y
 * ```
 *
 * @see joinConditions()
 *
 * @package oihana\arango\db\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function encloseCondition( string $condition , string $logicalOperator = Logic::AND ) :string
{
    // The texts first, for a parenthesis in a text closes nothing ; then each pair, from the innermost.
    $outside = preg_replace( '/(["\'`]|´)(?:\\\\.|(?!\1).)*+\1/s' , Char::EMPTY , $condition ) ?? $condition ;

    do
    {
        $outside = preg_replace( '/\([^()]*+\)|\[[^\[\]]*+]|\{[^{}]*+}/' , Char::EMPTY , $outside , -1 , $pairs ) ?? $condition ;
    }
    while ( $pairs > 0 ) ;

    $looser = $logicalOperator === Logic::OR ? '/\?/' : '/\?|\|\||\bOR\b/i' ;

    return preg_match( $looser , $outside ) === 1 ? betweenParentheses( $condition ) : $condition ;
}
