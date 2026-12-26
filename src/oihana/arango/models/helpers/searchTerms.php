<?php

namespace oihana\arango\models\helpers;

use oihana\enums\Char;

/**
 * Splits the text of a search into its terms, separated by commas, and writes a term that holds an apostrophe with both
 * of its signs.
 *
 * The straight apostrophe (`'`) is the one of a computer keyboard, the curly one (`’`) the one of the word processors and
 * of many phones. They are two different characters : searched as it is typed, « l’atelier » does not find « l'atelier ».
 * The terms of a search being alternatives, the second sign is one more term.
 *
 * - The straight apostrophe always comes first, whatever was typed : both signs give the same query, and the same order.
 * - The opening quote (`‘`), typed by some keyboards at the start of a word, is read as an apostrophe.
 * - A term without an apostrophe is returned as it is, blank or not.
 *
 * @param string $search The text of the search.
 *
 * @return string[] The terms, in order.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\searchTerms;
 *
 * searchTerms( 'oak,pine'        ) ; // [ 'oak' , 'pine' ]
 * searchTerms( 'l’atelier'       ) ; // [ "l'atelier" , 'l’atelier' ]
 * searchTerms( "oak,l'atelier"   ) ; // [ 'oak' , "l'atelier" , 'l’atelier' ]
 * ```
 *
 * @package oihana\arango\models\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function searchTerms( string $search ) :array
{
    $terms = [] ;

    foreach( explode( Char::COMMA , $search ) as $term )
    {
        $straight = str_replace( [ Char::QUOTE_LEFT , Char::QUOTE_RIGHT ] , Char::APOSTROPHE , $term ) ;

        $terms[] = $straight ;

        if( str_contains( $straight , Char::APOSTROPHE ) )
        {
            $terms[] = str_replace( Char::APOSTROPHE , Char::QUOTE_RIGHT , $straight ) ;
        }
    }

    return $terms ;
}
