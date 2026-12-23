<?php

namespace tests\oihana\arango\integration;

use Memcached;
use RuntimeException;
use Throwable;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\auth\UserMaxLevelResolver;
use oihana\arango\cache\DocumentFieldSetResolver;
use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of what is derived from a collection : a cached set of values, and the level of a user. Both must
 * follow every write that changes the collection.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
#[AllowMockObjectsWithoutExpectations]
final class CachesFollowTheWritesIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_caches_follow_writes_it' ;

    private const array COLLECTIONS = [ 'roles' , 'terms' , 'users' ] ;

    private const string DISABLED = 'terms.disabled' ;

    private const int EDGE_TYPE = 3 ;

    private const string USER_HAS_ROLES = 'user_has_roles' ;

    private ArangoDB $arango ;

    private Container $container ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        foreach( self::COLLECTIONS as $name )
        {
            $db->collection( $name )->create() ;
        }

        $db->collection( self::USER_HAS_ROLES )->create( [ 'type' => self::EDGE_TYPE ] ) ;
    }

    /**
     * @throws Throwable
     */
    protected function setUp() :void
    {
        parent::setUp() ;

        foreach( [ ...self::COLLECTIONS , self::USER_HAS_ROLES ] as $name )
        {
            self::$db->collection( $name )->truncate() ;
        }

        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $this->container = new Container() ;
        $this->container->set( LoggerInterface::class , new NullLogger() ) ;

        $this->arango = new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ;
    }

    /**
     * @throws Throwable
     */
    public function testACachedSetFollowsEveryWrite() :void
    {
        self::$db->collection( 'terms' )->insert( [ '_key' => 'a' , 'id' => 'oak'  , 'active' => true ] ) ;
        self::$db->collection( 'terms' )->insert( [ '_key' => 'b' , 'id' => 'pine' , 'active' => true ] ) ;

        $terms    = $this->terms() ;
        $disabled = new DocumentFieldSetResolver( $terms , $this->cache() , self::DISABLED , [ 'key' => 'active' , 'val' => false ] ) ;

        $this->container->set( self::DISABLED , $disabled ) ;

        $this->assertSame( [] , $disabled->values() ) ;

        $terms->replace( [ Arango::DOC => [ 'id' => 'oak' , 'active' => false ] , Arango::VALUE => 'a' ] ) ;
        $this->assertSame( [ 'oak' ] , $disabled->values() , 'replace()' ) ;

        $terms->upsert( $this->upsertInit( Arango::UPDATE , false ) ) ;
        $this->assertEqualsCanonicalizing( [ 'oak' , 'pine' ] , $disabled->values() , 'upsert()' ) ;

        $terms->repsert( $this->upsertInit( Arango::REPLACE , true ) ) ;
        $this->assertSame( [ 'oak' ] , $disabled->values() , 'repsert()' ) ;

        $terms->truncate() ;
        $this->assertSame( [] , $disabled->values() , 'truncate()' ) ;
    }

    /**
     * @throws Throwable
     */
    public function testAReadThatFailsIsForgottenAsSoonAsTheServerIsBack() :void
    {
        self::$db->collection( 'terms' )->insert( [ '_key' => 'a' , 'id' => 'oak' , 'active' => false ] ) ;

        $terms = new class( $this->container , $this->termsInit() ) extends Documents
        {
            public bool $down = true ;

            public function list( array $init = [] ) :array
            {
                return $this->down ? throw new RuntimeException( 'connection lost' ) : parent::list( $init ) ;
            }
        } ;

        $disabled = new DocumentFieldSetResolver( $terms , $this->cache() , self::DISABLED , [ 'key' => 'active' , 'val' => false ] ) ;

        $this->assertSame( [] , $disabled->values() ) ;

        $terms->down = false ;

        $this->assertSame( [ 'oak' ] , $disabled->values() ) ;
    }

    /**
     * @throws Throwable
     */
    public function testTheLevelOfAUserFollowsEveryWriteOfItsRole() :void
    {
        self::$db->collection( 'users' )->insert( [ '_key' => 'alice' ] ) ;
        self::$db->collection( 'roles' )->insert( [ '_key' => 'admin' , 'level' => 90 ] ) ;

        $users = $this->model( 'users' ) ;
        $roles = $this->model( 'roles' ) ;
        $held  = new Edges( $this->container , [ ...$this->init( self::USER_HAS_ROLES ) , AQL::FROM => $users , AQL::TO => $roles ] ) ;

        new UserMaxLevelResolver( $users , $held , $roles , new NullLogger() )->register() ;

        $held->insertEdge( 'alice' , 'admin' ) ;
        $this->assertSame( 90 , $this->level() ) ;

        $roles->update( [ Arango::DOC => [ 'level' => 50 ] , Arango::VALUE => 'admin' ] ) ;
        $this->assertSame( 50 , $this->level() , 'update()' ) ;

        $roles->replace( [ Arango::DOC => [ 'level' => 10 ] , Arango::VALUE => 'admin' ] ) ;
        $this->assertSame( 10 , $this->level() , 'replace()' ) ;

        $roles->upsert( [ Arango::SEARCH => [ '_key' => 'admin' ] , Arango::INSERT => [ 'level' => 5 ] , Arango::UPDATE => [ 'level' => 5 ] ] ) ;
        $this->assertSame( 5 , $this->level() , 'upsert()' ) ;
    }

    /**
     * An in-memory cache : no Memcached server is needed.
     */
    private function cache() :Memcached
    {
        $store = [] ;

        $cache = $this->getMockBuilder( Memcached::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'delete' , 'get' , 'set' ] )
            ->getMock() ;

        $cache->method( 'get' )->willReturnCallback( function( $key ) use ( &$store ) { return $store[ $key ] ?? false ; } ) ;
        $cache->method( 'set' )->willReturnCallback( function( $key , $value ) use ( &$store ) { $store[ $key ] = $value ; return true ; } ) ;
        $cache->method( 'delete' )->willReturnCallback( function( $key ) use ( &$store ) { unset( $store[ $key ] ) ; return true ; } ) ;

        return $cache ;
    }

    /**
     * @return array<string, mixed>
     */
    private function init( string $collection ) :array
    {
        return [ Arango::DATABASE => $this->arango , AQL::COLLECTION => $collection , AQL::LAZY => false ] ;
    }

    /**
     * The level stored on the user.
     *
     * @throws Throwable
     */
    private function level() :?int
    {
        return self::$db->collection( 'users' )->document( 'alice' )->get( 'maxLevel' ) ;
    }

    private function model( string $collection ) :Documents
    {
        return new Documents( $this->container , $this->init( $collection ) ) ;
    }

    private function terms() :Documents
    {
        return new Documents( $this->container , $this->termsInit() ) ;
    }

    /**
     * @return array<string, mixed>
     */
    private function termsInit() :array
    {
        return
        [
            ...$this->init( 'terms' ) ,
            AQL::FIELDS         => [ 'active' => [] , 'id' => [] ] ,
            AQL::FILTERS        => [ 'active' => 'bool' ] ,
            Arango::INVALIDATES => [ self::DISABLED ] ,
        ] ;
    }

    /**
     * @return array<string, mixed>
     */
    private function upsertInit( string $change , bool $active ) :array
    {
        $document = [ 'id' => 'pine' , 'active' => $active ] ;

        return [ Arango::SEARCH => [ 'id' => 'pine' ] , Arango::INSERT => $document , $change => $document ] ;
    }
}
