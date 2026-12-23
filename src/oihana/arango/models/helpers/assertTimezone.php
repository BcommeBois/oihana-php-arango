<?php

namespace oihana\arango\models\helpers ;

use oihana\arango\exceptions\RequestValidationException ;

use function oihana\core\date\isValidTimezone ;

/**
 * Refuses a timezone the request names and nobody knows.
 *
 * An unknown timezone used to be dropped : the date was then read in universal time, and the answer was wrong by a few
 * hours without a word.
 *
 * @param mixed $timezone The timezone, as the request sent it.
 *
 * @return void
 *
 * @throws RequestValidationException When the value is not the name of a timezone.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\assertTimezone;
 *
 * assertTimezone( 'Europe/Paris' ) ; // passes
 * assertTimezone( 'Europe/Pari'  ) ; // 400 : The timezone "Europe/Pari" is unknown.
 * ```
 *
 * @package oihana\arango\models\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function assertTimezone( mixed $timezone ) :void
{
    if ( !is_string( $timezone ) )
    {
        throw new RequestValidationException( sprintf( 'A timezone is a name, such as "Europe/Paris" : %s given.' , get_debug_type( $timezone ) ) ) ;
    }

    if ( !isValidTimezone( $timezone ) )
    {
        throw new RequestValidationException( sprintf( 'The timezone "%s" is unknown.' , $timezone ) ) ;
    }
}
