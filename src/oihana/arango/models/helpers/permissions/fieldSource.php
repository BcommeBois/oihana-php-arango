<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Field;
use oihana\enums\Char;

/**
 * Reads an entry of a projection : the stored path the field gives, its filter and its declaration.
 *
 * A projection accepts three spellings : `[ 'name' ]`, `[ 'name' => Filter::DEFAULT ]` and `[ 'name' => [ … ] ]`.
 *
 * @param int|string $key        The key of the entry.
 * @param mixed      $definition The value of the entry.
 *
 * @return array{0:array<int,string>,1:mixed,2:array<array-key,mixed>} The segments of the path, the filter, the declaration.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\fieldSource;
 *
 * fieldSource( 'places' , [ Field::FILTER => Filter::MAP , Field::NAME => 'company.addresses' ] ) ;
 * // [ [ 'company' , 'addresses' ] , 'map' , [ … ] ]
 *
 * fieldSource( 'name' , Filter::DEFAULT ) ; // [ [ 'name' ] , null , [] ]
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function fieldSource( int|string $key , mixed $definition ) :array
{
    $name     = is_int( $key ) && is_string( $definition ) ? $definition : (string) $key ;
    $filter   = is_string( $key ) && is_string( $definition ) ? $definition : null ;
    $settings = is_array( $definition ) ? $definition : [] ;
    $stored   = $settings[ Field::NAME ] ?? null ;

    return
    [
        explode( Char::DOT , str_replace( Char::GRAVE_ACCENT , Char::EMPTY , is_string( $stored ) ? $stored : $name ) ) ,
        $settings[ Field::FILTER ] ?? $filter ,
        $settings ,
    ] ;
}
