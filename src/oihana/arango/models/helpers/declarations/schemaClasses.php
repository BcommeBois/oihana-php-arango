<?php

namespace oihana\arango\models\helpers\declarations;

use Closure;
use ReflectionObject;

use org\schema\helpers\SchemaResolver;

/**
 * Lists every class the documents of a model can be built with.
 *
 * A name gives itself. A {@see SchemaResolver} gives each class of its map, and its default : the one a document gets
 * depends on the document. A `Closure` can give any class, so nothing can be listed.
 *
 * The names are given as they are written, whether the class exists or not : that is what the caller checks.
 *
 * @param null|string|Closure|SchemaResolver $schema The schema of the model (`AQL::SCHEMA`).
 *
 * @return array<int, string> The names of the classes, each one once.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\schemaClasses;
 *
 * schemaClasses( Book::class ) ;                                                               // [ Book::class ]
 * schemaClasses( new SchemaResolver( 'type' , [ 'post' => Article::class ] , Book::class ) ) ; // [ Article::class , Book::class ]
 * schemaClasses( fn( $document ) => $document[ 'class' ] ) ;                                   // []
 * ```
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function schemaClasses( null|string|Closure|SchemaResolver $schema ) :array
{
    $classes = [] ;

    if ( is_string( $schema ) )
    {
        $classes[] = $schema ;
    }
    else if ( $schema instanceof SchemaResolver )
    {
        // The resolver keeps its map and its default private.
        $resolver = new ReflectionObject( $schema ) ;

        $classes =
        [
            ...array_values( $resolver->getProperty( 'map' )->getValue( $schema ) ) ,
            $resolver->getProperty( 'default' )->getValue( $schema ) ,
        ] ;
    }

    return array_values( array_unique( array_filter( $classes , fn( mixed $class ) :bool => is_string( $class ) && $class !== '' ) ) ) ;
}
