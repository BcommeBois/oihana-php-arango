<?php

namespace tests\oihana\arango\models\traits\edges;

use oihana\arango\db\enums\AQL;
use oihana\models\notices\AfterDelete;

use DI\Container;
use PHPUnit\Framework\TestCase;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;
use tests\oihana\arango\models\traits\edges\mocks\MockEdges;

/**
 * Tier-2 coverage for {@see \oihana\arango\models\traits\edges\EdgesFromTrait}:
 * initializeFrom() / releaseFrom() (and the register/unregister of the
 * onDeleteVertex listener on the `from` model's afterDelete signal).
 */
final class EdgesFromTraitTest extends TestCase
{
    private function vertexModel() :MockDocuments
    {
        $model = new MockDocuments( 'users' ) ;
        $model->initializeDeleteSignals() ; // so register/unregister can (dis)connect afterDelete
        return $model ;
    }

    public function testInitializeFromWithDocumentSetsItAndReturnsSelf() :void
    {
        $from  = $this->vertexModel() ;
        $edges = new MockEdges( 'follows' ) ;

        $this->assertSame( $edges , $edges->initializeFrom( $from ) ) ;
        $this->assertSame( $from , $edges->from ) ;
    }

    public function testInitializeFromAcceptsTheArrayForm() :void
    {
        $from  = $this->vertexModel() ;
        $edges = new MockEdges( 'follows' ) ;

        $edges->initializeFrom( [ AQL::FROM => $from ] ) ;
        $this->assertSame( $from , $edges->from ) ;
    }

    public function testInitializeFromWithNullLeavesFromNull() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->initializeFrom( null ) ;
        $this->assertNull( $edges->from ) ;
    }

    public function testReleaseFromClearsTheReference() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->initializeFrom( $this->vertexModel() ) ;

        $edges->releaseFrom() ;
        $this->assertNull( $edges->from ) ;
    }

    public function testInitializeFromResolvesAStringServiceThroughTheContainer() :void
    {
        $from      = $this->vertexModel() ;
        $container = new Container() ;
        $container->set( 'usersModel' , $from ) ;

        $edges = new MockEdges( 'follows' ) ;
        $edges->initializeFrom( 'usersModel' , $container ) ;

        $this->assertSame( $from , $edges->from ) ;
    }

    /**
     * The edges of a deleted document are removed before the usual listeners are told, even those connected first.
     */
    public function testTheEdgesAreRemovedBeforeTheUsualListeners() :void
    {
        $model = $this->vertexModel() ;
        $edges = new MockEdges( 'follows' ) ;
        $edges->initializeDeleteSignals() ;

        $order = [] ;

        foreach( [ 'usual' => 0 , 'first' => MockEdges::DELETE_VERTEX_PRIORITY + 1 ] as $name => $priority )
        {
            $model->afterDelete->connect( function() use ( &$order , $name ) :void { $order[] = $name ; } , $priority ) ;
        }

        $edges->beforeDelete->connect( function() use ( &$order ) :void { $order[] = 'edges' ; } ) ;
        $edges->initializeFrom( $model ) ;

        $notice = new AfterDelete( data : (object) [ '_key' => 'alice' ] , target : $model ) ;

        $model->afterDelete->emit( $notice ) ;
        $this->assertSame( [ 'first' , 'edges' , 'usual' ] , $order ) ;

        $order = [] ;
        $edges->releaseFrom() ;

        $model->afterDelete->emit( $notice ) ;
        $this->assertSame( [ 'first' , 'usual' ] , $order ) ; // the listener is found again, whatever its priority
    }
}
