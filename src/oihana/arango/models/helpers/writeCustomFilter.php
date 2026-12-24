<?php

namespace oihana\arango\models\helpers;

use oihana\enums\Boolean;
use oihana\enums\Char;

use function oihana\core\strings\betweenParentheses;

/**
 * Writes the condition of a filter declared by a function : calls it, and puts what it gives between parentheses.
 *
 * Without them, an `a || b` escapes the conditions it is joined to : in `doc.masked != true && a || b`, a masked document
 * that holds `b` answers.
 *
 * Nothing, and `false`, are given back as they are : the first has nothing to join, and a relation reads the second as a
 * refusal, which its quantifier must not turn into `!(false)`.
 *
 * @param callable   $filter The function of the filter : `fn( array $init , ?array &$binds , string $docRef ) :?string`.
 * @param array      $init   The filter of the request (`key`, `op`, `val`…).
 * @param array|null $binds  The bind variables, populated by reference.
 * @param string     $docRef The document reference the condition reads.
 *
 * @return string|null The condition, or `null` when the function gives none.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\writeCustomFilter;
 *
 * $listed = fn( array $init , ?array &$binds , string $docRef ) :string => "$docRef.open == true || $docRef.pinned == true" ;
 *
 * writeCustomFilter( $listed , [ 'key' => 'listed' ] , $binds , 'doc' ) ; // (doc.open == true || doc.pinned == true)
 * ```
 *
 * @package oihana\arango\models\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function writeCustomFilter( callable $filter , array $init , ?array &$binds , string $docRef ) :?string
{
    $condition = $filter( $init , $binds , $docRef ) ;

    if ( !is_string( $condition ) || $condition === Char::EMPTY || $condition === Boolean::FALSE )
    {
        return $condition ;
    }

    return betweenParentheses( $condition , trim : false ) ;
}
