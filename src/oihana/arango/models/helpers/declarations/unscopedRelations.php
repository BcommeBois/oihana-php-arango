<?php

namespace oihana\arango\models\helpers\declarations;

use Throwable;

use Psr\Container\ContainerInterface;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;

use function oihana\arango\models\helpers\edges\getEdges;
use function oihana\arango\models\helpers\edges\resolveEdgeDirection;
use function oihana\arango\models\helpers\getDocuments;
use function oihana\arango\models\helpers\isPolymorphic;

/**
 * Finds the relations that lead to a model with conditions and declare none.
 *
 * The conditions of a model (`AQL::CONDITIONS`) hold for its own reads. A relation that leads to it does not take
 * them : it repeats them, in the `AQL::WHERE` of an edge or the `AQL::CONDITIONS` of a join. One that declares nothing
 * there may serve documents the model leaves out. Whether what it declares is the right condition is not checked.
 *
 * The branches of a polymorphic relation and the relations declared inside a definition are read too. A relation whose
 * model is not in the container is passed over.
 *
 * @param array                   $edges     The `AQL::EDGES` of the model.
 * @param array                   $joins     The `AQL::JOINS` of the model.
 * @param ContainerInterface|null $container The container the models are resolved from.
 *
 * @return array<string, string> The path of each relation (`edges.author`), and the collection it leads to.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\unscopedRelations;
 *
 * unscopedRelations( $books->edges , $books->joins , $container ) ; // [ 'joins.publisher' => 'organizations' ]
 * ```
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function unscopedRelations( array $edges , array $joins , ?ContainerInterface $container = null ) :array
{
    $found = [] ;

    $visit = function( string $path , mixed $definition , bool $isEdge ) use ( &$visit , &$found , $container ) :void
    {
        if ( !is_array( $definition ) ) // the name of another definition of the registry, which is visited there.
        {
            return ;
        }

        if ( isPolymorphic( $definition ) )
        {
            foreach ( $definition[ Arango::MAP ] as $type => $branch )
            {
                $visit( $path . '.' . $type , $branch , $isEdge ) ;
            }

            $visit( $path . '.' . Arango::FALLBACK , $definition[ Arango::FALLBACK ] ?? null , $isEdge ) ;

            return ;
        }

        foreach ( [ AQL::EDGES => true , AQL::JOINS => false ] as $registry => $nestedIsEdge )
        {
            foreach ( (array) ( $definition[ $registry ] ?? [] ) as $name => $nested )
            {
                $visit( $path . '.' . $registry . '.' . $name , $nested , $nestedIsEdge ) ;
            }
        }

        if ( !empty( $definition[ $isEdge ? AQL::WHERE : AQL::CONDITIONS ] ) )
        {
            return ;
        }

        try
        {
            if ( $isEdge )
            {
                $model   = getEdges( $definition[ AQL::MODEL ] ?? null , $container ) ;
                $targets = match ( resolveEdgeDirection( $definition ) )
                {
                    Traversal::INBOUND  => [ $model?->from ] ,
                    Traversal::OUTBOUND => [ $model?->to   ] ,
                    default             => [ $model?->from , $model?->to ] ,
                } ;
            }
            else
            {
                $targets = [ getDocuments( $definition[ AQL::MODEL ] ?? null , $container ) ] ;
            }
        }
        catch ( Throwable ) // a model that cannot be built is reported where it is declared.
        {
            return ;
        }

        foreach ( $targets as $target )
        {
            if ( $target instanceof Documents && $target->conditions !== [] )
            {
                $found[ $path ] = (string) $target->collection ;
            }
        }
    } ;

    foreach ( [ AQL::EDGES => $edges , AQL::JOINS => $joins ] as $registry => $definitions )
    {
        foreach ( $definitions as $name => $definition )
        {
            $visit( $registry . '.' . $name , $definition , $registry === AQL::EDGES ) ;
        }
    }

    return $found ;
}
