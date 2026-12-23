<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Field;

/**
 * Lists the sub-field maps of a field : its `Field::FIELDS`, and each bucket of its `AQL::SKIN_FIELDS`.
 *
 * A `Field::REQUIRES` is a permission, not a matter of skin : a lock declared in one bucket counts in all of them.
 *
 * @param array<array-key,mixed> $definition The declaration of the field.
 *
 * @return array<int,array<array-key,mixed>> The maps, empty when the field declares no sub-field.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\subFieldMaps;
 *
 * subFieldMaps( [ Field::FIELDS => [ 'city' => [] ] ] ) ; // [ [ 'city' => [] ] ]
 * subFieldMaps( [] ) ;                                    // []
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function subFieldMaps( array $definition ) :array
{
    $buckets = $definition[ AQL::SKIN_FIELDS ] ?? null ;

    return array_values( array_filter
    (
        [ $definition[ Field::FIELDS ] ?? null , ...( is_array( $buckets ) ? array_values( $buckets ) : [] ) ] ,
        is_array( ... )
    )) ;
}
