<?php

namespace tests\oihana\arango\integration;

use Throwable;

use DI\Container;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

use oihana\arango\clients\Database;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\controllers\traits\inject\InjectFilterTrait;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterLogic;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\arango\models\enums\filters\FilterType;

use oihana\controllers\enums\ControllerParam;
use oihana\enums\Output;
use oihana\enums\http\HttpStatusCode;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\arango\db\helpers\trustedAlt;
use function oihana\init\initConfig;

/**
 * Live validation of the `alt` a controller injects with its filter : a name, a list, or a chain signed with `trustedAlt()`.
 *
 * ```
 * p1  name Alice    pattern A%      p2  name Bob     pattern A%
 * p3  name ALBERT   pattern al%     p4  name Zoe     pattern doc.pattern
 * ```
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 */
#[Group( 'integration' )]
final class InjectedAltIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_injected_alt_it' ;

    /**
     * @throws Throwable
     */
    protected static function seed( Database $db ) :void
    {
        $db->collection( 'people' )->create() ;
        $db->query
        ( '
            FOR doc IN
            [
                { _key : "p1" , name : "Alice"  , pattern : "A%"  } ,
                { _key : "p2" , name : "Bob"    , pattern : "A%"  } ,
                { _key : "p3" , name : "ALBERT" , pattern : "al%" } ,
                { _key : "p4" , name : "Zoe"    , pattern : "doc.pattern" }
            ]
            INSERT doc INTO people
        ' ) ;
    }

    /**
     * @param callable $inject Receives the controller, and the `$init` by reference.
     * @param ?array   $filter The filter of the client.
     *
     * @throws Throwable
     */
    private function list( callable $inject , ?array $filter = null ) :Response
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        AppFactory::setContainer( $container ) ;
        $app = AppFactory::create() ;

        $controller = new class( $container ,
        [
            ControllerParam::APP    => $app ,
            ControllerParam::ROUTER => $app->getRouteCollector()->getRouteParser() ,
            ControllerParam::MODEL  => new Documents( $container ,
            [
                Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ,
                AQL::COLLECTION  => 'people' ,
                AQL::LAZY        => true ,
                AQL::SORTABLE    => [ '_key' => '_key' ] ,
                AQL::FILTERS     => [ 'name' => FilterType::STRING ] ,
            ] ) ,
        ] ) extends DocumentsController
        {
            use InjectFilterTrait { injectFilter as public ; injectFilters as public ; injectFilterGroup as public ; }

            /** @var callable */
            public $inject ;

            public function list( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
            {
                ( $this->inject )( $this , $init ) ;
                return parent::list( $request , $response , $args , $init ) ;
            }
        } ;

        $controller->inject = $inject ;

        $query = [ ControllerParam::SORT => '_key' ] ;

        if ( $filter !== null )
        {
            $query[ ControllerParam::FILTER ] = json_encode( $filter ) ;
        }

        return $controller->list( new ServerRequestFactory()->createServerRequest( 'GET' , '/' )->withQueryParams( $query ) , new ResponseFactory()->createResponse() ) ;
    }

    /**
     * @return array<string,array{0:mixed,1:mixed,2:string[]}> The `alt`, the value, and the documents found.
     */
    public static function alts() :array
    {
        $like = [ 'like' , 'doc.pattern' ] ;

        return
        [
            'none'                         => [ null                                                   , 'Alice' , [ 'p1' ] ] ,
            'a name'                       => [ 'lower'                                                , 'alice' , [ 'p1' ] ] ,
            'a function and its parameter' => [ [ 'left' , 2 ]                                         , 'Al'    , [ 'p1' ] ] ,
            'a list of functions'          => [ [ 'lower' , [ 'left' , 2 ] ]                           , 'al'    , [ 'p1' , 'p3' ] ] ,
            'both sides'                   => [ [ FilterParam::KEY => 'lower' , FilterParam::VAL => true ] , 'ALICE' , [ 'p1' ] ] ,
            'a field, not signed'          => [ $like                                                  , true    , [] ] ,
            'a field, signed'              => [ trustedAlt( $like )                                    , true    , [ 'p1' ] ] ,
            'a field, signed, excluded'    => [ trustedAlt( $like )                                    , false   , [ 'p2' , 'p3' , 'p4' ] ] ,
            'a list, signed'               => [ trustedAlt( [ 'lower' , $like ] )                      , true    , [ 'p3' ] ] ,
        ] ;
    }

    /**
     * @param string[] $expected
     *
     * @throws Throwable
     */
    #[DataProvider( 'alts' )]
    public function testTheInjectedAltIsApplied( mixed $alt , mixed $value , array $expected ) :void
    {
        $segment = [ FilterParam::KEY => 'name' , FilterParam::VAL => $value , ...( $alt === null ? [] : [ FilterParam::ALT => $alt ] ) ] ;

        $ways =
        [
            'injectFilter'      => fn( $controller , array &$init ) => $controller->injectFilter( $init , 'name' , $value , alt : $alt ) ,
            'injectFilters'     => fn( $controller , array &$init ) => $controller->injectFilters( $init , [ $segment ] ) ,
            'injectFilterGroup' => fn( $controller , array &$init ) => $controller->injectFilterGroup( $init , FilterLogic::AND , [ $segment ] ) ,
        ] ;

        foreach ( $ways as $name => $inject )
        {
            $this->assertSame( $expected , $this->keys( $this->list( $inject ) ) , $name ) ;

            $narrowed = [ FilterParam::KEY => 'name' , FilterParam::OP => FilterComparator::NE , FilterParam::VAL => 'Alice' ] ;

            $this->assertSame( array_values( array_diff( $expected , [ 'p1' ] ) ) , $this->keys( $this->list( $inject , $narrowed ) ) , $name . ', with the filter of a client' ) ;
        }
    }

    /**
     * @return string[]
     */
    private function keys( Response $response ) :array
    {
        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() , (string) $response->getBody() ) ;

        return array_column( json_decode( (string) $response->getBody() , true )[ Output::RESULT ] ?? [] , '_key' ) ;
    }
}
