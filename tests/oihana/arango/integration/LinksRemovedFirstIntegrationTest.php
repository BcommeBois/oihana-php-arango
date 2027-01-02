<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\Purge;

use PHPUnit\Framework\Attributes\Group;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use RuntimeException;
use Throwable;

use function oihana\init\initConfig;

/**
 * Live proof that the links of a deleted document are removed before the other listeners are told : one of them that fails leaves
 * no link to a document that is gone.
 *
 * ```
 * alice ──> admin , alice ──> editor , bob ──> admin
 * ```
 */
#[Group( 'integration' )]
final class LinksRemovedFirstIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_links_removed_first_it' ;

    private Documents $users ;

    private Documents $roles ;

    private ArangoDB $arango ;

    private Container $container ;

    protected static function seed( Database $db ) :void
    {
        $db->collection( 'users' )->create() ;
        $db->collection( 'roles' )->create() ;
        $db->collection( 'user_has_roles' )->create( [ 'type' => 3 ] ) ;
    }

    /**
     * @throws Throwable
     */
    protected function setUp() :void
    {
        parent::setUp() ; // skips when no server is reachable

        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $this->container = new Container() ;
        $this->container->set( LoggerInterface::class , new NullLogger() ) ;

        $this->arango = new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;
        $this->users  = new Documents( $this->container , [ AQL::DATABASE => $this->arango , AQL::COLLECTION => 'users' ] ) ;
        $this->roles  = new Documents( $this->container , [ AQL::DATABASE => $this->arango , AQL::COLLECTION => 'roles' ] ) ;

        foreach( [ 'users' => [ 'alice' , 'bob' ] , 'roles' => [ 'admin' , 'editor' ] ] as $collection => $keys )
        {
            self::$db->collection( $collection )->truncate() ;

            foreach( $keys as $key )
            {
                self::$db->collection( $collection )->insert( [ '_key' => $key ] ) ;
            }
        }

        self::$db->collection( 'user_has_roles' )->truncate() ;

        foreach( [ [ 'alice' , 'admin' ] , [ 'alice' , 'editor' ] , [ 'bob' , 'admin' ] ] as [ $user , $role ] )
        {
            self::$db->collection( 'user_has_roles' )->insert( [ '_from' => 'users/' . $user , '_to' => 'roles/' . $role ] ) ;
        }
    }

    /**
     * The model of the links, created after the listeners of the test : its own listener is connected the last.
     *
     * @throws Throwable
     */
    private function links( ?string $purge = null ) :Edges
    {
        return new Edges( $this->container ,
        [
            AQL::DATABASE   => $this->arango ,
            AQL::COLLECTION => 'user_has_roles' ,
            AQL::FROM       => $this->users ,
            AQL::TO         => $this->roles ,
            AQL::PURGE      => $purge ,
        ]) ;
    }

    private function failingMail() :callable
    {
        return static fn() => throw new RuntimeException( 'The mail server is down.' ) ;
    }

    private function assertTheMailFails( callable $delete ) :void
    {
        try
        {
            $delete() ;
            $this->fail( 'The error of the listener should reach the caller.' ) ;
        }
        catch( RuntimeException $error )
        {
            $this->assertSame( 'The mail server is down.' , $error->getMessage() ) ;
        }
    }

    public function testAListenerThatFailsLeavesNoLinkOnTheSideOfTheStart() :void
    {
        $this->users->afterDelete->connect( $this->failingMail() ) ;

        $links = $this->links() ;

        $this->assertTheMailFails( fn() => $this->users->delete( [ Arango::VALUE => 'alice' ] ) ) ;

        $this->assertSame( 1 , $this->users->count() ) ;
        $this->assertSame( 2 , $this->roles->count() ) ;
        $this->assertSame( 1 , $links->count() ) ; // the one of bob
    }

    public function testAListenerThatFailsLeavesNoLinkOnTheSideOfTheEnd() :void
    {
        $this->roles->afterDelete->connect( $this->failingMail() ) ;

        $links = $this->links() ;

        $this->assertTheMailFails( fn() => $this->roles->delete( [ Arango::VALUE => 'admin' ] ) ) ;

        $this->assertSame( 2 , $this->users->count() ) ;
        $this->assertSame( 1 , $links->count() ) ; // alice and editor
    }

    public function testThePurgeIsDoneToo() :void
    {
        $this->users->afterDelete->connect( $this->failingMail() ) ;

        $links = $this->links( Purge::OUTBOUND ) ;

        $this->assertTheMailFails( fn() => $this->users->delete( [ Arango::VALUE => 'alice' ] ) ) ;

        $this->assertSame( 0 , $this->roles->count() ) ;
        $this->assertSame( 0 , $links->count() ) ; // the one of bob goes with the role
    }

    /**
     * The links are gone, and the cascade stops there : the purge comes after the listeners of the model of the links.
     */
    public function testAListenerOfTheLinksThatFailsStopsTheCascade() :void
    {
        $links = $this->links( Purge::OUTBOUND ) ;
        $links->afterDelete->connect( $this->failingMail() ) ;

        $this->assertTheMailFails( fn() => $this->users->delete( [ Arango::VALUE => 'alice' ] ) ) ;

        $this->assertSame( 1 , $links->count() ) ;
        $this->assertSame( 2 , $this->roles->count() ) ;
    }

    public function testThePriorityOfAListenerChoosesItsPlaceAroundTheLinks() :void
    {
        $seen  = [] ;
        $links = null ;

        foreach( [ 'usual' => 0 , 'first' => 100 , 'last' => -100 ] as $name => $priority )
        {
            $this->users->afterDelete->connect( function() use ( &$seen , &$links , $name ) :void { $seen[ $name ] = $links->count() ; } , $priority ) ;
        }

        $this->users->beforeDelete->connect( function() use ( &$seen , &$links ) :void { $seen[ 'before' ] = $links->count() ; } ) ;

        $links = $this->links() ;

        $this->users->delete( [ Arango::VALUE => 'alice' ] ) ;

        $this->assertSame( [ 'before' => 3 , 'first' => 3 , 'usual' => 1 , 'last' => 1 ] , $seen ) ;
    }
}
