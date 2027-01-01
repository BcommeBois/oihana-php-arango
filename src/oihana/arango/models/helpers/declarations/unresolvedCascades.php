<?php

namespace oihana\arango\models\helpers\declarations;

use oihana\arango\db\enums\AQL;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use function oihana\core\container\dependencyName;

/**
 * Finds the models that the deletion of a document needs, and that are not found : its edges then stay, without an error.
 *
 * A model of edges names the two ends of its edges in `AQL::FROM` and `AQL::TO`. A model of documents names the models of
 * edges to build before a deletion, in `AQL::RESOLVE` or in `AQL::EDGES` given as a list. No model is built here :
 * the container is only asked whether it knows the name.
 *
 * @param Documents $model The model.
 *
 * @return array<string, string> The path of each model (`from`, `edges.__resolve__.0`), and its name ; an empty name when it gives none.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\unresolvedCascades;
 *
 * // new Edges( $container , [ AQL::COLLECTION => 'user_has_roles' , AQL::FROM => 'usres' , AQL::TO => 'roles' ] )
 * unresolvedCascades( $userRoles ) ; // [ 'from' => 'usres' ]
 * ```
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function unresolvedCascades( Documents $model ) :array
{
    $found = [] ;

    if ( $model instanceof Edges )
    {
        $found = array_filter( [ AQL::FROM => $model->missingFrom , AQL::TO => $model->missingTo ] , is_string( ... ) ) ;
    }

    $edges   = $model->edges ?? [] ;
    $resolve = $edges[ AQL::RESOLVE ] ?? null ;
    $lists   = [ AQL::EDGES . '.' . AQL::RESOLVE => is_array( $resolve ) && array_is_list( $resolve ) ? $resolve : [] ] ;

    unset( $edges[ AQL::RESOLVE ] ) ;

    if ( array_is_list( $edges ) )
    {
        $lists[ AQL::EDGES ] = array_filter( $edges , is_string( ... ) ) ; // the other entries are relations.
    }

    foreach ( $lists as $path => $references )
    {
        foreach ( $references as $index => $reference )
        {
            if ( !is_object( $reference ) && !( is_string( $reference ) && $reference !== '' && $model->container->has( $reference ) ) )
            {
                $found[ $path . '.' . $index ] = dependencyName( $reference ) ;
            }
        }
    }

    return $found ;
}
