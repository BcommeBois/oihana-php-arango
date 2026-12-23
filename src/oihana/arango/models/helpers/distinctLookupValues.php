<?php

namespace oihana\arango\models\helpers;

use oihana\arango\models\enums\filters\FilterLookup;

/**
 * The distinct values of a list, when each may be looked up on its own in an index, or `null`
 * when the list cannot be written that way.
 *
 * A list that holds a `null`, an object or another list is refused, and so is a list of more than
 * {@see FilterLookup::MAX_VALUES} distinct values : the caller then keeps the spelling that reads
 * no index, which answers the same documents.
 *
 * 🚨 The duplicates go strictly : `"22"` and `22` are two values, as `==` says in AQL, where
 * `array_unique()` would fold them together — and `true` with them.
 *
 * @param array<array-key,mixed> $values The values to look up.
 *
 * @return array<int,int|float|string|bool>|null
 *
 * @example
 * ```php
 * distinctLookupValues( [ 'a' , 'b' , 'a' ] ) ; // [ 'a' , 'b' ]
 * distinctLookupValues( [ 'a' , null ] ) ;      // null
 * ```
 *
 * @see listLookup() Writes the condition.
 *
 * @package oihana\arango\models\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function distinctLookupValues( array $values ) :?array
{
    $distinct = [] ;

    foreach ( $values as $value )
    {
        if ( !is_scalar( $value ) )
        {
            return null ;
        }

        if ( !in_array( $value , $distinct , true ) )
        {
            $distinct[] = $value ;
        }
    }

    return count( $distinct ) <= FilterLookup::MAX_VALUES ? $distinct : null ;
}
