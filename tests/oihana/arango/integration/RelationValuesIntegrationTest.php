<?php

namespace tests\oihana\arango\integration ;

use DI\Container ;

use oihana\arango\clients\Database ;
use oihana\arango\db\ArangoDB ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\ArangoConfig ;
use oihana\arango\db\enums\Traversal ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\Bound ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterType ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\Attributes\Group ;
use Psr\Log\LoggerInterface ;
use Psr\Log\NullLogger ;

use Throwable ;

use function oihana\arango\db\operations\aqlTraversal ;
use function oihana\init\initConfig ;

/**
 * What a relation answers is what the document linked holds : its numbers are numbers, its edges have a direction, and its
 * model may be an object.
 *
 * Each case reads the same places twice, through the edges that leave a shop and through its key, and expects the same
 * shops.
 */
#[Group( 'integration' )]
class RelationValuesIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_relation_values_it' ;

    protected static function seed( Database $db ) :void
    {
        $db->collection( 'places' )->create() ;
        $db->collection( 'shops'  )->create() ;
        $db->collection( 'shops_places' )->create( [ 'type' => 3 ] ) ;

        $places =
        [
            [ '_key' => '10' , 'area' => 50   , 'open' => true  , 'code' => '7' , 'city' => 'Lyon'  ] ,
            [ '_key' => '20' , 'area' => 500  , 'open' => false , 'code' => '8' , 'city' => 'Paris' ] ,
            [ '_key' => '30' , 'area' => null , 'open' => null  , 'code' => '9' , 'city' => 'Nice'  ] ,
        ] ;

        foreach ( $places as $index => $place )
        {
            $shop = [ 'small' , 'large' , 'unknown' ][ $index ] ;

            $db->collection( 'places' )->insert( $place ) ;
            $db->collection( 'shops'  )->insert( [ '_key' => $shop , 'place' => $place[ '_key' ] ] ) ;
            $db->collection( 'shops_places' )->insert( [ '_from' => "shops/$shop" , '_to' => "places/{$place[ '_key' ]}" ] ) ;
        }
    }

    /**
     * @return array<string, array{string, mixed, list<string>}>
     */
    public static function requests() :array
    {
        return
        [
            // field , value , expected shops
            'at most a number'       => [ 'area' , [ 'op' => 'le' , 'val' => 100 ] , [ 'small' ] ] ,
            'at least a number'      => [ 'area' , [ 'op' => 'ge' , 'val' => 100 ] , [ 'large' ] ] ,
            'a number'               => [ 'area' , 50                              , [ 'small' ] ] ,
            'a list of numbers'      => [ 'area' , [ 50 , 500 ]                    , [ 'large' , 'small' ] ] ,
            'a boolean'              => [ 'open' , false                           , [ 'large' ] ] ,
            'a text'                 => [ 'city' , 'Lyon,Nice'                     , [ 'small' , 'unknown' ] ] ,
            'an excluded text'       => [ 'city' , '-Lyon'                         , [ 'large' , 'unknown' ] ] ,
            'digits held as a text'  => [ 'code' , '7'                             , [ 'small' ] ] ,
            'a key given as number'  => [ '_key' , 10                              , [ 'small' ] ] ,
            'keys given as numbers'  => [ '_key' , [ 10 , 20 ]                     , [ 'large' , 'small' ] ] ,
        ] ;
    }

    /**
     * @param list<string> $expected
     *
     * @throws Throwable
     */
    #[DataProvider( 'requests' )]
    public function testAFacetComparesTheTypeTheFieldHolds( string $field , mixed $value , array $expected ) :void
    {
        $facets =
        [
            'edge' => [ Facet::TYPE => Facet::EDGE , AQL::EDGE => 'shops_places' , AQL::DIRECTION => Traversal::OUTBOUND , AQL::FIELDS => $field ] ,
            'join' => [ Facet::TYPE => Facet::JOIN , AQL::COLLECTION => 'places' , AQL::KEY => '_key' , Facet::PROPERTY => 'place' , AQL::FIELDS => $field ] ,
        ] ;

        $model = $this->model( 'shops' , [ AQL::FACETS => $facets ] ) ;

        foreach ( array_keys( $facets ) as $name )
        {
            $this->assertSame( $expected , $this->keys( $model->list( [ Arango::FACETS => [ $name => $value ] ] ) ) , $name ) ;
        }
    }

    /**
     * @throws Throwable
     */
    public function testABoundFollowsTheDeclaredDirection() :void
    {
        $shops  = $this->model( 'shops'  , [ AQL::BOUNDS => [ 'area' => [ AQL::EDGE => 'shops_places' , AQL::DIRECTION => Traversal::OUTBOUND , Bound::VALUE => 'area' ] ] ] ) ;
        $places = $this->model( 'places' , [ AQL::BOUNDS => [ 'area' => [ AQL::EDGE => 'shops_places' , Bound::VALUE => '_key' ] ] ] ) ;

        $this->assertEquals( [ 'area' => (object) [ 'min' => 50 , 'max' => 500 , 'count' => 2 ] ] , $this->objects( $shops->bounds( [ Arango::BOUNDS => 'area' ] ) ) ) ;

        // Without a direction, the edges are followed as before : towards the document.
        $this->assertSame( 3 , $this->objects( $places->bounds( [ Arango::BOUNDS => 'area' ] ) )[ 'area' ]->count ) ;
    }

    /**
     * @throws Throwable
     */
    public function testAFilterReachesAModelGivenAsAnObjectOrByItsName() :void
    {
        $container = $this->container() ;
        $places    = $this->model( 'places' , [] , $container ) ;
        $container->set( 'PlaceModel' , $places ) ;

        foreach ( [ 'PlaceModel' , $places ] as $target )
        {
            $shops = $this->model( 'shops' ,
            [
                AQL::FILTERS => [ 'place' => [ AQL::TYPE => Filter::JOIN , AQL::FILTERS => [ 'city' => FilterType::STRING ] ] ] ,
                AQL::JOINS   => [ 'place' => [ AQL::MODEL => $target , AQL::KEY => '_key' ] ] ,
            ] , $container ) ;

            $this->assertSame( [ 'small' ] , $this->keys( $shops->list( [ Arango::FILTER => [ 'key' => 'place.city' , 'val' => 'Lyon' ] ] ) ) ) ;
        }
    }

    /**
     * @throws Throwable
     */
    public function testATraversalWithOnlyAMaximumIsAccepted() :void
    {
        $binds = [] ;
        $query = aqlTraversal( [ AQL::START_VERTEX => 'shops/small' , AQL::EDGE_COLLECTION => 'shops_places' , AQL::MAX_DEPTH => 3 ] , $binds ) . ' RETURN vertex._key' ;

        $this->assertSame( [ '10' ] , iterator_to_array( self::$db->query( $query , $binds ) , false ) ) ;
    }

    private function arango() :ArangoDB
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;

        return new ArangoDB( [ ...( $config[ 'arango' ] ?? [] ) , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;
    }

    private function container() :Container
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return $container ;
    }

    /**
     * @param array<mixed> $documents
     *
     * @return list<string>
     */
    private function keys( array $documents ) :array
    {
        $keys = array_map( static fn( mixed $document ) :string => ( (object) $document )->_key , $documents ) ;
        sort( $keys ) ;

        return $keys ;
    }

    /**
     * @param array<string,mixed> $init
     */
    private function model( string $collection , array $init = [] , ?Container $container = null ) :Documents
    {
        return new Documents( $container ?? $this->container() ,
        [
            Arango::DATABASE => $this->arango() ,
            AQL::COLLECTION  => $collection ,
            AQL::LAZY        => false ,
            ...$init ,
        ]) ;
    }

    /**
     * @return array<string,object>
     */
    private function objects( mixed $rows ) :array
    {
        return array_map( static fn( mixed $row ) :object => (object) $row , (array) $rows ) ;
    }
}
