<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\clients\collection\indexes\PersistentIndex;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterType;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function oihana\arango\db\binds\aqlBindRef;
use function oihana\init\initConfig;

/**
 * Live proof that the filters and the facets of a list read the elements the response shows (`Field::WHERE`), and no other.
 *
 * The same request is asked twice : to the restricted model, and to a model without any restriction on a copy of the collection whose
 * hidden elements were removed. Both must answer the same documents, with and without an index on the list.
 */
#[Group( 'integration' )]
final class RestrictedListFilterIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_restricted_filter_it' ;

    /** The regions the caller is allowed. */
    private const array REGIONS = [ 'south' ] ;

    protected static function seed( Database $db ) :void
    {
        $room   = static fn( int $size , bool $public ) :array => [ 'size' => $size , 'public' => $public ] ;
        $home   = static fn( string $city , string $region , int $size , array $rooms = [] ) :array => [ 'city' => $city , 'region' => $region , 'size' => $size , 'rooms' => $rooms ] ;
        $people =
        [
            'alice' => [ $home( 'Lyon'   , 'south' , 50 , [ $room( 9 , true ) , $room( 99 , false ) ] ) , $home( 'Lille' , 'north' , 900 , [ $room( 7 , true ) ] ) ] ,
            'bob'   => [ $home( 'Lyon'   , 'south' , 70 , [ $room( 99 , false ) ] ) ] ,
            'carol' => [ $home( 'Nice'   , 'south' , 80 , [ $room( 9 , true ) , $room( 7 , true ) ] ) , $home( 'Lyon' , 'south' , 20 ) , $home( 'Paris' , 'north' , 10 ) ] ,
            'zoe'   => [ $home( 'Nantes' , 'west'  , 30 , [ $room( 9 , true ) ] ) ] ,
            'empty' => [] ,
            'none'  => null ,
        ] ;

        $visible = static fn( array $homes ) :array => array_map
        (
            static fn( array $home ) :array => [ ...$home , 'rooms' => array_values( array_filter( $home[ 'rooms' ] , static fn( array $room ) :bool => $room[ 'public' ] ) ) ] ,
            array_values( array_filter( $homes , static fn( array $home ) :bool => in_array( $home[ 'region' ] , self::REGIONS , true ) ) )
        ) ;

        foreach ( [ 'people' , 'people_indexed' , 'people_visible' ] as $name )
        {
            $collection = $db->collection( $name ) ;
            $collection->create() ;

            foreach ( $people as $key => $homes )
            {
                $homes = $homes !== null && $name === 'people_visible' ? $visible( $homes ) : $homes ;
                $collection->insert( [ '_key' => $key , ...( $homes === null ? [] : [ 'addresses' => $homes , 'contact' => [ 'homes' => $homes ] , 'places' => $homes ] ) , 'friend' => 'alice' ] ) ;
                $collection->insert( [ '_key' => $key . '_friend' , 'friend' => $key ] ) ;
            }
        }

        foreach ( [ 'addresses[*]' , 'addresses[*].city' , 'addresses[*].region' , 'contact.homes[*].city' ] as $field )
        {
            $db->collection( 'people_indexed' )->createIndex( new PersistentIndex( fields : [ $field ] ) ) ;
        }
    }

    private function model( string $collection ) :Documents
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;
        $container->set( 'people.model' , fn() :Documents => $this->model( $collection ) ) ;

        $isOpen = $collection === 'people_visible' ;
        $rooms  = [ Field::FILTER => Filter::MAP , Field::FIELDS => [ 'size' => [] ] , ...( $isOpen ? [] : [ Field::WHERE => [ 'public' , true ] ] ) ] ;
        $homes  =
        [
            Field::FILTER => Filter::MAP ,
            Field::FIELDS => [ 'city' => [] , 'size' => [] , 'rooms' => $rooms ] ,
            ...( $isOpen ? [] : [ Field::WHERE => [ 'region' , 'in' , aqlBindRef( 'regions' ) ] ] ) ,
        ] ;

        $filters =
        [
            AQL::TYPE    => Filter::ARRAY_EXPANSION ,
            AQL::FILTERS =>
            [
                'city'  => FilterType::STRING ,
                'size'  => FilterType::NUMBER ,
                'rooms' => [ AQL::TYPE => Filter::ARRAY_EXPANSION , AQL::FILTERS => [ 'size' => FilterType::NUMBER ] ] ,
            ] ,
        ] ;

        $friend = [ AQL::COLLECTION => $collection , AQL::MODEL => 'people.model' , Facet::PROPERTY => 'friend' ] ;

        return new Documents( $container ,
        [
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ,
            AQL::COLLECTION  => $collection ,
            AQL::LAZY        => false ,
            AQL::FIELDS      =>
            [
                '_key'      => [] ,
                'addresses' => $homes ,
                'contact'   => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'homes' => $homes ] ] ,
                'places'    => $homes ,
            ] ,
            AQL::JOINS    => [ 'friend' => [ AQL::MODEL => 'people.model' ] ] ,
            AQL::SORTABLE => [ '_key' ] ,
            AQL::FILTERS  =>
            [
                'addresses' => $filters ,
                'contact'   => [ AQL::TYPE => Filter::DOCUMENT , AQL::FILTERS => [ 'homes' => $filters ] ] ,
                'friend'    => [ AQL::TYPE => Filter::JOIN , AQL::FILTERS => [ 'addresses' => $filters ] ] ,
                'places'    => FilterType::ARRAY ,
            ] ,
            AQL::FACETS =>
            [
                'addresses' => [ Facet::TYPE => Facet::ARRAY_COMPLEX , AQL::FIELDS => [ 'city' , 'size' ] ] ,
                'city'      => [ Facet::TYPE => Facet::IN    , Facet::PROPERTY => 'addresses[*].city' ] ,
                'cities'    => [ Facet::TYPE => Facet::FIELD , Facet::PROPERTY => 'addresses[*].city' , Facet::OP => FilterComparator::LIKE ] ,
                'homes'     => [ Facet::TYPE => Facet::FIELD , Facet::PROPERTY => 'addresses' , Facet::OP => FilterComparator::EQ , Facet::ALT => 'count' ] ,
                'friendBy'  => [ Facet::TYPE => Facet::JOIN           , ...$friend , AQL::FIELDS => 'addresses[*].city' , Facet::OP => FilterComparator::LIKE ] ,
                'friendIs'  => [ Facet::TYPE => Facet::JOIN_COMPLEX   , ...$friend , AQL::FIELDS => [ 'addresses' ] , Facet::ALT => 'count' ] ,
                'rank'      => [ Facet::TYPE => Facet::LIST_FIELD_SORTED , Facet::PROPERTY => 'addresses[*].city' ] ,
            ] ,
        ] ) ;
    }

    private function keys( string $collection , array $init ) :array
    {
        $binds = $collection === 'people_visible' ? [] : [ 'regions' => self::REGIONS ] ;

        return array_map
        (
            static fn( object $document ) :string => $document->_key ,
            $this->model( $collection )->list( [ Arango::SORT => '_key' , ...$init , AQL::BINDS => $binds ] )
        ) ;
    }

    /**
     * @return array<string,array{0:array}>
     */
    public static function requests() :array
    {
        $requests = [] ;

        foreach ( [ 'addresses[*]' , 'contact.homes[*]' , 'friend.addresses[*]' ] as $list )
        {
            foreach ( [ 'Lyon' , 'Lille' , 'Nantes' ] as $city )
            {
                $filters =
                [
                    'equals'         => [ 'key' => $list . '.city' , 'val' => $city ] ,
                    'differs'        => [ 'key' => $list . '.city' , 'op' => 'ne' , 'val' => $city ] ,
                    'one of'         => [ 'key' => $list . '.city' , 'op' => 'in' , 'val' => [ $city , 'Nice' ] ] ,
                    'like'           => [ 'key' => $list . '.city' , 'op' => 'like' , 'val' => $city . '%' ] ,
                    'lower'          => [ 'key' => $list . '.city' , 'alt' => 'lower' , 'val' => strtolower( $city ) ] ,
                    'any'            => [ 'key' => $list . '.city' , 'quant' => 'any'  , 'val' => $city ] ,
                    'all'            => [ 'key' => $list . '.city' , 'quant' => 'all'  , 'val' => $city ] ,
                    'none'           => [ 'key' => $list . '.city' , 'quant' => 'none' , 'val' => $city ] ,
                    'at least two'   => [ 'key' => $list . '.size' , 'quant' => 2      , 'op' => 'gt' , 'val' => 5 ] ,
                    'match one'      => [ 'key' => $list , 'match' => [ 'city' => $city ] ] ,
                    'match two'      => [ 'key' => $list , 'match' => [ 'all' => [ [ 'key' => 'city' , 'val' => $city ] , [ 'key' => 'size' , 'op' => 'ge' , 'val' => 50 ] ] ] ] ,
                    'match none'     => [ 'key' => $list , 'quant' => 'none' , 'match' => [ 'city' => $city ] ] ,
                    'match all'      => [ 'key' => $list , 'quant' => 'all'  , 'match' => [ 'any' => [ [ 'key' => 'city' , 'val' => $city ] , [ 'key' => 'city' , 'val' => 'Nice' ] ] ] ] ,
                    'negated'        => [ 'not' , [ 'key' => $list . '.city' , 'val' => $city ] ] ,
                ] ;

                foreach ( $filters as $name => $filter )
                {
                    $requests[ "$list $city $name" ] = [ [ Arango::FILTER => $filter ] ] ;
                }
            }

            $filters =
            [
                'above'             => [ 'key' => $list . '.size' , 'op' => 'gt' , 'val' => 500 ] ,
                'under'             => [ 'key' => $list . '.size' , 'op' => 'lt' , 'val' => 15 ] ,
                'holds one'         => [ 'key' => $list ] ,
                'holds none'        => [ 'key' => $list , 'quant' => 'none' ] ,
                'holds two'         => [ 'key' => $list , 'quant' => 2 ] ,
                'holds three'       => [ 'key' => $list , 'quant' => 3 ] ,
                'inner seven'       => [ 'key' => $list . '.rooms[*].size' , 'val' => 7 ] ,
                'inner nine'        => [ 'key' => $list . '.rooms[*].size' , 'val' => 9 ] ,
                'inner ninety-nine' => [ 'key' => $list . '.rooms[*].size' , 'val' => 99 ] ,
                'inner match'       => [ 'key' => $list . '.rooms[*]' , 'match' => [ 'size' => 7 ] ] ,
                'inner one'         => [ 'key' => $list . '.rooms[*]' ] ,
                'inner two'         => [ 'key' => $list . '.rooms[*]' , 'quant' => 2 ] ,
                'inner none'        => [ 'key' => $list . '.rooms[*]' , 'quant' => 'none' ] ,
            ] ;

            foreach ( $filters as $name => $filter )
            {
                $requests[ "$list $name" ] = [ [ Arango::FILTER => $filter ] ] ;
            }
        }

        // A list read as a value : counted, or the attribute of its elements taken.
        $filters =
        [
            'count one'     => [ 'key' => 'places' , 'alt' => 'count' , 'op' => 'eq' , 'val' => 1 ] ,
            'count two'     => [ 'key' => 'places' , 'alt' => 'count' , 'op' => 'ge' , 'val' => 2 ] ,
            'plucked max'   => [ 'key' => 'places' , 'alt' => [ [ 'pluck' , 'size' ] , 'max' ] , 'op' => 'ge' , 'val' => 100 ] ,
            'plucked sum'   => [ 'key' => 'places' , 'alt' => [ [ 'pluck' , 'size' ] , 'sum' ] , 'op' => 'eq' , 'val' => 50 ] ,
            'plucked any'   => [ 'key' => 'places' , 'alt' => [ [ 'pluck' , 'city' ] ] , 'quant' => 'any' , 'val' => 'Lille' ] ,
            'no list'       => [ 'key' => 'places' , 'val' => null ] ,
        ] ;

        foreach ( $filters as $name => $filter )
        {
            $requests[ 'value ' . $name ] = [ [ Arango::FILTER => $filter ] ] ;
        }

        $facets =
        [
            'friend like'    => [ 'friendBy' => '%Lille%' ] ,
            'friend visible' => [ 'friendBy' => '%Lyon%' ] ,
            'friend count'   => [ 'friendIs' => [ 'addresses' => 1 ] ] ,
            'in'             => [ 'city' => 'Lyon,Lille' ] ,
            'in hidden'      => [ 'city' => 'Lille,Nantes' ] ,
            'all in'         => [ 'city' => [ 'op' => 'all.in'  , 'val' => 'Lyon,Nice' ] ] ,
            'none in'        => [ 'city' => [ 'op' => 'none.in' , 'val' => 'Lille,Nice' ] ] ,
            'in lower'       => [ 'city' => [ 'op' => 'any.in' , 'alt' => 'lower' , 'val' => 'lille,nice' ] ] ,
            'in lower seen'  => [ 'city' => [ 'op' => 'any.in' , 'alt' => 'lower' , 'val' => 'lyon' ] ] ,
            'none in lower'  => [ 'city' => [ 'op' => 'none.in' , 'alt' => 'lower' , 'val' => 'lille' ] ] ,
            'field like'     => [ 'cities' => '%Lille%' ] ,
            'field like not' => [ 'cities' => '-%Lille%' ] ,
            'field count'    => [ 'homes' => 1 ] ,
            'complex'        => [ 'addresses' => [ 'city' => 'Lille' ] ] ,
            'complex two'    => [ 'addresses' => [ 'city' => 'Lyon' , 'size' => 50 ] ] ,
            'complex not'    => [ 'addresses' => [ 'city' => '-Lyon' ] ] ,
        ] ;

        foreach ( $facets as $name => $facet )
        {
            $requests[ 'facet ' . $name ] = [ [ Arango::FACETS => $facet ] ] ;
        }

        // The rank of the facet is the whole order : the key does not decide before it.
        $requests[ 'facet rank' ] = [ [ Arango::FACETS => [ 'rank' => 'Paris,Nice,Lyon' ] , Arango::SORT => null ] ] ;

        return $requests ;
    }

    #[DataProvider( 'requests' )]
    public function testTheHiddenElementsAnswerNothing( array $init ) :void
    {
        $expected = $this->keys( 'people_visible' , $init ) ;
        $order    = array_key_exists( Arango::SORT , $init ) ? static fn( array $keys ) :array => array_slice( $keys , 0 , 1 ) : static fn( array $keys ) :array => $keys ;

        $this->assertSame( $order( $expected ) , $order( $this->keys( 'people'         , $init ) ) ) ;
        $this->assertSame( $order( $expected ) , $order( $this->keys( 'people_indexed' , $init ) ) , 'An index on the list changes the answer.' ) ;
    }

    /**
     * The counterpart of the comparison above : the requests do find documents.
     */
    public function testTheVisibleElementsStillAnswer() :void
    {
        $this->assertSame( [ 'alice' , 'bob' , 'carol' ] , $this->keys( 'people_indexed' , [ Arango::FILTER => [ 'key' => 'addresses[*].city' , 'val' => 'Lyon' ] ] ) ) ;
        $this->assertSame( []                            , $this->keys( 'people_indexed' , [ Arango::FILTER => [ 'key' => 'addresses[*].city' , 'val' => 'Lille' ] ] ) ) ;
        $this->assertSame( [ 'alice' , 'bob' , 'carol' ] , $this->keys( 'people_indexed' , [ Arango::FACETS => [ 'city' => [ 'op' => 'any.in' , 'alt' => 'lower' , 'val' => 'lyon'  ] ] ] ) ) ;
        $this->assertSame( []                            , $this->keys( 'people_indexed' , [ Arango::FACETS => [ 'city' => [ 'op' => 'any.in' , 'alt' => 'lower' , 'val' => 'lille' ] ] ] ) ) ;
        $this->assertSame( [ 'carol' ]                   , $this->keys( 'people_indexed' , [ Arango::FILTER => [ 'key' => 'addresses[*].rooms[*].size' , 'val' => 7 ] ] ) ) ;
    }

    /**
     * The index on the list still finds the documents of an equality.
     */
    public function testAnEqualityIsStillLookedUpInTheIndex() :void
    {
        $init = [ AQL::BINDS => [ 'regions' => self::REGIONS ] ] ;

        foreach ( [ [ Arango::FILTER => [ 'key' => 'addresses[*].city' , 'val' => 'Lyon' ] ] , [ Arango::FACETS => [ 'city' => 'Lyon,Nice' ] ] ] as $request )
        {
            $indexes = $this->model( 'people_indexed' )->explainList( [ ...$init , ...$request ] )->indexesUsed() ;

            $this->assertSame( [ 'addresses[*].city' ] , array_values( array_unique( array_merge( ...array_map( static fn( object $index ) :array => $index->fields , $indexes ) ) ) ) ) ;
        }
    }

    /**
     * A variable that is missing makes the query fail : it never opens the list.
     */
    public function testAMissingVariableFails() :void
    {
        $this->expectException( ArangoException::class ) ;
        $this->model( 'people' )->count( [ Arango::FILTER => [ 'key' => 'addresses[*].city' , 'val' => 'Lille' ] ] ) ;
    }
}
