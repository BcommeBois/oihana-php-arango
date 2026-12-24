<?php

namespace oihana\arango\db\helpers;

use function oihana\core\strings\formatQuotedString;

/**
 * Writes a text as an AQL string : between apostrophes, its own apostrophes and backslashes escaped.
 *
 * Unlike {@see aqlValue()}, it never reads the text as code : `doc.name`, `123` and `true` stay texts. A text that is
 * already an AQL string is given back as it is.
 *
 * @param string $value The text to write.
 *
 * @return string The AQL string.
 *
 * @example
 * ```php
 * use function oihana\arango\db\helpers\aqlString;
 *
 * echo aqlString( "it's"     ) ; // 'it\'s'
 * echo aqlString( '123'      ) ; // '123'
 * echo aqlString( 'doc.name' ) ; // 'doc.name'
 * echo aqlString( "'hello'"  ) ; // 'hello'
 * ```
 *
 * @see isAQLString()
 *
 * @package oihana\arango\db\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function aqlString( string $value ) :string
{
    return isAQLString( $value ) ? $value : formatQuotedString( $value ) ;
}
