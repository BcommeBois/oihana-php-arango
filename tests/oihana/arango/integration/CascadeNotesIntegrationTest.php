<?php

namespace tests\oihana\arango\integration;

use Throwable;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\Purge;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of the notes about the deletion of the edges : each fault leaves something in the base, and `diagnose()` names it.
 *
 * ```
 * users/alice ──► roles/admin      users/bob ──► roles/editor
 * ```
 *
 * The model of the edges is built on demand, as in an application : `users` names it in `AQL::RESOLVE`.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 */
#[Group( 'integration' )]
final class CascadeNotesIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_cascade_notes_it' ;

    private ArangoDB $arango ;

    /**
     * @throws Throwable
     */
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

        $this->arango = new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ;

        $db = $this->arango->database() ;

        foreach ( [ 'users' , 'roles' , 'user_has_roles' ] as $name )
        {
            $db->collection( $name )->truncate() ;
        }

        $db->query( 'FOR k IN [ "alice" , "bob"    ] INSERT { _key : k } INTO users' ) ;
        $db->query( 'FOR k IN [ "admin" , "editor" ] INSERT { _key : k } INTO roles' ) ;
        $db->query
        ( '
            FOR l IN [ [ "alice" , "admin" ] , [ "bob" , "editor" ] ]
            INSERT { _key : l[0] , _from : CONCAT( "users/" , l[0] ) , _to : CONCAT( "roles/" , l[1] ) } INTO user_has_roles
        ' ) ;
    }

    /**
     * @return array<string,array{0:array,1:mixed,2:string,3:array,4:array,5:array<int,string>}>
     * The options of the edges, the `AQL::EDGES` of the ends, what is deleted, the edges and the roles left, the notes of the three models.
     */
    public static function declarations() :array
    {
        $resolve = [ AQL::RESOLVE => [ 'user_has_roles' ] ] ;

        return
        [
            'a user, all is right'    => [ [] , $resolve                             , 'users' , [ 'bob' ] , [ 'admin' , 'editor' ] , [] ] ,
            'a user, a list of edges' => [ [] , [ 'user_has_roles' ]                 , 'users' , [ 'bob' ] , [ 'admin' , 'editor' ] , [] ] ,
            'a role, all is right'    => [ [] , $resolve                             , 'roles' , [ 'bob' ] , [ 'editor' ]           , [] ] ,
            'a purge'                 => [ [ AQL::PURGE => Purge::OUTBOUND ] , $resolve , 'users' , [ 'bob' ] , [ 'editor' ]        , [] ] ,

            'from, misspelt' =>
            [
                [ AQL::FROM => 'usres' ] , $resolve , 'users' , [ 'alice' , 'bob' ] , [ 'admin' , 'editor' ] ,
                [ 'from leads to the model "usres", which is not found' ] ,
            ] ,
            'to, misspelt' =>
            [
                [ AQL::TO => 'rolse' ] , $resolve , 'roles' , [ 'alice' , 'bob' ] , [ 'editor' ] ,
                [ 'to leads to the model "rolse", which is not found' ] ,
            ] ,
            'purge, misspelt' =>
            [
                [ AQL::PURGE => 'outbond' ] , $resolve , 'users' , [ 'bob' ] , [ 'admin' , 'editor' ] ,
                [ 'purge has the value "outbond", which does not exist : nothing is purged' ] ,
            ] ,
            'resolve, misspelt' =>
            [
                [] , [ AQL::RESOLVE => [ 'user_has_rolse' ] ] , 'users' , [ 'alice' , 'bob' ] , [ 'admin' , 'editor' ] ,
                [ 'edges.__resolve__.0 leads to the model "user_has_rolse", which is not found' ] ,
            ] ,
            'resolve, not a list' =>
            [
                [] , [ AQL::RESOLVE => 'user_has_roles' ] , 'users' , [ 'alice' , 'bob' ] , [ 'admin' , 'editor' ] ,
                [ 'edges.__resolve__ is not a list : the models it names are not read' ] ,
            ] ,
            'a list of edges, misspelt' =>
            [
                [] , [ 'user_has_rolse' ] , 'users' , [ 'alice' , 'bob' ] , [ 'admin' , 'editor' ] ,
                [ 'edges.0 leads to the model "user_has_rolse", which is not found' ] ,
            ] ,
        ] ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'declarations' )]
    public function testWhatStaysIsNoted( array $links , array $edges , string $deleted , array $edgesLeft , array $rolesLeft , array $notes ) :void
    {
        $container = $this->container( $links , $edges ) ;

        // The deletion comes first : nothing else has built the model of the edges.
        $container->get( $deleted )->delete( [ Arango::VALUE => $deleted === 'users' ? 'alice' : 'admin' ] ) ;

        $this->assertSame( $edgesLeft , $this->keys( 'user_has_roles' ) ) ;
        $this->assertSame( $rolesLeft , $this->keys( 'roles' ) ) ;

        // `doctor` reads the declarations in another process.
        $container = $this->container( $links , $edges ) ;
        $found     = [] ;

        foreach ( [ $deleted , 'user_has_roles' ] as $name )
        {
            $report = $container->get( $name )->diagnose()[ 0 ] ;

            $this->assertTrue( $report->inSync() , 'A note is not a failure.' ) ;

            $found = [ ...$found , ...$report->notes ] ;
        }

        $this->assertSame( $notes , $found ) ;
    }

    private function container( array $links , array $edges ) :Container
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $options = fn( string $name ) => [ Arango::DATABASE => $this->arango , AQL::LAZY => true , AQL::COLLECTION => $name ] ;

        foreach ( [ 'users' , 'roles' ] as $name )
        {
            $container->set( $name , fn() => new Documents( $container , [ ...$options( $name ) , AQL::EDGES => $edges ] ) ) ;
        }

        $container->set( 'user_has_roles' , fn() => new Edges( $container , [ ...$options( 'user_has_roles' ) , AQL::FROM => 'users' , AQL::TO => 'roles' , ...$links ] ) ) ;

        return $container ;
    }

    /**
     * @return array<int,string>
     *
     * @throws Throwable
     */
    private function keys( string $collection ) :array
    {
        return $this->arango->database()->query( 'FOR d IN ' . $collection . ' SORT d._key RETURN d._key' )->all() ;
    }
}
