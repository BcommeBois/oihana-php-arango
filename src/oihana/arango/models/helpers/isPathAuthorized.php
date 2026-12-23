<?php

namespace oihana\arango\models\helpers;

use function oihana\arango\models\helpers\permissions\isReadAuthorized;

/**
 * Decides whether a *dotted* attribute is allowed for the current request, against **one** field map.
 *
 * It is {@see isReadAuthorized()} on a single projection : the lock is looked up on the attribute the path reads,
 * under whatever name the map serves it, on each of its parents, and in every skin bucket of a structural field. A
 * single locked level denies the whole path — « what you cannot read, you cannot query on ».
 *
 * A locked field **inside** the value does not deny it. A parameter that reads a value goes through
 * {@see isReadAuthorized()}, with every projection of the model.
 *
 * As everywhere, the decision is deferred to {@see isAuthorized()} (OR over the subjects, fail-open when no authorizer
 * is injected), and a path the map does not declare is not gated.
 *
 * @param string                      $path   The dotted attribute path (e.g. `address.city`, `employee[*].salary`).
 * @param array<array-key,mixed>|null $fields The field map, keyed by field name.
 * @param array<array-key,mixed>      $init   The request-level init array. Reads `Arango::AUTHORIZER`.
 *
 * @return bool `true` when every level of the path is authorized, `false` as soon as one level is refused.
 *
 * @example
 * ```php
 * $fields =
 * [
 *     'address' =>
 *     [
 *         Field::FILTER => Filter::DOCUMENT ,
 *         Field::FIELDS => [ 'city' => [ Field::REQUIRES => 'geo:read' ] ] ,
 *     ] ,
 * ] ;
 * isPathAuthorized( 'address.city' , $fields , [ Arango::AUTHORIZER => fn() => false ] ) ; // false
 * isPathAuthorized( 'address.zip'  , $fields , [ Arango::AUTHORIZER => fn() => false ] ) ; // true (undeclared → ungated)
 * ```
 *
 * @package oihana\arango\models\helpers
 * @author  Marc Alcaraz (eKameleon)
 * @since   1.0.0
 */
function isPathAuthorized( string $path , ?array $fields , array $init = [] ) : bool
{
    return $fields === null || isReadAuthorized( $path , [ $fields ] , $init , whole : false ) ;
}
