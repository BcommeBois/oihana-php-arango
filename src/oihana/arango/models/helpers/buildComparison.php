<?php

namespace oihana\arango\models\helpers;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Comparator;
use oihana\arango\db\enums\Logic;

use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\predicate;
use function oihana\core\strings\predicates;

/**
 * Writes the comparison a filter or a facet asks for, and leaves the missing values out of a maximum.
 *
 * AQL ranks `null` below everything : `doc.width <= 1000` is true of a document without `width`. A comparison that only
 * gives a maximum (`<`, `<=`) therefore also asks for a value above `null`. Every other comparator is written as it is.
 *
 * The condition bears on the expression compared, not on the attribute : what an `alt` makes of a missing value
 * (`["coalesce",0]`) is a value like any other.
 *
 * 🚨 `> null`, and not `!= null` : it says the same thing, and an index reads it as the start of the range. With `!= null`
 * the index walks the missing values, then drops them one by one.
 *
 * @param string $left       The expression compared (`doc.width`, `LOWER(doc.name)`, `CURRENT.price`).
 * @param string $comparator The AQL comparator (`==`, `<=`, `IN`…).
 * @param string $right      The value, already bound (`@v0`).
 *
 * @return string
 *
 * @example
 * ```php
 * buildComparison( 'doc.width' , '>=' , '@v0' ) ; // doc.width >= @v0
 * buildComparison( 'doc.width' , '<=' , '@v0' ) ; // (doc.width > null && doc.width <= @v0)
 * ```
 *
 * @package oihana\arango\models\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function buildComparison( string $left , string $comparator , string $right ) :string
{
    $comparison = predicate( $left , $comparator , $right ) ;

    if ( $comparator !== Comparator::LESS_THAN && $comparator !== Comparator::LESS_THAN_OR_EQUAL )
    {
        return $comparison ;
    }

    return betweenParentheses( predicates( [ predicate( $left , Comparator::GREATER_THAN , AQL::NULL ) , $comparison ] , Logic::AND ) , trim : false ) ;
}
