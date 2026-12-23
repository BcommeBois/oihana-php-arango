<?php

namespace tests\oihana\arango\models\traits\edges;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Hydration;
use oihana\arango\db\enums\Traversal;
use oihana\arango\models\traits\edges\EdgesGetTrait;
use oihana\models\enums\Alter;

use org\schema\DefinedTerm;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use tests\oihana\arango\db\mocks\MockHydratedThing;
use tests\oihana\arango\db\mocks\MockNestedAmount;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;
use tests\oihana\arango\models\traits\edges\mocks\VertexReadEdges;
use tests\oihana\arango\models\traits\edges\mocks\VertexReadFacade;

/**
 * A vertex read through an edge is a document of **its own** model : its schema, its hydration mode and its alters apply,
 * never those of the edge ({@see EdgesGetTrait::getVertices()}).
 *
 * The edge of these tests declares all three, each one visible on the vertex if it leaked : a schema without the
 * `amount`, an alter that marks the name.
 */
final class EdgesVertexReadTest extends TestCase
{
    /**
     * The row every read answers.
     */
    private const array ROW = [ '_key' => '1' , 'name' => 'Pine' , 'amount' => [ 'value' => 12.5 , 'currency' => 'EUR' ] ] ;

    /**
     * An edge whose own schema and alters must stay on the edges, between two models that declare nothing.
     */
    private function edges( ?VertexReadFacade $facade = null ) :VertexReadEdges
    {
        $edges = new VertexReadEdges( $facade ?? new VertexReadFacade( [ self::ROW , self::ROW ] ) ) ;

        $edges->alters = [ 'name' => [ Alter::VALUE , 'altered by the edge' ] ] ;
        $edges->schema = DefinedTerm::class ;
        $edges->from   = $this->model( 'users'  ) ;
        $edges->to     = $this->model( 'groups' ) ;

        return $edges ;
    }

    private function model( string $collection ) :MockDocuments
    {
        $model = new MockDocuments( $collection )->initializeDeleteSignals() ;
        $model->schema = null ;

        return $model ;
    }

    public function testAVertexIsAlteredByItsOwnModel() :void
    {
        $edges = $this->edges() ;
        $edges->to->alters = [ 'name' => [ Alter::VALUE , 'altered by the group' ] ] ;

        $this->assertSame( [ 'altered by the group' , 'altered by the group' ] , array_column( $edges->getOutboundVertices( 'users/1' ) , 'name' ) ) ;
        $this->assertSame( 'altered by the group' , $edges->getFirstOutboundVertex( 'users/1' )->name ) ;
    }

    public function testInboundReadsTheModelOfTheOtherEnd() :void
    {
        $edges = $this->edges() ;
        $edges->from->alters = [ 'name' => [ Alter::VALUE , 'altered by the user' ] ] ;

        $this->assertSame( 'altered by the user' , $edges->getFirstInboundVertex( 'groups/1' )->name ) ;
    }

    public function testATargetGivenByTheCallReadsTheVertex() :void
    {
        $target = $this->model( 'teams' ) ;
        $target->alters = [ 'name' => [ Alter::VALUE , 'altered by the team' ] ] ;

        $this->assertSame( 'altered by the team' , $this->edges()->getFirstAnyVertex( 'users/1' , [ AQL::TARGET => $target ] )->name ) ;
    }

    /**
     * Where no alter applies : a model that declares none, a direction that names no model, a raw read.
     *
     * @return array<string,array{0: string, 1: array<string,mixed>}>
     */
    public static function unalteredReads() :array
    {
        return
        [
            'a model without alters' => [ Traversal::OUTBOUND , [] ] ,
            'any direction'          => [ Traversal::ANY      , [] ] ,
            'a raw read'             => [ Traversal::INBOUND  , [ AQL::RAW => true ] ] ,
        ] ;
    }

    /**
     * @param array<string,mixed> $init
     */
    #[DataProvider( 'unalteredReads' )]
    public function testTheAltersOfTheEdgeNeverReachAVertex( string $direction , array $init ) :void
    {
        $edges = $this->edges() ;
        $edges->from->alters = [ 'name' => [ Alter::VALUE , 'altered by the user' ] ] ;

        $vertex = $edges->getVertices( $direction , 'users/1' , [ AQL::FIRST => true , ...$init ] ) ;

        $this->assertSame( self::ROW , get_object_vars( $vertex ) ) ;
    }

    public function testAVertexIsHydratedInTheModeOfItsOwnModel() :void
    {
        $edges = $this->edges() ;
        $edges->to->schema    = MockHydratedThing::class ;
        $edges->to->hydration = Hydration::REFLECTION ;

        $this->assertInstanceOf( MockNestedAmount::class , $edges->getFirstOutboundVertex( 'users/1' )->amount ) ;
    }

    public function testTheHydrationModeOfTheEdgeNeverReachesAVertex() :void
    {
        $edges = $this->edges() ;
        $edges->hydration  = Hydration::REFLECTION ;
        $edges->to->schema = MockHydratedThing::class ;

        $this->assertIsArray( $edges->getFirstOutboundVertex( 'users/1' )->amount ) ;
    }

    /**
     * The schema the call gives is the most explicit one : it wins over the one of the model.
     */
    public function testTheSchemaOfTheCallWinsOverTheOneOfTheModel() :void
    {
        $edges = $this->edges() ;
        $edges->to->schema = DefinedTerm::class ;

        $this->assertInstanceOf( MockHydratedThing::class , $edges->getFirstOutboundVertex( 'users/1' , [ AQL::SCHEMA => MockHydratedThing::class ] ) ) ;
    }

    /**
     * An alter written as a function reads the request it serves, as it does on a `get()` or a `list()`.
     */
    public function testAnAlterReceivesTheRequest() :void
    {
        $edges = $this->edges() ;
        $edges->to->alters = [ 'name' => [ Alter::MAP , static fn( $document , $container , $key , $value , $params , $context ) => $value . ' ' . ( $context[ AQL::SKIN ] ?? '?' ) ] ] ;

        $this->assertSame( 'Pine full' , $edges->getFirstOutboundVertex( 'users/1' , [ AQL::SKIN => 'full' ] )->name ) ;
    }

    /**
     * An alter of the vertex may read through this same edge : the count stays the one of the read asked.
     */
    public function testAnAlterThatReadsTheEdgeKeepsTheCount() :void
    {
        $facade = new VertexReadFacade( [ self::ROW , self::ROW ] ) ;
        $edges  = $this->edges( $facade ) ;

        $edges->to->alters = [ 'name' => [ Alter::MAP , static function( $document , $container , $key , $value ) use ( $edges , $facade )
        {
            $facade->rows = [ self::ROW ] ;
            $edges->getDocuments( 'FOR doc IN follows RETURN doc' ) ;
            return $value ;
        } ] ] ;

        $edges->getOutboundVertices( 'users/1' ) ;

        $this->assertSame( 2 , $edges->foundRows() ) ;
    }

    /**
     * The edges themselves keep what their model declares.
     */
    public function testTheEdgesKeepTheirOwnSchemaAndAlters() :void
    {
        $edge = $this->edges()->getDocuments( 'FOR doc IN follows RETURN doc' )[ 0 ] ;

        $this->assertInstanceOf( DefinedTerm::class , $edge ) ;
        $this->assertSame( 'altered by the edge' , $edge->name ) ;
    }
}
