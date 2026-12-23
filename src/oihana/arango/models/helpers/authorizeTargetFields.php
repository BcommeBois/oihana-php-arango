<?php

namespace oihana\arango\models\helpers;

use oihana\arango\enums\Field;
use oihana\arango\models\Documents;

use function oihana\arango\models\helpers\permissions\authorizeServedFields;
use function oihana\arango\models\helpers\permissions\isSelfAuthorized;
use function oihana\arango\models\helpers\permissions\modelProjections;

/**
 * Re-applies the locks of the **target model** (`Field::REQUIRES`) to the fields a relation serves.
 *
 * The fields a relation declares (`AQL::FIELDS`, `AQL::SKIN_FIELDS`) *replace* those of the target model, with none of
 * its locks. Each one is checked on the attribute it reads, at any depth, against every projection of the model :
 * see {@see authorizeServedFields()}.
 *
 * Without a declaration, the fields are those of the model and already carry their locks. Only an attribute served open
 * under one name and locked under another is left to refuse.
 *
 * `Field::SELF_REQUIRES` keeps a field the model refuses, for the callers the relation names. It lives **only here** :
 * a direct read of the model never passes through this helper.
 *
 * Fail-open and idempotent : without a target model, a lock or an authorizer, the field is kept.
 *
 * @param array<array-key,mixed>|null $fields    The prepared fields of the relation.
 * @param Documents|null              $documents The target model.
 * @param array<array-key,mixed>      $init      The request-level init. Reads `Arango::AUTHORIZER`.
 * @param bool                        $declared  Whether the relation declares these fields, or takes those of the model.
 *
 * @return array<array-key,mixed>|null The fields, without those the target model refuses.
 *
 * @author  Marc Alcaraz (eKameleon)
 * @package oihana\arango\models\helpers
 */
function authorizeTargetFields( ?array $fields , ?Documents $documents , array $init = [] , bool $declared = true ) : ?array
{
    if ( !is_array( $fields ) || $fields === [] || !( $documents instanceof Documents ) )
    {
        return $fields ;
    }

    if ( $declared )
    {
        return authorizeServedFields( $fields , modelProjections( $documents ) , $init ) ;
    }

    return array_filter
    (
        $fields ,
        static function( mixed $options , int|string $key ) use ( $documents , $init ) :bool
        {
            $options = is_array( $options ) ? $options : [] ;

            return isPathAuthorized( (string) ( $options[ Field::NAME ] ?? $key ) , $documents->fields , $init )
                || isSelfAuthorized( $options , $init ) ;
        } ,
        ARRAY_FILTER_USE_BOTH
    ) ;
}
