<?php

namespace tests\oihana\arango\models\traits\edges;

use oihana\arango\db\enums\AQL;
use oihana\models\notices\AfterDelete;

use DI\Container;
use PHPUnit\Framework\TestCase;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;
use tests\oihana\arango\models\traits\edges\mocks\MockEdges;

/**
 * Tier-2 coverage for {@see \oihana\arango\models\traits\edges\EdgesToTrait}:
 * initializeTo() / releaseTo() (symmetric to EdgesFromTrait).
 */
final class EdgesToTraitTest extends TestCase
{
    private function vertexModel() :MockDocuments
    {
        $model = new MockDocuments( 'roles' ) ;
        $model->initializeDeleteSignals() ;
        return $model ;
    }

    public function testInitializeToWithDocumentSetsItAndReturnsSelf() :void
    {
        $to    = $this->vertexModel() ;
        $edges = new MockEdges( 'follows' ) ;

        $this->assertSame( $edges , $edges->initializeTo( $to ) ) ;
        $this->assertSame( $to , $edges->to ) ;
    }

    public function testInitializeToAcceptsTheArrayForm() :void
    {
        $to    = $this->vertexModel() ;
        $edges = new MockEdges( 'follows' ) ;

        $edges->initializeTo( [ AQL::TO => $to ] ) ;
        $this->assertSame( $to , $edges->to ) ;
    }

    public function testInitializeToWithNullLeavesToNull() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->initializeTo( null ) ;
        $this->assertNull( $edges->to ) ;
    }

    public function testReleaseToClearsTheReference() :void
    {
        $edges = new MockEdges( 'follows' ) ;
        $edges->initializeTo( $this->vertexModel() ) ;

        $edges->releaseTo() ;
        $this->assertNull( $edges->to ) ;
    }

    public function testInitializeToResolvesAStringServiceThroughTheContainer() :void
    {
        $to        = $this->vertexModel() ;
        $container = new Container() ;
        $container->set( 'rolesModel' , $to ) ;

        $edges = new MockEdges( 'follows' ) ;
        $edges->initializeTo( 'rolesModel' , $container ) ;

        $this->assertSame( $to , $edges->to ) ;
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
        $edges->initializeTo( $model ) ;

        $notice = new AfterDelete( data : (object) [ '_key' => 'alice' ] , target : $model ) ;

        $model->afterDelete->emit( $notice ) ;
        $this->assertSame( [ 'first' , 'edges' , 'usual' ] , $order ) ;

        $order = [] ;
        $edges->releaseTo() ;

        $model->afterDelete->emit( $notice ) ;
        $this->assertSame( [ 'first' , 'usual' ] , $order ) ; // the listener is found again, whatever its priority
    }
}
