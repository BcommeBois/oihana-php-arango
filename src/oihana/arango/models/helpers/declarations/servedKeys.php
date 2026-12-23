<?php

namespace oihana\arango\models\helpers\declarations;

use oihana\arango\enums\Field;
use oihana\arango\models\Documents;

/**
 * Lists the keys a model puts in the documents it builds with its class, whatever the skin.
 *
 * The keys come from `AQL::FIELDS` and from each projection of `AQL::SKIN_FIELDS`. A skin the model serves raw
 * (`AQL::RAW_SKINS`) is left out, and so is a field only such skins ask for : their rows go through no class.
 *
 * @param Documents $model The model.
 *
 * @return array<int, string> The keys, each one once.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\servedKeys;
 *
 * servedKeys( $books ) ; // [ '_key' , 'name' , 'author' ]
 * ```
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function servedKeys( Documents $model ) :array
{
    $projections = [ $model->fields , ...array_values( array_diff_key( $model->skinFields , array_flip( $model->rawSkins ) ) ) ] ;

    $keys = [] ;

    foreach ( $projections as $projection )
    {
        foreach ( is_array( $projection ) ? $projection : [] as $key => $options )
        {
            $skins = is_array( $options ) ? (array) ( $options[ Field::SKINS ] ?? [] ) : [] ;

            if ( is_string( $key ) && ( $skins === [] || array_diff( $skins , $model->rawSkins ) !== [] ) )
            {
                $keys[ $key ] = true ;
            }
        }
    }

    return array_map( strval( ... ) , array_keys( $keys ) ) ;
}
