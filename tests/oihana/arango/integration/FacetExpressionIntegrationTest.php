<?php

namespace tests\oihana\arango\integration ;

use Closure ;

use DI\Container ;

use oihana\arango\clients\Database ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\db\ArangoDB ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\ArangoConfig ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Field ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\Search ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterType ;
use oihana\controllers\enums\ControllerParam ;
use oihana\enums\http\HttpStatusCode ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\Attributes\Group ;

use Psr\Log\LoggerInterface ;
use Psr\Log\NullLogger ;

use Slim\Factory\AppFactory ;
use Slim\Psr7\Factory\ResponseFactory ;
use Slim\Psr7\Factory\ServerRequestFactory ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\init\initConfig ;

/**
 * A computed facet : a value no document stores is counted, and chosen, like a stored one.
 *
 * A book is a `draft` until it is published, then `open` on a public shelf or `held` on another. Every answer goes through
 * a real `DocumentsController` and a real store : one that binds a value nothing reads would be refused.
 */
#[Group( 'integration' )]
final class FacetExpressionIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_facet_expression_it' ;

    private const string COLLECTION = 'books' ;

    private const string VIEW = 'booksView' ;

    /**
     * The number of times the function of the facet `state` was called.
     */
    private int $calls = 0 ;

    protected static function seed( Database $db ) :void
    {
        $books = $db->collection( self::COLLECTION ) ;
        $books->create() ;
        $books->insert( [ '_key' => 'b1' , 'title' => 'Oak'        , 'kind' => 'atlas' , 'pages' => 100 , 'published' => 2020 , 'shelf' => 'hall'  ] ) ;
        $books->insert( [ '_key' => 'b2' , 'title' => 'Oak forest' , 'kind' => 'novel' , 'pages' => 300 , 'published' => 2021 , 'shelf' => 'hall'  ] ) ;
        $books->insert( [ '_key' => 'b3' , 'title' => 'Elm'        , 'kind' => 'novel' , 'pages' => 500 , 'published' => 2022 , 'shelf' => 'desk'  ] ) ;
        $books->insert( [ '_key' => 'b4' , 'title' => 'Oak house'  , 'kind' => 'atlas' , 'pages' => 700 , 'published' => 2023 , 'shelf' => 'cave'  ] ) ;
        $books->insert( [ '_key' => 'b5' , 'title' => 'Ash'        , 'kind' => 'novel' , 'shelf' => 'hall' ] ) ;
        $books->insert( [ '_key' => 'b6' , 'title' => 'Oak table' ] ) ;
    }

    /**
     * The state of a book. It binds the public shelves under a name of its own, as two declarations of a model may.
     */
    private function state() :Closure
    {
        return function( array &$binds , string $docRef ) :string
        {
            $this->calls++ ;

            return $docRef . '.published == null ? "draft" : ( ' . $docRef . '.shelf IN ' . aqlBind( [ 'hall' , 'desk' ] , $binds , 'publicShelves' ) . ' ? "open" : "held" )' ;
        } ;
    }

    /**
     * @param array<string, mixed> $init
     */
    private function model( array $init = [] ) :Documents
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $onPublicShelf = static fn( array &$binds , string $docRef ) :string => $docRef . '.shelf IN ' . aqlBind( [ 'hall' , 'desk' ] , $binds , 'publicShelves' ) ;

        return new Documents( $container ,
        [
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ,
            AQL::COLLECTION  => self::COLLECTION ,
            AQL::LAZY        => false ,
            AQL::SEARCHABLE  => [ 'title' ] ,
            AQL::SORTABLE    => [ '_key' => '_key' ] ,
            AQL::FILTERS     =>
            [
                'kind'     => FilterType::STRING ,
                'onPublic' => static fn( array $init , array &$binds , string $docRef ) :string => $onPublicShelf( $binds , $docRef ) ,
            ] ,
            AQL::FACETS      =>
            [
                'kind'     => [ Facet::TYPE => Facet::FIELD ] ,
                'state'    => [ Facet::TYPE => Facet::FIELD , Facet::OP => FilterComparator::EQ , Facet::EXPRESSION => $this->state() ] ,
                'stateTop' => [ Facet::EXPRESSION => $this->state() , Facet::LIMIT => 1 ] ,
                'onPublic' => [ Facet::EXPRESSION => $onPublicShelf ] ,
                'size'     => [ Facet::EXPRESSION => static fn( array &$binds , string $docRef ) :string => $docRef . '.pages == null ? null : ' . $docRef . '.pages / 100' ] ,
                'broken'   => [ Facet::EXPRESSION => 'doc.kind' ] ,
            ] ,
            ...$init ,
        ]) ;
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return array{int, array<string, mixed>}
     */
    private function answer( array $query , ?Documents $model = null ) :array
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        AppFactory::setContainer( $container ) ;
        $app = AppFactory::create() ;

        $controller = new DocumentsController( $container ,
        [
            ControllerParam::APP    => $app ,
            ControllerParam::ROUTER => $app->getRouteCollector()->getRouteParser() ,
            ControllerParam::MODEL  => $model ?? $this->model() ,
        ]) ;

        $query    = array_map( static fn( mixed $value ) :mixed => is_array( $value ) ? json_encode( $value ) : $value , [ 'sort' => '_key' , ...$query ] ) ;
        $request  = new ServerRequestFactory()->createServerRequest( 'GET' , '/' )->withQueryParams( $query ) ;
        $response = $controller->list( $request , new ResponseFactory()->createResponse() ) ;

        return [ $response->getStatusCode() , (array) json_decode( (string) $response->getBody() , true ) ] ;
    }

    /**
     * The buckets of an answer, as `dimension => [ value => count ]`.
     *
     * @param array<string, mixed> $body
     *
     * @return array<string, array<string, int>>
     */
    private function buckets( array $body ) :array
    {
        return array_map( static function( array $buckets ) :array
        {
            $counts = [] ;
            foreach ( $buckets as $bucket )
            {
                $counts[ json_encode( $bucket[ 'value' ] ) ] = $bucket[ 'count' ] ;
            }
            return $counts ;
        }
        , $body[ 'facets' ] ?? [] ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, array<string, int>>}>
     */
    public static function counts() :array
    {
        return
        [
            'alone'                     => [ [ 'facetCounts' => 'state' ]                                                      , [ 'state' => [ '"open"' => 3 , '"draft"' => 2 , '"held"' => 1 ] ] ] ,
            'without the documents'     => [ [ 'facetCounts' => 'state' , 'metaOnly' => 'true' ]                               , [ 'state' => [ '"open"' => 3 , '"draft"' => 2 , '"held"' => 1 ] ] ] ,
            'under a filter'            => [ [ 'facetCounts' => 'state' , 'filter' => [ 'key' => 'kind' , 'val' => 'atlas' ] ] , [ 'state' => [ '"held"' => 1 , '"open"' => 1 ] ] ] ,
            'under a search'            => [ [ 'facetCounts' => 'state' , 'search' => 'oak' ]                                  , [ 'state' => [ '"open"' => 2 , '"draft"' => 1 , '"held"' => 1 ] ] ] ,
            'beside a stored one'       => [ [ 'facetCounts' => 'state,kind' ]                                                 , [ 'state' => [ '"open"' => 3 , '"draft"' => 2 , '"held"' => 1 ] , 'kind' => [ '"novel"' => 3 , '"atlas"' => 2 , 'null' => 1 ] ] ] ,

            // The same value, bound under the same name by two declarations.
            'two computed ones'         => [ [ 'facetCounts' => 'state,onPublic' ]                                             , [ 'state' => [ '"open"' => 3 , '"draft"' => 2 , '"held"' => 1 ] , 'onPublic' => [ 'true' => 4 , 'false' => 2 ] ] ] ,
            'beside a filter function'  => [ [ 'facetCounts' => 'state' , 'filter' => [ 'key' => 'onPublic' , 'val' => true ] ] , [ 'state' => [ '"open"' => 3 , '"draft"' => 1 ] ] ] ,
            'chosen and counted'        => [ [ 'facetCounts' => 'state' , 'facets' => [ 'state' => 'open' ] ]                  , [ 'state' => [ '"open"' => 3 ] ] ] ,

            // How many buckets are kept.
            'its limit'                 => [ [ 'facetCounts' => 'stateTop' ]                                                   , [ 'stateTop' => [ '"open"' => 3 ] ] ] ,
            'the limit of the request'  => [ [ 'facetCounts' => 'state' , 'facetCountsLimit' => '2' ]                          , [ 'state' => [ '"open"' => 3 , '"draft"' => 2 ] ] ] ,
            'every bucket'              => [ [ 'facetCounts' => 'stateTop' , 'facetCountsLimit' => 'all' ]                     , [ 'stateTop' => [ '"open"' => 3 , '"draft"' => 2 , '"held"' => 1 ] ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed>              $query
     * @param array<string, array<string, int>> $expected
     */
    #[DataProvider( 'counts' )]
    public function testAComputedValueIsCounted( array $query , array $expected ) :void
    {
        [ $status , $body ] = $this->answer( $query ) ;

        $this->assertSame( HttpStatusCode::OK , $status , (string) json_encode( $body ) ) ;
        $this->assertSame( $expected , $this->buckets( $body ) ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function chosen() :array
    {
        return
        [
            'one value'              => [ [ 'state' => 'open' ]                                         , [ 'b1' , 'b2' , 'b3' ] ] ,
            'two values'             => [ [ 'state' => 'draft,held' ]                                   , [ 'b4' , 'b5' , 'b6' ] ] ,
            'an excluded value'      => [ [ 'state' => '-open' ]                                        , [ 'b4' , 'b5' , 'b6' ] ] ,
            'an unknown value'       => [ [ 'state' => 'lost' ]                                         , [] ] ,
            'beside a stored one'    => [ [ 'state' => 'draft,held' , 'kind' => 'atlas' ]               , [ 'b4' ] ] ,
            'two of them'            => [ [ 'state' => 'draft,held' , 'onPublic' => [ 'op' => 'eq' , 'val' => true ] ] , [ 'b5' ] ] ,

            // Both sides end with a parenthesis : the second facet must bear on the two values.
            'two values, transformed' => [ [ 'state' => [ 'op' => 'eq' , 'val' => 'DRAFT,HELD' , 'alt' => [ 'val' => 'lower' ] ] , 'kind' => 'atlas' ] , [ 'b4' ] ] ,

            // One of several values, or none of them. A document without the value is in no list.
            'one of, a text'         => [ [ 'state' => [ 'op' => 'in' , 'val' => 'draft,held' ] ]       , [ 'b4' , 'b5' , 'b6' ] ] ,
            'one of, a list'         => [ [ 'state' => [ 'op' => 'in' , 'val' => [ 'draft' , 'held' ] ] ] , [ 'b4' , 'b5' , 'b6' ] ] ,
            'one of a single value'  => [ [ 'kind'  => [ 'op' => 'in' , 'val' => 'atlas' ] ]            , [ 'b1' , 'b4' ] ] ,
            'one of, one excluded'   => [ [ 'kind'  => [ 'op' => 'in' , 'val' => 'atlas,-novel' ] ]     , [ 'b1' , 'b4' ] ] ,
            'one of a list of lists' => [ [ 'kind'  => [ 'op' => 'in' , 'val' => [ [ 'atlas' , 'map' ] ] ] ] , [ 'b1' , 'b4' ] ] ,
            'one of, transformed'    => [ [ 'kind'  => [ 'op' => 'in' , 'val' => 'ATLAS,MAP' , 'alt' => [ 'val' => 'lower' ] ] ] , [ 'b1' , 'b4' ] ] ,
            'none of a single value' => [ [ 'kind'  => [ 'op' => 'nin' , 'val' => 'atlas' ] ]           , [ 'b2' , 'b3' , 'b5' , 'b6' ] ] ,
            'none of'                => [ [ 'kind'  => [ 'op' => 'nin' , 'val' => 'atlas,novel' ] ]     , [ 'b6' ] ] ,

            // A maximum asks for a value, the one the expression gives.
            'at most'                => [ [ 'size' => [ 'op' => 'le' , 'val' => 3 ] ]                   , [ 'b1' , 'b2' ] ] ,
            'a range'                => [ [ 'size' => [ 'op' => 'between' , 'min' => 2 , 'max' => 5 ] ] , [ 'b2' , 'b3' ] ] ,
            'a range without bound'  => [ [ 'state' => [ 'op' => 'between' , 'min' => null ] ]          , [ 'b1' , 'b2' , 'b3' , 'b4' , 'b5' , 'b6' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $facets
     * @param list<string>         $expected
     */
    #[DataProvider( 'chosen' )]
    public function testAComputedValueIsChosen( array $facets , array $expected ) :void
    {
        [ $status , $body ] = $this->answer( [ 'facets' => $facets ] ) ;

        $this->assertSame( HttpStatusCode::OK , $status , (string) json_encode( $body ) ) ;
        $this->assertSame( $expected , array_column( $body[ 'result' ] ?? [] , '_key' ) ) ;
        $this->assertSame( count( $expected ) , $body[ 'total' ] ) ;
    }

    public function testAComputedValueIsCountedUnderAViewSearch() :void
    {
        $model = $this->model( [ AQL::LAZY => true , AQL::VIEW => [ Search::NAME => self::VIEW , Search::ANALYZER => 'text_en' , Search::FIELDS => [ 'title' => 1 ] ] ] ) ;
        $init  = [ Arango::SEARCH => 'oak' , Arango::FACET_COUNTS => 'state' ] ;
        $binds = [] ;

        $this->assertStringContainsString( 'FOR doc IN @@view SEARCH' , $model->buildFacetCountsQuery( $init , $binds ) ) ;

        // The View is filled a moment after it is created.
        for ( $attempt = 0 ; $attempt < 150 && array_sum( $model->facetCount( 'state' , [ Arango::SEARCH => 'oak' ] ) ) < 4 ; $attempt++ )
        {
            usleep( 100_000 ) ;
        }

        [ $status , $body ] = $this->answer( [ 'search' => 'oak' , 'facetCounts' => 'state' , 'metaOnly' => 'true' ] , $model ) ;

        $this->assertSame( HttpStatusCode::OK , $status , (string) json_encode( $body ) ) ;
        $this->assertSame( [ 'state' => [ '"open"' => 2 , '"draft"' => 1 , '"held"' => 1 ] ] , $this->buckets( $body ) ) ;
    }

    /**
     * What the function binds has to be read : it is called for a facet that is written, and for no other.
     */
    public function testTheFunctionIsCalledForAFacetThatIsWritten() :void
    {
        $model = $this->model() ;

        foreach ( [ [ 'facetCounts' => 'kind' ] , [ 'facets' => [ 'kind' => 'atlas' ] ] , [ 'facets' => [ 'state' => [] ] ] ] as $query )
        {
            $this->assertSame( HttpStatusCode::OK , $this->answer( $query , $model )[ 0 ] ) ;
        }

        $this->assertSame( 0 , $this->calls ) ;

        $model->facetCounts( [ Arango::FACET_COUNTS => 'state' ] ) ;

        $this->assertSame( 1 , $this->calls ) ;
    }

    /**
     * The library cannot know what the expression reads : the lock is the one of the declaration, or of the field that
     * bears its name.
     */
    public function testALockedFacetSaysNothing() :void
    {
        $locked  = [ Field::REQUIRES => 'books:state' ] ;
        $refused = [ Arango::AUTHORIZER => static fn( string $subject ) :bool => $subject !== 'books:state' ] ;

        $models =
        [
            'by its declaration' => $this->model( [ AQL::FACETS => [ 'state' => [ Facet::EXPRESSION => $this->state() , ...$locked ] ] ] ) ,
            'by its namesake'    => $this->model( [ AQL::FACETS => [ 'state' => [ Facet::EXPRESSION => $this->state() ] ] , AQL::FIELDS => [ '_key' => [] , 'state' => $locked ] ] ) ,
        ] ;

        foreach ( $models as $case => $model )
        {
            $this->assertSame( [] , $model->facetCounts( [ Arango::FACET_COUNTS => 'state' , ...$refused ] ) , $case ) ;
            $this->assertSame( 0  , $model->count( [ Arango::FACETS => [ 'state' => 'open' ] , ...$refused ] ) , $case ) ;
        }

        $this->assertSame( 0 , $this->calls , 'A locked facet binds nothing.' ) ;

        $this->assertSame( [ 'open' => 3 , 'draft' => 2 , 'held' => 1 ] , $models[ 'by its declaration' ]->facetCount( 'state' , [ Arango::AUTHORIZER => static fn() :bool => true ] ) ) ;
    }

    /**
     * No URL can fix a declaration : the answer is a `500`, where the facet is counted and where it is chosen.
     */
    public function testADeclarationThatCannotBeReadIsNotTheFaultOfTheRequest() :void
    {
        foreach ( [ [ 'facetCounts' => 'broken' ] , [ 'facets' => [ 'broken' => 'atlas' ] ] ] as $query )
        {
            $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->answer( $query )[ 0 ] ) ;
        }
    }

    public function testAnExpressionOnAnotherTypeIsNotTheFaultOfTheRequest() :void
    {
        $model = $this->model( [ AQL::FACETS => [ 'state' => [ Facet::TYPE => Facet::IN , Facet::EXPRESSION => $this->state() ] ] ] ) ;

        foreach ( [ [ 'facetCounts' => 'state' ] , [ 'facets' => [ 'state' => 'open' ] ] ] as $query )
        {
            $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $this->answer( $query , $model )[ 0 ] ) ;
        }
    }
}
