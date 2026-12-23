<?php

namespace tests\oihana\arango\integration;

use Throwable;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\Traversal;
use oihana\arango\db\results\BrokenEdges;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterType;
use oihana\arango\models\enums\Group as Grouping;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of what a relation answers when one of its edges leads to a document that is gone : every reader
 * leaves that edge out, and they all agree.
 *
 * ```
 * ann ─┬─ admins ── root
 *      └─ (gone)  ── deep        the edge to the document that is gone is the last created
 * bob ─── (gone)
 * cid
 * ```
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class DanglingEdgeIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_dangling_edge_it' ;

    private const string GROUPS = 'groups' ;

    private const string NOTES = 'notes' ;

    private const string USERS = 'users' ;

    private const string USERS_GROUPS = 'users_groups' ;

    private const int EDGE_TYPE = 3 ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $documents =
        [
            self::GROUPS => [ [ '_key' => 'admins' , 'name' => 'Admins' , 'score' => 5 ] , [ '_key' => 'root' , 'name' => 'Root' , 'score' => 9 ] , [ '_key' => 'deep' , 'name' => 'Deep' , 'score' => 1 ] ] ,
            self::NOTES  => [ [ '_key' => 'n1' , 'author' => 'users/ann' ] ] ,
            self::USERS  => [ [ '_key' => 'ann' ] , [ '_key' => 'bob' ] , [ '_key' => 'cid' ] ] ,
        ] ;

        foreach ( $documents as $name => $rows )
        {
            $collection = $db->collection( $name ) ;
            $collection->create() ;

            foreach ( $rows as $row )
            {
                $collection->insert( $row ) ;
            }
        }

        $edges = $db->collection( self::USERS_GROUPS ) ;
        $edges->create( [ 'type' => self::EDGE_TYPE ] ) ;

        $links =
        [
            [ 'users/ann'     , 'groups/gone'   , 2 ] ,
            [ 'users/ann'     , 'groups/admins' , 1 ] ,
            [ 'users/bob'     , 'groups/gone'   , 3 ] ,
            [ 'groups/admins' , 'groups/root'   , 4 ] ,
            [ 'groups/gone'   , 'groups/deep'   , 5 ] ,
        ] ;

        foreach ( $links as [ $from , $to , $created ] )
        {
            $edges->insert( [ '_from' => $from , '_to' => $to , 'created' => $created ] ) ;
        }
    }

    /**
     * The groups of the users, read every way a relation can be read.
     *
     * @throws Throwable
     */
    private function container() :Container
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $base =
        [
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ,
            AQL::LAZY        => false ,
        ] ;

        $named = [ '_key' => [] , 'name' => [] ] ;
        $model = static fn( string $collection , array $init ) :Documents => new Documents( $container , [ ...$base , AQL::COLLECTION => $collection , ...$init ] ) ;

        $container->set( self::GROUPS , $model( self::GROUPS , [ AQL::FIELDS => $named ] ) ) ;
        $container->set( 'people'     , $model( self::USERS  , [ AQL::FIELDS => [ '_key' => [] ] ] ) ) ;

        $container->set( self::USERS_GROUPS , new Edges( $container ,
        [
            ...$base ,
            AQL::COLLECTION => self::USERS_GROUPS ,
            AQL::FROM       => 'people' ,
            AQL::TO         => self::GROUPS ,
        ])) ;

        $relation = [ AQL::MODEL => self::USERS_GROUPS ] ;
        $facet    = [ AQL::EDGE => self::USERS_GROUPS , AQL::DIRECTION => Traversal::OUTBOUND ] ;

        $container->set( self::USERS , $model( self::USERS ,
        [
            AQL::FIELDS =>
            [
                '_key'      => [] ,
                'group'     => [ Field::FILTER => Filter::EDGE        ] ,
                'groups'    => [ Field::FILTER => Filter::EDGES       ] ,
                'numGroups' => [ Field::FILTER => Filter::EDGES_COUNT ] ,
                'reach'     => [ Field::FILTER => Filter::EDGES       ] ,
                'numReach'  => [ Field::FILTER => Filter::EDGES_COUNT ] ,
            ] ,
            AQL::EDGES =>
            [
                'group'     => $relation ,
                'groups'    => $relation ,
                'numGroups' => $relation ,
                'reach'     => [ ...$relation , AQL::MIN_DEPTH => 1 , AQL::MAX_DEPTH => 2 ] ,
                'numReach'  => [ ...$relation , AQL::MIN_DEPTH => 1 , AQL::MAX_DEPTH => 2 ] ,
            ] ,
            AQL::FILTERS   => [ 'groups' => [ AQL::TYPE => Filter::EDGES , AQL::FILTERS => [ 'name' => FilterType::STRING ] ] ] ,
            AQL::GROUPABLE => [ 'group' => [ AQL::EDGE => 'group' , Field::PATH => 'name' ] ] ,
            AQL::FACETS    =>
            [
                'groups' => [ ...$facet , Facet::TYPE => Facet::EDGE           , Facet::VALUE => 'name' ] ,
                'many'   => [ ...$facet , Facet::TYPE => Facet::EDGE_AGGREGATE , Facet::AGG => 'count' , Facet::OP => 'ge' ] ,
                'named'  => [ ...$facet , Facet::TYPE => Facet::EDGE_COMPLEX   , AQL::FIELDS => [ 'name' ] ] ,
            ] ,
        ])) ;

        $fromAuthor = [ ...$relation , Arango::SOURCE => 'author' ] ;

        $container->set( self::NOTES , $model( self::NOTES ,
        [
            AQL::FIELDS => [ '_key' => [] , 'groups' => [ Field::FILTER => Filter::EDGES ] , 'numGroups' => [ Field::FILTER => Filter::EDGES_COUNT ] ] ,
            AQL::EDGES  => [ 'groups' => $fromAuthor , 'numGroups' => $fromAuthor ] ,
        ])) ;

        return $container ;
    }

    /**
     * @throws Throwable
     */
    private function user( string $key ) :object
    {
        return $this->container()->get( self::USERS )->get( [ Arango::VALUE => $key ] ) ;
    }

    /**
     * The keys of the documents a relation holds, whatever their order.
     */
    private function keys( ?array $documents ) :array
    {
        $keys = array_map( static fn( object|array|null $document ) :?string => ( (array) $document )[ '_key' ] ?? null , $documents ?? [] ) ;

        sort( $keys ) ;

        return $keys ;
    }

    /**
     * @throws Throwable
     */
    private function usersOf( array $init ) :array
    {
        return $this->keys( $this->container()->get( self::USERS )->list( $init ) ) ;
    }

    /**
     * @throws Throwable
     */
    public function testTheEdgeToADocumentThatIsGoneNeverHidesAnother() :void
    {
        $this->assertSame( 'admins' , ( (array) $this->user( 'ann' )->group )[ '_key' ] ) ;
        $this->assertNull( $this->user( 'bob' )->group ) ;
        $this->assertNull( $this->user( 'cid' )->group ) ;
    }

    /**
     * @throws Throwable
     */
    public function testTheListAndItsCountAgree() :void
    {
        foreach ( [ 'ann' => [ 'admins' ] , 'bob' => [] , 'cid' => [] ] as $key => $expected )
        {
            $user = $this->user( $key ) ;

            $this->assertSame( $expected , $this->keys( $user->groups ) , $key ) ;
            $this->assertSame( count( $expected ) , $user->numGroups , $key ) ;
        }
    }

    /**
     * The walk goes on past a document that is gone : only that document is left out.
     *
     * @throws Throwable
     */
    public function testAWalkOnSeveralLevelsLeavesOutTheDocumentAlone() :void
    {
        $user = $this->user( 'ann' ) ;

        $this->assertSame( [ 'admins' , 'deep' , 'root' ] , $this->keys( $user->reach ) ) ;
        $this->assertSame( 3 , $user->numReach ) ;
    }

    /**
     * @throws Throwable
     */
    public function testTheVerticesReadByTheEdgesAreTheOnesTheyCount() :void
    {
        $edges = $this->container()->get( self::USERS_GROUPS ) ;

        $this->assertSame( [ 'admins' ] , $this->keys( $edges->getOutboundVertices( 'ann' ) ) ) ;
        $this->assertSame( [ 'admins' ] , $this->keys( $edges->getOutboundVertices( 'ann' , [ AQL::RAW => true ] ) ) ) ;
        $this->assertSame( 1 , $edges->countOutboundVertices( 'ann' ) ) ;
        $this->assertSame( 0 , $edges->countOutboundVertices( 'bob' ) ) ;
        $this->assertNull( $edges->getFirstOutboundVertex( 'bob' ) ) ;

        $this->assertSame( 2 , $edges->countEdges( 'ann' ) , 'An edge is counted, wherever it leads.' ) ;
    }

    /**
     * A filter of the caller is kept, given as a text or as a list.
     *
     * @throws Throwable
     */
    #[DataProvider( 'callerFilters' )]
    public function testTheFilterOfTheCallerIsKept( string|array $filter ) :void
    {
        $edges = $this->container()->get( self::USERS_GROUPS ) ;
        $init  = [ AQL::FILTER => $filter ] ;

        $this->assertSame( [ 'admins' ] , $this->keys( $edges->getOutboundVertices( 'ann' , $init ) ) ) ;
        $this->assertSame( 1 , $edges->countOutboundVertices( 'ann' , $init ) ) ;
    }

    public static function callerFilters() :array
    {
        return
        [
            'a text'             => [ 'vertex.score == 5 || vertex.score == null' ] ,
            'a list'             => [ [ 'vertex.score == 5 || vertex.score == null' ] ] ,
            'a list of several'  => [ [ 'vertex.score != 1' , 'vertex.score != 9' ] ] ,
        ] ;
    }

    /**
     * @throws Throwable
     */
    public function testAFilterDoesNotKeepADocumentByWhatIsGone() :void
    {
        $filter = static fn( array $condition ) :array => [ Arango::FILTER => [ 'key' => 'groups[*].name' , ...$condition ] ] ;

        $this->assertSame( []        , $this->usersOf( $filter( [ 'op' => 'ne' , 'val' => 'Admins' ] ) ) ) ;
        $this->assertSame( []        , $this->usersOf( $filter( [ 'op' => 'eq' , 'val' => null     ] ) ) ) ;
        $this->assertSame( [ 'ann' ] , $this->usersOf( $filter( [ 'op' => 'eq' , 'val' => 'Admins' ] ) ) ) ;
    }

    /**
     * @throws Throwable
     */
    public function testTheFacetsLeaveItOut() :void
    {
        $counts = $this->container()->get( self::USERS )->facetCounts( [ Arango::FACET_COUNTS => 'groups' ] ) ;

        $this->assertSame( [ [ 'value' => 'Admins' , 'count' => 1 ] ] , json_decode( json_encode( $counts[ 'groups' ] ) , true ) ) ;

        $this->assertSame( [ 'ann' ] , $this->usersOf( [ Arango::FACETS => [ 'many' => 1 ] ] ) ) ;
        $this->assertSame( []        , $this->usersOf( [ Arango::FACETS => [ 'many' => 2 ] ] ) ) ;
        $this->assertSame( [ 'ann' ] , $this->usersOf( [ Arango::FACETS => [ 'groups' => 'admins' ] ] ) ) ;
        $this->assertSame( []        , $this->usersOf( [ Arango::FACETS => [ 'named' => [ 'name' => '-Admins' ] ] ] ) ) ;
    }

    /**
     * A document is grouped by the document its relation serves.
     *
     * @throws Throwable
     */
    public function testAGroupIsTheDocumentTheRelationServes() :void
    {
        $rows = $this->container()->get( self::USERS )->list( [ Arango::GROUP => [ Grouping::BY => 'group' , Grouping::COUNT => 'count' ] ] ) ;
        $rows = array_column( json_decode( json_encode( $rows ) , true ) , 'count' , 'group' ) ;

        $this->assertEquals( [ 'Admins' => 1 , '' => 2 ] , $rows ) ;
    }

    /**
     * A relation that starts from a reference of the document : its count starts there too.
     *
     * @throws Throwable
     */
    public function testTheCountStartsWhereTheListDoes() :void
    {
        $note = $this->container()->get( self::NOTES )->get( [ Arango::VALUE => 'n1' ] ) ;

        $this->assertSame( [ 'admins' ] , $this->keys( $note->groups ) ) ;
        $this->assertSame( 1 , $note->numGroups ) ;
    }

    /**
     * The edges the answers leave out are the ones `doctor --edges` counts, and an empty collection counts none.
     *
     * @throws Throwable
     */
    public function testTheBrokenEdgesAreCounted() :void
    {
        $container = $this->container() ;
        $edges     = $container->get( self::USERS_GROUPS ) ;

        $this->assertEquals( new BrokenEdges( broken : 3 , from : 1 , to : 2 , total : 5 ) , $edges->countBrokenEdges() ) ;

        $empty = self::$db->collection( 'empty_edges' ) ;
        $empty->create( [ 'type' => self::EDGE_TYPE ] ) ;

        try
        {
            $edges->collection = 'empty_edges' ;
            $this->assertEquals( new BrokenEdges() , $edges->countBrokenEdges() ) ;

            // Both ends gone, one of them in a collection that does not exist : one edge, counted by each end.
            $empty->insert( [ '_from' => 'users/gone' , '_to' => 'nowhere/1' ] ) ;
            $this->assertEquals( new BrokenEdges( broken : 1 , from : 1 , to : 1 , total : 1 ) , $edges->countBrokenEdges() ) ;
        }
        finally
        {
            $empty->drop() ;
        }
    }
}
