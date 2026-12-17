<?php

namespace tests\oihana\arango\models\helpers\edges;

use PHPUnit\Framework\TestCase;

use oihana\arango\db\enums\options\TraversalOption;
use oihana\arango\db\enums\options\TraversalOrder;
use oihana\arango\db\enums\options\TraversalUniqueVertices;

use function oihana\arango\models\helpers\edges\edgeTraversalOptions;

/**
 * The traversal options every reader of a relation walks with — {@see edgeTraversalOptions()} : each vertex visited
 * once globally, unless the relation keeps the edges of one kind (`AQL::EDGE_WHERE`).
 *
 * @package tests\oihana\arango\models\helpers\edges
 * @author  Marc Alcaraz
 */
final class EdgeTraversalOptionsTest extends TestCase
{
    /**
     * A relation that keeps the edges of one kind visits a vertex once by path : the edge of the kind kept is never
     * hidden behind an edge of another kind to the same vertex.
     */
    public function testARelationThatKeepsItsEdgesVisitsEachPath() :void
    {
        $this->assertSame
        (
            [
                TraversalOption::ORDER           => TraversalOrder::BFS ,
                TraversalOption::UNIQUE_VERTICES => TraversalUniqueVertices::PATH ,
            ] ,
            edgeTraversalOptions( true )
        ) ;
    }

    /**
     * By default, breadth-first and each vertex visited once globally.
     */
    public function testByDefaultEachVertexIsVisitedOnce() :void
    {
        $this->assertSame
        (
            [
                TraversalOption::ORDER           => TraversalOrder::BFS ,
                TraversalOption::UNIQUE_VERTICES => TraversalUniqueVertices::GLOBAL ,
            ] ,
            edgeTraversalOptions()
        ) ;
    }

    /**
     * Saying the relation keeps no edge of its own kind is the default.
     */
    public function testWithoutAnEdgeConditionTheOptionsAreTheDefault() :void
    {
        $this->assertSame( edgeTraversalOptions() , edgeTraversalOptions( false ) ) ;
    }
}
