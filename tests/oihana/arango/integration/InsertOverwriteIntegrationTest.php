<?php

namespace tests\oihana\arango\integration;

use Throwable;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\options\InsertOptions;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\ArrayMode;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of `insert()` on a document already stored, with the `overwriteMode` `update` and `replace` : it keeps the date of its
 * creation, and `update` keeps the arrays the new document does not give. A document that is really new still receives both.
 *
 * ```
 * one   title One   tags [ a , b ]   numberOfTags 2   created 2020-01-01
 * ```
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 */
#[Group( 'integration' )]
final class InsertOverwriteIntegrationTest extends IntegrationTestCase
{
    private const string CREATED = '2020-01-01T00:00:00.000Z' ;

    protected static string $database = 'oihana_insert_overwrite_it' ;

    private Documents $posts ;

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

        $this->posts = new Documents( $container ,
        [
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ,
            AQL::LAZY        => true ,
            AQL::COLLECTION  => 'posts' ,
            AQL::ARRAYS      => [ 'tags' => [ ArrayMode::SET , Arango::COUNTER => 'numberOfTags' ] ] ,
        ] ) ;

        $this->posts->truncate() ;

        self::$db->query
        (
            'INSERT { _key : "one" , title : "One" , tags : [ "a" , "b" ] , numberOfTags : 2 , created : @created , modified : @created } INTO posts' ,
            [ 'created' => self::CREATED ]
        ) ;
    }

    /**
     * @return array<string,array{0:mixed,1:array,2:string|null,3:array|null,4:int|null}> The options, the input of `insert()`, then the
     *                                                                                   title, the tags and the counter of the document `one`.
     */
    public static function overwrites() :array
    {
        $update  = [ 'overwriteMode' => 'update'  ] ;
        $replace = [ 'overwriteMode' => 'replace' ] ;
        $uno     = [ '_key' => 'one' , 'title' => 'Uno' ] ;

        return
        [
            'update'                              => [ $update , [ Arango::DOC => $uno ]                                       , 'Uno' , [ 'a' , 'b' ] , 2 ] ,
            'update, an object'                   => [ $update , [ Arango::DOC => (object) $uno ]                              , 'Uno' , [ 'a' , 'b' ] , 2 ] ,
            'update, only the key'                => [ $update , [ Arango::DOC => [ '_key' => 'one' ] ]                        , 'One' , [ 'a' , 'b' ] , 2 ] ,
            'update, with an array'               => [ $update , [ Arango::DOC => [ ...$uno , 'tags' => [ 'x' ] ] ]            , 'Uno' , [ 'x' ]       , 1 ] ,
            'update, with an empty array'         => [ $update , [ Arango::DOC => [ ...$uno , 'tags' => [] ] ]                 , 'Uno' , []            , 0 ] ,
            'update, a counter without its array' => [ $update , [ Arango::DOC => [ ...$uno , 'numberOfTags' => 99 ] ]         , 'Uno' , [ 'a' , 'b' ] , 2 ] ,
            'update, an array given by ENSURE'    => [ $update , [ Arango::DOC => $uno , Arango::ENSURE => fn( array $doc ) :array  => [ ...$doc , 'tags' => [ 'x' ] ] ] , 'Uno' , [ 'x' ] , 1 ] ,
            'update, ENSURE returns an object'    => [ $update , [ Arango::DOC => $uno , Arango::ENSURE => fn( array $doc ) :object => (object) $doc ] , 'Uno' , [ 'a' , 'b' ] , 2 ] ,
            'update, an AQL text'                 => [ $update , [ Arango::DOC => '{ _key : "one" , title : CONCAT( "U" , "no" ) }' ] , 'Uno' , [ 'a' , 'b' ] , 2 ] ,
            'update, options as an object'        => [ new InsertOptions( $update )       , [ Arango::DOC => $uno ]            , 'Uno' , [ 'a' , 'b' ] , 2 ] ,
            'update, options as a text'           => [ "{ overwriteMode : 'update' }"     , [ Arango::DOC => $uno ]            , 'Uno' , [ 'a' , 'b' ] , 2 ] ,
            'replace'                             => [ $replace , [ Arango::DOC => $uno ]                                      , 'Uno' , []            , 0 ] ,
            'replace, with an array'              => [ $replace , [ Arango::DOC => [ '_key' => 'one' , 'tags' => [ 'x' ] ] ]   , null  , [ 'x' ]       , 1 ] ,
            'replace, an AQL text'                => [ $replace , [ Arango::DOC => '{ _key : "one" , title : "Uno" }' ]        , 'Uno' , null          , null ] ,
        ] ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'overwrites' )]
    public function testAStoredDocumentKeepsItsCreationAndItsArrays( mixed $options , array $init , ?string $title , ?array $tags , ?int $counter ) :void
    {
        $post = $this->posts->insert( [ ...$init , Arango::OPTIONS => $options ] ) ;

        $this->assertSame( [ [ 'one' , $title , $tags , $counter , self::CREATED ] ] , $this->stored() ) ;
        $this->assertSame( self::CREATED , $post->created ) ;
        $this->assertGreaterThan( self::CREATED , $post->modified ) ;
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function modes() :array
    {
        return [ 'update' => [ 'update' ] , 'replace' => [ 'replace' ] ] ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'modes' )]
    public function testANewDocumentReceivesItsDateAndItsEmptyArrays( string $mode ) :void
    {
        $options = [ 'overwriteMode' => $mode ] ;

        foreach ( [ [ '_key' => 'new' , 'title' => 'New' ] , [ 'title' => 'Without a key' ] , [ '_key' => 'counter' , 'numberOfTags' => 99 ] ] as $doc )
        {
            $post = $this->posts->insert( [ Arango::DOC => $doc , Arango::OPTIONS => $options ] ) ;

            $this->assertSame( [] , $post->tags ) ;
            $this->assertSame( 0  , $post->numberOfTags ) ;
            $this->assertSame( $post->created , $post->modified ) ;
            $this->assertGreaterThan( self::CREATED , $post->created ) ;
        }

        foreach ( [ '{ _key : "text" , title : "New" }' , '{ title : "New" }' ] as $doc )
        {
            $post = $this->posts->insert( [ Arango::DOC => $doc , Arango::OPTIONS => $options ] ) ;

            $this->assertGreaterThan( self::CREATED , $post->created ) ;
        }
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'modes' )]
    public function testACreationDateGivenIsWritten( string $mode ) :void
    {
        $date = '2024-05-12T00:00:00.000Z' ;

        foreach ( [ [ '_key' => 'one' , 'created' => $date ] , '{ _key : "one" , created : "' . $date . '" }' ] as $doc )
        {
            $this->assertSame( $date , $this->posts->insert( [ Arango::DOC => $doc , Arango::OPTIONS => [ 'overwriteMode' => $mode ] ] )->created ) ;
        }
    }

    /**
     * @throws Throwable
     */
    public function testIgnoreLeavesTheDocumentAlone() :void
    {
        $this->assertNull( $this->posts->insert( [ Arango::DOC => [ '_key' => 'one' , 'title' => 'Uno' ] , Arango::OPTIONS => [ 'overwriteMode' => 'ignore' ] ] ) ) ;
        $this->assertSame( [ [ 'one' , 'One' , [ 'a' , 'b' ] , 2 , self::CREATED ] ] , $this->stored() ) ;
    }

    /**
     * @return array The documents stored.
     *
     * @throws Throwable
     */
    private function stored() :array
    {
        return self::$db->query( 'FOR doc IN posts RETURN [ doc._key , doc.title , doc.tags , doc.numberOfTags , doc.created ]' )->all() ;
    }
}
