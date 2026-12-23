<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Arango;
use oihana\arango\models\enums\ReadAccess;
use oihana\enums\Char;

/**
 * Whether a parameter may read a **stored** path of the document : « what you cannot read, you cannot query on ».
 *
 * The one check of the filters, the facets and their counts, the bounds, the sort, the search, the groups and the
 * aggregates. It starts from the attribute the query reads, never from the name the client asked for : a field served
 * under another name, or only in one skin, keeps its lock whatever the parameter.
 *
 * As everywhere, a path no projection declares is not gated, and neither is a request without an authorizer.
 *
 * @param string                            $path        The stored path the query reads (`address.city`, `offers[*].price`).
 * @param array<int,array<array-key,mixed>> $projections The projections of the model (see {@see modelProjections()}).
 * @param array<array-key,mixed>            $init        The request-level init. Reads `Arango::AUTHORIZER`.
 * @param bool                              $whole       Whether the value itself is asked for. `false` for a presence or
 *                                                       a size : a locked field inside the value is then no obstacle.
 *
 * @return bool
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\isReadAuthorized;
 * use function oihana\arango\models\helpers\permissions\modelProjections;
 *
 * // 'wage' => [ Field::NAME => 'salary' , Field::REQUIRES => 'hr:read' ]
 * isReadAuthorized( 'salary' , modelProjections( $staff ) , $init ) ; // false without 'hr:read'
 *
 * // 'address' => [ … Field::FIELDS => [ 'zip' => [] , 'city' => [ Field::REQUIRES => 'geo:read' ] ] ]
 * isReadAuthorized( 'address' , modelProjections( $staff ) , $init ) ;                 // false : the city is inside
 * isReadAuthorized( 'address' , modelProjections( $staff ) , $init , whole : false ) ; // true  : is there an address ?
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function isReadAuthorized( string $path , array $projections , array $init = [] , bool $whole = true ) :bool
{
    if ( !is_callable( $init[ Arango::AUTHORIZER ] ?? null ) )
    {
        return true ;
    }

    // `offers[*].price`, `tags[0]` and a backticked name all read a plain attribute.
    $segments = explode( Char::DOT , (string) preg_replace( '/\[[^\]]*\]|`/' , Char::EMPTY , $path ) ) ;

    return !in_array( readAccess( $segments , $projections , $init , $whole ) , [ ReadAccess::REFUSED , ReadAccess::HELD ] , true ) ;
}
