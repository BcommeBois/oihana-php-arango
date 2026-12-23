<?php

namespace oihana\arango\models\helpers\edges;

use oihana\arango\db\enums\AQL;
use oihana\exceptions\UnsupportedOperationException;

use function oihana\arango\db\operations\aqlFilter;
use function oihana\arango\db\operators\notEqual;

/**
 * Leaves out the vertices that are gone : the `FILTER` that follows the traversal of every reader of a relation.
 *
 * Deleting a document does not delete the edges that lead to it, unless they are purged with it. ArangoDB keeps
 * walking such an edge and yields `null` for its vertex : a list answered an empty object, a count counted it, and a
 * single relation — the last edge created — could serve that empty object in place of a document that does exist.
 *
 * It is a `FILTER` of its own, never merged into another one : the conditions of the definition, or of the caller, keep
 * their text and their precedence. The walk itself goes on : on several levels, only the vertex that is gone is left out.
 *
 * The edges themselves are not read here : counting them still counts the ones that lead nowhere.
 *
 * @param string $vertexRef The AQL variable of the traversed vertex.
 *
 * @return string The `FILTER <vertex> != null` operation.
 *
 * @throws UnsupportedOperationException
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\edges\filterVertexExists;
 *
 * filterVertexExists( 'vertex' ) ; // 'FILTER vertex != null'
 * ```
 *
 * @package oihana\arango\models\helpers\edges
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function filterVertexExists( string $vertexRef ) :string
{
    return aqlFilter( notEqual( $vertexRef , AQL::NULL ) ) ;
}
