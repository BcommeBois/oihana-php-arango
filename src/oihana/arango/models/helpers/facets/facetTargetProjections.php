<?php

namespace oihana\arango\models\helpers\facets ;

use oihana\arango\db\enums\AQL ;

use Psr\Container\ContainerExceptionInterface ;
use Psr\Container\ContainerInterface ;
use Psr\Container\NotFoundExceptionInterface ;

use function oihana\arango\models\helpers\permissions\modelProjections ;

/**
 * Reads the projections of the model a linked facet or bound targets : they carry the permissions of its fields.
 *
 * The target model is optional (`AQL::MODEL`). Without one, only what the declaration names bounds what a request reads.
 *
 * @param array                   $facet     The declaration of the facet or of the bound.
 * @param ContainerInterface|null $container The container that holds the models.
 *
 * @return array<int,array<array-key,mixed>> The projections of the target model, empty when it names none the container holds.
 *
 * @throws ContainerExceptionInterface
 * @throws NotFoundExceptionInterface
 *
 * @example
 * ```php
 * facetTargetProjections( [ AQL::MODEL => 'authors.model' ] , $container ) ; // the projections of the authors
 * facetTargetProjections( [] , $container ) ;                                // []
 * ```
 *
 * @package oihana\arango\models\helpers\facets
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function facetTargetProjections( array $facet , ?ContainerInterface $container ) :array
{
    $model = $facet[ AQL::MODEL ] ?? null ;

    return is_string( $model ) && $container?->has( $model )
         ? modelProjections( $container->get( $model ) )
         : [] ;
}
