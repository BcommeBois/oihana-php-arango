<?php

namespace tests\oihana\arango\models\helpers\edges;

use DI\Container;

use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\enums\Scope;
use oihana\arango\models\Documents;

use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;
use tests\oihana\arango\models\traits\edges\mocks\MockEdges;

use function oihana\arango\db\binds\aqlBindRef;

/**
 * End-to-end coverage of `AQL::EDGE_WHERE` — the condition a relation reads on its **edges**.
 * One edge collection, `shop_has_picture`, serves two relations of a `shops` model : the cover
 * (one picture) and the gallery (a list), each keeping the edges of its own `slot`. Every case
 * asserts the AQL a real {@see Documents} renders through `buildListQuery()`.
 *
 * @package tests\oihana\arango\models\helpers\edges
 * @author  Marc Alcaraz
 */
final class EdgeWhereOnTheEdgeTest extends TestCase
{
    private Container $container ;

    protected function setUp() :void
    {
        $this->container = new Container() ;
        $this->container->set( LoggerInterface::class , new NullLogger() ) ;
    }

    /**
     * A bind on the edge is referenced by its name, never inlined.
     */
    public function testABindOnTheEdgeIsNeverInlined() :void
    {
        $aql = $this->render( $this->model( gallery: [ AQL::EDGE_WHERE => [ 'slot' , 'in' , aqlBindRef( 'slots' ) ] ] ) ) ;

        $this->assertStringContainsString( 'FILTER edge.slot IN @slots ' , $aql ) ;
        $this->assertStringNotContainsString( "'slots'" , $aql ) ;
    }

    /**
     * The count of a relation reads the edges its list reads : "2 pictures" never sits beside a
     * gallery of one.
     */
    public function testTheCountKeepsTheEdgesTheListKeeps() :void
    {
        $aql = $this->render( $this->model( galleryFilter: Filter::EDGES_COUNT ) ) ;

        $this->assertMatchesRegularExpression( "/LENGTH\\(FOR (\\w+)_v, \\1_e IN OUTBOUND doc shop_has_picture .* FILTER \\1_e\\.slot == 'gallery' RETURN \\1_v\\)/" , $aql ) ;
    }

    /**
     * Each relation keeps the edges of its own kind, though both walk the same collection.
     */
    public function testEachRelationKeepsTheEdgesOfItsOwnKind() :void
    {
        $aql = $this->render( $this->model() ) ;

        $this->assertSame( 2 , substr_count( $aql , 'IN OUTBOUND doc shop_has_picture' ) ) ;
        $this->assertStringContainsString( "FILTER edge.slot == 'cover' " , $aql ) ;
        $this->assertStringContainsString( "FILTER edge.slot == 'gallery' " , $aql ) ;
    }

    /**
     * A relation that keeps its edges visits a vertex once by path, its count too : a picture that is the cover and in
     * the gallery is not lost by the gallery.
     */
    public function testEachRelationVisitsAVertexOnceByPath() :void
    {
        $aql = $this->render( $this->model( galleryFilter: Filter::EDGES_COUNT ) ) ;

        $this->assertSame( 2 , substr_count( $aql , '"uniqueVertices":"path"' ) ) ;
        $this->assertStringNotContainsString( '"uniqueVertices":"global"' , $aql ) ;
    }

    /**
     * The condition on the edge follows the one on the vertex, in the same `FILTER`.
     */
    public function testTheEdgeConditionFollowsTheVertexOne() :void
    {
        $aql = $this->render( $this->model( gallery: [ AQL::WHERE => [ 'visible' , 'eq' , true ] ] ) ) ;

        $this->assertStringContainsString( "FILTER vertex.visible == true && edge.slot == 'gallery' " , $aql ) ;
    }

    /**
     * The gallery keeps its order, read on the edge (`Scope::EDGE`), after the filter.
     */
    public function testTheOrderIsReadOnTheEdgeAfterTheFilter() :void
    {
        $aql = $this->render( $this->model() ) ;

        $this->assertMatchesRegularExpression( "/FILTER edge\\.slot == 'gallery' SORT edge\\.position/" , $aql ) ;
    }

    /**
     * Without the key, the relation is the historical one : no `FILTER` but the one of the vertices that are gone,
     * each vertex visited once.
     */
    public function testWithoutTheKeyTheRelationKeepsEveryEdge() :void
    {
        $aql = $this->render( $this->model( cover: [ AQL::EDGE_WHERE => null ] , gallery: [ AQL::EDGE_WHERE => null ] ) ) ;

        $this->assertSame( 2 , substr_count( $aql , 'FILTER vertex != null' ) ) ;
        $this->assertSame( 2 , substr_count( $aql , 'FILTER' ) ) ;
        $this->assertStringNotContainsString( '"uniqueVertices":"path"' , $aql ) ;
    }

    /**
     * A `shops` model : `cover` (`Filter::EDGE`, one picture) and `gallery` (a list, in the order of
     * the edges) on the same `shop_has_picture` collection.
     *
     * @param array<string, mixed> $cover         Keys merged into the definition of the cover.
     * @param array<string, mixed> $gallery       Keys merged into the definition of the gallery.
     * @param string               $galleryFilter The cardinality marker of the gallery.
     *
     * @return Documents
     */
    private function model( array $cover = [] , array $gallery = [] , string $galleryFilter = Filter::EDGES ) :Documents
    {
        $pictures = new MockDocuments( 'pictures' ) ;
        $pictures->initializeDeleteSignals() ;

        $edges     = new MockEdges( 'shop_has_picture' ) ;
        $edges->to = $pictures ;

        return new Documents( $this->container ,
        [
            AQL::COLLECTION => 'shops' ,
            AQL::LAZY       => false ,
            AQL::FIELDS     =>
            [
                '_key'    => [] ,
                'cover'   => [ Field::FILTER => Filter::EDGE ] ,
                'gallery' => [ Field::FILTER => $galleryFilter ] ,
            ] ,
            AQL::EDGES =>
            [
                'cover' =>
                [
                    AQL::MODEL      => $edges ,
                    AQL::DIRECTION  => Traversal::OUTBOUND ,
                    AQL::EDGE_WHERE => [ 'slot' , 'eq' , 'cover' ] ,
                    ...$cover ,
                ] ,
                'gallery' =>
                [
                    AQL::MODEL      => $edges ,
                    AQL::DIRECTION  => Traversal::OUTBOUND ,
                    AQL::EDGE_WHERE => [ 'slot' , 'eq' , 'gallery' ] ,
                    AQL::SORT       => [ 'position' => Scope::EDGE ] ,
                    ...$gallery ,
                ] ,
            ] ,
        ]) ;
    }

    /**
     * Renders the list query of a model, with the random loop references flattened to `vertex` / `edge`.
     *
     * @param Documents $model The model.
     *
     * @return string
     */
    private function render( Documents $model ) :string
    {
        $binds = [] ;

        return preg_replace
        (
            [ '/vertex_\d+/' , '/edge_\d+/' , '/_([eju])\d+/' ] ,
            [ 'vertex' , 'edge' , '_$1' ] ,
            $model->buildListQuery( [] , $binds )
        ) ?? '' ;
    }
}
