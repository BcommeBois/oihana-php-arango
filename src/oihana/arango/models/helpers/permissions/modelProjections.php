<?php

namespace oihana\arango\models\helpers\permissions;

/**
 * Lists every projection of a model : its fields, and those of each skin.
 *
 * They are given together because a permission does not depend on the skin of the request : a lock declared in one
 * projection holds for all of them.
 *
 * @param object|null $model The model.
 *
 * @return array<int,array<array-key,mixed>> The field maps, empty when the model declares none.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\modelProjections;
 *
 * modelProjections( $books ) ; // [ [ 'name' => [] ] , [ 'name' => [] , 'price' => [ Field::REQUIRES => … ] ] ]
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function modelProjections( ?object $model ) :array
{
    $skins = $model->skinFields ?? null ;

    return array_values( array_filter
    (
        [ $model->fields ?? null , ...( is_array( $skins ) ? array_values( $skins ) : [] ) ] ,
        is_array( ... )
    )) ;
}
