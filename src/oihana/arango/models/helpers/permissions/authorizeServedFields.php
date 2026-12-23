<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;

use oihana\enums\Char;

use org\schema\constants\Prop;
use org\schema\constants\Schema;

use function oihana\arango\db\helpers\fields\collectWhenAttributes;

/**
 * Leaves out of a list of fields what the caller may not read of the document it is written against.
 *
 * A relation may declare its own fields. They carry none of the locks of the related model, so each one is checked
 * against the projections of that model, on the attribute it **reads** : its own, those of its sub-fields, and those its
 * conditions compare (`Field::WHEN`, `Field::ELSE`, `Field::WHERE`).
 *
 * - An object or a list served as a whole is left out when it holds a locked field. Served by sub-fields, it only loses
 *   the locked ones, and leaves with the last of them.
 * - A relation and a number of elements serve no value of the attribute : only its own lock counts.
 * - `Field::SELF_REQUIRES` keeps the field, and what it holds ({@see isSelfAuthorized()}).
 *
 * @param array<array-key,mixed>             $fields      The prepared fields of the relation.
 * @param array<int,array<array-key,mixed>>  $projections The projections of the related model ({@see modelProjections()}).
 * @param array<array-key,mixed>             $init        The request-level init. Reads `Arango::AUTHORIZER`.
 * @param string                             $parent      The path of the object that holds the fields, with its final dot.
 *
 * @return array<array-key,mixed>
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\authorizeServedFields;
 *
 * // The staff model locks address.city.
 * authorizeServedFields( [ 'name' => [] , 'address' => [] ] , modelProjections( $staff ) , $init ) ; // [ 'name' => [] ]
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function authorizeServedFields( array $fields , array $projections , array $init = [] , string $parent = Char::EMPTY ) :array
{
    if ( !is_callable( $init[ Arango::AUTHORIZER ] ?? null ) )
    {
        return $fields ;
    }

    foreach ( $fields as $key => $definition )
    {
        $options = is_array( $definition ) ? $definition : [] ;

        if ( isSelfAuthorized( $options , $init ) )
        {
            continue ;
        }

        $filter   = $options[ Field::FILTER ] ?? null ;
        $below    = $options[ Field::FIELDS ] ?? null ;
        $hasBelow = is_array( $below ) && $below !== [] ;
        $wrap     = $filter === Filter::WRAP ;
        $path     = $parent . ( $options[ Field::NAME ] ?? $key ) ;

        // What the field reads, and whether it serves all of it.
        $reads = [ $path => !$wrap && !$hasBelow && $filter !== Filter::ARRAY_COUNT && !isRelationFilter( $filter ) ] ;

        if ( ( $options[ Field::SCOPE ] ?? null ) === AQL::EDGE )
        {
            $reads = [ $path => false ] ; // read on the edge : only the name is shared with the document
        }
        else
        {
            if ( !isset( $options[ Field::NAME ] ) && in_array( $filter , [ Filter::ID , Filter::REVISION , Filter::URL ] , true ) )
            {
                $reads[ $parent . ( $filter === Filter::REVISION ? Prop::_REV : Prop::_KEY ) ] = true ;
            }

            if ( isset( $options[ Field::PATHS ] ) )
            {
                $reads[ $parent . ( $options[ Field::PROPERTY ] ?? Schema::ADDITIONAL_TYPE ) ] = true ; // chooses the route
            }

            foreach ( collectWhenAttributes( $options[ Field::WHEN ] ?? null ) as $attribute )
            {
                $reads[ $parent . $attribute ] = true ;
            }

            $else = $options[ Field::ELSE ] ?? null ;

            if ( is_array( $else ) && is_string( $else[ Field::PROPERTY ] ?? null ) )
            {
                $reads[ ( $filter === Filter::JOINS ? $path . Char::DOT : $parent ) . $else[ Field::PROPERTY ] ] = true ;
            }

            foreach ( collectWhenAttributes( $options[ Field::WHERE ] ?? null ) as $attribute )
            {
                $reads[ $path . Char::DOT . $attribute ] = true ; // on the elements of the list
            }
        }

        $served = array_all( $reads , static fn( bool $whole , int|string $read ) :bool => isReadAuthorized( (string) $read , $projections , $init , $whole ) ) ;

        if ( $served && $hasBelow )
        {
            $below  = authorizeServedFields( $below , $projections , $init , $wrap ? $parent : $path . Char::DOT ) ;
            $served = $below !== [] ;

            if ( $served )
            {
                $fields[ $key ][ Field::FIELDS ] = $below ;
            }
        }
        else if ( $served && $wrap ) // Field::RAW : the object itself
        {
            $served = $parent === Char::EMPTY
                    ? !hasLockedField( $projections , $init )
                    : isReadAuthorized( rtrim( $parent , Char::DOT ) , $projections , $init ) ;
        }

        if ( !$served )
        {
            unset( $fields[ $key ] ) ;
        }
    }

    return $fields ;
}
