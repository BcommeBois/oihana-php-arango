<?php

namespace tests\oihana\arango\models\traits\aql;

use DI\Container;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterType;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;
use tests\oihana\arango\models\traits\edges\mocks\MockEdges;

/**
 * The filters and the facets of a list the response restricts (`Field::WHERE`).
 *
 * They compared every element, and so told that a hidden one exists. What they answer is proven on a server, in
 * {@see \tests\oihana\arango\integration\RestrictedListFilterIntegrationTest} ; this test holds the written conditions, and the values
 * that cannot be restricted.
 */
final class RestrictedListConditionTest extends TestCase
{
    private const string HOMES = '(IS_ARRAY(doc.homes) ? NOOPT(doc.homes[* FILTER CURRENT.region == \'south\']) : null)' ;

    private ?MockEdges $knows = null ;

    /**
     * The models hold each other : the link is undone before they are destroyed, whatever the order.
     */
    protected function tearDown() :void
    {
        $this->knows->to = null ;
        $this->knows     = null ;
    }

    private function model() :MockDocuments
    {
        $rooms = [ Field::FILTER => Filter::MAP , Field::WHERE => [ 'public' , true ] , Field::FIELDS => [ 'size' => [] ] ] ;
        $homes = [ Field::FILTER => Filter::MAP , Field::WHERE => [ 'region' , 'south' ] , Field::FIELDS => [ 'city' => [] ] ] ;
        $array = [ AQL::TYPE => Filter::ARRAY_EXPANSION ] ;

        $container = new Container() ;
        $users     = new class( $container ) extends MockDocuments
        {
            public function __construct( Container $container )
            {
                parent::__construct( 'users' ) ;
                $this->container = $container ;
            }
        } ;
        $container->set( 'users.model' , $users ) ;

        $users->fields =
        [
            'name'    => [] ,
            'homes'   => $homes ,
            'flats'   => $homes ,
            'point'   => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'latitude' => [] , 'homes' => $homes ] ] ,
            'company' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'homes' => $homes , 'teams' => [ Field::FILTER => Filter::MAP , Field::FIELDS => [ 'rooms' => $rooms ] ] ] ] ,
            'stops'   => [ Field::FILTER => Filter::MAP , Field::FIELDS => [ 'scans' => [ Field::FILTER => Filter::MAP , Field::FIELDS => [ 'rooms' => $rooms ] ] ] ] ,
            'offers'  => [ Field::FILTER => Filter::MAP , Field::FIELDS => [ 'city' => [] , 'rooms' => $rooms ] ] ,
        ] ;
        $users->filters =
        [
            'homes'   => $array ,
            'flats'   => FilterType::BOOL ,
            'point'   => FilterType::GEO ,
            'company' => [ AQL::TYPE => Filter::DOCUMENT , AQL::FILTERS => [ 'homes' => $array , 'teams' => $array ] ] ,
            'stops'   => $array ,
            'offers'  => $array ,
            'knows'   => [ AQL::TYPE => Filter::EDGES , AQL::FILTERS => [ 'homes' => $array ] ] ,
            'whole'   => FilterType::VIRTUAL ,
        ] ;
        $this->knows     = new MockEdges( 'knows' ) ;
        $this->knows->to = $users ;
        $container->set( 'knows.model' , $this->knows ) ;
        $users->edges = [ 'knows' => [ AQL::MODEL => 'knows.model' , AQL::DIRECTION => Traversal::OUTBOUND ] ] ;

        $edge = [ AQL::EDGE => 'knows' , AQL::MODEL => 'users.model' ] ;
        $users->facets =
        [
            'homes'    => [ Facet::TYPE => Facet::ARRAY_COMPLEX , AQL::FIELDS => [ 'city' , 'size' ] ] ,
            'offers'   => [ Facet::TYPE => Facet::ARRAY_COMPLEX , AQL::FIELDS => [ 'city' , 'rooms' ] ] ,
            'rooms'    => [ Facet::TYPE => Facet::IN    , Facet::PROPERTY => 'offers[*].rooms' ] ,
            'company'  => [ Facet::TYPE => Facet::FIELD ] ,
            'computed' => [ Facet::TYPE => Facet::FIELD , Facet::EXPRESSION => static fn( array &$binds , string $doc ) :string => $doc . '.company' ] ,
            'knows'    => [ Facet::TYPE => Facet::EDGE           , ...$edge , AQL::FIELDS => 'name,company' ] ,
            'knowsAll' => [ Facet::TYPE => Facet::EDGE           , ...$edge , AQL::FIELDS => 'company' ] ,
            'knowsIs'  => [ Facet::TYPE => Facet::EDGE_COMPLEX   , ...$edge , AQL::FIELDS => [ 'name' , 'company' ] ] ,
            'knowsMax' => [ Facet::TYPE => Facet::EDGE_AGGREGATE , ...$edge , AQL::FIELDS => [ 'name' , 'company' ] , Facet::AGG => 'max' ] ,
        ] ;
        return $users ;
    }

    /**
     * @return array<string,array{0:array,1:string}>
     */
    public static function conditions() :array
    {
        $filter = static fn( array $filter ) :array => [ Arango::FILTER => $filter ] ;
        $facet  = static fn( array $facet  ) :array => [ Arango::FACETS => $facet  ] ;
        $number = [ 'key' => 'size' , 'op' => 'gt' , 'val' => 5 ] ;

        return
        [
            'an equality keeps the stored list'   => [ $filter( [ 'key' => 'homes[*].city' , 'val' => 'x' ] ) , '(@v IN doc.homes[*].city && NOOPT(@v IN ' . self::HOMES . '[*].city))' ] ,
            'so does a match on one attribute'    => [ $filter( [ 'key' => 'homes[*]' , 'match' => [ 'city' => 'x' ] ] ) , '(@v IN doc.homes[*].city && NOOPT(@v IN ' . self::HOMES . '[*].city))' ] ,
            'a comparison'                        => [ $filter( [ 'key' => 'homes[*].size' , 'op' => 'gt' , 'val' => 5 ] ) , 'LENGTH(' . self::HOMES . '[* FILTER CURRENT.size > @v]) > 0' ] ,
            'a quantifier'                        => [ $filter( [ 'key' => 'homes[*].size' , 'op' => 'gt' , 'val' => 5 , 'quant' => 'all' ] ) , self::HOMES . '[? ALL FILTER CURRENT.size > @v]' ] ,
            'a match'                             => [ $filter( [ 'key' => 'homes[*]' , 'quant' => 'none' , 'match' => [ 'all' => [ $number ] ] ] ) , self::HOMES . '[? NONE FILTER CURRENT.size > @v]' ] ,
            'how many there are'                  => [ $filter( [ 'key' => 'homes[*]' , 'quant' => 2 ] ) , 'LENGTH(' . self::HOMES . '[*]) >= 2' ] ,
            'behind an object'                    => [ $filter( [ 'key' => 'company.homes[*]' , 'match' => [ 'all' => [ $number ] ] ] ) , 'LENGTH(' . str_replace( 'doc.homes' , 'doc.company.homes' , self::HOMES ) . '[* FILTER CURRENT.size > @v]) > 0' ] ,
            'an inner list'                       => [ $filter( [ 'key' => 'offers[*].rooms[*]' , 'match' => [ 'all' => [ $number ] ] ] ) , 'FLATTEN(NOOPT(FLATTEN(doc.offers[*].rooms[*],1)[* FILTER CURRENT.public == true])[* FILTER CURRENT.size > @v],2)) > 0' ] ,
            'through an edge'                     => [ $filter( [ 'key' => 'knows[*].homes[*].size' , 'op' => 'gt' , 'val' => 5 ] ) , str_replace( 'doc.homes' , 'VERTEX.homes' , 'LENGTH(' . self::HOMES . '[* FILTER CURRENT.size > @v]) > 0' ) ] ,
            'a presence tells nothing'            => [ $filter( [ 'key' => 'company' , 'op' => 'ne' , 'val' => null ] ) , 'doc.company != @v' ] ,
            'a point reads its coordinates'       => [ $filter( [ 'key' => 'point' , 'val' => [ 'latitude' => 1 , 'longitude' => 2 ] , 'max' => 3 ] ) , 'DISTANCE(doc.point.latitude,doc.point.longitude,@v,@v)' ] ,
            'a complex facet'                     => [ $facet( [ 'homes' => [ 'city' => 'x' , 'size' => 5 ] ] ) , "FILTER doc_homes.region == 'south' && doc_homes.city == @v && doc_homes.size == @v RETURN 1" ] ,
            'a complex facet on the inner list'   => [ $facet( [ 'offers' => [ 'rooms' => 'x' ] ] ) , 'FILTER (IS_ARRAY(doc_offers.rooms) ? NOOPT(doc_offers.rooms[* FILTER CURRENT.public == true]) : null) == @v RETURN 1' ] ,
            'a computed facet reads what it says' => [ $facet( [ 'computed' => 'x' ] ) , '(doc.company) =~ @v' ] ,
            'a related field that holds the list' => [ $facet( [ 'knows' => 'x' ] ) , 'FILTER doc_knows.name == @v RETURN' ] ,
        ] ;
    }

    #[DataProvider( 'conditions' )]
    public function testTheConditionReadsTheVisibleElements( array $init , string $expected ) :void
    {
        $users = $this->model() ;
        $users->list( $init ) ;

        $this->assertStringContainsString( $expected , (string) preg_replace( [ '/@(?!@)\w+/' , '/(?<![.\w])(?!doc\b)\w+(?=\.homes\b)/' ] , [ '@v' , 'VERTEX' ] , $users->lastQuery ) ) ;
    }

    /**
     * @return array<string,array{0:array}>
     */
    public static function refusals() :array
    {
        $filter = static fn( array $filter ) :array => [ [ Arango::FILTER => $filter ] ] ;
        $facet  = static fn( array $facet  ) :array => [ [ Arango::FACETS => $facet  ] ] ;

        return
        [
            'the object that holds the list'        => $filter( [ 'key' => 'company' , 'val' => 'x' ] ) ,
            'the inner list of an element'          => $filter( [ 'key' => 'offers[*].rooms' , 'val' => 'x' ] ) ,
            'its length'                            => $filter( [ 'key' => 'offers[*].rooms' , 'alt' => 'count' , 'val' => 1 ] ) ,
            'a match on it'                         => $filter( [ 'key' => 'offers[*]' , 'match' => [ 'rooms' => 'x' ] ] ) ,
            'a match that denies it'                => $filter( [ 'key' => 'offers[*]' , 'quant' => 'none' , 'match' => [ 'rooms' => 'x' ] ] ) ,
            'a match in a list of a list'           => $filter( [ 'key' => 'stops[*].scans[*]' , 'match' => [ 'rooms' => 'x' ] ] ) ,
            'a match behind an object'              => $filter( [ 'key' => 'company.teams[*]' , 'match' => [ 'rooms' => 'x' ] ] ) ,
            'a list declared as a boolean'          => $filter( [ 'key' => 'flats' , 'val' => true ] ) ,
            'a facet on the object'                 => $facet( [ 'company' => 'x' ] ) ,
            'a facet on the inner lists'            => $facet( [ 'rooms' => 'x' ] ) ,
            'a related object that holds the list'  => $facet( [ 'knowsAll' => 'x' ] ) ,
            'the same, in a complex facet'          => $facet( [ 'knowsIs' => [ 'company' => 'x' ] ] ) ,
            'the same, aggregated'                  => $facet( [ 'knowsMax' => [ 'field' => 'company' , 'val' => 1 ] ] ) ,
        ] ;
    }

    /**
     * A value that cannot leave the hidden elements out answers `false`, as a locked field does.
     */
    #[DataProvider( 'refusals' )]
    public function testAValueThatHoldsTheListAnswersFalse( array $init ) :void
    {
        $users = $this->model() ;
        $users->list( $init ) ;

        $this->assertMatchesRegularExpression( '/FILTER .*\bfalse\b/' , $users->lastQuery ) ;
        $this->assertDoesNotMatchRegularExpression( '/(company|rooms|flats)\b(?!_)(?=.*FILTER false)/' , (string) strstr( $users->lastQuery , ' RETURN {' , true ) ) ;
    }
}
