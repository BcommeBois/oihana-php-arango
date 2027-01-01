<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use oihana\arango\clients\Database;
use oihana\arango\clients\collection\enums\CollectionType;
use oihana\arango\clients\collection\indexes\PersistentIndex;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\Logic;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\Group as GroupBy;
use oihana\arango\models\enums\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function oihana\arango\db\binds\aqlBindRef;
use function oihana\init\initConfig;

/**
 * Live proof that a sort, a distance, a grouping and a simple search read the elements the response shows (`Field::WHERE`), and no other.
 *
 * The same request is asked twice : to the restricted model, and to a model without any restriction on a copy of the collection whose
 * hidden elements were removed. Both must answer the same, with and without an index on the list.
 */
#[Group( 'integration' )]
final class RestrictedListOrderIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_restricted_order_it' ;

    /** The regions the caller is allowed. */
    private const array REGIONS = [ 'south' ] ;

    protected static function seed( Database $db ) :void
    {
        $home = static fn( string $city , string $region , float $latitude ) :array =>
        [
            'city'   => $city ,
            'region' => $region ,
            'label'  => [ 'fr' => 'Maison ' . $city ] ,
            'geo'    => [ 'latitude' => $latitude , 'longitude' => 4.0 ] ,
        ] ;

        $people =
        [
            'alice' => [ $home( 'Lyon'   , 'south' , 45.7 ) , $home( 'Lille'  , 'north' , 50.6 ) ] ,
            'bob'   => [ $home( 'Lyon'   , 'south' , 45.7 ) ] ,
            'carol' => [ $home( 'Amiens' , 'north' , 49.9 ) , $home( 'Nice'   , 'south' , 43.7 ) ] ,
            'dave'  => [ $home( 'Paris'  , 'north' , 48.9 ) , $home( 'Dijon'  , 'south' , 47.3 ) ] ,
            'zoe'   => [ $home( 'Nantes' , 'west'  , 47.2 ) ] ,
            'empty' => [] ,
            'none'  => null ,
        ] ;

        $visible = static fn( array $homes ) :array => array_values( array_filter( $homes , static fn( array $home ) :bool => in_array( $home[ 'region' ] , self::REGIONS , true ) ) ) ;
        $friends = [ 'alice' => 'dave' , 'bob' => 'alice' , 'carol' => 'bob' , 'dave' => 'zoe' , 'zoe' => 'carol' ] ;

        foreach ( [ 'people' , 'people_indexed' , 'people_visible' ] as $name )
        {
            $collection = $db->collection( $name ) ;
            $collection->create() ;

            $edges = $db->collection( $name . '_friends' ) ;
            $edges->create( [ 'type' => CollectionType::EDGE ] ) ;

            foreach ( $people as $key => $homes )
            {
                $homes = $homes !== null && $name === 'people_visible' ? $visible( $homes ) : $homes ;
                $collection->insert( [ '_key' => $key , 'name' => ucfirst( $key ) , ...( $homes === null ? [] : [ 'homes' => $homes , 'contact' => [ 'homes' => $homes ] ] ) ] ) ;
            }

            foreach ( $friends as $from => $to )
            {
                $edges->insert( [ '_from' => "$name/$from" , '_to' => "$name/$to" ] ) ;
            }
        }

        foreach ( [ 'homes' , 'homes[*].city' , 'contact.homes[*].city' ] as $field )
        {
            $db->collection( 'people_indexed' )->createIndex( new PersistentIndex( fields : [ $field ] ) ) ;
        }
    }

    private function model( string $collection , array $init = [] ) :Documents
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;
        $base   = [ Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) , AQL::LAZY => false ] ;

        $homes =
        [
            Field::FILTER => Filter::MAP ,
            Field::FIELDS => [ 'city' => [] , 'label' => [] , 'geo' => [] ] ,
            ...( $collection === 'people_visible' ? [] : [ Field::WHERE => [ 'region' , 'in' , aqlBindRef( 'regions' ) ] ] ) ,
        ] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;
        $container->set( 'friend.model' , new Documents( $container , [ ...$base , AQL::COLLECTION => $collection , AQL::FIELDS => [ '_key' => [] , 'homes' => $homes ] ] ) ) ;
        $container->set( 'friends' , new Edges( $container , [ ...$base , AQL::COLLECTION => $collection . '_friends' , AQL::FROM => 'friend.model' , AQL::TO => 'friend.model' ] ) ) ;

        return new Documents( $container ,
        [
            ...$base ,
            AQL::COLLECTION => $collection ,
            AQL::FIELDS     =>
            [
                '_key'    => [] ,
                'name'    => [] ,
                'homes'   => $homes ,
                'contact' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'homes' => $homes ] ] ,
                'friend'  => [ Field::FILTER => Filter::EDGE , Field::UNIQUE => 'the_friend' ] ,
            ] ,
            AQL::EDGES    => [ 'friend' => [ AQL::MODEL => 'friends' , AQL::DIRECTION => Traversal::OUTBOUND ] ] ,
            AQL::SORTABLE =>
            [
                '_key'    => '_key' ,
                'homes'   => 'homes' ,
                'cities'  => 'homes[*].city' ,
                'first'   => 'homes[0].city' ,
                'last'    => [ Field::PATH => 'homes[-1].city' , Field::NULLS_LAST => true ] ,
                'ranked'  => [ Field::PATH => 'homes[0].city' , Field::ORDER => [ 'Nice' , 'Lyon' , 'Amiens' ] ] ,
                'contact' => 'contact.homes[*].city' ,
                'label'   => [ Field::PATH => 'homes[0].label' , Field::FILTER => Filter::TRANSLATE , Field::ELSE => 'name' ] ,
                'geo'     => 'homes[0].geo' ,
                'friend'  => [ AQL::EDGE => 'friend' , Field::PATH => 'homes' ] ,
            ] ,
            AQL::GROUPABLE =>
            [
                'homes'  => 'homes' ,
                'nested' => 'contact.homes' ,
                'friend' => [ AQL::EDGE => 'friend' , Field::PATH => 'homes' ] ,
            ] ,
            Arango::AGGREGATABLE => [ 'homes' => 'homes' , 'nested' => 'contact.homes' ] ,
            AQL::SEARCHABLE      => [ 'name' , 'homes[*].city' , 'contact.homes[*].city' ] ,
            ...$init ,
        ] ) ;
    }

    private function answer( string $collection , array $init , array $model = [] ) :string
    {
        $binds = $collection === 'people_visible' ? [] : [ 'regions' => self::REGIONS ] ;
        $rows  = $this->model( $collection , $model )->list( [ ...$init , AQL::BINDS => $binds ] ) ;

        return (string) json_encode( isset( $init[ Arango::GROUP ] ) ? $rows : array_map( static fn( object $document ) :string => $document->_key , $rows ) ) ;
    }

    /**
     * @return array<string,array{0:array,1:array}>
     */
    public static function requests() :array
    {
        $requests = [] ;

        foreach ( [ 'homes' , 'cities' , 'first' , 'last' , 'ranked' , 'contact' , 'label' , 'friend' ] as $key )
        {
            $requests[ "sort $key" ]            = [ [ Arango::SORT => "$key,_key"  , Arango::LANG => 'fr' ] , [] ] ;
            $requests[ "sort $key descending" ] = [ [ Arango::SORT => "-$key,_key" , Arango::LANG => 'fr' ] , [] ] ;
        }

        $requests[ 'default sort' ] = [ [] , [ AQL::SORT_DEFAULT => 'first,_key' ] ] ;
        $requests[ 'tiebreak' ]     = [ [] , [ AQL::SORT_TIEBREAK => '-first,_key' ] ] ;
        $requests[ 'near' ]         = [ [ Arango::SORT => 'distance,_key' , Arango::NEAR => [ 'key' => 'geo' , 'latitude' => 50.6 , 'longitude' => 4.0 ] ] , [] ] ;

        foreach ( [ 'homes' , 'nested' , 'friend' ] as $key )
        {
            $requests[ "group $key" ]       = [ [ Arango::GROUP => [ GroupBy::BY => $key , GroupBy::COUNT => 'total' , GroupBy::SORT => $key ] ] , [] ] ;
            $requests[ "group $key count" ] = [ [ Arango::GROUP => [ GroupBy::BY => $key , GroupBy::ALT => [ $key => 'count' ] , GroupBy::COUNT => 'total' , GroupBy::SORT => $key ] ] , [] ] ;
            $requests[ "group $key pluck" ] = [ [ Arango::GROUP => [ GroupBy::BY => $key , GroupBy::ALT => [ $key => [ [ 'pluck' , 'city' ] ] ] , GroupBy::COUNT => 'total' , GroupBy::SORT => $key ] ] , [] ] ;
        }

        foreach ( [ 'homes' , 'nested' ] as $key )
        {
            $requests[ "aggregate $key" ] = [ [ Arango::GROUP => [ GroupBy::AGG => [ 'low' => "min:$key" , 'high' => "max:$key" ] ] ] , [] ] ;
        }

        foreach ( [ 'Lyon' , 'Lille' , 'Amiens,Nantes' , 'nice' , 'Alice Lyon' , 'Alice Lille' , 'Dave' ] as $search )
        {
            $init = [ Arango::SEARCH => $search , Arango::SORT => '_key' ] ;

            $requests[ "search $search" ]           = [ $init , [] ] ;
            $requests[ "search every $search" ]     = [ $init , [ Search::OPERATOR => Logic::AND ] ] ;
            $requests[ "search across $search" ]    = [ $init , [ Search::OPERATOR => Logic::AND , Search::ACROSS => true ] ] ;
            $requests[ "search lists of $search" ]  = [ $init , [ AQL::SEARCHABLE => [ 'homes' , 'contact.homes' ] ] ] ;
        }

        return $requests ;
    }

    #[DataProvider( 'requests' )]
    public function testTheHiddenElementsAnswerNothing( array $init , array $model ) :void
    {
        $expected = $this->answer( 'people_visible' , $init , $model ) ;

        $this->assertSame( $expected , $this->answer( 'people'         , $init , $model ) ) ;
        $this->assertSame( $expected , $this->answer( 'people_indexed' , $init , $model ) , 'An index on the list changes the answer.' ) ;
    }

    /**
     * The counterpart of the comparison above : the requests do order and find documents.
     */
    public function testTheVisibleElementsStillAnswer() :void
    {
        $this->assertSame( '["empty","none","zoe","dave","alice","bob","carol"]' , $this->answer( 'people' , [ Arango::SORT => 'first,_key' ] ) ) ;
        $this->assertSame( '["alice","bob"]'                                     , $this->answer( 'people' , [ Arango::SORT => '_key' , Arango::SEARCH => 'Lyon'  ] ) ) ;
        $this->assertSame( '[]'                                                  , $this->answer( 'people' , [ Arango::SORT => '_key' , Arango::SEARCH => 'Lille' ] ) ) ;
        $this->assertStringContainsString( '"total":2' , $this->answer( 'people' , [ Arango::GROUP => [ GroupBy::BY => 'homes' , GroupBy::ALT => [ 'homes' => [ [ 'pluck' , 'city' ] ] ] , GroupBy::COUNT => 'total' ] ] ) ) ;
    }

    /**
     * A variable that is missing makes the query fail : it never opens the list.
     */
    public function testAMissingVariableFails() :void
    {
        $this->expectException( ArangoException::class ) ;
        $this->model( 'people' )->count( [ Arango::SEARCH => 'Lille' ] ) ;
    }
}
