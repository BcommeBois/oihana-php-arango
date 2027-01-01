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
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of the name a call gives to the vertices of a traversal : `AQL::VERTEX_REF` or `AQL::DOC_REF`, one is enough.
 *
 * ```
 * users/alice ──► roles/admin , roles/editor      users/bob ──► roles/admin
 * ```
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 */
#[Group( 'integration' )]
final class VertexNameIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_vertex_name_it' ;

    private Edges $userHasRoles ;

    /**
     * @throws Throwable
     */
    protected static function seed( Database $db ) :void
    {
        foreach ( [ 'users' , 'roles' ] as $name )
        {
            $db->collection( $name )->create() ;
        }

        $db->collection( 'user_has_roles' )->create( [ 'type' => 3 ] ) ;

        $db->query( 'FOR u IN [ { _key : "alice" , name : "Alice" } , { _key : "bob" , name : "Bob" } ] INSERT u INTO users' ) ;
        $db->query( 'FOR r IN [ { _key : "admin" , name : "Administrator" } , { _key : "editor" , name : "Editor" } ] INSERT r INTO roles' ) ;
        $db->query
        ( '
            FOR l IN [ [ "alice" , "admin" ] , [ "alice" , "editor" ] , [ "bob" , "admin" ] ]
            INSERT { _from : CONCAT( "users/" , l[0] ) , _to : CONCAT( "roles/" , l[1] ) } INTO user_has_roles
        ' ) ;
    }

    /**
     * @throws Throwable
     */
    protected function setUp() :void
    {
        parent::setUp() ; // skips when no server is reachable

        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $db    = new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ;
        $model = fn( string $name ) => new Documents( $container ,
        [
            Arango::DATABASE  => $db ,
            AQL::LAZY         => true ,
            AQL::COLLECTION   => $name ,
            AQL::FIELDS       => [ '_key' => [] , 'name' => [] ] ,
            AQL::SORTABLE     => [ 'name' => 'name' ] ,
            AQL::SORT_DEFAULT => '-name' ,
        ] ) ;

        $this->userHasRoles = new Edges( $container ,
        [
            Arango::DATABASE => $db ,
            AQL::LAZY        => true ,
            AQL::COLLECTION  => 'user_has_roles' ,
            AQL::FROM        => $model( 'users' ) ,
            AQL::TO          => $model( 'roles' ) ,
        ] ) ;
    }

    /**
     * @return array<string,array{0:array,1:string}> The options of the call, and the name its conditions read.
     */
    public static function names() :array
    {
        return
        [
            'no option'                => [ []                                                     , 'vertex' ] ,
            'AQL::DOC_REF'             => [ [ AQL::DOC_REF    => 'role' ]                          , 'role'   ] ,
            'AQL::VERTEX_REF'          => [ [ AQL::VERTEX_REF => 'role' ]                          , 'role'   ] ,
            'both, the same'           => [ [ AQL::VERTEX_REF => 'role' , AQL::DOC_REF => 'role' ] , 'role'   ] ,
            'both, VERTEX_REF is read' => [ [ AQL::VERTEX_REF => 'role' , AQL::DOC_REF => 'doc'  ] , 'role'   ] ,
        ] ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'names' )]
    public function testTheVerticesAreRead( array $init , string $name ) :void
    {
        $keys = fn( array $vertices ) => array_map( fn( $vertex ) => $vertex->_key , $vertices ) ;
        $sort = [ ...$init , AQL::SORT => $name . '.name ASC' ] ;

        $this->assertSame( [ 'editor' , 'admin' ] , $keys( $this->userHasRoles->getOutboundVertices( 'alice' , $init ) ) , 'The sort of the model.' ) ;
        $this->assertSame( [ 'admin' , 'editor' ] , $keys( $this->userHasRoles->getOutboundVertices( 'alice' , $sort ) ) ) ;
        $this->assertSame( [ 'alice' , 'bob'    ] , $keys( $this->userHasRoles->getInboundVertices ( 'admin' , $sort ) ) ) ;
        $this->assertSame( [ 'admin' , 'editor' ] , $keys( $this->userHasRoles->getAnyVertices     ( 'alice' , $sort ) ) ) ;
        $this->assertSame( [ 'admin' , 'editor' ] , $keys( $this->userHasRoles->getVertices( Traversal::OUTBOUND , 'alice' , [ ...$sort , AQL::RAW => true ] ) ) ) ;

        $filter = [ ...$init , AQL::FILTER => [ $name . '.name == @name' ] , AQL::BINDS => [ 'name' => 'Editor' ] ] ;

        $this->assertSame( 'editor' , $this->userHasRoles->getFirstOutboundVertex( 'alice' , $filter )->_key ) ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'names' )]
    public function testTheVerticesAreCounted( array $init , string $name ) :void
    {
        $filter = [ ...$init , AQL::FILTER => [ 'STARTS_WITH( ' . $name . '.name , @start )' ] , AQL::BINDS => [ 'start' => 'A' ] ] ;

        $this->assertSame( 2 , $this->userHasRoles->countOutboundVertices( 'alice' , $init   ) ) ;
        $this->assertSame( 1 , $this->userHasRoles->countOutboundVertices( 'alice' , $filter ) ) ;
        $this->assertSame( 1 , $this->userHasRoles->countInboundVertices ( 'admin' , $filter ) ) ;
        $this->assertSame( 1 , $this->userHasRoles->countAnyVertices     ( 'alice' , $filter ) ) ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'names' )]
    public function testAVertexIsLookedFor( array $init , string $name ) :void
    {
        $this->assertTrue ( $this->userHasRoles->hasOutboundVertex( 'alice' , 'editor' , $init ) ) ;
        $this->assertFalse( $this->userHasRoles->hasOutboundVertex( 'bob'   , 'editor' , $init ) ) ;
        $this->assertTrue ( $this->userHasRoles->hasInboundVertex ( 'admin' , 'bob'    , $init ) ) ;
        $this->assertTrue ( $this->userHasRoles->hasAnyVertex     ( 'alice' , 'editor' , $init ) ) ;

        $filter = [ ...$init , AQL::FILTER => [ $name . '.name == "Administrator"' ] ] ;

        $this->assertTrue ( $this->userHasRoles->hasOutboundVertex( 'alice' , 'admin'  , $filter ) ) ;
        $this->assertFalse( $this->userHasRoles->hasOutboundVertex( 'alice' , 'editor' , $filter ) ) ;
    }
}
