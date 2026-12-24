<?php

namespace oihana\arango\models\helpers\declarations;

use Throwable;

use oihana\arango\db\enums\AQL;
use oihana\arango\models\Documents;

use function oihana\arango\models\helpers\edges\getEdges;
use function oihana\arango\models\helpers\getDocuments;
use function oihana\arango\models\helpers\isPolymorphic;

/**
 * Finds the relations whose model is not found : every request that serves them fails.
 *
 * An edge asks for a model of edges, a join for a model of documents. The branches of a polymorphic relation and the
 * relations declared inside a definition are read too.
 *
 * @param Documents $model The model.
 *
 * @return array<string, string> The path of each relation (`joins.author`), and the model it names ; an empty name when it gives none.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\unresolvedRelations;
 *
 * // AQL::JOINS => [ 'author' => [ AQL::MODEL => 'models.peple' ] ]
 * unresolvedRelations( $books ) ; // [ 'joins.author' => 'models.peple' ]
 * ```
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function unresolvedRelations( Documents $model ) :array
{
    $found = [] ;

    walkDeclarations
    (
        $model ,
        static function() :void {} ,
        function( string $path , array $definition , bool $isEdge ) use ( &$found , $model ) :void
        {
            if ( isPolymorphic( $definition ) ) // its branches carry the models.
            {
                return ;
            }

            $reference = $definition[ AQL::MODEL ] ?? null ;

            try
            {
                $target = $isEdge ? getEdges( $reference , $model->container ) : getDocuments( $reference , $model->container ) ;
            }
            catch ( Throwable ) // the model exists, and cannot be built : its own report says why.
            {
                return ;
            }

            if ( $target === null )
            {
                $found[ $path ] = match ( true )
                {
                    is_string( $reference ) => $reference ,
                    is_object( $reference ) => $reference::class ,
                    default                 => '' ,
                } ;
            }
        }
    ) ;

    return $found ;
}
