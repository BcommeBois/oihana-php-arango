<?php

namespace oihana\arango\models\helpers\edges;

use oihana\arango\db\enums\AQL;
use oihana\exceptions\ValidationException;
use org\schema\constants\Schema;

use function oihana\arango\models\helpers\sortRelationVariable;

/**
 * Generates the internal AQL 'SORT' clause for an edge variable subquery.
 *
 * This helper method interprets a flexible sort definition and constructs
 * the appropriate AQL 'SORT' expression.
 *
 * - If $definition is an array: Looks for `AQL::SORT` (property) and `AQL::ORDER` (ASC/DESC)
 * and sorts by the *vertex* property.
 * - If $definition is a string (legacy): Sorts by that string as the property on the *vertex* in ASC order.
 * - `AQL::SORT` may also be a list of properties, or a table `property => Scope` : a property whose
 *   scope is `Scope::EDGE` is sorted on the *edge*.
 * - If $definition is null (or `AQL::SORT` is not set in the array):
 * Sorts by the $defaultProperty (e.g., 'created') on the *edge* in DESC order.
 *
 * @param array<mixed>|string|null $definition       The sort configuration. Typically the `$definition` array from getEdgeVariable.
 * @param string            $vertexRef        The internal AQL vertex variable reference.
 * @param string            $edgeRef          The internal AQL edge variable reference.
 * @param string            $defaultProperty  The fallback property to sort by (default: 'created').
 *
 * @return string The generated AQL 'SORT' clause (e.g., "SORT v_myVar_collectionName.name ASC").
 *
 * @throws ValidationException If the sort definition cannot be read (see {@see sortRelationVariable()}).
 *
 * @example
 * Assume the following constant values for the examples:
 * - AQL::SORT = 'sort'
 * - AQL::ORDER = 'order'
 * - Order::DESC = 'DESC'
 * - Order::ASC = 'ASC'
 * - Schema::CREATED = 'created'
 * - AQL::EDGE_PREFIX = 'e_'
 * - AQL::VERTEX_PREFIX = 'v_'
 *
 * ### Case 1: Default sort (null definition)
 *
 * Sorts by 'created' on the *edge* (e_) in DESC order.
 *
 * ```php
 * echo sortEdgeVariable( null , 'friends_rel');
 * // Output: "SORT e_friends_rel.created DESC"
 * ```
 * ### Case 2: Legacy string sort (string definition)
 *
 * Sorts by 'name' on the *vertex* (v_) in ASC order.
 *
 * ```php
 * echo sortEdgeVariable( 'name' , 'friends_rel');
 * // Output: "SORT v_friends_rel.name ASC"
 * ```
 *
 * ### Case 3: Array definition (DESC)
 *
 * Sorts by 'age' on the *vertex* (v_) in DESC order.
 *
 * ```php
 * $definition =
 * [
 *     AQL::SORT  => 'age',
 *     AQL::ORDER => Order::DESC
 * ];
 * echo sortEdgeVariable( $definition, 'friends_rel' );
 * // Output: "SORT v_friends_rel.age DESC"
 * ```
 *
 * ### Case 4: Array definition (ASC)
 *
 * Sorts by 'lastName' on the *vertex* (v_) in ASC order.
 *
 * ```php
 * $definition = [ AQL::SORT => 'lastName' ]; // AQL::ORDER defaults to ASC
 * echo sortEdgeVariable( $definition , 'friends_rel');
 * // Output: "SORT v_friends_rel.lastName ASC"
 * ```
 *
 * ### Case 5: Several properties, on the edge then on the vertex
 *
 * A string key names a property and its scope ; an integer key a property on the vertex.
 *
 * ```php
 * $definition = [ AQL::SORT => [ 'rank' => Scope::EDGE , 'name' ] ];
 * echo sortEdgeVariable( $definition , 'v_friends' , 'e_friends' );
 * // Output: "SORT e_friends.rank ASC, v_friends.name ASC"
 * ```
 *
 * ###  Case 6: Array definition missing 'sort' key ---
 *
 * Falls back to default sort (Case 1).
 *
 * ```php
 * $def5 = [ AQL::ORDER => Order::DESC ];
 * echo sortEdgeVariable($def5, 'friends_rel');
 * // Output: "SORT e_friends_rel.created DESC"
 * * ```
 *
 */
function sortEdgeVariable
(
    null|array|string $definition ,
    string            $vertexRef       = AQL::VERTEX ,
    string            $edgeRef         = AQL::EDGE ,
    string            $defaultProperty = Schema::CREATED
)
:string
{
    // An explicit sort property targets the vertex, unless its scope names the edge ; the default fallback targets the edge.
    return sortRelationVariable( $definition , $vertexRef , $edgeRef , $defaultProperty , $edgeRef ) ;
}