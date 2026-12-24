<?php

namespace oihana\arango\db\helpers;

use oihana\arango\db\enums\Comparator;
use oihana\arango\db\enums\Logic;
use oihana\enums\Char;

use function oihana\arango\models\helpers\buildComparison;
use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\predicate;
use function oihana\core\strings\predicates;

/**
 * Assemble the AQL clauses of a `between` (range) comparison.
 *
 * Given an already-resolved left operand and the (already-resolved) lower/upper
 * bound expressions, builds the inclusive range test:
 *
 * ```aql
 * (left >= min && left <= max)   // both bounds
 *  left >= min                   // upper omitted (null)
 * (left > null && left <= max)   // lower omitted (null) : a missing value is under no maximum
 * ```
 *
 * Bound omission is the CALLER's policy: pass `null` for a bound to drop its
 * clause. Number/string filters drop the omitted side (one-sided range); date
 * filters resolve an omitted bound to "now" upstream, so they never pass null.
 * Returns `null` when both bounds are null.
 *
 * @param string      $left The left operand (e.g. `doc.price`, `DATE_DAY(doc.d)`).
 * @param string|null $min  The lower-bound AQL expression, or null to omit it.
 * @param string|null $max  The upper-bound AQL expression, or null to omit it.
 *
 * @return string|null The combined range clause, between parentheses when it gives a maximum ; `null` without any bound.
 *
 * @package oihana\arango\db\helpers
 * @since   1.0.0
 * @author  Marc Alcaraz
 */
function buildBetweenClauses( string $left , ?string $min , ?string $max ) : ?string
{
    // 🚨 `null`, not an empty string.
    //
    // Both mean "no clause", and only one behaves like it: `null` is dropped by the
    // composition layer, while `''` travels on as though it were a condition and
    // reaches the server as `FILTER  RETURN` — a syntax error on its own or inside an
    // `OR`. Inside an `AND` it was already dropped, and that half was always right;
    // this makes the other two agree with it.
    if ( $min === null && $max === null )
    {
        return null ;
    }

    // Without a minimum, nothing but the comparison itself leaves the missing values out.
    if ( $min === null )
    {
        return buildComparison( $left , Comparator::LESS_THAN_OR_EQUAL , $max ) ;
    }

    $minimum = predicate( $left , Comparator::GREATER_THAN_OR_EQUAL , $min ) ;

    if ( $max === null )
    {
        return $minimum ;
    }

    return betweenParentheses( predicates( [ $minimum , predicate( $left , Comparator::LESS_THAN_OR_EQUAL , $max ) ] , Logic::AND ) , trim : false ) ;
}
