<?php

namespace oihana\arango\models\helpers\facets;

use oihana\arango\models\enums\Facet;

use function oihana\arango\models\helpers\permissions\alteredRead;

/**
 * Says which stored path of the main document a facet reads, and whether it reads its value.
 *
 * - An edge reads nothing of the main document but its key : the name of the facet stands for the relation.
 * - The sub-fields of a list of objects (`Facet::ARRAY_COMPLEX`) are gated one by one, when they are asked for.
 * - A computed facet (`Facet::EXPRESSION`) reads what its function writes, which nothing here can know : its name stands for it.
 * - Any other facet reads its `Facet::PROPERTY`, or the attribute it is named after.
 *
 * @param string $key   The name of the facet.
 * @param array  $facet The declaration of the facet.
 * @param mixed  $alt   The `alt` chain applied to the attribute, for a `Facet::FIELD`.
 *
 * @return array{0:string,1:bool} The path, and whether its value is read.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\facets\facetRead;
 *
 * facetRead( 'pay'      , [ Facet::TYPE => Facet::FIELD , Facet::PROPERTY => 'salary' ] ) ; // [ 'salary'   , true  ]
 * facetRead( 'workshop' , [ Facet::TYPE => Facet::EDGE ] ) ;                                // [ 'workshop' , false ]
 * facetRead( 'state'    , [ Facet::EXPRESSION => $state ] ) ;                               // [ 'state'    , true  ]
 * ```
 *
 * @package oihana\arango\models\helpers\facets
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function facetRead( string $key , array $facet , mixed $alt = null ) :array
{
    if ( array_key_exists( Facet::EXPRESSION , $facet ) )
    {
        return [ $key , true ] ;
    }

    return match( $facet[ Facet::TYPE ] ?? Facet::FIELD )
    {
        Facet::ARRAY_COMPLEX , Facet::EDGE , Facet::EDGE_AGGREGATE , Facet::EDGE_COMPLEX => [ $key , false ] ,
        default => alteredRead( (string) ( $facet[ Facet::PROPERTY ] ?? $key ) , $alt ) ,
    } ;
}
