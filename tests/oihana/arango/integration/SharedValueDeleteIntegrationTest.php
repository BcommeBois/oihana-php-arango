<?php

namespace tests\oihana\arango\integration;

use Throwable;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\models\notices\AfterDelete;

use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of a `delete()` by a value several documents share : they are all returned, all announced, and none
 * leaves an edge behind.
 *
 * ```
 * b1 (shelf s1) ──┐
 * b2 (shelf s1) ──┼── alice
 * b3 (shelf s2) ──┘
 * ```
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class SharedValueDeleteIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_shared_value_delete_it' ;

    private Documents $books ;

    private Edges $links ;

    /**
     * Every case deletes : the documents and their edges are created again before each one.
     *
     * @throws Throwable
     */
    protected function setUp() :void
    {
        parent::setUp() ; // skips when no server is reachable

        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $base = [ Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) , AQL::LAZY => true ] ;

        $authors     = new Documents( $container , [ ...$base , AQL::COLLECTION => 'authors' ] ) ;
        $this->books = new Documents( $container , [ ...$base , AQL::COLLECTION => 'books'   ] ) ;
        $this->links = new Edges    ( $container , [ ...$base , AQL::COLLECTION => 'book_has_author' , AQL::FROM => $this->books , AQL::TO => $authors ] ) ;

        foreach ( [ $authors , $this->books , $this->links ] as $model )
        {
            $model->truncate() ;
        }

        $authors->insert( [ Arango::DOC => [ '_key' => 'alice' ] ] ) ;

        foreach ( [ 'b1' => 's1' , 'b2' => 's1' , 'b3' => 's2' ] as $key => $shelf )
        {
            $this->books->insert( [ Arango::DOC => [ '_key' => $key , 'shelf' => $shelf ] ] ) ;
            $this->links->insertEdge( $key , 'alice' ) ;
        }
    }

    /**
     * @throws Throwable
     */
    public function testEveryDocumentIsReturnedAnnouncedAndUnlinked() :void
    {
        $announced = null ;
        $listener  = function( AfterDelete $notice ) use ( &$announced ) { $announced = $notice->data ; } ;

        $this->books->afterDelete->connect( $listener ) ;

        $deleted = $this->books->delete( [ Arango::KEY => 'shelf' , Arango::VALUE => 's1' ] ) ;

        $this->assertIsArray( $deleted ) ;
        $this->assertEqualsCanonicalizing( [ 'b1' , 'b2' ] , array_column( $deleted , '_key' ) ) ;
        $this->assertSame( $deleted , $announced ) ;

        $this->assertSame( 1 , $this->books->count() ) ;
        $this->assertSame( 1 , $this->links->count() , 'Only the edge of b3 is left.' ) ;
        $this->assertSame( 0 , $this->links->countBrokenEdges()->broken ) ;
    }

    /**
     * @throws Throwable
     */
    public function testAValueHeldByOneDocumentReturnsThatDocument() :void
    {
        $deleted = $this->books->delete( [ Arango::KEY => 'shelf' , Arango::VALUE => 's2' ] ) ;

        $this->assertIsObject( $deleted ) ;
        $this->assertSame( 'b3' , $deleted->_key ) ;
        $this->assertSame( 2 , $this->links->count() ) ;
        $this->assertSame( 0 , $this->links->countBrokenEdges()->broken ) ;
    }

    /**
     * @throws Throwable
     */
    public function testAValueNoDocumentHoldsReturnsNull() :void
    {
        $this->assertNull( $this->books->delete( [ Arango::KEY => 'shelf' , Arango::VALUE => 's9' ] ) ) ;
        $this->assertSame( 3 , $this->links->count() ) ;
    }
}
