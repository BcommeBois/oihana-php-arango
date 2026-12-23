<?php

namespace oihana\arango\models\helpers\facets ;

use oihana\arango\db\enums\AQL ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\ContainerInterface ;
use Psr\Container\NotFoundExceptionInterface ;

/**
 * Reads the fields of the model a linked facet targets : they carry the permissions of its fields.
 *
 * The target model is optional (`AQL::MODEL`). Without one, only the declared `AQL::FIELDS` bound what a request reads.
 *
 * @param array                   $facet     The declaration of the facet.
 * @param ContainerInterface|null $container The container that holds the models.
 *
 * @return array|null The fields of the target model, or `null` when the facet names none the container holds.
 *
 * @throws ContainerExceptionInterface
 * @throws NotFoundExceptionInterface
 *
 * @example
 * ```php
 * facetTargetFields( [ AQL::MODEL => 'authors.model' ] , $container ) ; // the AQL::FIELDS of the authors
 * facetTargetFields( [] , $container ) ;                                // null
 * ```
 *
 * @package oihana\arango\models\helpers\facets
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function facetTargetFields( array $facet , ?ContainerInterface $container ) :?array
{
    $model = $facet[ AQL::MODEL ] ?? null ;

    return is_string( $model ) && $container?->has( $model )
         ? ( $container->get( $model )->fields ?? null )
         : null ;
}
