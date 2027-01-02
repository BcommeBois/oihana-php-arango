<?php

namespace tests\oihana\arango\integration;

use InvalidArgumentException;
use Throwable;
use UnexpectedValueException;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\controllers\enums\AQLType;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\Clause;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use oihana\signals\notices\Payload;

use org\schema\Thing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of the edges an `upsert()` or a `repsert()` writes along with its document.
 *
 * ```
 * alice —→ admin      bob (no role)
 * ```
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 */
#[Group( 'integration' )]
final class UpsertRelationsIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_upsert_relations_it' ;

    private Documents $users ;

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

        $base = [ Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) , AQL::LAZY => true ] ;

        $roles = new Documents( $container , [ ...$base , AQL::COLLECTION => 'roles' ] ) ;

        $container->set( 'users' , fn() => $this->users ) ;
        $container->set( 'roles' , $roles ) ;

        $this->users = new Documents( $container , [ ...$base , AQL::COLLECTION => 'users' ] ) ;

        $links = new Edges( $container , [ ...$base , AQL::COLLECTION => 'user_has_roles' , AQL::FROM => 'users' , AQL::TO => 'roles' ] ) ;

        $this->users->edges = [ 'roles' => [ AQL::MODEL => $links ] ] ;

        foreach ( [ $this->users , $roles , $links ] as $model )
        {
            $model->truncate() ;
        }

        foreach ( [ 'admin' , 'editor' ] as $role )
        {
            $roles->insert( [ Arango::DOC => [ '_key' => $role ] ] ) ;
        }

        $this->users->insert( [ Arango::DOC => [ '_key' => 'alice' ] ] ) ;
        $this->users->insert( [ Arango::DOC => [ '_key' => 'bob'   ] ] ) ;

        $links->insertEdge( 'alice' , 'admin' ) ;
    }

    /**
     * @return array<string,array<int,string>>
     *
     * @throws Throwable
     */
    private function links() :array
    {
        $links = [] ;

        foreach ( self::$db->query( 'FOR link IN user_has_roles SORT link._from , link._to RETURN [ PARSE_KEY( link._from ) , PARSE_KEY( link._to ) ]' )->all() as [ $user , $role ] )
        {
            $links[ $user ][] = $role ;
        }

        return $links ;
    }

    private function write( string $method , string $key , array $relation , array $init = [] ) :mixed
    {
        $change = $method === 'upsert' ? Arango::UPDATE : AQL::REPLACE ;

        return $this->users->$method
        ([
            Arango::SEARCH    => [ '_key' => $key ] ,
            Arango::INSERT    => [ '_key' => $key , 'name' => $key ] ,
            $change           => [ 'name' => $key ] ,
            Arango::RELATIONS => [ 'roles' => $relation ] ,
            ...$init ,
        ]) ;
    }

    public static function methods() :array
    {
        return
        [
            'upsert'                => [ 'upsert'  , [ Arango::TYPE => AQLType::EDGE ] ] ,
            'repsert'               => [ 'repsert' , [ Arango::TYPE => AQLType::EDGE ] ] ,
            'upsert, without type'  => [ 'upsert'  , []                                ] ,
            'repsert, without type' => [ 'repsert' , []                                ] ,
        ];
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'methods' )]
    public function testTheRelationIsWrittenForAStoredDocumentAndForANewOne( string $method , array $type ) :void
    {
        $this->write( $method , 'alice' , [ ...$type , Arango::VALUE => 'editor' ] ) ; // replaces admin
        $this->write( $method , 'paul'  , [ ...$type , Arango::VALUE => 'editor' ] ) ; // created with its role

        $this->assertSame( [ 'alice' => [ 'editor' ] , 'paul' => [ 'editor' ] ] , $this->links() ) ;

        $this->write( $method , 'alice' , [ ...$type , Arango::VALUE => 'admin' , Arango::UNIQUE => false ] ) ; // added
        $this->write( $method , 'paul'  , [ ...$type , Arango::VALUE => null ] ) ;                              // taken out

        $this->assertSame( [ 'alice' => [ 'admin' , 'editor' ] ] , $this->links() ) ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'methods' )]
    public function testTheRelationIsWrittenWithAStatus( string $method , array $type ) :void
    {
        $this->users->schema = Thing::class ;

        $result = $this->write( $method , 'paul' , [ ...$type , Arango::VALUE => 'editor' ] , [ Arango::RETURN => Clause::WITH_STATUS , Arango::RAW => true ] ) ;

        $this->assertSame( 'insert' , $result->type ) ;
        $this->assertSame( [ 'alice' => [ 'admin' ] , 'paul' => [ 'editor' ] ] , $this->links() ) ;

        // Without Arango::RAW, the schema drops the document from the answer : the call says it.
        $this->expectException( UnexpectedValueException::class ) ;
        $this->write( $method , 'bob' , [ ...$type , Arango::VALUE => 'editor' ] , [ Arango::RETURN => Clause::WITH_STATUS ] ) ;
    }

    /**
     * @throws Throwable
     */
    public function testWithoutRelationsNothingChanges() :void
    {
        $this->users->upsert( [ Arango::SEARCH => [ '_key' => 'alice' ] , Arango::INSERT => [ '_key' => 'alice' ] , Arango::UPDATE => [ 'name' => 'Alice' ] ] ) ;

        $this->assertSame( [ 'alice' => [ 'admin' ] ] , $this->links() ) ;
    }

    /**
     * @throws Throwable
     */
    public function testInsertAndUpdateWriteARelationWithoutAType() :void
    {
        $relations = [ 'roles' => [ Arango::VALUE => 'editor' ] ] ;

        $this->users->insert( [ Arango::DOC => [ '_key' => 'paul' ] , Arango::RELATIONS => $relations ] ) ;
        $this->users->update( [ Arango::VALUE => 'bob' , Arango::DOC => [ 'name' => 'Bob' ] , Arango::RELATIONS => $relations ] ) ;

        $this->assertSame( [ 'alice' => [ 'admin' ] , 'bob' => [ 'editor' ] , 'paul' => [ 'editor' ] ] , $this->links() ) ;
    }

    /**
     * The example of `wiki/{fr,en}/models/declaration.md` : the model writes the role, the application attaches the photo.
     *
     * @throws Throwable
     */
    #[DataProvider( 'writes' )]
    public function testARelationOfAnotherTypeReachesTheApplication( string $method , string $signal ) :void
    {
        $album = [] ;

        $this->users->$signal->connect( function( Payload $notice ) use ( &$album ) :void
        {
            $photo = $notice->context[ Arango::RELATIONS ][ 'photo' ] ?? null ;

            if( $photo !== null )
            {
                $album[ $notice->data->_key ] = $photo[ Arango::VALUE ] ;
            }
        }) ;

        $relations =
        [
            'roles' => [ Arango::TYPE => AQLType::EDGE , Arango::VALUE => 'editor' ] ,
            'photo' => [ Arango::TYPE => 'picture'     , Arango::VALUE => '42'     ] ,
        ] ;

        $written = $method === 'update'
                 ? $this->users->update( [ Arango::VALUE => 'alice' , Arango::DOC => [ 'name' => 'Alice' ] , Arango::RELATIONS => $relations ] )
                 : $this->write( $method , 'alice' , [] , [ Arango::RELATIONS => $relations ] ) ;

        $this->assertObjectNotHasProperty( 'photo' , $written ) ;
        $this->assertSame( [ 'alice' => '42' ] , $album ) ;
        $this->assertSame( [ 'alice' => [ 'editor' ] ] , $this->links() ) ;
    }

    public static function writes() :array
    {
        return [ 'update' => [ 'update' , 'afterUpdate' ] , 'upsert' => [ 'upsert' , 'afterUpsert' ] , 'repsert' => [ 'repsert' , 'afterUpsert' ] ] ;
    }

    /**
     * @throws Throwable
     */
    public function testUpdateManyRefusesRelationsAndWritesNothing() :void
    {
        try
        {
            $this->users->updateMany( [ Arango::DOCUMENTS => [ 'bob' => [ 'name' => 'Bob' ] ] , Arango::RELATIONS => [ 'roles' => [ Arango::VALUE => 'editor' ] ] ] ) ;
            $this->fail( 'The relations were left out in silence.' ) ;
        }
        catch ( InvalidArgumentException )
        {
            $this->assertSame( [ null ] , self::$db->query( 'RETURN DOCUMENT( "users/bob" ).name' )->all() ) ;
            $this->assertSame( [ 'alice' => [ 'admin' ] ] , $this->links() ) ;
        }
    }
}
