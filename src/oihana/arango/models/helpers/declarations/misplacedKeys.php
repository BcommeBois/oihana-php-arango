<?php

namespace oihana\arango\models\helpers\declarations;

use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

/**
 * Finds the options of a model that the library knows, and that a model does not read : `AQL::FILTER`, the option of a
 * call, in place of `AQL::FILTERS`.
 *
 * Such a key raises no error. 🚨 `AQL::REQUIRES` given to the model protects nothing : a permission is given to a field,
 * a relation or a facet. A key the library does not know is left to {@see unknownKeys()}.
 *
 * {@see Documents} and {@see Edges} alone are checked : a class of the application may read some of its own.
 *
 * @param Documents $model The model.
 *
 * @return array<int, string> The keys.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\misplacedKeys;
 *
 * // new Documents( $container , [ AQL::COLLECTION => 'users' , AQL::FILTER => [ 'name' => 'string' ] ] )
 * misplacedKeys( $users ) ; // [ 'filter' ]
 * ```
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function misplacedKeys( Documents $model ) :array
{
    if ( !in_array( $model::class , [ Documents::class , Edges::class ] , true ) )
    {
        return [] ;
    }

    $keys = array_filter( $model->declaredKeys , is_string( ... ) ) ;

    return array_values( array_diff( $keys , modelKeys( $model ) , unknownKeys( $model )[ '' ] ?? [] ) ) ;
}
