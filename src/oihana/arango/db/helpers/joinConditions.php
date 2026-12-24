<?php

namespace oihana\arango\db\helpers;

use oihana\arango\db\enums\Logic;

use function oihana\core\arrays\clean;
use function oihana\core\strings\predicates;

/**
 * Joins conditions into one, each of them kept whole.
 *
 * Among several, a condition that holds an "or" is put between parentheses ({@see encloseCondition()}) : the others
 * still apply to the whole of it. The empty ones are left out, and a lone condition is written as it is.
 *
 * @param array  $conditions      The conditions to join.
 * @param string $logicalOperator The operator that joins them (default {@see Logic::AND}).
 * @param bool   $useParentheses  Whether to wrap the result in parentheses.
 *
 * @return ?string The condition, or `null` when there is nothing to join.
 *
 * @example
 * ```php
 * use function oihana\arango\db\helpers\joinConditions;
 *
 * joinConditions( [ 'doc._key == @key' , 'doc.x == 1 || doc.y == 1' ] ) ; // doc._key == @key && (doc.x == 1 || doc.y == 1)
 * joinConditions( [ 'doc.x == 1' , 'doc.y == 1' ] , Logic::OR )         ; // doc.x == 1 || doc.y == 1
 * joinConditions( [ null , '' ] )                                       ; // null
 * ```
 *
 * @see aqlFilter()
 * @see aqlPrune()
 *
 * @package oihana\arango\db\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function joinConditions( array $conditions , string $logicalOperator = Logic::AND , bool $useParentheses = false ) :?string
{
    $conditions = clean( $conditions ) ?? [] ;

    if ( count( $conditions ) > 1 )
    {
        $conditions = array_map
        (
            fn( mixed $condition ) :mixed => is_string( $condition ) ? encloseCondition( $condition , $logicalOperator ) : $condition ,
            $conditions
        ) ;
    }

    return predicates( $conditions , $logicalOperator , $useParentheses ) ;
}
