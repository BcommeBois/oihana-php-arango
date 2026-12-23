<?php

namespace tests\oihana\arango\integration;

use Throwable;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\Hydration;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\models\enums\Alter;

use org\schema\DefinedTerm;

use PHPUnit\Framework\Attributes\Group;

use tests\oihana\arango\db\mocks\MockHydratedThing;
use tests\oihana\arango\db\mocks\MockNestedAmount;

use function oihana\init\initConfig;

/**
 * Live validation of a vertex read through an edge : the document `getVertices()` serves is the one the `get()` of its
 * own model serves, whatever the edge declares for itself.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class VertexReadIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_vertex_read_it' ;

    private const string OFFERS = 'offers' ;

    private const string SHOPS = 'shops' ;

    private const string SHOPS_OFFERS = 'shops_offers' ;

    private const int EDGE_TYPE = 3 ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $shops = $db->collection( self::SHOPS ) ;
        $shops->create() ;
        $shops->insert( [ '_key' => 's1' , 'name' => 'Harbour' ] ) ;

        $offers = $db->collection( self::OFFERS ) ;
        $offers->create() ;
        $offers->insert( [ '_key' => 'o1' , 'name' => 'Pine' , 'amount' => [ 'value' => 12.5 , 'currency' => 'EUR' ] ] ) ;

        $edges = $db->collection( self::SHOPS_OFFERS ) ;
        $edges->create( [ 'type' => self::EDGE_TYPE ] ) ;
        $edges->insert( [ '_from' => 'shops/s1' , '_to' => 'offers/o1' , 'name' => 'link' ] ) ;
    }

    /**
     * The offers, and the edges that lead to them : each declares its own schema, mode and alters.
     *
     * @return array{0: Documents, 1: Edges}
     *
     * @throws Throwable
     */
    private function models() :array
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $arangodb = new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ;

        $offers = new Documents( $container ,
        [
            Arango::DATABASE => $arangodb ,
            AQL::COLLECTION  => self::OFFERS ,
            AQL::LAZY        => false ,
            AQL::SCHEMA      => MockHydratedThing::class ,
            AQL::HYDRATION   => Hydration::REFLECTION ,
            AQL::ALTERS      => [ 'name' => [ Alter::MAP , static fn( $document , $container , $key , $value ) :string => strtoupper( $value ) ] ] ,
            AQL::FIELDS      => [ '_key' => [] , 'name' => [] , 'amount' => [] ] ,
        ]) ;

        $edges = new Edges( $container ,
        [
            Arango::DATABASE => $arangodb ,
            AQL::COLLECTION  => self::SHOPS_OFFERS ,
            AQL::LAZY        => false ,
            AQL::SCHEMA      => DefinedTerm::class ,
            AQL::ALTERS      => [ 'name' => [ Alter::VALUE , 'altered by the edge' ] ] ,
            AQL::FROM        => new Documents( $container , [ Arango::DATABASE => $arangodb , AQL::COLLECTION => self::SHOPS , AQL::LAZY => false ] ) ,
            AQL::TO          => $offers ,
        ]) ;

        return [ $offers , $edges ] ;
    }

    /**
     * @throws Throwable
     */
    public function testTheVertexIsTheDocumentItsOwnModelServes() :void
    {
        [ $offers , $edges ] = $this->models() ;

        $vertex = $edges->getFirstOutboundVertex( 's1' ) ;

        $this->assertInstanceOf( MockHydratedThing::class , $vertex ) ;
        $this->assertInstanceOf( MockNestedAmount::class , $vertex->amount ) ;
        $this->assertSame( 'PINE' , $vertex->name ) ;
        $this->assertEquals( $offers->get( [ Arango::VALUE => 'o1' ] ) , $vertex ) ;
    }

    /**
     * The other end declares neither schema nor alter : nothing of the edge reaches it.
     *
     * @throws Throwable
     */
    public function testNothingOfTheEdgeReachesTheVertex() :void
    {
        [ , $edges ] = $this->models() ;

        $vertex = $edges->getFirstInboundVertex( 'o1' ) ;

        $this->assertNotInstanceOf( DefinedTerm::class , $vertex ) ;
        $this->assertSame( 'Harbour' , $vertex->name ) ;
        $this->assertSame( 'altered by the edge' , $edges->list()[ 0 ]->name , 'The edge itself keeps its alters.' ) ;
    }
}
