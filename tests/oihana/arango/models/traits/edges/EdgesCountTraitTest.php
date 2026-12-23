<?php

namespace tests\oihana\arango\models\traits\edges;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Logic;
use oihana\arango\db\enums\Traversal;
use oihana\arango\db\results\BrokenEdges;

use PHPUnit\Framework\TestCase;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;
use tests\oihana\arango\models\traits\edges\mocks\MockEdges;

/**
 * Tier-2 coverage for {@see \oihana\arango\models\traits\edges\EdgesCountTrait}:
 * the `_from`/`_to` filtered countEdges() and the directional vertex-traversal
 * counters (countVertices + the Any/Inbound/Outbound wrappers).
 */
final class EdgesCountTraitTest extends TestCase
{
    /**
     * Replaces the random `edgeCollection_<hex>` bind name with a stable token.
     *
     * @param string $query The query to normalise.
     *
     * @return string The normalised query.
     */
    private function normalize( string $query ) :string
    {
        return preg_replace( '/edgeCollection_[0-9a-f]+/' , 'edgeCollection_X' , $query ) ;
    }
    public function testCountBrokenEdgesReadsBothEndsOfEachEdge() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->firstResult = (object) [ 'broken' => 3 , 'from' => 1 , 'to' => 2 , 'total' => 9 ] ;

        $this->assertEquals( new BrokenEdges( 3 , 1 , 2 , 9 ) , $edges->countBrokenEdges() ) ;
        $this->assertSame
        (
            'FOR edge IN @@collection'
            . ' LET noFrom = DOCUMENT(edge._from) == null LET noTo = DOCUMENT(edge._to) == null'
            . ' COLLECT AGGREGATE broken = SUM(noFrom || noTo ? 1 : 0), from = SUM(noFrom ? 1 : 0), to = SUM(noTo ? 1 : 0), total = LENGTH(1)'
            . ' RETURN {broken, from, to, total}' ,
            $edges->lastQuery ,
        ) ;
        $this->assertSame( [ '@collection' => 'follows' ] , $edges->lastBinds ) ;
    }

    /**
     * The server answers `null` for the sum of nothing.
     */
    public function testCountBrokenEdgesOfAnEmptyCollection() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->firstResult = [ 'broken' => null , 'from' => null , 'to' => null , 'total' => 0 ] ;

        $this->assertEquals( new BrokenEdges() , $edges->countBrokenEdges() ) ;
    }

    public function testCountEdgesWithFromAndTo() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->firstResult = 7 ;

        $this->assertSame( 7 , $edges->countEdges( 'users/1' , 'roles/2' ) ) ;
        $this->assertSame
        (
            'RETURN LENGTH(FOR doc IN @@collection FILTER doc._from == @from && doc._to == @to RETURN 1)' ,
            $edges->lastQuery ,
        ) ;
    }

    /**
     * The condition of the caller holds for both ends : without parentheses, the second one would escape it.
     */
    public function testCountEdgesOfEitherEndKeepsTheCondition() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->firstResult = 0 ;

        $edges->countEdges( 'users/1' , 'roles/2' , [ AQL::OPERATOR => Logic::OR , AQL::FILTER => [ 'doc.kind == 1' ] ] ) ;

        $this->assertSame
        (
            'RETURN LENGTH(FOR doc IN @@collection FILTER doc.kind == 1 && (doc._from == @from || doc._to == @to) RETURN 1)' ,
            $edges->lastQuery ,
        ) ;
    }

    /**
     * A caller predicate joins the vertex equalities, the way `deleteEdge()`
     * assembles its own `FILTER` — so a count (and the `existEdge()` it backs) can
     * be narrowed by the same init as the deletion it gates, and the two agree on
     * what exists. Dropping it also left `AQL::BINDS` declared but unused, which
     * the server refuses outright: measured live as
     * `bind parameter '__scope' was not declared in the query`.
     */
    public function testCountEdgesInlinesTheCallerFilterWithItsBinds() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->firstResult = 0 ;

        $edges->countEdges( 'users/1' , 'roles/2' ,
        [
            AQL::FILTER => [ 'doc.__scope == @__scope' ] ,
            AQL::BINDS  => [ '__scope' => 'visible' ] ,
        ]) ;

        $this->assertSame
        (
            'RETURN LENGTH(FOR doc IN @@collection FILTER doc.__scope == @__scope && doc._from == @from && doc._to == @to RETURN 1)' ,
            $edges->lastQuery ,
        ) ;

        $this->assertSame( 'visible' , $edges->lastBinds[ '__scope' ] ?? null ) ;
    }

    public function testCountEdgesFromOnly() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->firstResult = 3 ;

        $this->assertSame( 3 , $edges->countEdges( 'users/1' ) ) ;
        $this->assertSame
        (
            'RETURN LENGTH(FOR doc IN @@collection FILTER doc._from == @from RETURN 1)' ,
            $edges->lastQuery ,
        ) ;
    }

    public function testCountVerticesBuildsDirectionalTraversalCount() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->firstResult = 4 ;

        $this->assertSame( 4 , $edges->countVertices( Traversal::INBOUND , 'roles/2' ) ) ;
        $this->assertSame
        (
            'FOR vertex IN INBOUND @startVertex @@edgeCollection_X FILTER vertex != null COLLECT WITH COUNT INTO length RETURN length' ,
            $this->normalize( $edges->lastQuery ) ,
        ) ;
        $this->assertSame( 'roles/2' , $edges->lastBinds[ 'startVertex' ] ) ;
    }

    public function testCountInboundVerticesUsesInboundDirection() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->firstResult = 2 ;

        $this->assertSame( 2 , $edges->countInboundVertices( 'roles/2' ) ) ;
        $this->assertStringContainsString( 'IN INBOUND @startVertex' , $edges->lastQuery ) ;
    }

    public function testCountOutboundVerticesUsesOutboundDirection() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->firstResult = 5 ;

        $this->assertSame( 5 , $edges->countOutboundVertices( 'users/1' ) ) ;
        $this->assertStringContainsString( 'IN OUTBOUND @startVertex' , $edges->lastQuery ) ;
    }

    public function testCountAnyVerticesUsesAnyDirection() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->firstResult = 9 ;

        $this->assertSame( 9 , $edges->countAnyVertices( 'users/1' ) ) ;
        $this->assertStringContainsString( 'IN ANY @startVertex' , $edges->lastQuery ) ;
    }

    // ---------- WITH clause (anonymous traversal counts, cluster-safe)

    public function testCountVerticesPrependsWithFromCollectionInbound() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->from = ( new MockDocuments( 'users' ) )->initializeDeleteSignals() ;
        $edges->to   = ( new MockDocuments( 'roles' ) )->initializeDeleteSignals() ;
        $edges->firstResult = 4 ;

        $this->assertSame( 4 , $edges->countVertices( Traversal::INBOUND , 'roles/2' ) ) ;
        $this->assertSame
        (
            'WITH users FOR vertex IN INBOUND @startVertex @@edgeCollection_X FILTER vertex != null COLLECT WITH COUNT INTO length RETURN length' ,
            $this->normalize( $edges->lastQuery ) ,
        ) ;
    }

    public function testCountVerticesPrependsWithToCollectionOutbound() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->from = ( new MockDocuments( 'users' ) )->initializeDeleteSignals() ;
        $edges->to   = ( new MockDocuments( 'roles' ) )->initializeDeleteSignals() ;
        $edges->firstResult = 5 ;

        $edges->countVertices( Traversal::OUTBOUND , 'users/1' ) ;
        $this->assertStringStartsWith
        (
            'WITH roles FOR vertex IN OUTBOUND @startVertex' ,
            $this->normalize( $edges->lastQuery ) ,
        ) ;
    }

    public function testCountVerticesPrependsWithBothCollectionsAny() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->from = ( new MockDocuments( 'users' ) )->initializeDeleteSignals() ;
        $edges->to   = ( new MockDocuments( 'roles' ) )->initializeDeleteSignals() ;
        $edges->firstResult = 9 ;

        $edges->countVertices( Traversal::ANY , 'users/1' ) ;
        $this->assertStringStartsWith
        (
            'WITH users, roles FOR vertex IN ANY @startVertex' ,
            $this->normalize( $edges->lastQuery ) ,
        ) ;
    }

    public function testCountVerticesWithNamedGraphOmitsWith() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->from = ( new MockDocuments( 'users' ) )->initializeDeleteSignals() ;
        $edges->to   = ( new MockDocuments( 'roles' ) )->initializeDeleteSignals() ;
        $edges->firstResult = 1 ;

        $edges->countVertices( Traversal::OUTBOUND , 'users/1' , [ AQL::GRAPH => 'social' ] ) ;
        $this->assertStringStartsWith( 'FOR vertex IN OUTBOUND @startVertex' , $edges->lastQuery ) ;
    }

    public function testCountVerticesExplicitWithOverridesDerivation() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->firstResult = 1 ;

        $edges->countVertices( Traversal::OUTBOUND , 'users/1' , [ AQL::WITH => [ 'alpha' , 'beta' ] ] ) ;
        $this->assertStringStartsWith
        (
            'WITH alpha, beta FOR vertex IN OUTBOUND @startVertex' ,
            $this->normalize( $edges->lastQuery ) ,
        ) ;
    }

    public function testCountVerticesWithoutVertexModelsOmitsWith() :void
    {
        $edges = new MockEdges( 'follows' ) ; // from / to stay null
        $edges->firstResult = 1 ;

        $edges->countVertices( Traversal::INBOUND , 'roles/2' ) ;
        $this->assertStringStartsWith( 'FOR vertex IN INBOUND @startVertex' , $edges->lastQuery ) ;
    }
}
