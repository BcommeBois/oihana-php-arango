<?php

namespace oihana\arango\models\helpers;

use UnexpectedValueException;

use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;

/**
 * Records that a relation is being projected, and refuses the one that comes back to itself.
 *
 * A relation projects the relations of the model it reaches. Two models that lead to each other — a book to its author,
 * the author to the books — would therefore be projected one inside the other without end. The definition is what tells
 * them apart : the same one, met again inside its own projection, projects the same thing again, always.
 *
 * Reaching the same model twice is not a cycle : a definition that pins its own `AQL::FIELDS` or `AQL::SKIN` is
 * another definition, and it is how such a pair of models is declared.
 *
 * @param string $name       The name of the relation, for the message.
 * @param array  $definition The definition of the relation.
 * @param array  $init       The request-level init of the enclosing projection.
 *
 * @return array The init to project the relation with.
 *
 * @throws UnexpectedValueException If the relation is already being projected.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\enterRelation;
 *
 * $init = enterRelation( 'author' , $definition , $init ) ; // the relations of the author are projected with it
 * ```
 *
 * @package oihana\arango\models\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function enterRelation( string $name , array $definition , array $init = [] ) :array
{
    unset( $definition[ Field::UNIQUE ] ) ; // the variable of this projection, drawn at random.

    $trail = $init[ Arango::RELATION_TRAIL ] ?? [] ;

    if ( in_array( $definition , $trail , true ) )
    {
        throw new UnexpectedValueException( sprintf
        (
            'The relation "%s" leads back to itself, and its projection would never end : pin the fields (AQL::FIELDS) or the skin (AQL::SKIN) of one of the relations that lead there.' ,
            $name ,
        )) ;
    }

    return [ ...$init , Arango::RELATION_TRAIL => [ ...$trail , $definition ] ] ;
}
