<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Field;

use function oihana\arango\models\helpers\isAuthorized;

/**
 * Whether the caller holds the right a relation gives on its own (`Field::SELF_REQUIRES`).
 *
 * It is an affirmative grant : without a subject the answer is `false`. An empty or malformed value never borrows the
 * « no subject → allowed » of {@see isAuthorized()}, which would reopen what the related model locks.
 *
 * @param array<array-key,mixed> $definition The definition of a field, or of a relation.
 * @param array<array-key,mixed> $init       The request-level init. Reads `Arango::AUTHORIZER`.
 *
 * @return bool
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\isSelfAuthorized;
 *
 * isSelfAuthorized( [ Field::SELF_REQUIRES => 'people:self' ] , $init ) ; // true for a caller who holds people:self
 * isSelfAuthorized( [ Field::SELF_REQUIRES => [] ] , $init ) ;            // false
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function isSelfAuthorized( array $definition , array $init = [] ) :bool
{
    $subjects = array_filter( (array) ( $definition[ Field::SELF_REQUIRES ] ?? [] ) , 'is_string' ) ;

    return $subjects !== [] && isAuthorized( [ Field::REQUIRES => array_values( $subjects ) ] , $init ) ;
}
