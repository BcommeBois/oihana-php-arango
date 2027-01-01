<?php

namespace oihana\arango\models\helpers;

use oihana\arango\db\enums\Comparator;
use oihana\arango\db\enums\Logic;
use oihana\enums\Boolean;

use function oihana\arango\db\functions\noOpt;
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
 * A list the response restricts is written in full ({@see visibleKey()}), and no index serves it. `$stored` is then the same list as
 * the document stores it : an index finds the documents, and the restricted list keeps the right ones among them.
 *
 * @param array<int,string> $terms  The values, already bound (`@v0`).
 * @param string            $list   The list (`doc.tags`, `doc.orders[*].id`).
 * @param string|null       $stored The list as it is stored, when `$list` is only a part of it.
 *
 * @return string
 *
 * @example
 * ```php
 * listLookup( [ '@v0' ]         , 'doc.tags' ) ; // @v0 IN doc.tags
 * listLookup( [ '@v0' , '@v1' ] , 'doc.tags' ) ; // (@v0 IN doc.tags || @v1 IN doc.tags)
 *
 * listLookup( [ '@v0' ] , 'NOOPT(doc.tags[* FILTER CURRENT != "x"])' , 'doc.tags' ) ;
 * // (@v0 IN doc.tags && NOOPT(@v0 IN NOOPT(doc.tags[* FILTER CURRENT != "x"])))
 * ```
 *
 * @see distinctLookupValues() Tells whether a list of values may be written this way.
 *
 * @package oihana\arango\models\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function listLookup( array $terms , string $list , ?string $stored = null ) :string
{
    if ( $terms === [] )
    {
        return Boolean::FALSE ;
    }

    if ( $stored !== null )
    {
        return betweenParentheses( predicates( [ listLookup( $terms , $stored ) , noOpt( listLookup( $terms , $list ) ) ] , Logic::AND ) , trim : false ) ;
    }

    $lookups = array_map( static fn( string $term ) :string => predicate( $term , Comparator::IN , $list ) , $terms ) ;

    return count( $lookups ) === 1 ? $lookups[ 0 ] : betweenParentheses( predicates( $lookups , Logic::OR ) ) ;
}
