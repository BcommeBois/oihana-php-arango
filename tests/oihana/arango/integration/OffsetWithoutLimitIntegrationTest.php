<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use oihana\arango\clients\collection\enums\CollectionType;
use oihana\arango\clients\Database;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\controllers\enums\ControllerParam;
use oihana\enums\Output;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

use function oihana\arango\db\operations\aqlLimit;
use function oihana\init\initConfig;

/**
 * Live proof that an offset skips documents without a limit, and that the server takes the limit written for it.
 *
 * Three users, sorted by name : a dropped offset answers Alice first.
 */
#[Group( 'integration' )]
final class OffsetWithoutLimitIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_offset_without_limit_it' ;

    private const array ALL = [ 'alice' , 'bob' , 'zoe' ] ;

    private Container $container ;

    private Documents $users ;

    private Edges $follows ;

    protected static function seed( Database $db ) :void
    {
        $users   = $db->collection( 'users' ) ;
        $follows = $db->collection( 'follows' ) ;

        $users->create() ;
        $follows->create( [ 'type' => CollectionType::EDGE ] ) ;

        foreach ( [ 'alice' => 'Lyon' , 'bob' => 'Nantes' , 'zoe' => 'Paris' ] as $key => $city )
        {
            $users->insert( [ '_key' => $key , 'name' => ucfirst( $key ) , 'city' => $city ] ) ;
            $follows->insert( [ '_from' => 'users/alice' , '_to' => 'users/' . $key ] ) ;
        }
    }

    protected function setUp() :void
    {
        parent::setUp() ;

        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;
        $base   = [ AQL::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) , AQL::LAZY => false ] ;

        $this->container = new Container() ;
        $this->container->set( LoggerInterface::class , new NullLogger() ) ;

        $this->users = new Documents( $this->container ,
        [
            ...$base ,
            AQL::COLLECTION   => 'users' ,
            AQL::SORTABLE     => [ 'name' ] ,
            AQL::SORT_DEFAULT => 'name' ,
            AQL::GROUPABLE    => [ 'city' ] ,
        ]) ;
        $this->container->set( 'users' , $this->users ) ;

        $this->follows = new Edges( $this->container , [ ...$base , AQL::COLLECTION => 'follows' , AQL::FROM => 'users' , AQL::TO => 'users' ] ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, array<int, string>, int}>
     */
    public static function pages() :array
    {
        return
        [
            'neither'                       => [ []                                               , self::ALL           , 0 ] ,
            'a limit'                       => [ [ Arango::LIMIT => 2 ]                           , [ 'alice' , 'bob' ] , 3 ] ,
            'a limit and an offset'         => [ [ Arango::LIMIT => 1 , Arango::OFFSET => 1 ]     , [ 'bob' ]           , 3 ] ,
            'an offset'                     => [ [ Arango::OFFSET => 1 ]                          , [ 'bob' , 'zoe' ]   , 3 ] ,
            'an offset, and a limit of 0'   => [ [ Arango::LIMIT => 0 , Arango::OFFSET => 2 ]     , [ 'zoe' ]           , 3 ] ,
            'an offset, and a null limit'   => [ [ Arango::LIMIT => null , Arango::OFFSET => 2 ]  , [ 'zoe' ]           , 3 ] ,
            'an offset beyond the last one' => [ [ Arango::OFFSET => 9 ]                          , []                  , 3 ] ,
            'a negative offset'             => [ [ Arango::OFFSET => -1 ]                         , self::ALL           , 0 ] ,
            'a limit, a negative offset'    => [ [ Arango::LIMIT => 2 , Arango::OFFSET => -1 ]    , [ 'alice' , 'bob' ] , 3 ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $page
     * @param array<int, string>   $expected
     */
    #[DataProvider( 'pages' )]
    public function testEveryReadOfAListSkipsTheSameDocuments( array $page , array $expected , int $total ) :void
    {
        $keys = static fn( iterable $documents ) :array => array_map( static fn( $user ) => $user->_key , [ ...$documents ] ) ;

        $this->assertSame( $expected , $keys( $this->users->list( $page ) ) ) ;
        $this->assertSame( $total , $this->users->foundRows() ) ;

        $this->assertSame( $expected , $keys( $this->users->stream( $page ) ) ) ;
        $this->assertSame( $total , $this->users->foundRows() ) ;

        $this->assertSame( $expected , $keys( $this->follows->getOutboundVertices( 'users/alice' , $page ) ) ) ;
        $this->assertCount( count( $expected ) , $this->users->list( [ ...$page , Arango::GROUP => 'city' ] ) ) ;
    }

    public function testTheServerTakesTheBoundLimit() :void
    {
        $binds = [] ;
        $query = 'FOR user IN users SORT user.name ' . aqlLimit( 0 , 1 , $binds ) . ' RETURN user._key' ;

        $this->assertSame( [ 'bob' , 'zoe' ] , self::$db->query( $query , $binds )->all() ) ;
    }

    public function testAUrlSkipsAndKeepsItsTotal() :void
    {
        AppFactory::setContainer( $this->container ) ;
        $app = AppFactory::create() ;

        $controller = new DocumentsController( $this->container ,
        [
            ControllerParam::APP    => $app ,
            ControllerParam::ROUTER => $app->getRouteCollector()->getRouteParser() ,
            ControllerParam::MODEL  => $this->users ,
        ]) ;

        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , '/users' )->withQueryParams( [ 'limit' => '0' , 'offset' => '1' ] ) ;
        $response = $controller->list( $request , new ResponseFactory()->createResponse() ) ;
        $payload  = json_decode( (string) $response->getBody() , true ) ;

        $this->assertSame( [ 'bob' , 'zoe' ] , array_column( $payload[ Output::RESULT ] ?? [] , '_key' ) ) ;
        $this->assertSame( 3 , $payload[ Output::TOTAL ] ?? null ) ;
    }
}
