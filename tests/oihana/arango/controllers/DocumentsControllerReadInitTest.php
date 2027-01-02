<?php

namespace tests\oihana\arango\controllers;

use oihana\arango\controllers\DocumentsController;
use oihana\arango\enums\Arango;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\ArrayMode;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

use Psr\Http\Message\ServerRequestInterface as Request;

use tests\oihana\arango\controllers\mocks\RecordingDocuments;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

/**
 * What the four read handlers of {@see DocumentsController} hand to the model.
 *
 * Each one used to write its own array, and each one forgot something : the count had neither the
 * route placeholders nor the conditions, `get` dropped the variables of its conditions, `last` all
 * but the conditions.
 *
 * @package tests\oihana\arango\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( DocumentsController::class )]
final class DocumentsControllerReadInitTest extends ControllerTestCase
{
    private const array LANGUAGES = [ 'languages' => [ 'fr' , 'en' ] ] ;

    /**
     * What every read takes from the route, the server and the request.
     */
    private const array SHARED =
    [
        Arango::ACTIVE , Arango::ARGS , Arango::BINDS , Arango::CONDITIONS , Arango::DEFAULT_LANG , Arango::LANG , Arango::OPERATION ,
    ] ;

    /**
     * What a read over several documents adds.
     */
    private const array SCOPE = [ Arango::FACETS , Arango::FILTER , Arango::SEARCH ] ;

    /**
     * What belongs to one read, or to a few : a new option enters this list by a decision, or fails the parity below.
     */
    private const array OWN =
    [
        'count' => [] ,
        'get'   => [ Arango::CACHEABLE , Arango::KEY , Arango::SKIN , Arango::VALUE ] ,
        'last'  => [ Arango::SKIN ] ,
        'list'  => [ Arango::GROUP , Arango::LIMIT , Arango::NEAR , Arango::OFFSET , Arango::SKIN , Arango::SORT ] ,
    ] ;

    /**
     * @return array<string,array{0:string}>
     */
    public static function reads() :array
    {
        return [ 'count' => [ 'count' ] , 'get' => [ 'get' ] , 'last' => [ 'last' ] , 'list' => [ 'list' ] ] ;
    }

    /**
     * ⭐ An option added to one read, and forgotten in the others, falls here.
     */
    #[DataProvider( 'reads' )]
    public function testEachReadCarriesTheSharedOptionsAndItsOwn( string $read ) :void
    {
        $expected = [ ...self::SHARED , ...( $read === 'get' ? [] : self::SCOPE ) , ...self::OWN[ $read ] ] ;
        $actual   = array_keys( $this->initOf( $read ) ) ;

        sort( $expected ) ;
        sort( $actual   ) ;

        $this->assertSame( $expected , $actual ) ;
    }

    /**
     * The route placeholders, the condition of the server and its variable reach every read.
     */
    #[DataProvider( 'reads' )]
    public function testTheRouteAndTheServerReachEveryRead( string $read ) :void
    {
        $scope = [ Arango::CONDITIONS => [ 'doc.kind == @kind' ] , Arango::BINDS => [ 'kind' => 'wood' ] ] ;
        $init  = $this->initOf( $read , init: $scope ) ;

        $this->assertSame( [ 'shop' => 's1' , Arango::ID => 'k1' ] , $init[ Arango::ARGS ] ) ;
        $this->assertSame( $scope[ Arango::CONDITIONS ] , $init[ Arango::CONDITIONS ] ) ;
        $this->assertSame( $scope[ Arango::BINDS      ] , $init[ Arango::BINDS      ] ) ;
    }

    /**
     * `active` is `true` unless the server or the request says otherwise — `get` ignored the server.
     */
    #[DataProvider( 'reads' )]
    public function testTheServerDecidesOfTheActiveDocuments( string $read ) :void
    {
        $this->assertTrue ( $this->initOf( $read )[ Arango::ACTIVE ] ) ;
        $this->assertFalse( $this->initOf( $read , init: [ Arango::ACTIVE => false ] )[ Arango::ACTIVE ] ) ;
        $this->assertFalse( $this->initOf( $read , [ Arango::ACTIVE => '0' ] )[ Arango::ACTIVE ] ) ;
    }

    /**
     * A View searches the fields of the requested language : the count must search the same ones as the list.
     */
    #[DataProvider( 'reads' )]
    public function testTheRequestedLanguageReachesEveryRead( string $read ) :void
    {
        $this->assertSame( 'fr' , $this->initOf( $read , [ Arango::LANG => 'fr' ] )[ Arango::LANG ] ) ;
    }

    /**
     * The request narrows the last document as it narrows the list.
     */
    public function testTheRequestNarrowsTheListItsCountAndItsLastDocument() :void
    {
        $query = [ Arango::FILTER => '{"key":"kind","val":"wood"}' , Arango::FACETS => '{"kind":"wood"}' , Arango::SEARCH => 'oak' ] ;

        foreach ( [ 'count' , 'last' , 'list' ] as $read )
        {
            $init = $this->initOf( $read , $query ) ;

            $this->assertSame( [ 'key' => 'kind' , 'val' => 'wood' ] , $init[ Arango::FILTER ] , $read ) ;
            $this->assertSame( [ 'kind' => 'wood' ]                  , $init[ Arango::FACETS ] , $read ) ;
            $this->assertSame( 'oak'                                 , $init[ Arango::SEARCH ] , $read ) ;
        }
    }

    /**
     * The address a list answers with echoes the language only next to another parameter of the page,
     * the group or the filters — as it always did.
     */
    public function testTheListStillEchoesTheLanguageInTheSameCases() :void
    {
        $cases =
        [
            [ [ Arango::LANG => 'fr' ]                                     , false ] ,
            [ [ Arango::LANG => 'fr' , Arango::SEARCH => 'oak' ]           , false ] ,
            [ [ Arango::LANG => 'fr' , Arango::LIMIT  => '5' ]             , true  ] ,
            [ [ Arango::LANG => 'fr' , Arango::FACETS => '{}' ]            , true  ] ,
            [ [ Arango::LANG => 'fr' , Arango::GROUP  => '{"by":"kind"}' ] , true  ] ,
        ] ;

        foreach ( $cases as [ $query , $expected ] )
        {
            $model      = new MockDocuments( 'shelf' ) ;
            $model->groupable = [ 'kind' => 'kind' ] ;

            $controller = $this->makeDocumentsController( $model , self::LANGUAGES ) ;
            $response   = $controller->list( $this->makeRequest( $query ) , $this->makeResponse() ) ;
            $payload    = json_decode( (string) $response->getBody() , true ) ;

            $this->assertSame( $expected , str_contains( $payload[ 'url' ] ?? '' , 'lang=fr' ) , json_encode( $payload ) ) ;
        }
    }

    /**
     * @return array<string,array{0:array<string,string>,1:array<string,mixed>,2:string}>
     */
    public static function distanceSorts() :array
    {
        $near    = [ Arango::NEAR => '{"key":"geo","latitude":48.85,"longitude":2.35}' ] ;
        $unknown = [ Arango::NEAR => '{"key":"home","latitude":48.85,"longitude":2.35}' ] ;
        $default = [ 'sortDefault' => '-year' ] ;
        $nearest = 'SORT DISTANCE(doc.geo.latitude,doc.geo.longitude,@lat,@lng)' ;

        return
        [
            'a point alone'                                 => [ $near                                , []       , $nearest . ' ASC'  ] ,
            'a point, before the default of the controller' => [ $near                                , $default , $nearest . ' ASC'  ] ,
            'a point and an empty sort'                     => [ [ ...$near , Arango::SORT => '' ]          , $default , $nearest . ' ASC'  ] ,
            'a point, the farthest first'                   => [ [ ...$near , Arango::SORT => '-distance' ] , $default , $nearest . ' DESC' ] ,
            'the sort of the client comes first'            => [ [ ...$near , Arango::SORT => 'name' ]      , $default , 'SORT doc.name ASC'  ] ,
            'a key that is not sortable, controller default' => [ $unknown                            , $default , 'SORT doc.year DESC' ] ,
            'a key that is not sortable, model default'     => [ $unknown                             , []       , 'SORT doc.name ASC'  ] ,
            'a default of the controller that orders nothing' => [ $unknown              , [ 'sortDefault' => 'price' ] , 'SORT doc.name ASC'  ] ,
            'no point, controller default'                  => [ []                                   , $default , 'SORT doc.year DESC' ] ,
        ] ;
    }

    /**
     * The point of `?near=` reached no model : the list came back in its usual order, and nothing said so.
     */
    #[DataProvider( 'distanceSorts' )]
    public function testThePointOfTheRequestOrdersTheList( array $query , array $definition , string $expected ) :void
    {
        $model              = new MockDocuments( 'shelf' ) ;
        $model->sortable    = [ 'geo' => 'geo' , 'name' => 'name' , 'year' => 'year' ] ;
        $model->sortDefault = 'name' ;

        $this->makeDocumentsController( $model , $definition )->list( $this->makeRequest( $query ) ) ;

        $names = [] ;
        foreach ( [ '@lat' => 48.85 , '@lng' => 2.35 ] as $alias => $value )
        {
            $name = array_search( $value , $model->lastBinds , true ) ;
            if ( $name !== false )
            {
                $names[ '@' . $name ] = $alias ;
            }
        }

        $this->assertStringContainsString( $expected , strtr( $model->lastQuery , $names ) ) ;
        $this->assertCount( str_contains( $expected , 'DISTANCE' ) ? 2 : 0 , $names , 'a coordinate is bound only when it is read' ) ;
    }

    /**
     * @return array<string,array{0:array,1:array,2:string}>
     */
    public static function facetRanks() :array
    {
        $ranked  = [ Arango::FACETS => '{"tags":"new,sale"}' ] ;
        $single  = [ Arango::FACETS => '{"tags":"sale"}' ] ;
        $default = [ 'sortDefault' => '-year' ] ;
        $rank    = 'SORT MIN((doc.tags)[* FILTER POSITION([@tags_0,@tags_1],CURRENT) RETURN POSITION([@tags_0,@tags_1],CURRENT,true)]) ASC' ;

        return
        [
            'before the default of the model'      => [ $ranked                                , []       , $rank . ', doc.name ASC'  ] ,
            'before the default of the controller' => [ $ranked                                , $default , $rank . ', doc.year DESC' ] ,
            'with an empty sort'                   => [ [ ...$ranked , Arango::SORT => '' ]     , $default , $rank . ', doc.name ASC'  ] ,
            'the sort of the client comes first'   => [ [ ...$ranked , Arango::SORT => 'name' ] , $default , 'SORT doc.name ASC'       ] ,
            'a single value gives no order'        => [ $single                                , $default , 'SORT doc.year DESC'      ] ,
        ] ;
    }

    /**
     * The default sort of the controller reaches the model as the sort of the call : the order of the facet would never win.
     */
    #[DataProvider( 'facetRanks' )]
    public function testTheOrderOfAFacetComesBeforeTheDefaultSort( array $query , array $definition , string $expected ) :void
    {
        $model              = new MockDocuments( 'shelf' ) ;
        $model->facets      = [ 'tags' => [ Facet::TYPE => Facet::LIST_FIELD_SORTED ] ] ;
        $model->sortable    = [ 'name' => 'name' , 'year' => 'year' ] ;
        $model->sortDefault = 'name' ;

        $this->makeDocumentsController( $model , $definition )->list( $this->makeRequest( $query ) ) ;

        $this->assertStringContainsString( $expected , $model->lastQuery ) ;
    }

    public function testAPointThatCannotBeReadAnswers400() :void
    {
        $model    = new MockDocuments( 'shelf' ) ;
        $response = $this->makeDocumentsController( $model )->list( $this->makeRequest( [ Arango::NEAR => '{"key"' ] ) , $this->makeResponse() ) ;

        $this->assertSame( 400 , $response->getStatusCode() ) ;
        $this->assertStringContainsString( 'The near parameter is not valid JSON.' , (string) $response->getBody() ) ;
        $this->assertSame( '' , $model->lastQuery ) ;

        foreach ( [ '{"key":"geo","latitude":48.85}' => 'two numbers' , '{"latitude":48.85,"longitude":2.35}' => 'needs a' ] as $near => $reason )
        {
            $response = $this->makeDocumentsController( $model )->list( $this->makeRequest( [ Arango::NEAR => $near ] ) , $this->makeResponse() ) ;

            $this->assertSame( 400 , $response->getStatusCode() ) ;
            $this->assertStringContainsString( $reason , (string) $response->getBody() ) ;
            $this->assertSame( '' , $model->lastQuery ) ;
        }
    }

    /**
     * The other reads of one document : a property, and the ones that follow a write. They forwarded
     * the condition of the server without its variable, which the database refuses.
     */
    public function testTheReadsOfOneDocumentTakeTheVariableOfTheirCondition() :void
    {
        $scope = [ Arango::CONDITIONS => [ 'doc.kind == @kind' ] , Arango::BINDS => [ 'kind' => 'wood' ] ] ;
        $args  = [ Arango::ID => 'k1' ] ;
        $patch = $this->makeRequest( [] , 'PATCH' )->withParsedBody( [ 'tags' => [ 'a' ] , Arango::VALUE => 'a' ] ) ;
        $tags  = [ 'property' => 'tags' ] ;

        $reads =
        [
            'a property'                => fn( RecordingDocuments $model ) => $this->makePropertyController( $model , $tags )->get( null , null , $args , $scope ) ,
            'a property, after a write' => fn( RecordingDocuments $model ) => $this->makePropertyController( $model , $tags )->patch( $patch , null , $args , $scope ) ,
            'a document, after a write' => fn( RecordingDocuments $model ) => $this->makeDocumentsController( $model )->update( $patch , null , $args , $scope ) ,
            'the owner of a list'       => fn( RecordingDocuments $model ) => $this->makeArrayPropertyController( $model , [ ...$tags , 'respondWithOwner' => true ] )->addItem( $patch , null , $args , $scope ) ,
        ] ;

        foreach ( $reads as $name => $read )
        {
            $model = new RecordingDocuments( 'shelf' ) ;
            $model->arrays       = [ 'tags' => [ Arango::MODE => ArrayMode::LIST , Arango::COUNTER => null ] ] ;
            $model->firstResult  = 1 ;
            $model->objectResult = (object) [ '_key' => 'k1' , 'tags' => [ 'a' ] ] ;

            $read( $model ) ;

            $init = $model->lastInitOf( 'get' ) ;

            $this->assertIsArray( $init , "$name : nothing was read" ) ;
            $this->assertSame( $scope[ Arango::CONDITIONS ] , $init[ Arango::CONDITIONS ] , $name ) ;
            $this->assertSame( $scope[ Arango::BINDS      ] , $init[ Arango::BINDS      ] , $name ) ;
        }
    }

    /**
     * The init a read hands to its hook, which is the one the model receives.
     *
     * @param array<string,string> $query
     * @param array<string,mixed>  $init
     *
     * @return array<string,mixed>
     */
    private function initOf( string $read , array $query = [] , array $init = [] ) :array
    {
        $model = new MockDocuments( 'shelf' ) ;
        $model->firstResult = 0 ;

        [ $container , $definition ] = $this->controllerArgsOf( $model , self::LANGUAGES ) ;

        $controller = new class( $container , $definition ) extends DocumentsController
        {
            /** @var array<string,mixed> */
            public array $seen = [] ;

            protected function beforeModelCall( ?Request $request , array &$init ) :void
            {
                $this->seen = $init ;
            }
        } ;

        $controller->{ $read }( $this->makeRequest( $query ) , null , [ 'shop' => 's1' , Arango::ID => 'k1' ] , $init ) ;

        return $controller->seen ;
    }
}
