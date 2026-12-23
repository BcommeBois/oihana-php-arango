<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Filter;

/**
 * Whether a field is built from other documents : an edge or a join, one or several, or their number.
 *
 * @param mixed $filter The `Field::FILTER` of the field.
 *
 * @return bool
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\isRelationFilter;
 *
 * isRelationFilter( Filter::JOIN     ) ; // true
 * isRelationFilter( Filter::DOCUMENT ) ; // false
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function isRelationFilter( mixed $filter ) :bool
{
    return in_array
    (
        $filter ,
        [
            Filter::EDGE       , Filter::EDGES         , Filter::EDGES_COUNT   ,
            Filter::JOIN       , Filter::JOINS         , Filter::JOINS_COUNT   ,
            Filter::JOIN_ARRAY , Filter::JOIN_MULTIPLE ,
        ] ,
        true
    ) ;
}
