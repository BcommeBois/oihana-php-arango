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
 * Live validation of the counter of an embedded array when a **whole document** is written : whatever the write, the counter stored
 * is the length of the array stored.
 *
 * ```
 * one   tags [ a , b ]   numberOfTags 2
 * ```
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 */
#[Group( 'integration' )]
final class ArrayCounterIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_array_counter_it' ;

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
            AQL::ARRAYS      => [ 'tags' => [ ArrayMode::SET , Arango::COUNTER => 'numberOfTags' ] , 'notes' => ArrayMode::LIST ] ,
        ] ) ;

        $this->posts->truncate() ;

        self::$db->query( 'INSERT { _key : "one" , title : "One" , tags : [ "a" , "b" ] , numberOfTags : 2 } INTO posts' ) ;
    }

    /**
     * @return array<string,array{0:string,1:array,2:string,3:mixed,4:int|null}> The method, its options, the key of the document
     *                                                                           written, then its tags and its counter.
     */
    public static function writes() :array
    {
        $tags   = [ 'x' , 'y' , 'z' ] ;
        $upsert = fn( string $key , array $doc ) :array =>
        [
            Arango::SEARCH => [ '_key' => $key ] ,
            Arango::INSERT => [ '_key' => $key , ...$doc ] ,
            AQL::UPDATE    => $doc ,
            AQL::REPLACE   => $doc ,
        ] ;

        return
        [
            'insert'                              => [ 'insert'     , [ Arango::DOC => [ '_key' => 'new' , 'tags' => $tags ] ]                           , 'new' , $tags , 3 ] ,
            'insert, an object'                   => [ 'insert'     , [ Arango::DOC => (object) [ '_key' => 'new' , 'tags' => $tags ] ]                  , 'new' , $tags , 3 ] ,
            'insert, a counter given by hand'     => [ 'insert'     , [ Arango::DOC => [ '_key' => 'new' , 'tags' => $tags , 'numberOfTags' => 99 ] ]    , 'new' , $tags , 3 ] ,
            'insert, without the array'           => [ 'insert'     , [ Arango::DOC => [ '_key' => 'new' ] ]                                             , 'new' , []    , 0 ] ,
            'insert, a counter without the array' => [ 'insert'     , [ Arango::DOC => [ '_key' => 'new' , 'numberOfTags' => 99 ] ]                      , 'new' , []    , 0 ] ,
            'insert, the array given by ENSURE'   => [ 'insert'     , [ Arango::DOC => [ '_key' => 'new' ] , Arango::ENSURE => fn( array $doc ) :array => [ ...$doc , 'tags' => [ 'x' ] ] ] , 'new' , [ 'x' ] , 1 ] ,
            'update'                              => [ 'update'     , [ Arango::VALUE => 'one' , Arango::DOC => [ 'tags' => $tags ] ]                    , 'one' , $tags , 3 ] ,
            'update, a counter given by hand'     => [ 'update'     , [ Arango::VALUE => 'one' , Arango::DOC => [ 'tags' => $tags , 'numberOfTags' => 99 ] ] , 'one' , $tags , 3 ] ,
            'update, an empty array'              => [ 'update'     , [ Arango::VALUE => 'one' , Arango::DOC => [ 'tags' => [] ] ]                       , 'one' , []    , 0 ] ,
            'update, a null'                      => [ 'update'     , [ Arango::VALUE => 'one' , Arango::DOC => [ 'tags' => null ] ]                     , 'one' , null  , 0 ] ,
            'update, without the array'           => [ 'update'     , [ Arango::VALUE => 'one' , Arango::DOC => [ 'title' => 'Uno' ] ]                   , 'one' , [ 'a' , 'b' ] , 2 ] ,
            'replace'                             => [ 'replace'    , [ Arango::VALUE => 'one' , Arango::DOC => [ 'tags' => $tags ] ]                    , 'one' , $tags , 3 ] ,
            'replace, without the array'          => [ 'replace'    , [ Arango::VALUE => 'one' , Arango::DOC => [ 'title' => 'Uno' ] ]                   , 'one' , null  , null ] ,
            'upsert that creates'                 => [ 'upsert'     , $upsert( 'new' , [ 'tags' => $tags ] )                                             , 'new' , $tags , 3 ] ,
            'upsert that updates'                 => [ 'upsert'     , $upsert( 'one' , [ 'tags' => $tags ] )                                             , 'one' , $tags , 3 ] ,
            'repsert that creates'                => [ 'repsert'    , $upsert( 'new' , [ 'tags' => $tags ] )                                             , 'new' , $tags , 3 ] ,
            'repsert that replaces'               => [ 'repsert'    , $upsert( 'one' , [ 'tags' => $tags ] )                                             , 'one' , $tags , 3 ] ,
            'updateMany'                          => [ 'updateMany' , [ Arango::DOCUMENTS => [ 'one' => [ 'tags' => $tags ] ] ]                          , 'one' , $tags , 3 ] ,
            'updateMany, without the array'       => [ 'updateMany' , [ Arango::DOCUMENTS => [ 'one' => [ 'title' => 'Uno' ] ] ]                         , 'one' , [ 'a' , 'b' ] , 2 ] ,
        ] ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'writes' )]
    public function testTheCounterIsTheLengthOfTheArrayWritten( string $method , array $init , string $key , ?array $tags , ?int $counter ) :void
    {
        $this->posts->$method( $init ) ;

        $this->assertSame
        (
            [ [ $tags , $counter ] ] ,
            self::$db->query( 'FOR doc IN posts FILTER doc._key == @key RETURN [ doc.tags , doc.numberOfTags ]' , [ 'key' => $key ] )->all()
        ) ;
    }

    /**
     * The search of an `upsert()` describes a document to find : a counter added there would find another one, or none.
     *
     * @throws Throwable
     */
    public function testTheSearchOfAnUpsertIsLeftAsItIs() :void
    {
        self::$db->query( 'UPDATE "one" WITH { numberOfTags : 7 } IN posts' ) ;

        $this->posts->upsert
        ([
            Arango::SEARCH => [ 'tags' => [ 'a' , 'b' ] ] ,
            Arango::INSERT => [ '_key' => 'new' ] ,
            AQL::UPDATE    => [ 'title' => 'Found' ] ,
        ]) ;

        $this->assertSame( [ 'Found' ] , self::$db->query( 'FOR doc IN posts RETURN doc.title' )->all() ) ;
    }
}
