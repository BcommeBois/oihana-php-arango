<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Arango;

use function oihana\core\accessors\deleteKeyValue;

/**
 * Leaves out of a **stored** document the attributes the caller may not read.
 *
 * For an answer that serves the document as it is stored, without any projection. An object or a list that holds a
 * locked field is left out with it. An attribute no projection declares is not gated, and stays.
 *
 * The given document does not change : a copy is answered, of the same class, or the document itself when it has
 * nothing to lose.
 *
 * @param object                            $document    The stored document.
 * @param array<int,array<array-key,mixed>> $projections The projections of its model ({@see modelProjections()}).
 * @param array<array-key,mixed>            $init        The request-level init. Reads `Arango::AUTHORIZER`.
 *
 * @return object
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\modelProjections;
 * use function oihana\arango\models\helpers\permissions\withoutLockedAttributes;
 *
 * // The model locks 'verified'.
 * withoutLockedAttributes( $loan , modelProjections( $loans ) , $init ) ; // { _key , _from , _to , since }
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function withoutLockedAttributes( object $document , array $projections , array $init = [] ) :object
{
    if ( !is_callable( $init[ Arango::AUTHORIZER ] ?? null ) )
    {
        return $document ;
    }

    $locked = array_values( array_filter
    (
        array_map( strval( ... ) , array_keys( get_object_vars( $document ) ) ) ,
        static fn( string $attribute ) :bool => !isReadAuthorized( $attribute , $projections , $init )
    )) ;

    return $locked === [] ? $document : deleteKeyValue( clone $document , $locked ) ;
}
