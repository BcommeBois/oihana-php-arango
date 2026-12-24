<?php

namespace oihana\arango\db\operations;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Operator;
use oihana\enums\Char;
use oihana\exceptions\BindException;

use UnexpectedValueException;

use function oihana\arango\db\binds\aqlBind;

/**
 * Builds an AQL traversal range clause (e.g., `1..1`, `1..5`).
 *
 * ### Supports
 *
 * - Fixed ranges (`1..1`, `2..5`).
 * - A maximum alone, which starts at the first level (`3` gives `1..3`).
 * - Bind parameters to avoid query plan cache invalidation.
 *
 * ### AQL Syntax
 *
 * ```aql
 * FOR v, e, p IN 1..1 OUTBOUND ...
 * FOR v, e, p IN 1..5 OUTBOUND ...
 * ```
 *
 * ArangoDB has no open range : a minimum alone is refused here, a traversal without an end may follow a cycle for ever.
 *
 * ### Why use bind parameters?
 *
 * Using placeholders like `@minDepth` and `@maxDepth` allows ArangoDB to reuse
 * query execution plans, improving performance for repeated queries.
 *
 * ### Examples
 * ```php
 * // Fixed range
 * echo aqlTraversalRange(1, 1);
 * // 1..1
 *
 * // Only a maximum
 * echo aqlTraversalRange(null, 3);
 * // 1..3
 *
 * // With bind parameters
 * $binds = [];
 * echo aqlTraversalRange(1, 5, $binds);
 * // @minDepth..@maxDepth
 * // $binds = ['minDepth' => 1, 'maxDepth' => 5]
 *
 * // With null parameters
 * echo aqlTraversalRange();
 * // ""
 * ```
 *
 * 🔑 **Two traversals of one query keep their own depths.** The binds keep their fixed
 * names, `@minDepth` / `@maxDepth`, as long as the name is free — or bound to the same
 * depth. A second traversal with ANOTHER depth (two filters through two ranged edges)
 * draws a name of its own (`@minDepth_123456`) : the fixed name would have refused it
 * with a {@see BindException}, a valid request failing on a name nobody chose.
 *
 * @param int|null    $minDepth     Minimum depth (inclusive). If null, the first level.
 * @param int|null    $maxDepth     Maximum depth (inclusive). Required with a minimum.
 * @param array|null &$binds        Optional reference to a binds array for parameterized queries.
 * @param string      $defaultRange The default range if $minDepth=null && $maxDepth=null (Default "").
 *
 * @return string AQL traversal range (e.g., "1..1", "@minDepth..@maxDepth").
 * @throws BindException            If parameter binding fails.
 * @throws UnexpectedValueException If a minimum is given without a maximum.
 *
 * @package oihana\arango\db\operations
 * @since   1.0.0
 * @author  Marc Alcaraz
 */
function aqlTraversalRange
(
    ?int   $minDepth     = null ,
    ?int   $maxDepth     = null ,
    ?array &$binds       = null ,
    string $defaultRange = Char::EMPTY // "1..1"
)
: string
{
    if ( $minDepth === null && $maxDepth === null )
    {
        return $defaultRange ;
    }

    if ( $maxDepth === null )
    {
        throw new UnexpectedValueException( __FUNCTION__ . ' failed, a minimum depth requires a maximum : ArangoDB has no open range.' ) ;
    }

    $minDepth ??= min( 1 , $maxDepth ) ; // a maximum of 0 is the start vertex alone

    if ( !is_array( $binds ) )
    {
        return $minDepth . Operator::RANGE . $maxDepth ;
    }

    $bind = static function( int $depth , string $name ) use ( &$binds ) :string
    {
        $taken = array_key_exists( $name , $binds ) && $binds[ $name ] !== $depth ;

        return aqlBind( $depth , $binds , $taken ? null : $name , $name ) ;
    } ;

    return $bind( $minDepth , AQL::MIN_DEPTH ) . Operator::RANGE . $bind( $maxDepth , AQL::MAX_DEPTH ) ;
}
