<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use oihana\arango\clients\Database;
use oihana\arango\controllers\DocumentsController;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Facet;
use oihana\controllers\enums\ControllerParam;
use oihana\enums\Output;
use oihana\enums\http\HttpStatusCode;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

use function oihana\init\initConfig;

/**
 * Live proof, through a real `DocumentsController` and a real store, of what `?facets=` answers : a `400` when it
 * cannot be read, and the right documents when it can.
 *
 * Five documents, one of them without any list : a dropped facet answers all five.
 */
#[Group( 'integration' )]
final class FacetRefusalIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_facet_refusal_it' ;

    private const string COLLECTION = 'tasks' ;

    protected static function seed( Database $db ) :void
    {
        $tasks = $db->collection( self::COLLECTION ) ;
        $tasks->create() ;
        $tasks->insert( [ '_key' => 't1' , 'team' => 'dev' , 'level' => 1.4 , 'marks' => [ 9 ]  , 'steps' => [ [ 'name' => 'cut' , 'kind' => 'oak' , 'cost' => 5 ] ] ] ) ;
        $tasks->insert( [ '_key' => 't2' , 'team' => 'qa'  , 'level' => 1.6 , 'marks' => [ 8 ]  , 'steps' => [ [ 'name' => 'cut' , 'kind' => 'elm' , 'cost' => 7 ] ] ] ) ;
        $tasks->insert( [ '_key' => 't3' , 'team' => 'ops' , 'level' => 3   , 'marks' => []     , 'steps' => [ [ 'name' => 'dry' , 'kind' => 'elm' , 'cost' => 9 ] ] ] ) ;
        $tasks->insert( [ '_key' => 't4' , 'team' => 'art' , 'level' => 4   ] ) ;
        $tasks->insert( [ '_key' => 't5' , 'team' => 'art' , 'level' => 5   , 'marks' => null   , 'steps' => 'none' ] ) ;
    }

    private function list( mixed $facets ) :Response
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        AppFactory::setContainer( $container ) ;
        $app = AppFactory::create() ;

        $model = new Documents( $container ,
        [
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ,
            AQL::COLLECTION  => self::COLLECTION ,
            AQL::LAZY        => false ,
            AQL::FIELDS      => [ '_key' => [] , 'steps' => [ Field::FIELDS => [ 'name' => [] , 'kind' => [] , 'cost' => [ Field::REQUIRES => 'steps:cost' ] ] ] ] ,
            AQL::SORTABLE    => [ '_key' => '_key' ] ,
            Arango::FACETS   =>
            [
                'team'  => [ Facet::TYPE => Facet::FIELD ] ,
                'level' => [ Facet::TYPE => Facet::FIELD ] ,
                'marks' => [ Facet::TYPE => Facet::IN ] ,
                'steps' => [ Facet::TYPE => Facet::ARRAY_COMPLEX , AQL::FIELDS => [ 'name' , 'kind' , 'cost' ] ] ,
            ] ,
        ]) ;

        // A caller who holds no permission : what the session of a real request would tell the model.
        $controller = new class( $container ,
        [
            ControllerParam::APP    => $app ,
            ControllerParam::ROUTER => $app->getRouteCollector()->getRouteParser() ,
            ControllerParam::MODEL  => $model ,
        ]) extends DocumentsController
        {
            protected function beforeModelCall( ?Request $request , array &$init ) :void
            {
                $init[ Arango::AUTHORIZER ] = static fn() :bool => false ;
            }
        } ;

        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/' )
                 ->withQueryParams( [ ControllerParam::FACETS => json_encode( $facets ) , ControllerParam::SORT => '_key' ] ) ;

        return $controller->list( $request , new ResponseFactory()->createResponse() ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, array<int, string>}>
     */
    public static function read() :array
    {
        $all = [ 't1' , 't2' , 't3' , 't4' , 't5' ] ;

        return
        [
            'one value'                           => [ [ 'team'  => 'dev' ]                                                            , [ 't1' ]        ] ,
            'two wanted, one excluded'            => [ [ 'team'  => 'dev,qa,-ops' ]                                                    , [ 't1' , 't2' ] ] ,
            'the same, excluded first'            => [ [ 'team'  => '-ops,dev,qa' ]                                                    , [ 't1' , 't2' ] ] ,
            'only excluded'                       => [ [ 'team'  => '-dev,-art' ]                                                      , [ 't2' , 't3' ] ] ,
            'a list facet, a lone number'         => [ [ 'marks' => 9 ]                                                                , [ 't1' ]        ] ,
            'between, through an alt'             => [ [ 'level' => [ 'op' => 'between' , 'min' => 2 , 'max' => 3 , 'alt' => 'rnd' ] ] , [ 't2' , 't3' ] ] ,
            'a document without the list'         => [ [ 'steps' => [ 'name' => 'cut' ] ]                                              , [ 't1' , 't2' ] ] ,
            'a list of values, and another field' => [ [ 'steps' => [ 'name' => [ 'cut' , 'dry' ] , 'kind' => 'elm' ] ]                , [ 't2' , 't3' ] ] ,
            'a wanted and an excluded sub-value'  => [ [ 'steps' => [ 'name' => [ '-dry' , 'cut' ] ] ]                                 , [ 't1' , 't2' ] ] ,
            'a hidden sub-field'                  => [ [ 'steps' => [ 'cost' => 5 ] ]                                                  , []              ] ,
            'an empty list'                       => [ [ 'marks' => [] ]                                                               , $all            ] ,
            'an empty object'                     => [ [ 'steps' => [] ]                                                               , $all            ] ,
            'between without a bound'             => [ [ 'level' => [ 'op' => 'between' , 'min' => null ] ]                            , $all            ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $facets
     * @param array<int, string>   $expected
     */
    #[DataProvider( 'read' )]
    public function testAReadFacetAnswersItsDocuments( array $facets , array $expected ) :void
    {
        $response = $this->list( $facets ) ;
        $payload  = json_decode( (string) $response->getBody() , true ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() , (string) $response->getBody() ) ;
        $this->assertSame( $expected , array_column( $payload[ Output::RESULT ] ?? [] , '_key' ) ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refused() :array
    {
        return
        [
            'an unknown facet'     => [ [ 'tean'  => 'dev' ]                            , 'tean'   ] ,
            'an unknown operator'  => [ [ 'team'  => [ 'op' => 'bogus' , 'val' => 1 ] ] , 'bogus'  ] ,
            'no value'             => [ [ 'team'  => [ 'op' => 'eq' ] ]                 , 'team'   ] ,
            'an unknown sub-field' => [ [ 'steps' => [ 'secret' => 5 ] ]                , 'secret' ] ,
            'a text for an object' => [ [ 'steps' => 'cut' ]                            , 'steps'  ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $facets
     */
    #[DataProvider( 'refused' )]
    public function testAFacetThatCannotBeReadAnswersABadRequest( array $facets , string $named ) :void
    {
        $response = $this->list( $facets ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() , (string) $response->getBody() ) ;
        $this->assertStringContainsString( $named , (string) $response->getBody() ) ;
    }
}
