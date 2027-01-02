<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

use Throwable;

use oihana\arango\clients\collection\enums\CollectionType;
use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\controllers\enums\AQLType;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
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
 * Live proof that a document keeps the date of its creation : the one it is created with, then the same one when it is replaced.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class CreationDateIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_creation_date_it' ;

    private const string BOOKS = 'books' ;
    private const string GIVEN = '2024-05-12T00:00:00.000Z' ;
    private const string OLD   = '2020-01-01T00:00:00.000Z' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $db->collection( self::BOOKS )->create() ;
    }

    /**
     * Each case writes : `b1` has a creation date, `b2` never had one.
     *
     * @throws ArangoException
     */
    protected function setUp() :void
    {
        parent::setUp() ;

        self::$db->query( 'FOR doc IN books REMOVE doc IN books' ) ;

        self::$db->collection( self::BOOKS )->insert( [ '_key' => 'b1' , 'title' => 'Dune' , 'pages' => 1 , 'created' => self::OLD , 'modified' => self::OLD ] ) ;
        self::$db->collection( self::BOOKS )->insert( [ '_key' => 'b2' , 'title' => 'Emma' ] ) ;
    }

    /**
     * @throws Throwable
     */
    public function testAReplacementKeepsTheCreationDate() :void
    {
        $new = $this->books()->replace( [ Arango::VALUE => 'b1' , Arango::DOC => [ 'title' => 'Dune II' ] ] ) ;

        $this->assertSame   ( self::OLD , $new->created ?? null ) ;
        $this->assertNotSame( self::OLD , $new->modified ) ;
        $this->assertObjectNotHasProperty( 'pages' , $new , 'the rest of the former document is replaced' ) ;

        $new = $this->books()->replace( [ Arango::VALUE => 'b2' , Arango::DOC => [ 'title' => 'Emma II' ] ] ) ;

        $this->assertObjectNotHasProperty( 'created' , $new , 'a date that never existed is not invented' ) ;
    }

    /**
     * @throws Throwable
     */
    public function testAReplacementTakesTheDateItIsGiven() :void
    {
        $new = $this->books()->replace( [ Arango::VALUE => 'b1' , Arango::DOC => [ 'created' => self::GIVEN ] ] ) ;

        $this->assertSame( self::GIVEN , $new->created ) ;

        $new = $this->books()->replace( [ Arango::VALUE => 'b1' , Arango::DOC => [ 'title' => 'Dune' ] , Arango::TOUCH => false ] ) ;

        $this->assertObjectNotHasProperty( 'created'  , $new , 'the write carries its own dates' ) ;
        $this->assertObjectNotHasProperty( 'modified' , $new ) ;
    }

    /**
     * @throws Throwable
     */
    public function testARepsertKeepsTheCreationDateOfTheDocumentItFinds() :void
    {
        $write = fn( string $key , array $document , array $init = [] ) => $this->books()->repsert
        ([
            Arango::SEARCH  => [ Schema::_KEY => $key ] ,
            Arango::INSERT  => [ Schema::_KEY => $key , ...$document ] ,
            Arango::REPLACE => $document ,
            ...$init ,
        ]) ;

        $this->assertSame( self::OLD   , $write( 'b1' , [ 'title' => 'Dune II' ] )->created ?? null ) ;
        $this->assertSame( self::GIVEN , $write( 'b1' , [ 'created' => self::GIVEN ] )->created ) ;

        $this->assertObjectNotHasProperty( 'created' , $write( 'b1' , [ 'title' => 'Dune' ] , [ Arango::TOUCH => false ] ) ) ;

        // Created by the write : it is dated by it.
        $new = $write( 'b3' , [ 'title' => 'Ulysses' ] ) ;

        $this->assertSame( $new->modified , $new->created ) ;
    }

    /**
     * A document copied from another system was created there, not by the copy.
     *
     * @throws Throwable
     */
    public function testACreationTakesTheDateItIsGiven() :void
    {
        $books = $this->books() ;

        $new = $books->insert( [ Arango::DOC => [ 'title' => 'Ulysses' , 'created' => self::GIVEN , 'modified' => self::OLD ] ] ) ;

        $this->assertSame   ( self::GIVEN , $new->created ) ;
        $this->assertNotSame( self::OLD   , $new->modified , 'only the creation date is taken' ) ;

        $new = $books->insert( [ Arango::DOC => '{ title : "Ulysses" , created : "' . self::GIVEN . '" }' ] ) ;

        $this->assertSame            ( self::GIVEN , $new->created ) ;
        $this->assertObjectHasProperty( 'modified'  , $new ) ;

        foreach ( [ [ 'title' => 'Ulysses' ] , [ 'title' => 'Ulysses' , 'created' => null ] ] as $document )
        {
            $new = $books->insert( [ Arango::DOC => $document , Arango::OMIT_WHEN => [] ] ) ;
            $this->assertSame( $new->modified , $new->created , 'without a date, it is created now' ) ;
        }
    }

    /**
     * `Arango::TOUCH => false` : the document is stored with its own dates, and none is written for it.
     *
     * @throws Throwable
     */
    public function testACreationCarriesItsOwnDates() :void
    {
        $books = $this->books() ;
        $dates = fn( array $init ) :array => array_intersect_key( (array) $books->insert( [ Arango::TOUCH => false , ...$init ] ) , [ 'created' => 1 , 'modified' => 1 ] ) ;
        $own   = [ 'created' => self::GIVEN , 'modified' => self::OLD ] ;
        $text  = '{ title : "Ulysses" , created : "' . self::GIVEN . '" , modified : "' . self::OLD . '" }' ;

        $this->assertEquals( $own , $dates( [ Arango::DOC => [ 'title' => 'Ulysses' , ...$own ] ] ) ) ;
        $this->assertEquals( $own , $dates( [ Arango::DOC => (object) [ 'title' => 'Ulysses' , ...$own ] ] ) ) ;
        $this->assertEquals( $own , $dates( [ Arango::DOC => $text ] ) ) ;

        $this->assertSame( [] , $dates( [ Arango::DOC => [ 'title' => 'Ulysses' ] ] )   , 'a date that is not given is not written' ) ;
        $this->assertSame( [] , $dates( [ Arango::DOC => '{ title : "Ulysses" }' ] ) ) ;

        $new = $books->insert( [ Arango::DOC => [ 'title' => 'Ulysses' , ...$own ] , Arango::TOUCH => null ] ) ;
        $this->assertNotSame( self::OLD , $new->modified , 'null chooses nothing' ) ;
    }

    /**
     * @throws Throwable
     */
    public function testALinkCarriesItsOwnDates() :void
    {
        self::$db->collection( 'sequels' )->create( [ 'type' => CollectionType::EDGE ] ) ;

        $sequels = new Edges( $this->container() , [ Arango::DATABASE => $this->books()->getDatabase() , AQL::LAZY => false , AQL::COLLECTION => 'sequels' ] ) ;
        $link    = $sequels->insertEdge( 'books/b1' , 'books/b2' , [ 'created' => self::GIVEN , 'modified' => self::OLD ] , [ Arango::TOUCH => false ] ) ;

        $this->assertSame( [ self::GIVEN , self::OLD ] , [ $link->created , $link->modified ] ) ;
    }

    /**
     * The document found under the same key : `update` leaves its dates, `replace` takes them out as `replace()` does.
     *
     * @throws Throwable
     */
    public function testACreationThatFindsADocumentWritesNoDateEither() :void
    {
        foreach ( [ [ 'title' => 'Dune II' ] , '{ _key : "b1" , title : "Dune II" }' ] as $document )
        {
            $this->setUp() ;

            $write = fn( string $mode ) => $this->books()->insert
            ([
                Arango::DOC     => is_array( $document ) ? [ Schema::_KEY => 'b1' , ...$document ] : $document ,
                Arango::OPTIONS => [ 'overwriteMode' => $mode ] ,
                Arango::TOUCH   => false ,
            ]) ;

            $new = $write( 'update' ) ;
            $this->assertSame( [ 'Dune II' , 1 , self::OLD , self::OLD ] , [ $new->title , $new->pages , $new->created , $new->modified ] ) ;

            $new = $write( 'replace' ) ;
            $this->assertObjectNotHasProperty( 'created'  , $new ) ;
            $this->assertObjectNotHasProperty( 'modified' , $new ) ;
        }
    }

    /**
     * The first passage of a copy writes the same creation date as the next ones.
     *
     * @throws Throwable
     */
    public function testAnUpsertTakesTheDateItIsGivenFromTheFirstPassage() :void
    {
        $books = $this->books() ;

        foreach ( [ 'upsert' => Arango::UPDATE , 'repsert' => Arango::REPLACE ] as $method => $clause )
        {
            $copy = [ Schema::_KEY => $method , 'title' => 'Ulysses' , 'created' => self::GIVEN ] ;

            foreach ( [ 'first' , 'second' ] as $passage )
            {
                $new = $books->$method( [ Arango::SEARCH => [ Schema::_KEY => $method ] , Arango::INSERT => $copy , $clause => $copy ] ) ;

                $this->assertSame            ( self::GIVEN , $new->created , $method . ' , ' . $passage . ' passage' ) ;
                $this->assertObjectHasProperty( 'modified'  , $new ) ;
            }
        }
    }

    /**
     * A client chooses the date only when the payload declares it : a body nothing declares is taken whole, but for it.
     *
     * @throws Throwable
     */
    public function testAPostTakesTheDateOnlyWhenThePayloadDeclaresIt() :void
    {
        $titles  = [ 'title' => AQLType::STRING ] ;
        $payload = fn( array $fields ) :array => [ ControllerParam::PAYLOAD => [ HttpMethod::POST => $fields ] ] ;

        foreach ( [ [ [] , false ] , [ $payload( $titles ) , false ] , [ $payload( [ ...$titles , 'created' => AQLType::STRING ] ) , true ] ] as [ $init , $taken ] )
        {
            self::$db->query( 'FOR doc IN books REMOVE doc IN books' ) ;

            $request  = new ServerRequestFactory()->createServerRequest( HttpMethod::POST , '/' )->withParsedBody( [ 'title' => 'Ulysses' , 'created' => self::GIVEN ] ) ;
            $response = $this->controller( $init )->post( $request , new ResponseFactory()->createResponse() ) ;

            $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

            $rows = self::$db->query( 'FOR doc IN books RETURN [ doc.title , doc.created == @given , IS_STRING( doc.created ) ]' , [ 'given' => self::GIVEN ] )->all() ;
            $this->assertSame( [ [ 'Ulysses' , $taken , true ] ] , $rows ) ;
        }
    }

    /**
     * A document may be written as an AQL expression, dated like any other.
     *
     * @throws Throwable
     */
    public function testADocumentWrittenAsAnExpressionIsDatedToo() :void
    {
        $books = $this->books() ;

        $new = $books->insert( [ Arango::DOC => '{ _key : "b4" , title : UPPER( "emma" ) }' ] ) ;

        $this->assertSame ( 'EMMA' , $new->title ) ;
        $this->assertMatchesRegularExpression( '/^\d{4}-\d{2}-\d{2}T/' , $new->created ) ;
        $this->assertObjectHasProperty( 'modified' , $new ) ;

        $new = $books->update( [ Arango::VALUE => 'b1' , Arango::DOC => '{ pages : doc.pages + 1 }' ] ) ;

        $this->assertSame   ( [ 2 , 'Dune' , self::OLD ] , [ $new->pages , $new->title , $new->created ] ) ;
        $this->assertNotSame( self::OLD , $new->modified ) ;

        $new = $books->replace( [ Arango::VALUE => 'b1' , Arango::DOC => '{ title : "Dune II" }' ] ) ;

        $this->assertSame( [ 'Dune II' , self::OLD ] , [ $new->title , $new->created ?? null ] ) ;
        $this->assertObjectNotHasProperty( 'pages' , $new ) ;

        $new = $books->replace( [ Arango::VALUE => 'b1' , Arango::DOC => '{ created : "' . self::GIVEN . '" }' ] ) ;

        $this->assertSame( self::GIVEN , $new->created ) ;
    }

    /**
     * @throws Throwable
     */
    public function testAPutKeepsTheCreationDate() :void
    {
        $controller = $this->controller( [ ControllerParam::PAYLOAD => [ HttpMethod::PUT => [ 'title' => AQLType::STRING ] ] ] ) ;

        $request  = new ServerRequestFactory()->createServerRequest( HttpMethod::PUT , '/' )->withParsedBody( [ 'title' => 'Dune II' ] ) ;
        $response = $controller->put( $request , new ResponseFactory()->createResponse() , [ Schema::ID => 'b1' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;

        foreach ( self::$db->query( 'FOR doc IN books FILTER doc._key == "b1" RETURN [ doc.title , doc.created ]' ) as $row )
        {
            $this->assertSame( [ 'Dune II' , self::OLD ] , $row ) ;
        }
    }

    /**
     * @throws Throwable
     */
    private function books() :Documents
    {
        $config   = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arangodb = new ArangoDB( [ ...( $config[ 'arango' ] ?? [] ) , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;

        return new Documents( $this->container() , [ Arango::DATABASE => $arangodb , AQL::LAZY => false , AQL::COLLECTION => self::BOOKS ] ) ;
    }

    /**
     * @throws Throwable
     */
    private function controller( array $init = [] ) :DocumentsController
    {
        $container = $this->container() ;

        AppFactory::setContainer( $container ) ;
        $app = AppFactory::create() ;

        return new DocumentsController( $container ,
        [
            ControllerParam::APP    => $app ,
            ControllerParam::ROUTER => $app->getRouteCollector()->getRouteParser() ,
            ControllerParam::MODEL  => $this->books() ,
            ...$init ,
        ]) ;
    }

    private function container() :Container
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return $container ;
    }
}
