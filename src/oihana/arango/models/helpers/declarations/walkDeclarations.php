<?php

namespace oihana\arango\models\helpers\declarations;

use Throwable;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;

use function oihana\arango\models\helpers\edges\getEdges;
use function oihana\arango\models\helpers\edges\resolveEdgeDirection;
use function oihana\arango\models\helpers\edges\resolveEdgeTarget;
use function oihana\arango\models\helpers\getDocuments;
use function oihana\arango\models\helpers\isPolymorphic;

/**
 * Goes through the fields and the relations a model declares, whatever their depth.
 *
 * The fields of the model are read, those of each skin, the fields nested in them, and those its relations declare. The
 * branches of a polymorphic relation are relations too. A relation given by a name is another entry of the registry, met
 * there.
 *
 * @param Documents     $model    The model.
 * @param callable      $field    Called for each field : `fn( string $path , mixed $options , ?array $scope ) :void`. The
 *                                scope holds the `AQL::EDGES` and the `AQL::JOINS` the field may name ; it is `null` where
 *                                none is read, or when they are not known.
 * @param callable|null $relation Called for each relation : `fn( string $path , array $definition , bool $isEdge ) :void`.
 *
 * @return void
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\walkDeclarations;
 *
 * walkDeclarations( $books , function( string $path ) :void { echo $path , PHP_EOL ; } ) ;
 *
 * // fields.name
 * // fields.address
 * // fields.address.fields.city
 * // joins.author.fields.name
 * ```
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function walkDeclarations( Documents $model , callable $field , ?callable $relation = null ) :void
{
    $registries = static fn( mixed $source ) :array =>
    [
        AQL::EDGES => (array) ( is_array( $source ) ? $source[ AQL::EDGES ] ?? [] : $source?->edges ) ,
        AQL::JOINS => (array) ( is_array( $source ) ? $source[ AQL::JOINS ] ?? [] : $source?->joins ) ,
    ] ;

    // The relations a sub-document may name : its own, and never those of the model.
    $fieldScope = static function( mixed $options ) use ( $registries ) :?array
    {
        $filter = is_array( $options ) ? ( $options[ Field::FILTER ] ?? null ) : null ;
        $read   = $filter === Filter::DOCUMENT || ( $filter === Filter::WRAP && ( $options[ Field::RAW ] ?? false ) !== true ) ;

        return $read ? $registries( $options ) : null ;
    } ;

    // The relations the fields of a relation may name : its own, or those of the model it leads to.
    $relationScope = static function( array $definition , bool $isEdge ) use ( $model , $registries ) :?array
    {
        try
        {
            if ( $isEdge )
            {
                $edges  = getEdges( $definition[ AQL::MODEL ] ?? null , $model->container ) ;
                $found  = $edges !== null ;
                $target = $found ? resolveEdgeTarget( $edges , resolveEdgeDirection( $definition ) ) : null ;
            }
            else
            {
                $target = getDocuments( $definition[ AQL::MODEL ] ?? null , $model->container ) ;
                $found  = $target !== null ;
            }
        }
        catch ( Throwable ) // a model that cannot be built is reported where it is declared.
        {
            return null ;
        }

        if ( !$found )
        {
            return null ;
        }

        $own = $registries( $definition ) ;
        $its = $registries( $target     ) ;

        return
        [
            AQL::EDGES => $own[ AQL::EDGES ] ?: $its[ AQL::EDGES ] ,
            AQL::JOINS => $own[ AQL::JOINS ] ?: $its[ AQL::JOINS ] ,
        ] ;
    } ;

    $visitRelation = function( callable $visit , mixed $definition , string $path , bool $isEdge ) use ( &$visitRelation , $relation , $relationScope ) :void
    {
        if ( !is_array( $definition ) ) // the name of another definition of the registry, which is visited there.
        {
            return ;
        }

        if ( $relation !== null )
        {
            $relation( $path , $definition , $isEdge ) ;
        }

        $visit( $definition , $path . '.' , $relationScope( $definition , $isEdge ) ) ;

        if ( isPolymorphic( $definition ) )
        {
            foreach ( [ ...$definition[ Arango::MAP ] , Arango::FALLBACK => $definition[ Arango::FALLBACK ] ?? null ] as $type => $branch )
            {
                $visitRelation( $visit , $branch , $path . '.' . $type , $isEdge ) ;
            }
        }
    } ;

    $visit = function( mixed $definition , string $path , ?array $scope ) use ( &$visit , $visitRelation , $field , $fieldScope ) :void
    {
        if ( !is_array( $definition ) )
        {
            return ;
        }

        $projections = [ $path . AQL::FIELDS => $definition[ AQL::FIELDS ] ?? null ] ;

        foreach ( (array) ( $definition[ AQL::SKIN_FIELDS ] ?? [] ) as $skin => $projection )
        {
            $projections[ $path . AQL::SKIN_FIELDS . '.' . $skin ] = $projection ;
        }

        foreach ( $projections as $place => $projection )
        {
            foreach ( is_array( $projection ) ? $projection : [] as $name => $options )
            {
                $field( $place . '.' . $name , $options , $scope ) ;

                $visit( $options , $place . '.' . $name . '.' , $fieldScope( $options ) ) ;
            }
        }

        foreach ( [ AQL::EDGES , AQL::JOINS ] as $registry )
        {
            foreach ( (array) ( $definition[ $registry ] ?? [] ) as $name => $entry )
            {
                if ( $name !== AQL::RESOLVE ) // the models to build, not a relation.
                {
                    $visitRelation( $visit , $entry , $path . $registry . '.' . $name , $registry === AQL::EDGES ) ;
                }
            }
        }
    } ;

    $visit
    (
        [
            AQL::FIELDS      => $model->fields ,
            AQL::SKIN_FIELDS => $model->skinFields ,
            AQL::EDGES       => $model->edges ,
            AQL::JOINS       => $model->joins ,
        ] ,
        '' ,
        $registries( $model )
    ) ;
}
