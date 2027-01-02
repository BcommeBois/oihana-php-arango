<?php

namespace oihana\arango\models\helpers\relations;

use oihana\arango\controllers\enums\AQLType;
use oihana\arango\enums\Arango;

/**
 * Keeps, among the relations given to a write ({@see Arango::RELATIONS}), those the model writes : the edges.
 *
 * - A relation is an edge when its `Arango::TYPE` is {@see AQLType::EDGE}, or when it gives none.
 * - **Another type is neither written nor refused.** It belongs to the code that gave it : a controller may carry a picture
 *   or a file along with the edges, and attach it once the document is written. Refusing it would make that write fail.
 *
 * @param mixed $relations The relations of the write, by name.
 *
 * @return array<string, array<string, mixed>> The edges alone, by name.
 *
 * @example
 * ```php
 * edgeRelations
 * ([
 *     'roles' => [ Arango::TYPE => AQLType::EDGE , Arango::VALUE => 'editor' ] ,
 *     'team'  => [ Arango::VALUE => 'north' ] ,
 *     'photo' => [ Arango::TYPE => 'picture' , Arango::VALUE => '42' ] ,
 * ]) ;
 * // the relations 'roles' and 'team'
 * ```
 *
 * @package oihana\arango\models\helpers\relations
 * @author  Marc Alcaraz
 */
function edgeRelations( mixed $relations ) :array
{
    return array_filter
    (
        is_array( $relations ) ? $relations : [] ,
        static fn( mixed $options ) :bool => is_array( $options ) && ( $options[ Arango::TYPE ] ?? AQLType::EDGE ) === AQLType::EDGE
    ) ;
}
