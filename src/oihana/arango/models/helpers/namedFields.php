<?php

namespace oihana\arango\models\helpers;

use oihana\arango\db\enums\AQL;

use function oihana\arango\db\helpers\resolveSkinFields;

/**
 * Finds the declaration of the fields asked by their name, whatever the skin that serves them.
 *
 * A model may declare a field in several projections : the first one that holds it wins, in the order given. The same rule
 * applies to the sub-fields of an object or a list (`AQL::SKIN_FIELDS` on the field) : without common ones, it takes those
 * of the first skin that declares some. When none does, the field is left as it is : no skin serves it.
 *
 * The locks are not read here : each declaration keeps its own.
 *
 * @param array<int,string>                 $names       The names asked.
 * @param array<int,array<array-key,mixed>> $projections The field maps to look in, the first one first.
 *
 * @return array<string,mixed> The declarations found, by name. A name nothing declares is absent.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\namedFields;
 *
 * $common = [ 'title' => [] ] ;
 * $full   = [ 'title' => [] , 'wage' => [ Field::NAME => 'salary' ] ] ;
 *
 * namedFields( [ 'wage' , 'note' ] , [ $common , $full ] ) ; // [ 'wage' => [ Field::NAME => 'salary' ] ]
 * ```
 *
 * @package oihana\arango\models\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function namedFields( array $names , array $projections ) :array
{
    $fields = [] ;

    foreach ( $names as $name )
    {
        $projection = array_find( $projections , static fn( array $projection ) :bool => array_key_exists( $name , $projection ) ) ;

        if ( $projection === null )
        {
            continue ;
        }

        $field = $projection[ $name ] ;
        $skins = is_array( $field ) ? $field[ AQL::SKIN_FIELDS ] ?? null : null ;

        if ( is_array( $skins ) && empty( resolveSkinFields( $field , null ) ) )
        {
            $subFields = array_find( $skins , static fn( mixed $fields ) :bool => !empty( $fields ) ) ;

            if ( $subFields !== null )
            {
                $field[ AQL::FIELDS ] = $subFields ;
                unset( $field[ AQL::SKIN_FIELDS ] ) ;
            }
        }

        $fields[ $name ] = $field ;
    }

    return $fields ;
}
