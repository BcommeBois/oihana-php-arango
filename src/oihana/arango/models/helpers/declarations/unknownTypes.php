<?php

namespace oihana\arango\models\helpers\declarations;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterType;

use function oihana\core\callables\resolveCallable;

/**
 * Finds the filters and the facets whose type does not exist.
 *
 * A request that uses such a filter is refused. Such a facet is read as a `Facet::FIELD`, which raises no error. A facet
 * without a type is a `Facet::FIELD` on purpose, and is not reported ; a filter given by a callable neither.
 *
 * @param Documents $model The model.
 *
 * @return array<string, string> The path of each one (`filters.size`), and its type ; an empty type when it gives none.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\unknownTypes;
 *
 * // AQL::FILTERS => [ 'size' => 'numbr' , 'name' => FilterType::STRING ]
 * unknownTypes( $books ) ; // [ 'filters.size' => 'numbr' ]
 * ```
 *
 * @see Facet::TYPES
 * @see FilterType
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function unknownTypes( Documents $model ) :array
{
    $found = [] ;
    $nodes = [ Filter::ARRAY_EXPANSION , Filter::DOCUMENT , Filter::EDGE , Filter::EDGES , Filter::JOIN , Filter::JOINS ] ;

    $visit = function( array $filters , string $path ) use ( &$visit , &$found , $nodes ) :void
    {
        foreach ( $filters as $name => $filter )
        {
            if ( resolveCallable( $filter ) !== null )
            {
                continue ;
            }

            $type = is_array( $filter ) ? ( $filter[ AQL::TYPE ] ?? '' ) : $filter ;

            if ( is_string( $type ) && !FilterType::includes( $type , true ) && !( is_array( $filter ) && in_array( $type , $nodes , true ) ) )
            {
                $found[ $path . '.' . $name ] = $type ;
            }

            if ( is_array( $filter ) && is_array( $filter[ AQL::FILTERS ] ?? null ) )
            {
                $visit( $filter[ AQL::FILTERS ] , $path . '.' . $name . '.' . AQL::FILTERS ) ;
            }
        }
    } ;

    $visit( $model->filters ?? [] , AQL::FILTERS ) ;

    foreach ( $model->facets ?? [] as $name => $facet )
    {
        $type = is_array( $facet ) ? ( $facet[ Facet::TYPE ] ?? null ) : null ;

        if ( is_string( $type ) && !in_array( $type , Facet::TYPES , true ) )
        {
            $found[ AQL::FACETS . '.' . $name ] = $type ;
        }
    }

    return $found ;
}
