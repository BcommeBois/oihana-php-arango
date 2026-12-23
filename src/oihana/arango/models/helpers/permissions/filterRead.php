<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterParam;

use function oihana\arango\db\helpers\requestAlt;

/**
 * Says which stored path a filter reads, and whether it reads its value.
 *
 * `{"key":"address","op":"ne","val":null}` asks whether there is an address : it reads nothing of what the address
 * holds. Any other comparison does, and an `alt` chain is followed (see {@see alteredRead()}).
 *
 * @param string                 $path   The stored path of the filter.
 * @param array<array-key,mixed> $filter The filter segment (`op`, `val`, `alt`).
 *
 * @return array{0:string,1:bool} The path, and whether its value is read.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\filterRead;
 *
 * filterRead( 'address' , [ 'op' => 'ne' , 'val' => null ] ) ;             // [ 'address' , false ]
 * filterRead( 'address' , [ 'alt' => 'jsonStringify' , 'val' => '{}' ] ) ; // [ 'address' , true  ]
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function filterRead( string $path , array $filter ) :array
{
    $alt = requestAlt( $filter[ FilterParam::ALT ] ?? null ) ;

    $isPresence = $alt === null
               && ( $filter[ FilterParam::VAL ] ?? null ) === null
               && in_array( $filter[ FilterParam::OP ] ?? FilterComparator::EQ , [ FilterComparator::EQ , FilterComparator::NE ] , true ) ;

    return $isPresence ? [ $path , false ] : alteredRead( $path , $alt ) ;
}
