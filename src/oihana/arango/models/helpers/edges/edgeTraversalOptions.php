<?php

namespace oihana\arango\models\helpers\edges;

use oihana\arango\db\enums\options\TraversalOption;
use oihana\arango\db\enums\options\TraversalOrder;
use oihana\arango\db\enums\options\TraversalUniqueVertices;

/**
 * The traversal options every edge relation is walked with — breadth-first, and each
 * vertex visited **once globally**.
 *
 * `uniqueVertices: global` is not cosmetic, it decides *how many* rows come back. Two
 * shapes make a vertex reachable more than once: a **diamond** (`a → b → d` plus
 * `a → c → d`) and a plainly **duplicated edge** (`a → c` created twice). ArangoDB's
 * default (`uniqueVertices: none`) yields such a vertex once per path.
 *
 * The list always passed these options; the count passed none — so the two disagreed
 * on the same data, measured live on the shapes above:
 *
 * | Declaration | List | Count, before |
 * |---|---|---|
 * | depth 1, one duplicated edge | `[ b , c ]` → 2 | **3** |
 * | `1..5` over the diamond      | `[ b , c , d ]` → 3 | **6** |
 *
 * Both builders now read the options here, so a count can no longer over-count rows
 * the list de-duplicated.
 *
 * A relation that keeps the edges of one kind (`AQL::EDGE_WHERE`) is walked with
 * `uniqueVertices: path` instead. Its condition is read on the edge **after** the
 * traversal : visited once globally, a vertex joined by two edges of different kinds
 * comes through the first one only, and is lost when that one is not of the kind kept.
 * With `path`, each edge that passes the condition gives its row — and two identical
 * edges that both pass it give the vertex twice.
 *
 * | Declaration | `global` | `path` |
 * |---|---|---|
 * | `c` joined by `cover` and `photos`, `EDGE_WHERE photos` | `[]` or `[ c ]`, by the order of the walk | `[ c ]` |
 *
 * @param bool $edgeWhere Whether the relation declares `AQL::EDGE_WHERE`.
 *
 * @return array The `AQL::OPTIONS` payload of an edge traversal.
 *
 * @package oihana\arango\models\helpers\edges
 * @since   1.0.0
 * @author  Marc Alcaraz
 */
function edgeTraversalOptions( bool $edgeWhere = false ) :array
{
    return
    [
        TraversalOption::ORDER           => TraversalOrder::BFS ,
        TraversalOption::UNIQUE_VERTICES => $edgeWhere ? TraversalUniqueVertices::PATH : TraversalUniqueVertices::GLOBAL ,
    ] ;
}
