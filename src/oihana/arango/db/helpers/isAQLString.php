<?php

namespace oihana\arango\db\helpers;

/**
 * Indicates if a value is one text written in AQL, from its first apostrophe to its last.
 *
 * An apostrophe inside is escaped. Without this rule, `'one' and 'two'`, an ordinary text, would be taken for code.
 *
 * @param mixed $value The value to check.
 *
 * @return bool
 *
 * @example
 * ```php
 * use function oihana\arango\db\helpers\isAQLString;
 *
 * isAQLString( "'hello'"         ) ; // true
 * isAQLString( "'it\\'s'"        ) ; // true
 * isAQLString( "hello"           ) ; // false
 * isAQLString( "'one' and 'two'" ) ; // false
 * ```
 *
 * @see aqlString()
 *
 * @package oihana\arango\db\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function isAQLString( mixed $value ) :bool
{
    return is_string( $value ) && preg_match( "/^'(?:[^'\\\\]++|\\\\.)*+'\z/s" , $value ) === 1 ;
}
