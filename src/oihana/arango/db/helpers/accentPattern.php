<?php

namespace oihana\arango\db\helpers ;

use oihana\core\strings\helpers\LatinConverter ;
use oihana\enums\Char ;

/**
 * Writes the regular expression that finds a text without looking at its accents : `chene` finds « chêne », and
 * `chêne` finds « chene ».
 *
 * Each letter becomes the list of its variants, taken from the table of {@see LatinConverter}. Two letters also find the
 * character that joins them : `boeuf` finds « bœuf ». An accent stored as a second character (`e` followed by the
 * accent alone, as in the names of files written by some systems) is found too.
 *
 * Every other character is searched as it is written : `c++`, `100%` or `(a)` are no commands.
 *
 * The pattern is in lower case, and is meant to be **bound**, in a `REGEX_TEST` that ignores the capitals
 * ({@see \oihana\arango\db\functions\strings\regexTest()}).
 *
 * @param string $text The text to search.
 *
 * @return string The pattern.
 *
 * @example
 * ```php
 * use function oihana\arango\db\functions\strings\regexTest;
 * use function oihana\arango\db\helpers\accentPattern;
 *
 * $binds[ 'word' ] = accentPattern( 'Chêne' ) ;
 *
 * regexTest( 'doc.name' , '@word' , caseInsensitive: true ) ; // REGEX_TEST(doc.name,@word,true)
 * ```
 *
 * @see https://docs.arangodb.com/stable/aql/functions/string/#regular-expression-syntax
 *
 * @package oihana\arango\db\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function accentPattern( string $text ) :string
{
    /**
     * The letters, alone or by two, and the characters they stand for.
     *
     * @var array<string, string>|null $variants
     */
    static $variants = null ;

    /**
     * The same table, the other way round : a character, and the letters that replace it.
     *
     * @var array<string, string> $plain
     */
    static $plain = [] ;

    if( $variants === null )
    {
        $variants = [] ;

        foreach( LatinConverter::LATINS as $character => $letters )
        {
            $character = mb_strtolower( (string) $character ) ;
            $letters   = strtolower( $letters ) ;

            // The other alphabets keep their letters : they are searched as they are written.
            if( !isset( $plain[ $character ] ) && preg_match( '/^\p{Latin}$/u' , $character ) === 1 && preg_match( '/^[a-z]{1,2}$/' , $letters ) === 1 )
            {
                $plain   [ $character ] = $letters ;
                $variants[ $letters   ] = ( $variants[ $letters ] ?? Char::EMPTY ) . $character ;
            }
        }
    }

    // The accents stored as a second character go first, then the table replaces the others.
    $text       = (string) preg_replace( '/(\p{Latin})\p{M}+/u' , '$1' , mb_strtolower( $text ) ) ;
    $characters = mb_str_split( strtr( $text , $plain ) ) ;
    $pattern    = Char::EMPTY ;
    $joined     = Char::EMPTY ; // the characters that join the previous letter and this one

    foreach( $characters as $index => $character )
    {
        $before = $joined ;
        $joined = $variants[ $character . ( $characters[ $index + 1 ] ?? Char::SPACE ) ] ?? Char::EMPTY ;
        $letter = isset( $variants[ $character ] ) || $joined !== Char::EMPTY
                ? '[' . $character . ( $variants[ $character ] ?? Char::EMPTY ) . $joined . ']\p{M}*'
                : addcslashes( $character , '\\^$.|?*+()[]{}' ) ;

        // The second letter is already there when the character just before joins the two.
        $pattern .= $before === Char::EMPTY ? $letter : '(?:' . $letter . '|(?<=[' . $before . ']))' ;
    }

    return $pattern ;
}
