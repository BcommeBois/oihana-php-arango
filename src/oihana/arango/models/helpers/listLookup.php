<?php

namespace oihana\arango\models\helpers;

use oihana\arango\db\enums\Comparator;
use oihana\arango\db\enums\Logic;
use oihana\enums\Boolean;

use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\predicate;
use function oihana\core\strings\predicates;

/**
 * Writes « the list holds one of these values » as an index serves it : one `IN` per value,
 * joined by `||`.
 *
 * 🚨 **Never `ANY ==` nor `ANY IN`.** They say the same thing, and ArangoDB looks neither up in an
 * index : every document is read — measured, as for `INTERSECTION()`.
 *
 * No value names no document : the condition is then `false`.
 *
 * @param array<int,string> $terms The values, already bound (`@v0`).
 * @param string            $list  The list (`doc.tags`, `doc.orders[*].id`).
 *
 * @return string
 *
 * @example
 * ```php
 * listLookup( [ '@v0' ]         , 'doc.tags' ) ; // @v0 IN doc.tags
 * listLookup( [ '@v0' , '@v1' ] , 'doc.tags' ) ; // (@v0 IN doc.tags || @v1 IN doc.tags)
 * ```
 *
 * @see distinctLookupValues() Tells whether a list of values may be written this way.
 *
 * @package oihana\arango\models\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function listLookup( array $terms , string $list ) :string
{
    if ( $terms === [] )
    {
        return Boolean::FALSE ;
    }

    $lookups = array_map( static fn( string $term ) :string => predicate( $term , Comparator::IN , $list ) , $terms ) ;

    return count( $lookups ) === 1 ? $lookups[ 0 ] : betweenParentheses( predicates( $lookups , Logic::OR ) ) ;
}
