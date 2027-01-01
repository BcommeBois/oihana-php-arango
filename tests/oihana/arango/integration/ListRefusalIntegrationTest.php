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
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Bound;
use oihana\arango\models\enums\filters\FilterType;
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
 * Live proof, through a real `DocumentsController` and a real store, of what `?search=`, `?filter=`, `?sort=` and
 * `?bounds=` answer : a `400` when they cannot be read, and the right documents when they can.
 *
 * Five documents, one of them empty : a dropped condition answers all five.
 */
#[Group( 'integration' )]
final class ListRefusalIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_list_refusal_it' ;

    private const string COLLECTION = 'plans' ;

    private const array PARIS = [ 'latitude' => 48.8566 , 'longitude' => 2.3522 ] ;

    protected static function seed( Database $db ) :void
    {
        $plans = $db->collection( self::COLLECTION ) ;
        $plans->create() ;
        $plans->insert( [ '_key' => 'p1' , 'name' => 'plan_a'     , 'active' => true  , 'width' => 1.2 , 'geo' => self::PARIS , 'marks' => [ 1 , 2 , 3 , 4 ] , 'vector' => [ 1 , 0 ] , 'created' => '2026-06-15T10:00:00' , 'address' => [ 'city' => 'Nantes' ] ] ) ;
        $plans->insert( [ '_key' => 'p2' , 'name' => 'planXa'     , 'active' => false , 'width' => 1.7 , 'geo' => [ 'latitude' => 50.6292 , 'longitude' => 3.0573 ] , 'marks' => [ 9 ] , 'vector' => [ 0 , 1 ] , 'created' => '2026-06-15T08:00:00' , 'address' => [ 'city' => 'Lille' ] ] ) ;
        $plans->insert( [ '_key' => 'p3' , 'name' => '100% oak'   , 'active' => true  , 'width' => 900 , 'address' => [ 'city' => 'Brest' ] ] ) ;
        $plans->insert( [ '_key' => 'p4' , 'name' => 'a\\b'       , 'active' => false , 'width' => 4 ] ) ;
        $plans->insert( [ '_key' => 'p5' ] ) ;
    }

    /**
     * @param array<string, mixed> $query
     */
    private function list( array $query ) :Response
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
            AQL::FIELDS      => [ '_key' => [] , 'title' => [ Field::FILTER => Filter::TRANSLATE ] ] ,
            AQL::SEARCHABLE  => [ 'name' ] ,
            AQL::SORTABLE    => [ '_key' => '_key' , 'city' => [ 'address' , 'city' ] , 'title' => 'title' ] ,
            AQL::GROUPABLE   => [ 'active' => 'active' ] ,
            AQL::BOUNDS      => [ 'width' => [ Bound::MAX => 500 ] ] ,
            AQL::FILTERS     =>
            [
                'name'    => FilterType::STRING ,
                'active'  => FilterType::BOOL ,
                'created' => FilterType::DATE ,
                'marks'   => FilterType::ARRAY ,
                'vector'  => FilterType::ARRAY ,
                'geo'     => FilterType::GEO ,
                'either'  => static fn( array $init , array &$binds , string $docRef ) :string => $docRef . '.width > 100 || ' . $docRef . '.width == 1.2' ,
                'outsize' => static fn( array $init , array &$binds , string $docRef ) :string => '(' . $docRef . '.width > 100) || (' . $docRef . '.width == 1.2)' ,
            ] ,
        ]) ;

        $controller = new DocumentsController( $container ,
        [
            ControllerParam::APP    => $app ,
            ControllerParam::ROUTER => $app->getRouteCollector()->getRouteParser() ,
            ControllerParam::MODEL  => $model ,
        ]) ;

        if ( is_array( $query[ ControllerParam::FILTER ] ?? null ) )
        {
            $query[ ControllerParam::FILTER ] = json_encode( $query[ ControllerParam::FILTER ] , JSON_PRESERVE_ZERO_FRACTION ) ;
        }

        $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/' )->withQueryParams( [ ControllerParam::SORT => '_key' , ...$query ] ) ;

        return $controller->list( $request , new ResponseFactory()->createResponse() ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, array<int, string>}>
     */
    public static function read() :array
    {
        $all    = [ 'p1' , 'p2' , 'p3' , 'p4' , 'p5' ] ;
        $filter = static fn( array $filter ) :array => [ ControllerParam::FILTER => $filter ] ;

        return
        [
            'a word'                         => [ [ 'search' => 'oak' ]     , [ 'p3' ] ] ,
            'a word and a final comma'       => [ [ 'search' => 'oak,' ]    , [ 'p3' ] ] ,
            'spaces around a word'           => [ [ 'search' => ' oak , ' ] , [ 'p3' ] ] ,
            'an underscore'                  => [ [ 'search' => 'plan_a' ]  , [ 'p1' ] ] ,
            'a percent'                      => [ [ 'search' => '%' ]       , [ 'p3' ] ] ,
            'a backslash'                    => [ [ 'search' => 'a\\b' ]    , [ 'p4' ] ] ,
            'no word at all'                 => [ [ 'search' => ' , ' ]     , $all     ] ,
            'true'                           => [ $filter( [ 'key' => 'active' , 'val' => true  ] ) , [ 'p1' , 'p3' ] ] ,
            'false'                          => [ $filter( [ 'key' => 'active' , 'val' => false ] ) , [ 'p2' , 'p4' ] ] ,
            'null'                           => [ $filter( [ 'key' => 'active' , 'val' => null  ] ) , [ 'p5' ]        ] ,
            'within 5 km'                    => [ $filter( [ 'key' => 'geo' , 'val' => self::PARIS , 'max' => 5000 ] ) , [ 'p1' ] ] ,
            'beyond 5 km'                    => [ $filter( [ 'key' => 'geo' , 'val' => self::PARIS , 'min' => 5000 ] ) , [ 'p2' ] ] ,
            'a date and its timezone'        => [ $filter( [ 'key' => 'created' , 'op' => 'between' , 'min' => '2026-06-15T09:00:00' , 'max' => '2026-06-15T11:00:00' , 'tz' => 'Europe/Paris' ] ) , [ 'p2' ] ] ,
            'findFirst from a start'         => [ $filter( [ 'key' => 'name' , 'val' => 5 , 'alt' => [ [ 'findFirst' , 'a' , 3 ] ] ] ) , [ 'p1' , 'p2' ] ] ,
            'findFirst in the whole text'    => [ $filter( [ 'key' => 'name' , 'val' => 6 , 'alt' => [ [ 'findFirst' , 'ak' ] ] ] ) , [ 'p3' ] ] ,
            'findLast in the whole text'     => [ $filter( [ 'key' => 'name' , 'val' => 5 , 'alt' => [ [ 'findLast' , 'a' ] ] ] ) , [ 'p1' , 'p2' ] ] ,
            'percentile, interpolation'      => [ $filter( [ 'key' => 'marks' , 'val' => 2.5 , 'alt' => [ [ 'percentile' , 50 , 'interpolation' ] ] ] ) , [ 'p1' ] ] ,
            'percentile, rank'               => [ $filter( [ 'key' => 'marks' , 'val' => 2   , 'alt' => [ [ 'percentile' , 50 , 'rank' ] ] ] ) , [ 'p1' ] ] ,
            'cosSimilarity with a list'      => [ $filter( [ 'key' => 'vector' , 'op' => 'gt' , 'val' => 0.9 , 'alt' => [ [ 'cosSimilarity' , [ 1 , 0 ] ] ] ] ) , [ 'p1' ] ] ,
            'dateLocalToUTC'                 => [ $filter( [ 'key' => 'created' , 'val' => '2026-06-15T08:00:00.000Z' , 'alt' => [ [ 'dateLocalToUTC' , 'Europe/Paris' ] ] ] ) , [ 'p1' ] ] ,
            'dateUTCToLocal'                 => [ $filter( [ 'key' => 'created' , 'val' => '2026-06-15T10:00:00.000' , 'alt' => [ [ 'dateUTCToLocal' , 'Europe/Paris' ] ] ] ) , [ 'p2' ] ] ,
            'a function'                     => [ $filter( [ 'key' => 'outsize' ] ) , [ 'p1' , 'p3' ] ] ,
            'the negation of a function'     => [ $filter( [ 'not' , [ 'key' => 'outsize' ] ] ) , [ 'p2' , 'p4' , 'p5' ] ] ,
            'a function in a group'          => [ $filter( [ 'and' , [ 'key' => 'active' , 'val' => false ] , [ 'key' => 'either' ] ] ) , [] ] ,
            'a function beside a search'     => [ [ ...$filter( [ 'key' => 'either' ] ) , 'search' => 'plan' ] , [ 'p1' ] ] ,
            'a path written as a list'       => [ [ 'sort' => '-city' ] , [ 'p1' , 'p2' , 'p3' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $query
     * @param array<int, string>   $expected
     */
    #[DataProvider( 'read' )]
    public function testAReadListAnswersItsDocuments( array $query , array $expected ) :void
    {
        $response = $this->list( $query ) ;
        $payload  = json_decode( (string) $response->getBody() , true ) ;
        $keys     = array_column( $payload[ Output::RESULT ] ?? [] , '_key' ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() , (string) $response->getBody() ) ;
        $this->assertSame( $expected , isset( $query[ ControllerParam::SORT ] ) ? array_slice( $keys , 0 , count( $expected ) ) : $keys ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refused() :array
    {
        $filter = static fn( array $filter ) :array => [ ControllerParam::FILTER => $filter ] ;

        return
        [
            'the text true'               => [ $filter( [ 'key' => 'active' , 'val' => 'true' ] ) , 'active' ] ,
            'one for true'                => [ $filter( [ 'key' => 'active' , 'val' => 1 ] ) , 'active' ] ,
            'an unknown timezone'         => [ $filter( [ 'key' => 'created' , 'val' => '2026-06-15' , 'tz' => 'Nowhere' ] ) , 'Nowhere' ] ,
            'an unknown timezone, alt'    => [ $filter( [ 'key' => 'created' , 'val' => '2026-06-15' , 'alt' => [ [ 'dateLocalToUTC' , 'Nowhere' ] ] ] ) , 'Nowhere' ] ,
            'half a point'                => [ $filter( [ 'key' => 'geo' , 'val' => [ 'latitude' => 48.85 ] , 'max' => 5000 ] ) , 'longitude' ] ,
            'no radius'                   => [ $filter( [ 'key' => 'geo' , 'val' => self::PARIS ] ) , 'radius' ] ,
            'another operator'            => [ $filter( [ 'key' => 'geo' , 'op' => 'eq' , 'val' => self::PARIS , 'max' => 5000 ] ) , 'distance' ] ,
            'the timezone of the server'  => [ $filter( [ 'key' => 'created' , 'val' => 'UTC' , 'alt' => 'dateTimezone' ] ) , 'dateTimezone' ] ,
            'an unknown percentile'       => [ $filter( [ 'key' => 'marks' , 'val' => 2 , 'alt' => [ [ 'percentile' , 50 , 'median' ] ] ] ) , 'percentile' ] ,
            'an undeclared group key'     => [ [ 'groupBy' => 'city' ] , 'The group key \\"city\\" is not groupable.' ] ,
            'a group key beside another'  => [ [ 'group' => '{"by":"active,city","count":true}' ] , 'city' ] ,
            'bounds with brackets'        => [ [ 'bounds' => [ 'width' ] ] , 'bounds' ] ,
            'groupBy with brackets'       => [ [ 'groupBy' => [ 'active' ] ] , 'groupBy' ] ,
            'facetCounts with brackets'   => [ [ 'facetCounts' => [ 'active' ] ] , 'facetCounts' ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider( 'refused' )]
    public function testAListThatCannotBeReadAnswersABadRequest( array $query , string $named ) :void
    {
        $response = $this->list( $query ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() , (string) $response->getBody() ) ;
        $this->assertStringContainsString( $named , (string) $response->getBody() ) ;
    }

    /**
     * Four documents hold a width, three of them under the maximum : the fifth, without a width, was counted.
     */
    public function testAMaximumCountsTheDocumentsThatHoldAValue() :void
    {
        $response = $this->list( [ 'bounds' => 'width' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() , (string) $response->getBody() ) ;
        $this->assertStringContainsString( '"count":3' , (string) preg_replace( '/\s+/' , '' , (string) $response->getBody() ) ) ;
    }

    public function testAnUnknownLanguageStillSorts() :void
    {
        $response = $this->list( [ 'lang' => 'zz' , 'sort' => 'title' ] ) ;

        $this->assertSame( HttpStatusCode::OK , $response->getStatusCode() , (string) $response->getBody() ) ;
    }
}
