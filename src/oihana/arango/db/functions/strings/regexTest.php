<?php

namespace oihana\arango\db\functions\strings;

use oihana\arango\db\enums\functions\StringFunction;
use oihana\enums\Boolean;
use oihana\enums\Char;

use function oihana\core\strings\func;

/**
 * Check whether a regular expression matches a part of a string.
 *
 * This helper wraps the ArangoDB AQL function `REGEX_TEST(text, search, caseInsensitive)`. The pattern matches
 * anywhere in the text, unless it holds `^` or `$`.
 *
 * A text typed by a person is not a pattern : see {@see \oihana\arango\db\helpers\accentPattern()} to search it as it
 * is written.
 *
 * @param string $text            The text to search in.
 * @param string $pattern         The regular expression.
 * @param bool   $caseInsensitive When true, the capitals do not matter. Default false.
 *
 * @return string The formatted AQL expression.
 *
 * @example
 * ```php
 * use function oihana\arango\db\functions\strings\regexTest;
 *
 * echo regexTest( 'doc.name' , '@pattern' ) ;        // REGEX_TEST(doc.name,@pattern)
 * echo regexTest( 'doc.name' , '@pattern' , true ) ; // REGEX_TEST(doc.name,@pattern,true)
 * ```
 *
 * @see https://docs.arangodb.com/stable/aql/functions/string/#regex_test
 * @see like() For a pattern with wildcards.
 *
 * @package oihana\arango\db\functions\strings
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function regexTest( string $text , string $pattern , bool $caseInsensitive = false ) :string
{
    return func( StringFunction::REGEX_TEST , [ $text , $pattern , $caseInsensitive ? Boolean::TRUE : Char::EMPTY ] ) ;
}
