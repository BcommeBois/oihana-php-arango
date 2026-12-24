<?php

namespace oihana\arango\models\helpers\declarations;

use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;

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

    walkDeclarations( $model , function( string $path , mixed $options ) use ( &$found ) :void
    {
        $filter = is_array( $options ) ? ( $options[ Field::FILTER ] ?? null ) : $options ;

        if ( is_string( $filter ) && !in_array( $filter , Filter::PROJECTED , true ) )
        {
            $found[ $path ] = $filter ;
        }
    }) ;

    return $found ;
}
