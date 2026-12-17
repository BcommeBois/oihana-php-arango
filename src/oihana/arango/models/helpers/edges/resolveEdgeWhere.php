<?php

namespace oihana\arango\models\helpers\edges;

use oihana\arango\db\enums\AQL;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use function oihana\arango\db\helpers\fields\buildWhenCondition;

/**
 * Compiles the condition an edge definition declares on its **edges** — `AQL::EDGE_WHERE` —
 * against the traversed edge, or returns `null` when nothing is declared.
 *
 * `AQL::WHERE` says which **vertices** a relation yields ; `AQL::EDGE_WHERE` says which
 * **edges** it walks through, for the data an edge carries itself. One edge collection
 * may then serve several relations — each one keeps the edges of its own kind :
 *
 * ```php
 * AQL::EDGES =>
 * [
 *     'cover'   => [ AQL::MODEL => 'shops:pictures' , AQL::EDGE_WHERE => [ 'slot' , 'eq' , 'cover'   ] ] ,
 *     'gallery' => [ AQL::MODEL => 'shops:pictures' , AQL::EDGE_WHERE => [ 'slot' , 'eq' , 'gallery' ] ] ,
 * ]
 * ```
 *
 * ```aql
 * ( FOR vertex, edge IN OUTBOUND doc shop_has_picture FILTER edge.slot == 'gallery' RETURN … )
 * ```
 *
 * The grammar is the one of `AQL::WHERE` — `Field::WHEN` —, so a value may hold an
 * `aqlBindRef()`. Both keys go in the same `FILTER`, vertex first. On a ranged relation
 * (`AQL::MAX_DEPTH`) the edge is the last one walked, and the condition filters the output
 * only, as `AQL::WHERE` does.
 *
 * It lives in its own helper because **every reader of a relation reads it the same way** —
 * the projection, the count, the grouping and the filter on the relation —, so a count never
 * announces a number its list contradicts.
 *
 * @param array<array-key, mixed> $definition The edge definition (reads `AQL::EDGE_WHERE`).
 * @param string                  $edgeRef    The AQL variable of the traversed edge.
 *
 * @return string|null The predicate, or null when the definition declares none.
 *
 * @throws UnsupportedOperationException If the condition descriptor is malformed.
 * @throws ValidationException           If a condition attribute name is unsafe.
 *
 * @package oihana\arango\models\helpers\edges
 * @since   1.0.0
 * @author  Marc Alcaraz
 */
function resolveEdgeWhere( array $definition , string $edgeRef ) :?string
{
    $where = $definition[ AQL::EDGE_WHERE ] ?? null ;
    return $where !== null ? buildWhenCondition( $where , $edgeRef ) : null ;
}
