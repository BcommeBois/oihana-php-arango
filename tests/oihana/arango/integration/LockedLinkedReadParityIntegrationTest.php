<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\TraversalController;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\Bound;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterType;
use oihana\arango\models\enums\Group as GroupBy;

use oihana\controllers\enums\ControllerParam;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;

use function oihana\init\initConfig;

/**
 * Live proof that a locked field of a **linked** document answers no parameter of the document that leads to it.
 *
 * A team knows its lead twice, through an edge and through a stored key. The lead's `salary` is locked in the model of
 * the staff, three ways, and each parameter of the teams asks for it, without the right and with it.
 *
 * The counterpart of {@see LockedReadParityIntegrationTest}, on the other side of a relation.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class LockedLinkedReadParityIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_locked_linked_it' ;

    private const string LEADS = 'leads' ;

    private const string STAFF = 'staff' ;

    private const string SUBJECT = 'staff:private' ;

    private const string TEAMS = 'teams' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $db->collection( self::LEADS )->create( [ 'type' => 3 ] ) ;
        $db->collection( self::STAFF )->create() ;
        $db->collection( self::TEAMS )->create() ;

        foreach ( [ 'alpha' => [ 'ann' , 5000 ] , 'beta' => [ 'bob' , 1000 ] ] as $team => [ $lead , $salary ] )
        {
            $db->collection( self::STAFF )->insert( [ '_key' => $lead , 'name' => $lead , 'salary' => $salary ] ) ;
            $db->collection( self::TEAMS )->insert( [ '_key' => $team , 'boss' => $lead , 'members' => [ $lead ] ] ) ;
            $db->collection( self::LEADS )->insert( [ '_from' => self::STAFF . '/' . $lead , '_to' => self::TEAMS . '/' . $team ] ) ;
        }
    }

    /**
     * The places the lock may be declared, in the model of the staff.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function locks() :array
    {
        $lock = [ Field::REQUIRES => self::SUBJECT ] ;
        $open = [ '_key' => [] , 'name' => [] ] ;

        return
        [
            'the same name' => [ AQL::FIELDS => [ ...$open , 'salary' => $lock ] ] ,
            'another name'  => [ AQL::FIELDS => [ ...$open , 'wage' => [ Field::NAME => 'salary' , ...$lock ] ] ] ,
            'one skin'      => [ AQL::FIELDS => $open , AQL::SKIN_FIELDS => [ '*' => $open , 'full' => [ ...$open , 'salary' => $lock ] ] ] ,
        ] ;
    }

    /**
     * The questions, and what each one answers.
     *
     * @return array<string,array{0:string,1:array<string,mixed>,2:mixed,3:mixed}> The read, its init, the answer without the right, the answer with it.
     */
    private static function questions() :array
    {
        $bounds = [ 'min' => 1000 , 'max' => 5000 , 'count' => 2 ] ;
        $facet  = static fn( string $key , mixed $value ) :array => [ 'keys' , [ Arango::FACETS => [ $key => $value ] ] , [] , [ 'alpha' ] ] ;
        $filter = static fn( string $key ) :array => [ 'keys' , [ Arango::FILTER => [ 'key' => $key , 'op' => 'ge' , 'val' => 4000 ] ] , [] , [ 'alpha' ] ] ;

        return
        [
            'filter, edge'                => $filter( 'lead.salary' ) ,
            'filter, join'                => $filter( 'boss.salary' ) ,
            'facet, edge'                 => $facet( 'leadPay' , 5000 ) ,
            'facet, join'                 => $facet( 'bossPay' , 5000 ) ,
            'facet, edge, not'            => [ 'keys' , [ Arango::FACETS => [ 'leadText' => '-5000' ] ] , [] , [ 'beta' ] ] ,
            'facet, complex edge'         => $facet( 'leadIs'  , [ 'salary' => 5000 ] ) ,
            'facet, complex join'         => $facet( 'bossIs'  , [ 'salary' => 5000 ] ) ,
            'facet, aggregated edge'      => $facet( 'leadMax' , 4000 ) ,
            'facet, aggregated join'      => $facet( 'bossMax' , 4000 ) ,
            'facet counts, edge'          => [ 'facetCounts' , [ Arango::FACET_COUNTS => 'leadPay' ]            , null , [ 1000 , 5000 ] ] ,
            'facet counts, join'          => [ 'facetCounts' , [ Arango::FACET_COUNTS => 'bossPay' ]            , null , [ 1000 , 5000 ] ] ,
            'bounds, edge'                => [ 'bounds'      , [ Arango::BOUNDS => 'leadPay' ]                  , null , $bounds ] ,
            'bounds, join'                => [ 'bounds'      , [ Arango::BOUNDS => 'bossPay' ]                  , null , $bounds ] ,
            'group'                       => [ 'group'       , [ Arango::GROUP => [ GroupBy::BY => 'pay' ] ]    , null , [ 1000 , 5000 ] ] ,

            // What stays allowed.
            'filter, open field'          => [ 'keys'        , [ Arango::FILTER => [ 'key' => 'lead.name' , 'val' => 'ann' ] ] , [ 'alpha' ] , [ 'alpha' ] ] ,
            'facet, one field of two'     => [ 'keys'        , [ Arango::FACETS => [ 'leadAny' => 'ann' ] ]     , [ 'alpha' ] , [ 'alpha' ] ] ,
            'facet, its locked field'     => [ 'keys'        , [ Arango::FACETS => [ 'leadAny' => 5000 ] ]      , [] , [ 'alpha' ] ] ,
            'facet counts, open field'    => [ 'facetCounts' , [ Arango::FACET_COUNTS => 'leadName' ]           , [ 'ann' , 'bob' ] , [ 'ann' , 'bob' ] ] ,
            'group, open field'           => [ 'group'       , [ Arango::GROUP => [ GroupBy::BY => 'who' ] ]    , [ 'ann' , 'bob' ] , [ 'ann' , 'bob' ] ] ,
        ] ;
    }

    /**
     * Every question, asked of every place the lock is declared.
     *
     * @return iterable<string,array{0:string,1:string}>
     */
    public static function cases() :iterable
    {
        foreach ( array_keys( self::locks() ) as $place )
        {
            foreach ( array_keys( self::questions() ) as $question )
            {
                yield $question . ' — locked under ' . $place => [ $place , $question ] ;
            }
        }
    }

    #[DataProvider( 'cases' )]
    public function testALockedFieldOfTheLinkedDocumentAnswersNoParameter( string $place , string $question ) :void
    {
        [ $read , $init , $refused ] = self::questions()[ $question ] ;

        $this->assertSame( $refused , $this->ask( $place , $read , [ ...$init , ...$this->right( false ) ] ) ) ;
    }

    #[DataProvider( 'cases' )]
    public function testTheRightToReadGivesTheAnswer( string $place , string $question ) :void
    {
        [ $read , $init , , $granted ] = self::questions()[ $question ] ;

        $this->assertSame( $granted , $this->ask( $place , $read , [ ...$init , ...$this->right( true ) ] ) ) ;
    }

    /**
     * A sort through a relation orders on what the relation serves : a locked field is not there.
     */
    public function testASortReadsWhatTheRelationServes() :void
    {
        $order = fn( string $sort , bool $granted ) :array => $this->ask( 'the same name' , 'order' , [ Arango::SORT => $sort , ...$this->right( $granted ) ] ) ;

        $this->assertSame( $order( 'pay' , false ) , $order( '-pay' , false ) ) ;
        $this->assertSame( [ 'beta' , 'alpha' ] , $order( 'pay'  , true ) ) ;
        $this->assertSame( [ 'alpha' , 'beta' ] , $order( '-pay' , true ) ) ;
    }

    /**
     * A relation locked on its definition can neither group nor order the list, and the list still answers.
     */
    public function testALockedRelationNeitherGroupsNorOrders() :void
    {
        $lock  = [ AQL::REQUIRES => self::SUBJECT ] ;
        $group = [ Arango::GROUP => [ GroupBy::BY => 'who' ] ] ;

        $this->assertNull( $this->ask( 'the same name' , 'group' , [ ...$group , ...$this->right( false ) ] , $lock ) ) ;
        $this->assertSame( [ 'ann' , 'bob' ] , $this->ask( 'the same name' , 'group' , [ ...$group , ...$this->right( true ) ] , $lock ) ) ;

        $order = fn( string $sort ) :array => $this->ask( 'the same name' , 'order' , [ Arango::SORT => $sort , ...$this->right( false ) ] , $lock ) ;

        $this->assertCount( 2 , $order( 'who' ) ) ;
        $this->assertSame( $order( 'who' ) , $order( '-who' ) ) ;
    }

    /**
     * The number of a locked join leaves the answer with the join, under its name and under another one.
     */
    public function testTheNumberOfALockedJoinIsNotServed() :void
    {
        $served = fn( bool $granted ) :array => array_first( $this->rows( 'the same name' , $this->right( $granted ) , [ AQL::REQUIRES => self::SUBJECT ] ) ) ;

        $this->assertSame( 1 , $served( true )[ 'members' ] ?? null ) ;
        $this->assertSame( 1 , $served( true )[ 'size'    ] ?? null ) ;

        $this->assertArrayNotHasKey( 'members' , $served( false ) ) ;
        $this->assertArrayNotHasKey( 'size'    , $served( false ) ) ;
    }

    /**
     * The conditions of a join mask the same documents in a filter as in the answer.
     */
    public function testTheConditionsOfAJoinReceiveTheCaller() :void
    {
        $conditions = static function( string $join , string $parent , array $init ) :array
        {
            return isset( $init[ Arango::AUTHORIZER ] ) && $init[ Arango::AUTHORIZER ]( self::SUBJECT ) ? [] : [ $join . ".name != 'ann'" ] ;
        } ;

        $keys = fn( bool $granted ) :mixed => $this->ask
        (
            'the same name' ,
            'keys' ,
            [ Arango::FILTER => [ 'key' => 'boss.name' , 'val' => 'ann' ] , ...$this->right( $granted ) ] ,
            [ AQL::CONDITIONS => $conditions ]
        ) ;

        $this->assertSame( []          , $keys( false ) ) ;
        $this->assertSame( [ 'alpha' ] , $keys( true  ) ) ;
    }

    /**
     * The filter of a traversal follows the locks of the vertices it reaches.
     */
    #[DataProvider( 'places' )]
    public function testAFilterOfATraversalFollowsTheLocksOfItsVertices( string $place ) :void
    {
        $leads = $this->teams( $place , [] )->container->get( self::LEADS ) ;

        $container = new Container() ;
        AppFactory::setContainer( $container ) ;
        $app = AppFactory::create() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;
        $container->set( self::LEADS , $leads ) ;

        $controller = new TraversalController( $container ,
        [
            ControllerParam::APP      => $app ,
            ControllerParam::ROUTER   => $app->getRouteCollector()->getRouteParser() ,
            TraversalController::EDGE => self::LEADS ,
        ]) ;

        $names = function( string $method , array $filter , bool $granted , string $id = 'alpha' ) use ( $controller ) :array
        {
            $request = new ServerRequestFactory()->createServerRequest( 'GET' , '/' )->withQueryParams( [ Arango::FILTER => json_encode( $filter ) ] ) ;

            return array_column( $this->plain( $controller->{ $method }( $request , null , [ Schema::ID => $id ] , $this->right( $granted ) ) ) , '_key' ) ;
        } ;

        $paid = [ 'key' => 'salary' , 'op' => 'ge' , 'val' => 4000 ] ;

        // The staff leads the teams : a team goes up to its lead.
        $this->assertSame( []        , $names( 'getAncestors' , $paid , false ) ) ;
        $this->assertSame( [ 'ann' ] , $names( 'getAncestors' , $paid , true  ) ) ;
        $this->assertSame( [ 'ann' ] , $names( 'getAncestors' , [ 'key' => 'name' , 'val' => 'ann' ] , false ) ) ;

        // The teams lock nothing : the end the traversal does not reach is not asked.
        $this->assertSame( [ 'alpha' ] , $names( 'getDescendants' , [ 'key' => 'boss' , 'val' => 'ann' ] , false , 'ann' ) ) ;
    }

    /**
     * The places the lock may be declared.
     *
     * @return iterable<string,array{0:string}>
     */
    public static function places() :iterable
    {
        foreach ( array_keys( self::locks() ) as $place )
        {
            yield $place => [ $place ] ;
        }
    }

    /**
     * Asks one question of the teams, and keeps what tells the two of them apart.
     *
     * @param string              $place    Where the lock is declared.
     * @param string              $read     The read.
     * @param array<string,mixed> $init     The init of the read.
     * @param array<string,mixed> $relation What the relations declare more.
     *
     * @return mixed The keys, the values or the bounds ; `null` when the read gives none.
     */
    private function ask( string $place , string $read , array $init , array $relation = [] ) :mixed
    {
        if ( $read === 'bounds' || $read === 'facetCounts' )
        {
            $teams  = $this->teams( $place , $relation ) ;
            $answer = $this->plain( $read === 'bounds' ? $teams->bounds( $init ) : $teams->facetCounts( $init ) ) ;
            $answer = is_array( $answer ) ? array_first( $answer ) : null ;

            return $read === 'bounds' || $answer === null ? $answer : $this->sorted( array_column( $answer , 'value' ) ) ;
        }

        $rows = $this->rows( $place , $init , $relation ) ;

        if ( $read === 'group' )
        {
            // A refused dimension leaves the list as it is : a row that carries it tells the value.
            $values = array_column( array_filter( $rows , static fn( array $row ) :bool => !isset( $row[ '_key' ] ) ) , $init[ Arango::GROUP ][ GroupBy::BY ] ) ;

            return $values === [] ? null : $this->sorted( $values ) ;
        }

        $keys = array_column( $rows , '_key' ) ;

        return $read === 'order' ? $keys : $this->sorted( $keys ) ;
    }

    /**
     * The answer as a client reads it.
     */
    private function plain( mixed $value ) :mixed
    {
        return json_decode( json_encode( $value ) , true ) ;
    }

    /**
     * The init of a caller, with or without the right to read.
     *
     * @return array<string,callable>
     */
    private function right( bool $granted ) :array
    {
        return [ Arango::AUTHORIZER => static fn( string $subject ) :bool => $granted && $subject === self::SUBJECT ] ;
    }

    /**
     * The rows of a list of teams.
     *
     * @param array<string,mixed> $init     The init of the read.
     * @param array<string,mixed> $relation What the relations declare more.
     */
    private function rows( string $place , array $init , array $relation = [] ) :array
    {
        return $this->plain( $this->teams( $place , $relation )->list( $init ) ) ;
    }

    /**
     * Sorts a list of values.
     */
    private function sorted( array $values ) :array
    {
        sort( $values ) ;

        return $values ;
    }

    /**
     * The teams, asked through every parameter that reads their lead.
     *
     * @param string              $place    Where the lock is declared.
     * @param array<string,mixed> $relation What the relations declare more.
     */
    private function teams( string $place , array $relation ) :Documents
    {
        $config    = initConfig( basePath : dirname( __DIR__ , 4 ) . '/configs' , file : 'config.toml' )[ 'arango' ] ?? [] ;
        $config    = [ ...$config , ArangoConfig::DATABASE => self::$database ] ;
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $lead  = [ 'name' => FilterType::STRING , 'salary' => FilterType::NUMBER ] ;
        $base  = [ Arango::DATABASE => new ArangoDB( $config , new NullLogger() ) , AQL::LAZY => false ] ;
        $staff = new Documents( $container , [ ...$base , AQL::COLLECTION => self::STAFF , ...self::locks()[ $place ] ] ) ;
        $ends  = new Documents( $container , [ ...$base , AQL::COLLECTION => self::TEAMS ] ) ;

        $container->set( self::STAFF , $staff ) ;
        $container->set( self::LEADS , new Edges( $container , [ ...$base , AQL::COLLECTION => self::LEADS , AQL::FROM => $staff , AQL::TO => $ends , AQL::FILTERS => $lead + [ 'boss' => FilterType::STRING ] ] ) ) ;

        $edge = [ AQL::EDGE       => self::LEADS , AQL::DIRECTION => Traversal::INBOUND , AQL::MODEL => self::STAFF ] ;
        $join = [ AQL::COLLECTION => self::STAFF , Facet::PROPERTY => 'boss' , AQL::MODEL => self::STAFF ] ;

        return new Documents( $container ,
        [
            ...$base ,
            AQL::COLLECTION => self::TEAMS ,
            AQL::FIELDS     =>
            [
                '_key'    => [] ,
                'lead'    => [ Field::FILTER => Filter::EDGE , Field::UNIQUE => 'the_lead' ] ,
                'boss'    => [ Field::FILTER => Filter::JOIN ] ,
                'members' => [ Field::FILTER => Filter::JOINS_COUNT ] ,
                'size'    => [ Field::FILTER => Filter::JOINS_COUNT , Field::NAME => 'members' ] ,
            ] ,
            AQL::EDGES      => [ 'lead' => [ AQL::MODEL => self::LEADS , AQL::DIRECTION => Traversal::INBOUND , ...$relation ] ] ,
            AQL::JOINS      =>
            [
                'boss'    => [ AQL::MODEL => self::STAFF , ...$relation ] ,
                'members' => [ AQL::MODEL => self::STAFF , ...$relation ] ,
            ] ,
            AQL::FILTERS    =>
            [
                'lead' => [ AQL::TYPE => Filter::EDGE , AQL::FILTERS => $lead ] ,
                'boss' => [ AQL::TYPE => Filter::JOIN , AQL::FILTERS => $lead ] ,
            ] ,
            AQL::SORTABLE   =>
            [
                'pay' => [ AQL::EDGE => 'lead' , Field::PATH => 'salary' ] ,
                'who' => [ AQL::EDGE => 'lead' , Field::PATH => 'name'   ] ,
            ] ,
            AQL::GROUPABLE  =>
            [
                'pay' => [ AQL::EDGE => 'lead' , Field::PATH => 'salary' ] ,
                'who' => [ AQL::EDGE => 'lead' , Field::PATH => 'name'   ] ,
            ] ,
            AQL::BOUNDS     =>
            [
                'bossPay' => [ AQL::COLLECTION => self::STAFF , Bound::PROPERTY => 'boss' , Bound::VALUE => 'salary' , AQL::MODEL => self::STAFF ] ,
                'leadPay' => [ AQL::EDGE => self::LEADS , Bound::VALUE => 'salary' , AQL::MODEL => self::STAFF ] ,
            ] ,
            AQL::FACETS     =>
            [
                'leadPay'  => [ Facet::TYPE => Facet::EDGE           , ...$edge , AQL::FIELDS => 'salary'          , Facet::VALUE => 'salary' ] ,
                'leadAny'  => [ Facet::TYPE => Facet::EDGE           , ...$edge , AQL::FIELDS => 'name,salary' ] ,
                'leadName' => [ Facet::TYPE => Facet::EDGE           , ...$edge , Facet::VALUE => 'name' ] ,
                'leadText' => [ Facet::TYPE => Facet::EDGE           , ...$edge , AQL::FIELDS => 'salary'          , Facet::ALT => 'jsonStringify' ] , // the `-` of an exclusion is read in a text
                'leadIs'   => [ Facet::TYPE => Facet::EDGE_COMPLEX   , ...$edge , AQL::FIELDS => [ 'salary' ] ] ,
                'leadMax'  => [ Facet::TYPE => Facet::EDGE_AGGREGATE , ...$edge , AQL::FIELDS => 'salary'          , Facet::AGG => 'max' ] ,
                'bossPay'  => [ Facet::TYPE => Facet::JOIN           , ...$join , AQL::FIELDS => 'salary'          , Facet::VALUE => 'salary' ] ,
                'bossIs'   => [ Facet::TYPE => Facet::JOIN_COMPLEX   , ...$join , AQL::FIELDS => [ 'salary' ] ] ,
                'bossMax'  => [ Facet::TYPE => Facet::JOIN_AGGREGATE , ...$join , AQL::FIELDS => 'salary'          , Facet::AGG => 'max' ] ,
            ] ,
        ]) ;
    }
}
