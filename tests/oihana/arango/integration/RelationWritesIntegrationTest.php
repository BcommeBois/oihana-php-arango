<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use InvalidArgumentException;

use Psr\Http\Message\ResponseInterface as Response;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

use Throwable;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\controllers\enums\AQLType;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\Logic;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use oihana\controllers\enums\ControllerParam;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof of what a write does to the relations of a document, and of what the links of an edges model find and
 * remove : what is asserted is read back from the collections.
 *
 * A book stands on one shelf, at most.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class RelationWritesIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_relation_writes_it' ;

    private const string BOOKS   = 'books' ;
    private const string PLACES  = 'book_shelf' ;
    private const string SHELVES = 'shelves' ;

    /**
     * An old date, which any write replaces.
     */
    private const string OLD = '2020-01-01T00:00:00.000Z' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $db->collection    ( self::BOOKS   )->create() ;
        $db->collection    ( self::SHELVES )->create() ;
        $db->edgeCollection( self::PLACES  )->create() ;

        foreach ( [ 's1' , 's2' , 's3' ] as $key )
        {
            $db->collection( self::SHELVES )->insert( [ '_key' => $key ] ) ;
        }
    }

    /**
     * Each case writes. Before every one of them, `b1` stands on `s1` and `b2` on `s1` and `s2`.
     *
     * @throws ArangoException
     */
    protected function setUp() :void
    {
        parent::setUp() ;

        foreach ( [ self::BOOKS , self::PLACES ] as $collection )
        {
            self::$db->query( 'FOR doc IN ' . $collection . ' REMOVE doc IN ' . $collection ) ;
        }

        foreach ( [ 'b1' , 'b2' ] as $key )
        {
            self::$db->collection( self::BOOKS )->insert( [ '_key' => $key , 'title' => 'Dune' , 'modified' => self::OLD ] ) ;
        }

        foreach ( [ [ 'b1' , 's1' , 'lent' ] , [ 'b2' , 's1' , 'lent' ] , [ 'b2' , 's2' , 'kept' ] ] as [ $book , $shelf , $kind ] )
        {
            self::$db->edgeCollection( self::PLACES )->insert( [ '_from' => 'books/' . $book , '_to' => 'shelves/' . $shelf , 'kind' => $kind ] ) ;
        }
    }

    // ---- the relations of a document --------------------------------------

    /**
     * @throws Throwable
     */
    public function testAPatchOnlyTouchesTheRelationItNames() :void
    {
        $this->write( HttpMethod::PATCH , [ 'title' => 'Dune II' ] ) ;

        $this->assertSame( [ 'shelves/s1' ] , $this->shelvesOf( 'b1' ) , 'a PATCH of the title removed the shelf' ) ;
        $this->assertArrayNotHasKey( 'shelf' , $this->book( 'b1' ) ) ;

        $this->write( HttpMethod::PATCH , [ 'shelf' => 's2' ] ) ;

        $this->assertSame( [ 'shelves/s2' ] , $this->shelvesOf( 'b1' ) ) ;
        $this->assertSame( 'Dune II' , $this->book( 'b1' )[ 'title' ] ?? null ) ;

        $this->write( HttpMethod::PATCH , [ 'shelf' => null ] ) ;

        $this->assertSame( [] , $this->shelvesOf( 'b1' ) ) ;
    }

    /**
     * The document is written with its relation : its date needs nothing more.
     *
     * @throws Throwable
     */
    public function testAChangeOfRelationAloneDatesTheDocument() :void
    {
        $this->write( HttpMethod::PATCH , [ 'shelf' => 's2' ] ) ;

        $this->assertNotSame( self::OLD , $this->book( 'b1' )[ 'modified' ] ?? null ) ;
        $this->assertSame   ( self::OLD , $this->book( 'b2' )[ 'modified' ] ?? null ) ;
    }

    /**
     * @throws Throwable
     */
    public function testAPutStillRemovesTheRelationItDoesNotName() :void
    {
        $this->write( HttpMethod::PUT , [ 'title' => 'Dune II' ] ) ;

        $this->assertSame( [] , $this->shelvesOf( 'b1' ) ) ;
    }

    // ---- the links ---------------------------------------------------------

    /**
     * What a probe counts is what the same options remove.
     *
     * @throws Throwable
     */
    public function testADeletionRemovesWhatTheSameOptionsCount() :void
    {
        $cases =
        [
            'both ends'                => [ 1 , 'b2' , 's1' , [] ] ,
            'another variable'         => [ 1 , 'b2' , 's1' , [ AQL::DOC_REF => 'place' ] ] ,
            'either end'               => [ 3 , 'b2' , 's1' , [ AQL::OPERATOR => Logic::OR ] ] ,
            'either end, a condition'  => [ 1 , 'b2' , 's1' , [ AQL::OPERATOR => Logic::OR , AQL::FILTER => [ 'doc.kind == @kind' ] , AQL::BINDS => [ 'kind' => 'kept' ] ] ] ,
            'a condition alone'        => [ 2 , null , null , [ AQL::FILTER => [ 'doc.kind == "lent"' ] ] ] ,
        ] ;

        foreach ( $cases as $label => [ $expected , $from , $to , $init ] )
        {
            $this->setUp() ;

            $places = $this->places() ;

            $this->assertSame ( $expected , $places->countEdges( $from , $to , $init ) , $label ) ;
            $this->assertCount( $expected , $places->deleteEdge( $from , $to , [ ...$init , AQL::FIRST => false ] ) , $label ) ;
            $this->assertSame ( 3 - $expected , $this->total() , $label ) ;
        }
    }

    /**
     * @throws Throwable
     */
    public function testADeletionWithoutAnyEndRemovesNothing() :void
    {
        try
        {
            $this->places()->deleteEdge() ;
            $this->fail( 'the collection was emptied' ) ;
        }
        catch ( InvalidArgumentException )
        {
            $this->assertSame( 3 , $this->total() ) ;
        }
    }

    /**
     * A condition says which links count as existing.
     *
     * @throws Throwable
     */
    public function testACreationTakesAConditionForItsProbe() :void
    {
        $edge = $this->places()->insertEdge( 'b1' , 's1' , [ 'kind' => 'kept' ] , [ AQL::FILTER => [ 'doc.kind == @kind' ] , AQL::BINDS => [ 'kind' => 'kept' ] ] ) ;

        $this->assertSame( 'kept' , $edge->kind ?? null ) ;
        $this->assertSame( [ 'shelves/s1' , 'shelves/s1' ] , $this->shelvesOf( 'b1' ) ) ;
    }

    // ---- harness ------------------------------------------------------------

    /**
     * @return array{0:Container,1:array}
     */
    private function base() :array
    {
        $config   = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arangodb = new ArangoDB( [ ...( $config[ 'arango' ] ?? [] ) , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return [ $container , [ Arango::DATABASE => $arangodb , AQL::LAZY => false ] ] ;
    }

    /**
     * A book, read straight from the database.
     *
     * @throws ArangoException
     */
    private function book( string $key ) :array
    {
        return (array) ( $this->rows( 'FOR doc IN books FILTER doc._key == "' . $key . '" RETURN doc' )[ 0 ] ?? [] ) ;
    }

    /**
     * @throws Throwable
     */
    private function places() :Edges
    {
        [ $container , $init ] = $this->base() ;

        return new Edges( $container ,
        [
            ...$init ,
            AQL::COLLECTION => self::PLACES ,
            AQL::FROM       => new Documents( $container , [ ...$init , AQL::COLLECTION => self::BOOKS   ] ) ,
            AQL::TO         => new Documents( $container , [ ...$init , AQL::COLLECTION => self::SHELVES ] ) ,
        ]) ;
    }

    /**
     * @throws ArangoException
     */
    private function rows( string $query ) :array
    {
        $rows = [] ;

        foreach ( self::$db->query( $query ) as $row )
        {
            $rows[] = $row ;
        }

        return $rows ;
    }

    /**
     * @return array<int,string>
     *
     * @throws ArangoException
     */
    private function shelvesOf( string $book ) :array
    {
        return $this->rows( 'FOR doc IN book_shelf FILTER doc._from == "books/' . $book . '" SORT doc._to RETURN doc._to' ) ;
    }

    /**
     * @throws ArangoException
     */
    private function total() :int
    {
        return $this->rows( 'RETURN LENGTH( book_shelf )' )[ 0 ] ;
    }

    /**
     * Sends the write of `b1`, through a controller that declares its title and its shelf.
     *
     * @throws Throwable
     */
    private function write( string $method , array $body ) :Response
    {
        [ $container , $init ] = $this->base() ;

        AppFactory::setContainer( $container ) ;
        $app = AppFactory::create() ;

        $controller = new DocumentsController( $container ,
        [
            ControllerParam::APP     => $app ,
            ControllerParam::ROUTER  => $app->getRouteCollector()->getRouteParser() ,
            ControllerParam::MODEL   => new Documents( $container , [ ...$init , AQL::COLLECTION => self::BOOKS ] ) ,
            ControllerParam::PAYLOAD =>
            [
                Arango::COMPRESS => [ HttpMethod::PATCH ] ,
                HttpMethod::ALL  =>
                [
                    'title' => AQLType::STRING ,
                    'shelf' => [ Arango::TYPE => AQLType::EDGE , Arango::EDGES => $this->places() ] ,
                ] ,
            ] ,
        ]) ;

        $request  = new ServerRequestFactory()->createServerRequest( $method , '/' )->withParsedBody( $body ) ;
        $response = $controller->{ strtolower( $method ) }( $request , new ResponseFactory()->createResponse() , [ Schema::ID => 'b1' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

        return $response ;
    }
}
