<?php

namespace oihana\arango\models\helpers\declarations;

use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;

/**
 * Finds the fields whose `Field::ALTERS` is not read, because they ask for a treatment (`Field::FILTER`) : a relation, a
 * sub-document, a date, …
 *
 * `Field::ALTERS` transforms a plain field inside the query. Beside a treatment, it raises no error, and the value is served
 * without it. To transform that value in PHP, once the document is read, name the field in `AQL::ALTERS`, at the root of the
 * model. A treatment that does not exist is left to {@see unknownTreatments()}.
 *
 * The fields of the model are read, those of each skin, the fields nested in them, and those its relations declare.
 *
 * @param Documents $model The model.
 *
 * @return array<string, string> The path of each field (`fields.roles`), and the treatment it asks for.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\ignoredAlters;
 *
 * // AQL::FIELDS =>
 * // [
 * //     'name'  => [ Field::ALTERS => 'upper' ] ,
 * //     'roles' => [ Field::FILTER => Filter::EDGES , Field::ALTERS => 'upper' ] ,
 * // ]
 * ignoredAlters( $users ) ; // [ 'fields.roles' => 'edges' ]
 * ```
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function ignoredAlters( Documents $model ) :array
{
    $found = [] ;

    walkDeclarations( $model , function( string $path , mixed $options ) use ( &$found ) :void
    {
        if ( !is_array( $options ) || !isset( $options[ Field::ALTERS ] ) )
        {
            return ;
        }

        $filter = $options[ Field::FILTER ] ?? null ;

        if ( is_string( $filter ) && in_array( $filter , Filter::PROJECTED , true ) )
        {
            $found[ $path ] = $filter ;
        }
    }) ;

    return $found ;
}
