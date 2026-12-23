<?php

namespace tests\oihana\arango\models\helpers\edges;

use UnexpectedValueException;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;

use PHPUnit\Framework\TestCase;

use tests\oihana\arango\models\traits\edges\mocks\MockEdges;

use function oihana\arango\db\binds\aqlBindRef;
use function oihana\arango\models\helpers\edges\buildPolymorphicEdgeVariable;

/**
 * Coverage for {@see buildPolymorphicEdgeVariable()} — builds a
 * `LET name = APPEND( ( FOR … ) , ( FOR … ) )` polymorphic edge whose traversed
 * collection is chosen by a discriminator field of the start vertex.
 *
 * The vertex / edge loop refs are random (`vertex_<n>` / `edge_<n>`), normalized
 * to `vertex` / `edge` before the exact assertions.
 *
 * @package tests\oihana\arango\models\helpers\edges
 * @author  Marc Alcaraz
 */
final class BuildPolymorphicEdgeVariableTest extends TestCase
{
    private const string OPTIONS = 'OPTIONS {"order":"bfs","uniqueVertices":"global"}' ;

    public function testThrowsWhenNameIsEmpty() :void
    {
        $this->expectException( UnexpectedValueException::class ) ;

        buildPolymorphicEdgeVariable( '' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           => [ 'w' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) ] ] ,
        ]) ;
    }

    public function testThrowsWhenMapMissingOrEmpty() :void
    {
        $this->expectException( UnexpectedValueException::class ) ;

        buildPolymorphicEdgeVariable( 'area' , [ Arango::DISCRIMINATOR => 'kind' , Arango::MAP => [] ] ) ;
    }

    public function testThrowsWhenDiscriminatorMissing() :void
    {
        $this->expectException( UnexpectedValueException::class ) ;

        buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::MAP => [ 'w' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) ] ] ,
        ]) ;
    }

    public function testThrowsWhenBranchIsNotAnArray() :void
    {
        $this->expectException( UnexpectedValueException::class ) ;

        buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           => [ 'w' => 'not-a-branch' ] ,
        ]) ;
    }

    public function testTwoBranchesBuildAppendWithGuards() :void
    {
        $result = $this->normalize( buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           =>
            [
                'warehouse' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) , Arango::PROPERTY => 'name' ] ,
                'company'   => [ AQL::MODEL => new MockEdges( 'company_edges'   ) , Arango::PROPERTY => 'name' ] ,
            ] ,
        ]) ) ;

        $this->assertSame
        (
            'LET area = APPEND(' .
            '(FOR vertex, edge IN OUTBOUND doc warehouse_edges ' . self::OPTIONS . ' FILTER vertex != null ' .
            'FILTER doc.kind == "warehouse" SORT edge.created DESC RETURN vertex.name),' .
            '(FOR vertex, edge IN OUTBOUND doc company_edges ' . self::OPTIONS . ' FILTER vertex != null ' .
            'FILTER doc.kind == "company" SORT edge.created DESC RETURN vertex.name))' ,
            $result
        ) ;
    }

    public function testSingleBranchHasNoAppend() :void
    {
        $result = $this->normalize( buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           => [ 'warehouse' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) , Arango::PROPERTY => 'name' ] ] ,
        ]) ) ;

        $this->assertSame
        (
            'LET area = (FOR vertex, edge IN OUTBOUND doc warehouse_edges ' . self::OPTIONS . ' FILTER vertex != null ' .
            'FILTER doc.kind == "warehouse" SORT edge.created DESC RETURN vertex.name)' ,
            $result
        ) ;
    }

    public function testUniqueOverridesTheVariableName() :void
    {
        $result = $this->normalize( buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::UNIQUE        => 'zone' ,
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           => [ 'warehouse' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) , Arango::PROPERTY => 'name' ] ] ,
        ]) ) ;

        $this->assertStringStartsWith( 'LET zone = ' , $result ) ;
    }

    public function testSourceMovesTheTraversalStartWhileDiscriminatorStaysOnTheParent() :void
    {
        // Arango::SOURCE moves the traversal start vertex to doc.selector.providerId,
        // but the discriminator guard STAYS resolved on the parent document (doc.kind).
        $result = $this->normalize( buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::SOURCE        => 'selector.providerId' ,
            Arango::MAP           =>
            [
                'warehouse' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) , Arango::PROPERTY => 'name' ] ,
                'company'   => [ AQL::MODEL => new MockEdges( 'company_edges'   ) , Arango::PROPERTY => 'name' ] ,
            ] ,
        ]) ) ;

        $this->assertSame
        (
            'LET area = APPEND(' .
            '(FOR vertex, edge IN OUTBOUND doc.selector.providerId warehouse_edges ' . self::OPTIONS . ' FILTER vertex != null ' .
            'FILTER doc.kind == "warehouse" SORT edge.created DESC RETURN vertex.name),' .
            '(FOR vertex, edge IN OUTBOUND doc.selector.providerId company_edges ' . self::OPTIONS . ' FILTER vertex != null ' .
            'FILTER doc.kind == "company" SORT edge.created DESC RETURN vertex.name))' ,
            $result
        ) ;
    }

    public function testDirectionCanVaryPerBranch() :void
    {
        $result = $this->normalize( buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           =>
            [
                'warehouse' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) , Arango::PROPERTY => 'name' ] ,
                'company'   => [ AQL::MODEL => new MockEdges( 'company_edges' ) , AQL::DIRECTION => Traversal::INBOUND , Arango::PROPERTY => 'name' ] ,
            ] ,
        ]) ) ;

        $this->assertStringContainsString( 'IN OUTBOUND doc warehouse_edges' , $result ) ;
        $this->assertStringContainsString( 'IN INBOUND doc company_edges'    , $result ) ;
    }

    public function testStartVertexIsHonoredInTheGuardAndTraversal() :void
    {
        $result = $this->normalize( buildPolymorphicEdgeVariable
        (
            'area' ,
            [
                Arango::DISCRIMINATOR => 'selector.kind' ,
                Arango::MAP           => [ 'warehouse' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) , Arango::PROPERTY => 'name' ] ] ,
            ] ,
            'parent'
        ) ) ;

        $this->assertStringContainsString( 'IN OUTBOUND parent warehouse_edges' , $result ) ;
        $this->assertStringContainsString( 'FILTER parent.selector.kind == "warehouse"' , $result ) ;
    }

    // ---- per-branch gating + fallback (lot 2, via the shared assembler) --

    public function testDeniedBranchIsDroppedFromAppend() :void
    {
        $result = $this->normalize( buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           =>
            [
                'warehouse' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) , AQL::REQUIRES => 'warehouse:read' , Arango::PROPERTY => 'name' ] ,
                'company'   => [ AQL::MODEL => new MockEdges( 'company_edges'   ) , Arango::PROPERTY => 'name' ] ,
            ] ,
        ] , AQL::DOC , null , [ Arango::AUTHORIZER => fn( string $s ) => $s !== 'warehouse:read' ] ) ) ;

        $this->assertSame
        (
            'LET area = (FOR vertex, edge IN OUTBOUND doc company_edges ' . self::OPTIONS . ' FILTER vertex != null ' .
            'FILTER doc.kind == "company" SORT edge.created DESC RETURN vertex.name)' ,
            $result
        ) ;
    }

    public function testAllBranchesDeniedEmitsEmptyArray() :void
    {
        $result = buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           =>
            [
                'warehouse' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) , AQL::REQUIRES => 'x' ] ,
                'company'   => [ AQL::MODEL => new MockEdges( 'company_edges'   ) , AQL::REQUIRES => 'y' ] ,
            ] ,
        ] , AQL::DOC , null , [ Arango::AUTHORIZER => fn() => false ] ) ;

        $this->assertSame( 'LET area = []' , $result ) ;
    }

    public function testFallbackBranchIsGuardedByNotInKnownTypes() :void
    {
        $result = $this->normalize( buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           =>
            [
                'warehouse' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) , Arango::PROPERTY => 'name' ] ,
                'company'   => [ AQL::MODEL => new MockEdges( 'company_edges'   ) , Arango::PROPERTY => 'name' ] ,
            ] ,
            Arango::FALLBACK      => [ AQL::MODEL => new MockEdges( 'region_edges' ) , Arango::PROPERTY => 'name' ] ,
        ]) ) ;

        $this->assertStringContainsString( 'IN OUTBOUND doc region_edges' , $result ) ;
        $this->assertStringContainsString( 'FILTER doc.kind NOT IN ["warehouse","company"]' , $result ) ;
    }

    public function testFallbackBranchDeniedIsDropped() :void
    {
        $result = $this->normalize( buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           => [ 'warehouse' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) , Arango::PROPERTY => 'name' ] ] ,
            Arango::FALLBACK      => [ AQL::MODEL => new MockEdges( 'region_edges' ) , AQL::REQUIRES => 'region:read' , Arango::PROPERTY => 'name' ] ,
        ] , AQL::DOC , null , [ Arango::AUTHORIZER => fn() => false ] ) ) ;

        $this->assertStringNotContainsString( 'region_edges' , $result ) ;
        $this->assertStringContainsString( 'IN OUTBOUND doc warehouse_edges' , $result ) ;
    }

    public function testThrowsWhenFallbackIsNotAnArray() :void
    {
        $this->expectException( UnexpectedValueException::class ) ;

        buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           => [ 'warehouse' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) , Arango::PROPERTY => 'name' ] ] ,
            Arango::FALLBACK      => 'not-a-branch' ,
        ]) ;
    }

    // ------------------------------------------------------------------ AQL::WHERE (per branch, on top of the guard)

    /**
     * `AQL::WHERE` is declared PER BRANCH — each branch traverses a different
     * collection, so the masked set differs per branch — and lands in the same
     * `FILTER` as the discriminator guard, **after** it. The guard must survive:
     * lose it and every branch of the `APPEND` yields rows at once.
     */
    public function testWhereCumulatesWithTheBranchGuard() :void
    {
        $result = $this->normalize( buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           =>
            [
                'warehouse' =>
                [
                    AQL::MODEL       => new MockEdges( 'warehouse_edges' ) ,
                    Arango::PROPERTY => 'name' ,
                    AQL::WHERE       => [ 'id' , 'nin' , aqlBindRef( 'hiddenWarehouses' ) ] ,
                ] ,
                'company' =>
                [
                    AQL::MODEL       => new MockEdges( 'company_edges' ) ,
                    Arango::PROPERTY => 'name' ,
                    AQL::WHERE       => [ 'status' , 'active' ] ,
                ] ,
            ] ,
        ]) ) ;

        $this->assertSame
        (
            'LET area = APPEND(' .
            '(FOR vertex, edge IN OUTBOUND doc warehouse_edges ' . self::OPTIONS . ' FILTER vertex != null ' .
            'FILTER doc.kind == "warehouse" && vertex.id NOT IN @hiddenWarehouses ' .
            'SORT edge.created DESC RETURN vertex.name),' .
            '(FOR vertex, edge IN OUTBOUND doc company_edges ' . self::OPTIONS . ' FILTER vertex != null ' .
            'FILTER doc.kind == "company" && ' . "vertex.status == 'active' " .
            'SORT edge.created DESC RETURN vertex.name))' ,
            $result
        ) ;
    }

    /** A branch without the key keeps its bare guard while its sibling is restricted. */
    public function testWhereOnOneBranchLeavesTheOtherUntouched() :void
    {
        $result = $this->normalize( buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           =>
            [
                'warehouse' =>
                [
                    AQL::MODEL       => new MockEdges( 'warehouse_edges' ) ,
                    Arango::PROPERTY => 'name' ,
                    AQL::WHERE       => [ 'status' , 'active' ] ,
                ] ,
                'company' => [ AQL::MODEL => new MockEdges( 'company_edges' ) , Arango::PROPERTY => 'name' ] ,
            ] ,
        ]) ) ;

        $this->assertStringContainsString( 'FILTER doc.kind == "warehouse" && ' . "vertex.status == 'active' " , $result ) ;
        $this->assertStringContainsString( 'FILTER doc.kind == "company" SORT' , $result ) ;
    }

    /** The `Arango::FALLBACK` branch is a definition too, so it can be restricted as well. */
    public function testWhereAppliesToTheFallbackBranch() :void
    {
        $result = $this->normalize( buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           => [ 'warehouse' => [ AQL::MODEL => new MockEdges( 'warehouse_edges' ) , Arango::PROPERTY => 'name' ] ] ,
            Arango::FALLBACK      =>
            [
                AQL::MODEL       => new MockEdges( 'other_edges' ) ,
                Arango::PROPERTY => 'name' ,
                AQL::WHERE       => [ 'id' , 'nin' , aqlBindRef( 'hidden' ) ] ,
            ] ,
        ]) ) ;

        $this->assertStringContainsString
        (
            'FILTER doc.kind NOT IN ["warehouse"] && vertex.id NOT IN @hidden ' ,
            $result
        ) ;
    }

    /**
     * A branch may be ranged and prune its masked descent, while the discriminator
     * guard keeps its place in the `FILTER`. The two clauses sit in distinct slots —
     * `PRUNE` before the `OPTIONS`, the guard after — so neither can shadow the other.
     */
    public function testPruneComposesWithTheBranchGuardOnARangedBranch() :void
    {
        $result = $this->normalize( buildPolymorphicEdgeVariable( 'area' ,
        [
            Arango::DISCRIMINATOR => 'kind' ,
            Arango::MAP           =>
            [
                'warehouse' =>
                [
                    AQL::MODEL       => new MockEdges( 'warehouse_edges' ) ,
                    Arango::PROPERTY => 'name' ,
                    AQL::MAX_DEPTH   => 3 ,
                    AQL::WHERE       => [ 'id' , 'nin' , aqlBindRef( 'hidden' ) ] ,
                    AQL::PRUNE       => true ,
                ] ,
            ] ,
        ]) ) ;

        $this->assertSame
        (
            'LET area = (FOR vertex, edge IN 1..3 OUTBOUND doc warehouse_edges ' .
            'PRUNE !(vertex.id NOT IN @hidden) ' . self::OPTIONS . ' FILTER vertex != null ' .
            'FILTER doc.kind == "warehouse" && vertex.id NOT IN @hidden ' .
            'SORT edge.created DESC RETURN vertex.name)' ,
            $result
        ) ;
    }

    /**
     * Normalizes the random `vertex_<n>` / `edge_<n>` loop refs to stable tokens.
     *
     * @param string $aql
     *
     * @return string
     */
    private function normalize( string $aql ) :string
    {
        return preg_replace( [ '/vertex_\d+/' , '/edge_\d+/' ] , [ 'vertex' , 'edge' ] , $aql ) ;
    }
}
