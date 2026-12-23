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
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use org\schema\DefinedTerm;

use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of a key whose values have an order of their own (`Field::ORDER`) and of the keys it brings with it
 * (`Field::THEN`) — and of a vertex read through an edge that declares a schema.
 *
 * The unit suite freezes the compiled expression. Only the server says that it accepts the bound list, and that the rows
 * come back in the announced order : the seed gives the priorities an order their text contradicts.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class OrderedSortIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_ordered_sort_it' ;

    private const string TASKS = 'tasks' ;

    private const string TASKS_TASKS = 'tasks_tasks' ;

    private const int EDGE_TYPE = 3 ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $tasks = $db->collection( self::TASKS ) ;
        $tasks->create() ;

        foreach
        ([
            [ '_key' => 't1' , 'name' => 'Paint'  , 'priority' => 'low'    ] ,
            [ '_key' => 't2' , 'name' => 'Sand'   , 'priority' => 'high'   ] ,
            [ '_key' => 't3' , 'name' => 'Order'  , 'priority' => null     ] ,
            [ '_key' => 't4' , 'name' => 'Call'   , 'priority' => 'normal' ] ,
            [ '_key' => 't5' , 'name' => 'Cut'    , 'priority' => 'high'   ] ,
            [ '_key' => 't6' , 'name' => 'Clean'  , 'priority' => 'later'  ] ,
            [ '_key' => 't7' , 'name' => 'Brush' ] ,
        ]
        as $task )
        {
            $tasks->insert( $task ) ;
        }

        $edges = $db->collection( self::TASKS_TASKS ) ;
        $edges->create( [ 'type' => self::EDGE_TYPE ] ) ;
        $edges->insert( [ '_from' => 'tasks/t1' , '_to' => 'tasks/t2' ] ) ;
    }

    /**
     * @return array{0: ArangoDB, 1: Container}
     *
     * @throws Throwable
     */
    private function context() :array
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return [ new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) , $container ] ;
    }

    /**
     * The keys of the tasks a list serves, in their order.
     *
     * @param array<string,mixed> $init
     *
     * @return list<string>
     *
     * @throws Throwable
     */
    private function keys( array $init ) :array
    {
        [ $arangodb , $container ] = $this->context() ;

        $model = new Documents( $container ,
        [
            Arango::DATABASE => $arangodb ,
            AQL::COLLECTION  => self::TASKS ,
            AQL::LAZY        => false ,
            AQL::FIELDS      => [ '_key' => [] , 'name' => [] ] ,
            AQL::SORTABLE    =>
            [
                '_key' , 'name' ,
                'priority' => [ Field::ORDER => [ 'high' , 'normal' , 'low' ] , Field::THEN => 'name' ] ,
            ] ,
            AQL::SORT_TIEBREAK => '_key' ,
        ]) ;

        return array_map( static fn( object $task ) :string => $task->_key , $model->list( $init ) ) ;
    }

    /**
     * High, normal, low, then the tasks without a known priority — null, absent or out of the list — by name.
     *
     * @throws Throwable
     */
    public function testTheTasksComeInTheOrderOfTheirPriority() :void
    {
        $this->assertSame( [ 't5' , 't2' , 't4' , 't1' , 't7' , 't6' , 't3' ] , $this->keys( [ Arango::SORT => 'priority' ] ) ) ;
    }

    /**
     * Only the priorities are flipped : the names stay ascending, and the unknown priorities stay last.
     *
     * @throws Throwable
     */
    public function testDescendingFlipsOnlyThePriorities() :void
    {
        $this->assertSame( [ 't1' , 't4' , 't5' , 't2' , 't7' , 't6' , 't3' ] , $this->keys( [ Arango::SORT => '-priority' ] ) ) ;
    }

    /**
     * @throws Throwable
     */
    public function testTheCallerMayTurnAFollowerRound() :void
    {
        $this->assertSame( [ 't2' , 't5' , 't4' , 't1' , 't3' , 't6' , 't7' ] , $this->keys( [ Arango::SORT => 'priority,-name' ] ) ) ;
    }

    /**
     * Page after page, each task is served once.
     *
     * @throws Throwable
     */
    public function testThePagesFollowEachOther() :void
    {
        $pages = [] ;

        foreach ( [ 0 , 2 , 4 , 6 ] as $offset )
        {
            $pages = [ ...$pages , ...$this->keys( [ Arango::SORT => 'priority' , Arango::LIMIT => 2 , Arango::OFFSET => $offset ] ) ] ;
        }

        $this->assertSame( [ 't5' , 't2' , 't4' , 't1' , 't7' , 't6' , 't3' ] , $pages ) ;
    }

    /**
     * The edge declares a schema and names no vertex model : the task it leads to keeps the property that schema does
     * not declare.
     *
     * @throws Throwable
     */
    public function testAVertexKeepsThePropertiesTheSchemaOfTheEdgeDoesNotDeclare() :void
    {
        [ $arangodb , $container ] = $this->context() ;

        $edges = new Edges( $container ,
        [
            Arango::DATABASE => $arangodb ,
            AQL::COLLECTION  => self::TASKS_TASKS ,
            AQL::SCHEMA      => DefinedTerm::class ,
            AQL::LAZY        => false ,
        ]) ;

        $task = $edges->getFirstOutboundVertex( 'tasks/t1' ) ;

        $this->assertNotInstanceOf( DefinedTerm::class , $task ) ;
        $this->assertSame( 'high' , $task->priority ?? null ) ;
        $this->assertInstanceOf( DefinedTerm::class , $edges->list()[ 0 ] ?? null , 'The edge itself keeps its schema.' ) ;
    }
}
