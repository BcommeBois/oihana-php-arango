<?php

namespace oihana\arango\models\helpers\facets ;

use oihana\enums\Char ;
use org\schema\constants\Schema ;

/**
 * Gives a requested value the type of the field it is compared to.
 *
 * ArangoDB ranks every number under every text : compared to `"100"`, any number is « at most 100 ». A value keeps the type
 * the request gave it, so a number is compared to a number.
 *
 * The attributes ArangoDB writes itself — `_key`, `_id`, `_rev`, `_from`, `_to` — are always texts : a number sent for one of
 * them, `{"shelf":12}`, is written as the text it stands for.
 *
 * @param string $field The path of the compared field (`area`, `_key`, `brand._key`).
 * @param mixed  $value The value asked for.
 *
 * @return mixed The value to bind.
 *
 * @example
 * ```php
 * facetFieldTerm( 'area' , 100  ) ; // 100
 * facetFieldTerm( 'area' , '100') ; // '100'
 * facetFieldTerm( '_key' , 1234 ) ; // '1234'
 * ```
 *
 * @package oihana\arango\models\helpers\facets
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function facetFieldTerm( string $field , mixed $value ) :mixed
{
    if( !is_int( $value ) && !is_float( $value ) )
    {
        return $value ;
    }

    $position  = strrpos( $field , Char::DOT ) ;
    $attribute = $position === false ? $field : substr( $field , $position + 1 ) ;

    return in_array( $attribute , [ Schema::_KEY , Schema::_ID , Schema::_REV , Schema::_FROM , Schema::_TO ] , true )
         ? (string) $value
         : $value ;
}
