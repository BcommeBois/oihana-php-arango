<?php

namespace oihana\arango\models\helpers\declarations;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;

/**
 * Finds the fields and the filters that ask for a relation the model does not declare : a request that uses them fails.
 *
 * A field finds its relation, by its own name, in the `AQL::EDGES` or the `AQL::JOINS` of the place it is declared in : the
 * model, a sub-document, or a relation, which takes those of its model when it declares none. A field that names its
 * variable (`Field::UNIQUE`) may read the one of another field, and is passed over. Only the filters of the first level
 * are read.
 *
 * @param Documents $model The model.
 *
 * @return array<string, string> The path of each one (`fields.author`), and the registry it is missing from.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\undeclaredRelations;
 *
 * // AQL::FIELDS => [ 'author' => Filter::JOIN ] , and no AQL::JOINS
 * undeclaredRelations( $books ) ; // [ 'fields.author' => 'joins' ]
 * ```
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function undeclaredRelations( Documents $model ) :array
{
    $found = [] ;

    $registryOf = static fn( mixed $filter ) :?string => match ( $filter )
    {
        Filter::EDGE , Filter::EDGES , Filter::EDGES_COUNT => AQL::EDGES ,
        Filter::JOIN , Filter::JOINS                       => AQL::JOINS ,
        default                                            => null ,
    } ;

    $isDeclared = static function( array $relations , string $name ) :bool
    {
        $definition = $relations[ $name ] ?? null ;

        return is_array( is_string( $definition ) ? ( $relations[ $definition ] ?? null ) : $definition ) ;
    } ;

    walkDeclarations( $model , function( string $path , mixed $options , ?array $scope ) use ( &$found , $registryOf , $isDeclared ) :void
    {
        $registry = $registryOf( is_array( $options ) ? ( $options[ Field::FILTER ] ?? null ) : $options ) ;

        if ( $registry === null || $scope === null || isset( $options[ Field::UNIQUE ] ) )
        {
            return ;
        }

        if ( !$isDeclared( $scope[ $registry ] , substr( $path , strrpos( $path , '.' ) + 1 ) ) )
        {
            $found[ $path ] = $registry ;
        }
    }) ;

    foreach ( $model->filters ?? [] as $name => $filter )
    {
        $registry = is_array( $filter ) ? $registryOf( $filter[ AQL::TYPE ] ?? null ) : null ;

        if ( $registry !== null && !$isDeclared( (array) $model->{ $registry } , (string) ( $filter[ AQL::RELATION ] ?? $name ) ) )
        {
            $found[ AQL::FILTERS . '.' . $name ] = $registry ;
        }
    }

    return $found ;
}
