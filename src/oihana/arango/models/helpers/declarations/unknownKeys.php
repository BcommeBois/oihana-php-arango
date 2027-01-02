<?php

namespace oihana\arango\models\helpers\declarations;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\Search;
use oihana\models\enums\ModelParam;

/**
 * Finds the keys of the declarations no part of the library knows, a misspelt one most of the time.
 *
 * Such a key raises no error : it is not read. 🚨 On a permission, `requirs` for `requires`, the field is then open to
 * everyone. The options of the model are read, then the keys of its fields and its relations at any depth, those of
 * its facets, its filters, its searched and sorted fields, and of its View.
 *
 * A key the library knows but reads elsewhere is not reported : {@see misplacedKeys()} does it for the options of the
 * model. Those are checked on {@see Documents} and {@see Edges} alone : a class of the application may read some of its own.
 *
 * @param Documents $model The model.
 *
 * @return array<string, array<int, string>> The keys by place (`fields.name`) ; the place of the model itself is empty.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\unknownKeys;
 *
 * // AQL::FIELDS => [ 'cost' => [ 'requirs' => 'books:cost' ] ]
 * unknownKeys( $books ) ; // [ 'fields.cost' => [ 'requirs' ] ]
 * ```
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function unknownKeys( Documents $model ) :array
{
    $found  = [] ;
    $common = [ ...AQL::enums() , ...Arango::enums() , ...Field::enums() ] ;
    $search = Search::enums() ;

    $check = function( string $place , mixed $declaration , array $known ) use ( &$found ) :void
    {
        $keys    = is_array( $declaration ) ? array_filter( array_keys( $declaration ) , is_string( ... ) ) : [] ;
        $unknown = array_values( array_diff( $keys , $known ) ) ;

        if ( $unknown !== [] )
        {
            $found[ $place ] = $unknown ;
        }
    } ;

    if ( in_array( $model::class , [ Documents::class , Edges::class ] , true ) )
    {
        $check( '' , array_flip( $model->declaredKeys ) , [ ...$common , ...$search , ...ModelParam::enums() , ...modelKeys( $model ) ] ) ;
    }

    walkDeclarations
    (
        $model ,
        fn( string $path , mixed $options    ) => $check( $path , $options    , $common ) ,
        fn( string $path , array $definition ) => $check( $path , $definition , $common )
    ) ;

    foreach ( $model->facets ?? [] as $name => $facet )
    {
        $check( AQL::FACETS . '.' . $name , $facet , [ ...$common , ...Facet::enums() ] ) ;
    }

    $visitFilters = function( array $filters , string $path ) use ( &$visitFilters , $check , $common ) :void
    {
        foreach ( $filters as $name => $filter )
        {
            $check( $path . '.' . $name , $filter , $common ) ;

            if ( is_array( $filter ) && is_array( $filter[ AQL::FILTERS ] ?? null ) )
            {
                $visitFilters( $filter[ AQL::FILTERS ] , $path . '.' . $name . '.' . AQL::FILTERS ) ;
            }
        }
    } ;

    $visitFilters( $model->filters ?? [] , AQL::FILTERS ) ;

    foreach ( $model->searchable ?? [] as $name => $entry )
    {
        $check( AQL::SEARCHABLE . '.' . ( is_array( $entry ) ? ( $entry[ Search::KEY ] ?? $name ) : $name ) , $entry , $search ) ;
    }

    foreach ( $model->sortable ?? [] as $name => $entry )
    {
        $check( AQL::SORTABLE . '.' . $name , $entry , $common ) ;
    }

    if ( is_array( $model->view ) )
    {
        $check( AQL::VIEW , $model->view , $search ) ;

        foreach ( (array) ( $model->view[ Search::FIELDS ] ?? [] ) as $name => $options )
        {
            $place = AQL::VIEW . '.' . Search::FIELDS . '.' . $name ;

            $check( $place , $options , $search ) ;

            foreach ( [ Search::NGRAM , Search::EXACT ] as $option )
            {
                $check( $place . '.' . $option , is_array( $options ) ? ( $options[ $option ] ?? null ) : null , $search ) ;
            }
        }
    }

    return $found ;
}
