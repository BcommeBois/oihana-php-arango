<?php

namespace tests\oihana\arango\integration;

use Throwable;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\ArrayMode;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of the name a call gives to the document (`Arango::PREFIX`, `Arango::DOC_REF` for `delete()`) : its conditions read
 * that name, and the conditions of the model still read `doc`.
 *
 * ```
 * alice , bob   visits 0   ·   zoe   visits 5   ·   ghost   visits 0 , hidden by the conditions of the model
 * ```
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 */
#[Group( 'integration' )]
final class DocumentAliasIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_document_alias_it' ;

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

        $this->users = new Documents( $container ,
        [
            Arango::DATABASE  => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ,
            AQL::LAZY         => true ,
            AQL::COLLECTION   => 'users' ,
            AQL::CONDITIONS   => [ 'doc.hidden != true' ] ,
            Arango::ACTIVABLE => true ,
            AQL::ARRAYS       => [ 'steps' => [ ArrayMode::LIST , Arango::ITEM_KEY => 'id' , Arango::POSITION_KEY => 'rank' ] , 'tags' => ArrayMode::LIST ] ,
        ] ) ;

        $this->users->truncate() ;

        self::$db->query
        ( '
            FOR doc IN [ { _key : "alice" , visits : 0 } , { _key : "bob" , visits : 0 } , { _key : "zoe" , visits : 5 } , { _key : "ghost" , visits : 0 , hidden : true } ]
            INSERT MERGE( doc , { active : true , tags : [ "a" , "b" ] , steps : [ { id : "a" } , { id : "b" } ] } ) INTO users
        ' ) ;
    }

    /**
     * @return array<string,array{0:string,1:array,2:string}> The method, its options, and the option that names the document.
     */
    public static function calls() :array
    {
        $tags  = [ Arango::FIELD => 'tags'  ] ;
        $steps = [ Arango::FIELD => 'steps' ] ;

        return
        [
            'get'                       => [ 'get'          , []                                                                      , Arango::PREFIX  ] ,
            'get, the active ones'      => [ 'get'          , [ Arango::ACTIVE => true ]                                              , Arango::PREFIX  ] ,
            'exist'                     => [ 'exist'        , []                                                                      , Arango::PREFIX  ] ,
            'update'                    => [ 'update'       , [ Arango::DOC => [ 'ok' => true ] ]                                     , Arango::PREFIX  ] ,
            'update, an AQL text'       => [ 'update'       , [ Arango::DOC => '{ visits : user.visits + doc.visits + 1 }' ]          , Arango::PREFIX  ] ,
            'updateDate'                => [ 'updateDate'   , []                                                                      , Arango::PREFIX  ] ,
            'replace'                   => [ 'replace'      , [ Arango::DOC => [ 'ok' => true ] ]                                     , Arango::PREFIX  ] ,
            'delete'                    => [ 'delete'       , []                                                                      , Arango::DOC_REF ] ,
            'delete, named by PREFIX'   => [ 'delete'       , []                                                                      , Arango::PREFIX  ] ,
            'arrayInsert'               => [ 'arrayInsert'  , [ ...$tags  , Arango::VALUE => 'c' ]                                    , Arango::PREFIX  ] ,
            'arrayMove'                 => [ 'arrayMove'    , [ ...$tags  , Arango::VALUE => 'b' , Arango::POSITION => 0 ]            , Arango::PREFIX  ] ,
            'arrayMove, by key'         => [ 'arrayMove'    , [ ...$steps , Arango::VALUE => 'b' , Arango::POSITION => 0 ]            , Arango::PREFIX  ] ,
            'arrayRemove'               => [ 'arrayRemove'  , [ ...$tags  , Arango::VALUE => 'a' ]                                    , Arango::PREFIX  ] ,
            'arrayReorder'              => [ 'arrayReorder' , [ ...$steps , Arango::VALUE => [ 'b' , 'a' ] ]                          , Arango::PREFIX  ] ,
            'arrayUpdate'               => [ 'arrayUpdate'  , [ ...$steps , Arango::VALUE => 'a' , Arango::PATCH => [ 'ok' => true ] ] , Arango::PREFIX  ] ,
        ] ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'calls' )]
    public function testTheConditionsReadTheNameGiven( string $method , array $init , string $option ) :void
    {
        $target = str_starts_with( $method , 'array' ) ? Arango::OWNER : Arango::VALUE ;
        $init   = [ ...$init , $option => 'user' , Arango::CONDITIONS => [ 'user.visits == 0' ] ] ;

        $this->assertEmpty( $this->users->$method( [ ...$init , $target => 'zoe' ] ) , 'The condition is not met.' ) ;

        $found = $this->users->$method( [ ...$init , $target => 'bob' ] ) ;

        $method === 'exist' ? $this->assertTrue( $found ) : $this->assertSame( 'bob' , $found->_key ) ;
    }

    /**
     * @throws Throwable
     */
    public function testTheConditionsOfTheModelStillReadDoc() :void
    {
        $init = [ Arango::PREFIX => 'user' , Arango::VALUE => 'ghost' , Arango::CONDITIONS => [ 'user.visits == 0' ] ] ;

        $this->assertNull ( $this->users->get  ( $init ) ) ;
        $this->assertFalse( $this->users->exist( $init ) ) ;
    }

    /**
     * @throws Throwable
     */
    public function testTheArrayReadsTakeTheNameToo() :void
    {
        $init = [ Arango::PREFIX => 'user' , Arango::FIELD => 'tags' ] ;

        $this->assertTrue ( $this->users->arrayContains( [ ...$init , Arango::OWNER => 'bob' , Arango::VALUE => 'a' ] ) ) ;
        $this->assertFalse( $this->users->arrayContains( [ ...$init , Arango::OWNER => 'bob' , Arango::VALUE => 'z' ] ) ) ;
        $this->assertSame ( 4 , $this->users->arrayPurgeRef( [ ...$init , Arango::VALUE => 'a' , Arango::COUNT => true ] ) ) ;
    }
}
