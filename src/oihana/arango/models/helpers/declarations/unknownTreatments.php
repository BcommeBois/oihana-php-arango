<?php

namespace oihana\arango\models\helpers\declarations;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;

use function oihana\arango\models\helpers\isPolymorphic;

/**
 * Finds the fields that ask for a treatment (`Field::FILTER`) no projection applies.
 *
 * Such a field raises no error : its value is served as it is stored. The fields of the model are read, those of each
 * skin, the fields nested in them, and those its relations declare.
 *
 * @param Documents $model The model.
 *
 * @return array<string, string> The path of each field (`fields.name`), and the treatment it asks for.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\unknownTreatments;
 *
 * // AQL::FIELDS => [ 'name' => 'uper' , 'born' => Filter::DATETIME ]
 * unknownTreatments( $people ) ; // [ 'fields.name' => 'uper' ]
 * ```
 *
 * @see Filter::PROJECTED
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function unknownTreatments( Documents $model ) :array
{
    $found = [] ;

    $visit = function( mixed $definition , string $path ) use ( &$visit , &$found ) :void
    {
        if ( !is_array( $definition ) ) // the name of another definition of the registry, which is visited there.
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
                $filter = is_array( $options ) ? ( $options[ Field::FILTER ] ?? null ) : $options ;

                if ( is_string( $filter ) && !in_array( $filter , Filter::PROJECTED , true ) )
                {
                    $found[ $place . '.' . $name ] = $filter ;
                }

                $visit( $options , $place . '.' . $name . '.' ) ;
            }
        }

        foreach ( [ AQL::EDGES , AQL::JOINS ] as $registry )
        {
            foreach ( (array) ( $definition[ $registry ] ?? [] ) as $name => $relation )
            {
                $visit( $relation , $path . $registry . '.' . $name . '.' ) ;
            }
        }

        if ( isPolymorphic( $definition ) )
        {
            foreach ( [ ...$definition[ Arango::MAP ] , Arango::FALLBACK => $definition[ Arango::FALLBACK ] ?? null ] as $type => $branch )
            {
                $visit( $branch , $path . $type . '.' ) ;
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
        ''
    ) ;

    return $found ;
}
