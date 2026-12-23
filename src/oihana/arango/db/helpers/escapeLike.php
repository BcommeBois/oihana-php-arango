<?php

namespace oihana\arango\db\helpers ;

/**
 * Escapes a text before it goes into a `LIKE` pattern, so that it is searched as it is written.
 *
 * `LIKE` reads `%` as « any characters », `_` as « one character » and `\` as the character that escapes the two others.
 * A text typed by a person holds them as ordinary characters : `plan_a` must not find `planXa`.
 *
 * The text is meant to be **bound** : nothing here protects a text pasted into the query.
 *
 * @param string $text The text to search.
 *
 * @return string The text, its `%`, `_` and `\` preceded by a `\`.
 *
 * @example
 * ```php
 * use function oihana\arango\db\helpers\escapeLike;
 *
 * escapeLike( 'plan_a' ) ; // plan\_a
 * escapeLike( '100%'   ) ; // 100\%
 * ```
 *
 * @see https://docs.arangodb.com/stable/aql/functions/string/#like
 *
 * @package oihana\arango\db\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function escapeLike( string $text ) :string
{
    return addcslashes( $text , '%_\\' ) ;
}
