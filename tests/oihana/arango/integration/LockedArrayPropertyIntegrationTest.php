<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use Psr\Http\Message\ResponseInterface as Response;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\ArrayPropertyController;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\ArrayMode;

use oihana\controllers\enums\ControllerParam;
use oihana\enums\Output;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof that the element-level operations of a list ({@see ArrayPropertyController}) follow its lock.
 *
 * Without the right, asking whether a value is in the list answers `404`, as for an absent one, and a write is done but
 * only answers what a `GET` of the property would.
 *
 * The staff member holds three lists : `labels`, locked ; `skills`, open ; `reviews`, open, targeted by key, with a
 * locked `score` inside each element.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class LockedArrayPropertyIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_locked_array_it' ;

    private const string STAFF = 'staff' ;

    private const string SUBJECT = 'staff:private' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $db->collection( self::STAFF )->create() ;
    }

    /**
     * Each case writes : the document is restored before every one of them.
     *
     * @throws ArangoException
     */
    protected function setUp() :void
    {
        parent::setUp() ;

        self::$db->query( 'FOR doc IN ' . self::STAFF . ' REMOVE doc IN ' . self::STAFF ) ;

        self::$db->collection( self::STAFF )->insert
        ([
            '_key'    => 'ann' ,
            'labels'  => [ 'late' , 'moving' ] ,
            'skills'  => [ 'php' , 'aql' ] ,
            'reviews' => [ [ 'id' => 'r1' , 'title' => 'spring' , 'score' => 2 ] , [ 'id' => 'r2' , 'title' => 'autumn' , 'score' => 5 ] ] ,
        ]) ;
    }

    /**
     * Whether a value is in a locked list : the two answers are the same, to the letter.
     */
    public function testAPresentValueOfALockedListAnswersAsAnAbsentOne() :void
    {
        $present = $this->call( 'labels' , 'hasItem' , 'late'    , granted: false ) ;
        $absent  = $this->call( 'labels' , 'hasItem' , 'unknown' , granted: false ) ;

        $this->assertSame( 404 , $present->getStatusCode() ) ;
        $this->assertSame( 404 , $absent->getStatusCode()  ) ;
        $this->assertSame( (string) $absent->getBody() , (string) $present->getBody() ) ;

        foreach ( [ true , null ] as $granted )
        {
            $this->assertSame( 200 , $this->call( 'labels' , 'hasItem' , 'late'    , granted: $granted )->getStatusCode() ) ;
            $this->assertSame( 404 , $this->call( 'labels' , 'hasItem' , 'unknown' , granted: $granted )->getStatusCode() ) ;
        }
    }

    /**
     * An open list does not change, and neither does the key of an element which holds a locked field : only the key is
     * read. The whole element, compared by value, would tell the locked field.
     */
    public function testAnOpenListStillAnswers() :void
    {
        $review = [ 'id' => 'r1' , 'title' => 'spring' , 'score' => 2 ] ;

        $this->assertSame( 200 , $this->call( 'skills'  , 'hasItem' , 'php' , granted: false )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->call( 'reviews' , 'hasItem' , 'r1'  , granted: false )->getStatusCode() ) ;

        $this->assertSame( 404 , $this->call( 'reviews' , 'hasItem' , $review , granted: false , itemKey: null )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->call( 'reviews' , 'hasItem' , $review , granted: true  , itemKey: null )->getStatusCode() ) ;
    }

    /**
     * The key of the elements may be the locked field.
     */
    public function testALockedKeyTellsNothing() :void
    {
        $this->assertSame( 404 , $this->call( 'reviews' , 'hasItem' , 5 , granted: false , itemKey: 'score' )->getStatusCode() ) ;
        $this->assertSame( 200 , $this->call( 'reviews' , 'hasItem' , 5 , granted: true  , itemKey: 'score' )->getStatusCode() ) ;
    }

    /**
     * The writes on a locked list : the operation, its value, its body, and the list stored after it.
     *
     * @return array<string,array{0:string,1:mixed,2:array<string,mixed>,3:array<int,string>}>
     */
    public static function writes() :array
    {
        return
        [
            'add'    => [ 'addItem'    , null     , [ Arango::VALUE    => 'new' ] , [ 'late' , 'moving' , 'new' ] ] ,
            'remove' => [ 'removeItem' , 'late'   , []                            , [ 'moving' ]                  ] ,
            'move'   => [ 'moveItem'   , 'moving' , [ Arango::POSITION => 0     ] , [ 'moving' , 'late' ]         ] ,
        ] ;
    }

    #[DataProvider( 'writes' )]
    public function testAWriteOnALockedListIsDoneButDoesNotShowIt( string $method , mixed $value , array $body , array $expected ) :void
    {
        $response = $this->call( 'labels' , $method , $value , $body , granted: false ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertNull( $this->served( $response ) ) ;
        $this->assertSame( $expected , $this->stored( 'labels' ) ) ;
    }

    #[DataProvider( 'writes' )]
    public function testAWriteStillAnswersTheListWithTheRight( string $method , mixed $value , array $body , array $expected ) :void
    {
        $this->assertSame( $expected , $this->served( $this->call( 'labels' , $method , $value , $body , granted: true ) ) ) ;
    }

    /**
     * The writes on a list whose elements hold a locked field : the operation, its value, its body, and the titles
     * expected in the answer.
     *
     * @return array<string,array{0:string,1:mixed,2:array<string,mixed>,3:array<int,string>}>
     */
    public static function keyedWrites() :array
    {
        return
        [
            'add'     => [ 'addItem'      , null , [ Arango::VALUE => [ 'id' => 'r3' , 'title' => 'winter' , 'score' => 4 ] ] , [ 'spring' , 'autumn' , 'winter' ] ] ,
            'remove'  => [ 'removeItem'   , 'r1' , []                                                                         , [ 'autumn' ]                       ] ,
            'move'    => [ 'moveItem'     , 'r2' , [ Arango::POSITION => 0 ]                                                  , [ 'autumn' , 'spring' ]            ] ,
            'reorder' => [ 'reorderItems' , null , [ Arango::VALUE => [ 'r2' , 'r1' ] ]                                       , [ 'autumn' , 'spring' ]            ] ,
            'update'  => [ 'updateItem'   , 'r1' , [ 'title' => 'summer' ]                                                    , [ 'summer' , 'autumn' ]            ] ,
        ] ;
    }

    #[DataProvider( 'keyedWrites' )]
    public function testAWriteLeavesTheLockedFieldOfTheElementsOut( string $method , mixed $value , array $body , array $titles ) :void
    {
        $refused = $this->served( $this->call( 'reviews' , $method , $value , $body , granted: false ) ) ;

        $this->assertSame( $titles , array_column( $refused , 'title' ) ) ;
        $this->assertSame( []      , array_column( $refused , 'score' ) ) ;

        $this->assertCount( count( $titles ) , array_column( $this->stored( 'reviews' ) , 'score' ) ) ;
    }

    public function testAWriteStillAnswersTheWholeElementsWithTheRight() :void
    {
        $granted = $this->served( $this->call( 'reviews' , 'moveItem' , 'r2' , [ Arango::POSITION => 0 ] , granted: true ) ) ;

        $this->assertSame( [ 5 , 2 ] , array_column( $granted , 'score' ) ) ;
    }

    /**
     * A controller that answers the owner reads it under the same rights.
     */
    public function testTheOwnerIsServedWithoutItsLockedParts() :void
    {
        $owner = $this->served( $this->call( 'labels' , 'addItem' , null , [ Arango::VALUE => 'new' ] , granted: false , more: [ ArrayPropertyController::RESPOND_WITH_OWNER => true ] ) ) ;

        $this->assertArrayNotHasKey( 'labels' , $owner ) ;
        $this->assertSame( [ 'php' , 'aql' ]       , $owner[ 'skills' ] ) ;
        $this->assertSame( [ 'spring' , 'autumn' ] , array_column( $owner[ 'reviews' ] , 'title' ) ) ;
        $this->assertSame( []                      , array_column( $owner[ 'reviews' ] , 'score' ) ) ;
    }

    /**
     * Calls one operation of a list, as a route does.
     *
     * @param string              $property The list.
     * @param string              $method   The operation.
     * @param mixed               $value    The value of the route, `null` when the body holds it.
     * @param array<string,mixed> $body     The body of the request.
     * @param bool|null           $granted  Whether the caller holds the right ; `null` without any check.
     * @param string|null         $itemKey  The key of the reviews.
     * @param array<string,mixed> $more     What else the controller declares.
     */
    private function call( string $property , string $method , mixed $value , array $body = [] , ?bool $granted = null , ?string $itemKey = 'id' , array $more = [] ) :Response
    {
        $config    = initConfig( basePath : dirname( __DIR__ , 4 ) . '/configs' , file : 'config.toml' )[ 'arango' ] ?? [] ;
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        AppFactory::setContainer( $container ) ;
        $app = AppFactory::create() ;

        $model = new Documents( $container ,
        [
            Arango::DATABASE => new ArangoDB( [ ...$config , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ,
            AQL::COLLECTION  => self::STAFF ,
            AQL::LAZY        => false ,
            AQL::ARRAYS      =>
            [
                'labels'  => [ Arango::MODE => ArrayMode::LIST ] ,
                'skills'  => [ Arango::MODE => ArrayMode::LIST ] ,
                'reviews' => [ Arango::MODE => ArrayMode::LIST , Arango::ITEM_KEY => $itemKey ] ,
            ] ,
            AQL::FIELDS      =>
            [
                'labels'  => [ Field::REQUIRES => self::SUBJECT ] ,
                'skills'  => [] ,
                'reviews' => [ Field::FILTER => Filter::MAP , Field::FIELDS =>
                [
                    'id'    => [] ,
                    'title' => [] ,
                    'score' => [ Field::REQUIRES => self::SUBJECT ] ,
                ]] ,
            ] ,
        ]) ;

        $controller = new ArrayPropertyController( $container ,
        [
            ArrayPropertyController::PROPERTY => $property ,
            ControllerParam::APP              => $app ,
            ControllerParam::MODEL            => $model ,
            ControllerParam::ROUTER           => $app->getRouteCollector()->getRouteParser() ,
            ...$more ,
        ]) ;

        return $controller->$method
        (
            new ServerRequestFactory()->createServerRequest( 'POST' , '/' )->withParsedBody( $body ) ,
            new ResponseFactory()->createResponse() ,
            [ Arango::ID => 'ann' , ...( $value === null ? [] : [ Arango::VALUE => $value ] ) ] ,
            $granted === null ? [] : [ Arango::AUTHORIZER => static fn() :bool => $granted ]
        ) ;
    }

    /**
     * The `result` of an answer.
     */
    private function served( Response $response ) :mixed
    {
        return json_decode( (string) $response->getBody() , true )[ Output::RESULT ] ?? null ;
    }

    /**
     * What the database holds, without any lock.
     */
    private function stored( string $property ) :mixed
    {
        return self::$db->query( 'FOR doc IN ' . self::STAFF . ' RETURN doc.' . $property )->all()[ 0 ] ;
    }
}
