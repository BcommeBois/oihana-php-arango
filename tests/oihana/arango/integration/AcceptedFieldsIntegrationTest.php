<?php

namespace tests\oihana\arango\integration;

use DI\Container;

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
use oihana\arango\controllers\EdgesController;
use oihana\arango\controllers\enums\AQLType;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use oihana\controllers\enums\ControllerParam;
use oihana\enums\Output;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof that a write only stores the fields the controller declares (`Arango::PAYLOAD`), on a link as on a
 * document : what is asserted is read back from the collection, not from the answer.
 *
 * The library lends `books` to `readers` ; a loan holds the date the client gives, and a `verified` mark only a
 * librarian may read.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class AcceptedFieldsIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_accepted_fields_it' ;

    private const string BOOKS   = 'books' ;
    private const string LOANS   = 'loans' ;
    private const string READERS = 'readers' ;

    /**
     * What the client sends : a declared field, and all it should not be able to choose.
     */
    private const array BODY = [ '_key' => 'forced' , '_from' => 'readers/other' , 'since' => '2026-12-01' , 'verified' => true , 'price' => 1 ] ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $db->collection    ( self::BOOKS   )->create() ;
        $db->collection    ( self::READERS )->create() ;
        $db->edgeCollection( self::LOANS   )->create() ;

        $db->collection( self::READERS )->insert( [ '_key' => 'ann' ] ) ;
    }

    /**
     * Each case writes : the book is restored, and the loans removed, before every one of them.
     *
     * @throws ArangoException
     */
    protected function setUp() :void
    {
        parent::setUp() ;

        self::$db->query( 'FOR doc IN ' . self::LOANS . ' REMOVE doc IN ' . self::LOANS ) ;
        self::$db->query( 'FOR doc IN ' . self::BOOKS . ' REMOVE doc IN ' . self::BOOKS ) ;

        self::$db->collection( self::BOOKS )->insert( [ '_key' => 'b1' , 'title' => 'Dune' , 'price' => 12 ] ) ;
    }

    // ---- a link ----------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testALinkOnlyStoresTheDeclaredFields() :void
    {
        $response = $this->lend( [ HttpMethod::POST => [ 'since' => AQLType::STRING ] ] ) ;

        $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;

        $loan = $this->stored( self::LOANS ) ;

        $this->assertSame( '2026-12-01'  , $loan[ 'since' ] ?? null ) ;
        $this->assertSame( 'readers/ann' , $loan[ '_from' ] ?? null ) ;
        $this->assertNotSame( 'forced'   , $loan[ '_key'  ] ?? null ) ;
        $this->assertArrayNotHasKey( 'verified' , $loan ) ;
        $this->assertArrayNotHasKey( 'price'    , $loan ) ;
    }

    /**
     * @throws Throwable
     */
    public function testALinkWithoutAPayloadIgnoresTheBody() :void
    {
        $response = $this->lend() ;

        $this->assertSame( HttpStatusCode::CREATED , $response->getStatusCode() ) ;

        $loan = $this->stored( self::LOANS ) ;

        $this->assertNotSame( 'forced' , $loan[ '_key' ] ?? null ) ;
        $this->assertSame( [] , array_intersect( [ 'since' , 'verified' , 'price' ] , array_keys( $loan ) ) ) ;
    }

    /**
     * The field is stored, and only answered to who may read it — when the link is created as when it is removed.
     *
     * @throws Throwable
     */
    public function testALockedFieldOfALinkIsStoredAndNotAnswered() :void
    {
        $payload = [ HttpMethod::POST => [ 'since' => AQLType::STRING , 'verified' => AQLType::BOOL ] ] ;
        $denied  = [ Arango::AUTHORIZER => static fn() :bool => false ] ;

        $created = $this->answerOf( $this->lend( $payload , $denied ) ) ;

        $this->assertTrue( $this->stored( self::LOANS )[ 'verified' ] ?? null ) ;
        $this->assertArrayNotHasKey( 'verified' , $created ) ;
        $this->assertSame( '2026-12-01'  , $created[ 'since' ] ?? null ) ;
        $this->assertSame( 'readers/ann' , $created[ '_from' ] ?? null ) ; // the shape of the answer does not change

        $removed = $this->answerOf( $this->loans( $payload )->delete( $this->request( HttpMethod::DELETE ) , $this->response() , $this->ends() , $denied ) ) ;
        $removed = $removed[ 0 ] ?? $removed ;

        $this->assertArrayNotHasKey( 'verified' , $removed ) ;
        $this->assertSame( '2026-12-01' , $removed[ 'since' ] ?? null ) ;

        $this->assertTrue( $this->answerOf( $this->lend( $payload ) )[ 'verified' ] ?? null ) ; // without any lock to apply
    }

    // ---- a document ------------------------------------------------------

    /**
     * @throws Throwable
     */
    public function testAVerbThePayloadDoesNotCoverLeavesTheDocumentAsItIs() :void
    {
        $books = $this->books( [ HttpMethod::POST => [ 'title' => AQLType::STRING ] ] ) ;

        foreach ( [ HttpMethod::PATCH => 'patch' , HttpMethod::PUT => 'put' ] as $method => $handler )
        {
            $response = $books->$handler( $this->request( $method , [ 'title' => 'Other' , 'price' => 0 ] ) , $this->response() , [ Schema::ID => 'b1' ] ) ;

            $this->assertSame( HttpStatusCode::METHOD_NOT_ALLOWED , $response->getStatusCode() , $method ) ;
            $this->assertSame( [ 'Dune' , 12 ] , $this->titleAndPrice() , $method ) ;
        }
    }

    /**
     * @throws Throwable
     */
    public function testAnEmptyListOpensTheVerbWithoutAnyField() :void
    {
        $books    = $this->books( [ HttpMethod::PATCH => [] ] ) ;
        $response = $books->patch( $this->request( HttpMethod::PATCH , [ 'price' => 0 ] ) , $this->response() , [ Schema::ID => 'b1' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [ 'Dune' , 12 ] , $this->titleAndPrice() ) ;
    }

    /**
     * Without any payload, a documents controller still takes the whole body.
     *
     * @throws Throwable
     */
    public function testADocumentWithoutAPayloadStillTakesTheBody() :void
    {
        $response = $this->books()->patch( $this->request( HttpMethod::PATCH , [ 'price' => 9 ] ) , $this->response() , [ Schema::ID => 'b1' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() ) ;
        $this->assertSame( [ 'Dune' , 9 ] , $this->titleAndPrice() ) ;
    }

    // ---- harness ---------------------------------------------------------

    /**
     * The `result` of an answer.
     */
    private function answerOf( Response $response ) :array
    {
        $response->getBody()->rewind() ;

        return json_decode( $response->getBody()->getContents() , true )[ Output::RESULT ] ?? [] ;
    }

    /**
     * The controller of the books, with the given payload.
     *
     * @throws Throwable
     */
    private function books( ?array $payload = null ) :DocumentsController
    {
        [ $container , $init , $arangodb ] = $this->wiring( $payload ) ;

        $model = new Documents( $container , [ Arango::DATABASE => $arangodb , AQL::COLLECTION => self::BOOKS , AQL::LAZY => false ] ) ;

        return new DocumentsController( $container , [ ...$init , ControllerParam::MODEL => $model ] ) ;
    }

    /**
     * The two ends of the loan, as the route gives them.
     *
     * @return array<string,string>
     */
    private function ends() :array
    {
        return [ Schema::ID => 'ann' , EdgesController::TARGET_ID => 'b1' ] ;
    }

    /**
     * Posts the loan of the book to the reader.
     *
     * @throws Throwable
     */
    private function lend( ?array $payload = null , array $init = [] ) :Response
    {
        return $this->loans( $payload )->post( $this->request( HttpMethod::POST , self::BODY ) , $this->response() , $this->ends() , $init ) ;
    }

    /**
     * The controller of the loans, with the given payload.
     *
     * @throws Throwable
     */
    private function loans( ?array $payload = null ) :EdgesController
    {
        [ $container , $init , $arangodb ] = $this->wiring( $payload ) ;

        $books   = new Documents( $container , [ Arango::DATABASE => $arangodb , AQL::COLLECTION => self::BOOKS   , AQL::LAZY => false ] ) ;
        $readers = new Documents( $container , [ Arango::DATABASE => $arangodb , AQL::COLLECTION => self::READERS , AQL::LAZY => false ] ) ;

        $loans = new Edges( $container ,
        [
            Arango::DATABASE => $arangodb   ,
            AQL::COLLECTION  => self::LOANS ,
            AQL::FROM        => $readers    ,
            AQL::TO          => $books      ,
            AQL::LAZY        => false       ,
        ]) ;

        $loans->fields = [ 'since' => [] , 'verified' => [ Field::REQUIRES => 'loans.verified:read' ] ] ;

        $container->set( 'loans.service' , $loans ) ;

        return new EdgesController( $container , [ ...$init , EdgesController::EDGES => 'loans.service' ] ) ;
    }

    private function request( string $method , array $body = [] ) :mixed
    {
        return new ServerRequestFactory()->createServerRequest( $method , '/' )->withParsedBody( $body ) ;
    }

    private function response() :Response
    {
        return new ResponseFactory()->createResponse() ;
    }

    /**
     * The only document of a collection, read straight from the database.
     *
     * @throws ArangoException
     */
    private function stored( string $collection ) :array
    {
        foreach ( self::$db->query( 'FOR doc IN ' . $collection . ' RETURN doc' ) as $row )
        {
            return (array) $row ;
        }

        return [] ;
    }

    /**
     * @throws ArangoException
     */
    private function titleAndPrice() :array
    {
        $book = $this->stored( self::BOOKS ) ;

        return [ $book[ 'title' ] ?? null , $book[ 'price' ] ?? null ] ;
    }

    /**
     * The container, the shared init of a controller and the database.
     *
     * @return array{0:Container,1:array,2:ArangoDB}
     *
     * @throws Throwable
     */
    private function wiring( ?array $payload ) :array
    {
        $config   = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arangodb = new ArangoDB( [ ...( $config[ 'arango' ] ?? [] ) , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        AppFactory::setContainer( $container ) ;
        $app = AppFactory::create() ;

        $init = [ ControllerParam::APP => $app , ControllerParam::ROUTER => $app->getRouteCollector()->getRouteParser() ] ;

        if ( $payload !== null )
        {
            $init[ ControllerParam::PAYLOAD ] = $payload ;
        }

        return [ $container , $init , $arangodb ] ;
    }
}
