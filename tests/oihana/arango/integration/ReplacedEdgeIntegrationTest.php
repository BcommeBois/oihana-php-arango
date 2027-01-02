<?php

namespace tests\oihana\arango\integration;

use RuntimeException;
use Throwable;
use TypeError;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\collection\indexes\PersistentIndex;
use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\clients\exceptions\enums\ErrorCode;
use oihana\arango\controllers\enums\AQLType;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of the edge that replaces the former ones ({@see Arango::RELATIONS}) : a write that fails never leaves the document without edge.
 *
 * ```
 * alice ──> editor
 * ```
 *
 * Each case runs on an ordinary collection, on one whose unique index allows a single edge per user, or on both.
 */
#[Group( 'integration' )]
final class ReplacedEdgeIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_replaced_edge_it' ;

    private const string PLAIN  = 'plain_links' ;
    private const string SINGLE = 'single_links' ;

    private Documents $users ;

    private Documents $roles ;

    private Edges $links ;

    private array $told = [] ;

    protected static function seed( Database $db ) :void
    {
        $db->collection( 'users' )->create() ;
        $db->collection( 'roles' )->create() ;
        $db->collection( self::PLAIN  )->create( [ 'type' => 3 ] ) ;
        $db->collection( self::SINGLE )->create( [ 'type' => 3 ] ) ;
        $db->collection( self::SINGLE )->createIndex( new PersistentIndex( fields: [ '_from' ] , unique: true ) ) ;
    }

    /**
     * @throws Throwable
     */
    private function open( string $collection ) :void
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $base = [ AQL::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ] ;

        $this->users = new Documents( $container , [ ...$base , AQL::COLLECTION => 'users' ] ) ;
        $this->roles = new Documents( $container , [ ...$base , AQL::COLLECTION => 'roles' ] ) ;
        $this->links = new Edges( $container , [ ...$base , AQL::COLLECTION => $collection , AQL::FROM => $this->users , AQL::TO => $this->roles ] ) ;

        foreach ( [ 'users' , 'roles' , $collection ] as $name )
        {
            self::$db->collection( $name )->truncate() ;
        }

        foreach ( [ 'users' => [ 'alice' , 'bob' ] , 'roles' => [ 'admin' , 'editor' , 'reader' ] ] as $name => $keys )
        {
            foreach ( $keys as $key )
            {
                self::$db->collection( $name )->insert( [ '_key' => $key ] ) ;
            }
        }

        $this->store( $collection , 'e1' , 'alice' , 'editor' ) ;

        $this->told = [] ;
        $this->links->afterInsert->connect( function( $notice ) { $this->told[] = '+' . basename( $notice->data->_to ) ; } ) ;
        $this->links->afterDelete->connect( function( $notice ) { foreach ( $notice->data as $edge ) { $this->told[] = '-' . basename( $edge->_to ) ; } } ) ;
    }

    private function store( string $collection , string $key , string $user , string $role ) :void
    {
        self::$db->collection( $collection )->insert
        ([
            '_key' => $key , '_from' => 'users/' . $user , '_to' => 'roles/' . $role , 'note' => 'kept' , 'created' => '2020-01-01T00:00:00.000Z' , 'modified' => '2021-01-01T00:00:00.000Z' ,
        ]) ;
    }

    private function give( mixed $role , string $direction = Traversal::OUTBOUND ) :void
    {
        $model    = $direction === Traversal::INBOUND ? $this->roles : $this->users ;
        $document = $direction === Traversal::INBOUND ? 'editor'     : 'alice' ;

        $model->update
        ([
            Arango::VALUE     => $document ,
            Arango::DOC       => [ 'city' => 'Lyon' ] ,
            Arango::RELATIONS => [ 'roles' => [ Arango::TYPE => AQLType::EDGE , Arango::EDGES => $this->links , Arango::VALUE => $role , Arango::DIRECTION => $direction ] ] ,
        ]) ;
    }

    private function assertRefused( string $message , callable $write ) :void
    {
        try
        {
            $write() ;
        }
        catch ( RuntimeException $error )
        {
            $this->assertSame( $message , $error->getMessage() ) ;
            return ;
        }

        $this->fail( 'The error should reach the caller.' ) ;
    }

    /**
     * @return array<string,array<int,string>> The roles by user, as `key:role`.
     */
    private function stored() :array
    {
        $stored = [] ;

        foreach ( self::$db->query( 'FOR edge IN ' . $this->links->collection . ' SORT edge._from , edge._to , edge._key RETURN [ PARSE_KEY( edge._from ) , PARSE_KEY( edge._to ) ]' )->all() as [ $user , $role ] )
        {
            $stored[ $user ][] = $role ;
        }

        return $stored ;
    }

    private function assertTheFormerEdgeIsWhole() :void
    {
        $edge = self::$db->query( 'FOR edge IN ' . $this->links->collection . ' RETURN UNSET( edge , "_id" , "_rev" )' )->all() ;

        $this->assertEquals
        (
            [ [ '_key' => 'e1' , '_from' => 'users/alice' , '_to' => 'roles/editor' , 'note' => 'kept' , 'created' => '2020-01-01T00:00:00.000Z' , 'modified' => '2021-01-01T00:00:00.000Z' ] ] ,
            array_map( fn( $item ) => (array) $item , $edge )
        ) ;
    }

    /**
     * Throws at the given call of a listener.
     */
    private function refuseAt( int $call , string $message ) :callable
    {
        $count = 0 ;

        return static function() use ( &$count , $call , $message ) :void
        {
            if ( ++$count === $call )
            {
                throw new RuntimeException( $message ) ;
            }
        } ;
    }

    public static function collections() :array
    {
        return [ 'an ordinary collection' => [ self::PLAIN ] , 'a single edge per user' => [ self::SINGLE ] ] ;
    }

    #[DataProvider( 'collections' )]
    public function testTheNewEdgeReplacesTheFormerOne( string $collection ) :void
    {
        $this->open( $collection ) ;
        $this->give( 'admin' ) ;

        $this->assertSame( [ 'alice' => [ 'admin' ] ] , $this->stored() ) ;
        $this->assertSame( $collection === self::PLAIN ? [ '+admin' , '-editor' ] : [ '-editor' , '+admin' ] , $this->told ) ;
    }

    #[DataProvider( 'collections' )]
    public function testARefusedEdgeLeavesTheFormerOne( string $collection ) :void
    {
        $this->open( $collection ) ;
        $this->links->beforeInsert->connect( $this->refuseAt( 1 , 'Not this role.' ) ) ;

        $this->assertRefused( 'Not this role.' , fn() => $this->give( 'admin' ) ) ;

        $this->assertTheFormerEdgeIsWhole() ;
        $this->assertSame( [] , $this->told ) ;
    }

    #[DataProvider( 'collections' )]
    public function testARefusedRemovalLeavesTheFormerEdge( string $collection ) :void
    {
        $this->open( $collection ) ;
        $this->links->beforeDelete->connect( $this->refuseAt( 1 , 'This role stays.' ) ) ;

        $this->assertRefused( 'This role stays.' , fn() => $this->give( 'admin' ) ) ;

        $this->assertTheFormerEdgeIsWhole() ;
        $this->assertSame( $collection === self::PLAIN ? [ '+admin' , '-admin' ] : [] , $this->told ) ;
    }

    /**
     * The new edge cannot be removed either : both stay.
     */
    public function testAListenerThatRefusesEveryRemovalLeavesBothEdges() :void
    {
        $this->open( self::PLAIN ) ;
        $this->links->beforeDelete->connect( static fn() => throw new RuntimeException( 'No removal.' ) ) ;

        $this->assertRefused( 'No removal.' , fn() => $this->give( 'admin' ) ) ;

        $this->assertSame( [ 'alice' => [ 'admin' , 'editor' ] ] , $this->stored() ) ;
    }

    #[DataProvider( 'collections' )]
    public function testAListenerThatFailsOnceTheEdgeIsWrittenLeavesTheNewOne( string $collection ) :void
    {
        $this->open( $collection ) ;
        $this->links->afterInsert->connect( $this->refuseAt( 1 , 'The mail server is down.' ) ) ;

        $this->assertRefused( 'The mail server is down.' , fn() => $this->give( 'admin' ) ) ;

        $this->assertSame( [ 'alice' => [ 'admin' ] ] , $this->stored() ) ;
    }

    public function testAListenerThatFailsOnceTheFormerEdgeIsRemovedLeavesTheNewOne() :void
    {
        $this->open( self::PLAIN ) ;
        $this->links->afterDelete->connect( $this->refuseAt( 1 , 'The mail server is down.' ) ) ;

        $this->assertRefused( 'The mail server is down.' , fn() => $this->give( 'admin' ) ) ;

        $this->assertSame( [ 'alice' => [ 'admin' ] ] , $this->stored() ) ;
    }

    public function testWithASingleEdgePerUserTheFormerOneIsWrittenBack() :void
    {
        $this->open( self::SINGLE ) ;
        $this->links->beforeInsert->connect( $this->refuseAt( 2 , 'Not this role.' ) ) ; // the second attempt

        $this->assertRefused( 'Not this role.' , fn() => $this->give( 'admin' ) ) ;

        $this->assertTheFormerEdgeIsWhole() ;
        $this->assertSame( [ '-editor' , '+editor' ] , $this->told ) ;
    }

    public function testWithASingleEdgePerUserAListenerToldOfTheRemovalThatFailsBringsTheFormerOneBack() :void
    {
        $this->open( self::SINGLE ) ;
        $this->links->afterDelete->connect( $this->refuseAt( 1 , 'The mail server is down.' ) ) ;

        $this->assertRefused( 'The mail server is down.' , fn() => $this->give( 'admin' ) ) ;

        $this->assertTheFormerEdgeIsWhole() ;
    }

    public function testAnEdgeThatAlreadyExistsIsKept() :void
    {
        $this->open( self::PLAIN ) ;
        $this->give( 'editor' ) ;
        $this->give( 'roles/editor' ) ;

        $this->assertTheFormerEdgeIsWhole() ;
        $this->assertSame( [] , $this->told ) ;
    }

    public function testEveryFormerEdgeIsReplaced() :void
    {
        $this->open( self::PLAIN ) ;
        $this->store( self::PLAIN , 'e2' , 'alice' , 'reader' ) ;
        $this->store( self::PLAIN , 'e3' , 'alice' , 'editor' ) ; // the same edge, twice
        $this->store( self::PLAIN , 'e4' , 'bob'   , 'reader' ) ;

        $this->give( 'editor' ) ;
        $this->assertSame( [ 'alice' => [ 'editor' ] , 'bob' => [ 'reader' ] ] , $this->stored() ) ;

        $this->give( 'admin' ) ;
        $this->assertSame( [ 'alice' => [ 'admin' ] , 'bob' => [ 'reader' ] ] , $this->stored() ) ;
    }

    public function testFromTheOtherSideARefusedEdgeLeavesTheFormerOne() :void
    {
        $this->open( self::PLAIN ) ;
        $this->links->beforeInsert->connect( $this->refuseAt( 1 , 'Not this user.' ) ) ;

        $this->assertRefused( 'Not this user.' , fn() => $this->give( 'bob' , Traversal::INBOUND ) ) ;
        $this->assertTheFormerEdgeIsWhole() ;

        $this->give( 'bob' , Traversal::INBOUND ) ;
        $this->assertSame( [ 'bob' => [ 'editor' ] ] , $this->stored() ) ;
    }

    /**
     * The unique index is about the user : from the side of the role, the edge that is in the way is not one of those to replace.
     */
    public function testAnEdgeTheIndexStillRefusesLeavesTheFormerOne() :void
    {
        $this->open( self::SINGLE ) ;
        $this->store( self::SINGLE , 'e2' , 'bob' , 'reader' ) ;

        try
        {
            $this->give( 'bob' , Traversal::INBOUND ) ;
            $this->fail( 'The index should refuse a second edge of bob.' ) ;
        }
        catch ( ArangoException $error )
        {
            $this->assertSame( ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED , $error->errorNum ) ;
        }

        $this->assertSame( [ 'alice' => [ 'editor' ] , 'bob' => [ 'reader' ] ] , $this->stored() ) ;
    }

    public function testAListOfValuesLeavesTheFormerEdge() :void
    {
        $this->open( self::PLAIN ) ;

        try
        {
            $this->give( [ 'admin' , 'reader' ] ) ;
            $this->fail( 'A list of values should be refused.' ) ;
        }
        catch ( TypeError )
        {
            $this->assertTheFormerEdgeIsWhole() ;
        }
    }

    public function testWithoutValueTheFormerEdgeIsRemoved() :void
    {
        $this->open( self::PLAIN ) ;
        $this->give( null ) ;

        $this->assertSame( [] , $this->stored() ) ;
    }
}
