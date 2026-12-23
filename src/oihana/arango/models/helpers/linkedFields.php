<?php

namespace oihana\arango\models\helpers;

use oihana\arango\models\Documents;

use oihana\exceptions\ValidationException;

use function oihana\arango\db\helpers\resolveSkinFields;
use function oihana\arango\models\helpers\permissions\hasLockedField;
use function oihana\arango\models\helpers\permissions\modelProjections;

/**
 * Gives the fields a relation serves of the document it leads to, without those the caller may not read.
 *
 * They are the fields the relation declares for the skin (`AQL::SKIN_FIELDS`, then `AQL::FIELDS`), otherwise those of the
 * related model. Without any for the skin, the relation serves the whole document, unless it holds a field locked to the
 * caller.
 *
 * 🚨 An empty list is not « without any » : a list the permissions empty serves an empty object, never the document.
 *
 * @param array<string,mixed> $definition The definition of the relation.
 * @param Documents           $documents  The model of the related document.
 * @param string|null         $skin       The skin of the relation.
 * @param string|null         $name       The name of the relation, which prefixes the variables of the nested ones.
 * @param array<string,mixed> $init       The request-level init. Reads `Arango::AUTHORIZER`.
 *
 * @return array<array-key,mixed>|null The prepared fields, or `null` for the whole document.
 *
 * @throws ValidationException When a field cannot be prepared.
 *
 * @example
 * ```php
 * // The staff model locks `salary`.
 * linkedFields( [ AQL::FIELDS => [ 'name' => [] , 'salary' => [] ] ] , $staff , null , 'lead' , $init ) ; // name only
 * linkedFields( [ AQL::FIELDS => [ 'salary' => [] ] ] , $staff , null , 'lead' , $init ) ;                // []
 * ```
 *
 * @package oihana\arango\models\helpers
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function linkedFields( array $definition , Documents $documents , ?string $skin = null , ?string $name = null , array $init = [] ) :?array
{
    $declared = resolveSkinFields( $definition , $skin ) ;
    $fields   = $documents->prepareQueryFields( $declared , $skin , $name ) ;

    if ( $fields !== null )
    {
        return authorizeTargetFields( $fields , $documents , $init , declared : $declared !== null ) ;
    }

    return hasLockedField( modelProjections( $documents ) , $init ) ? [] : null ;
}
