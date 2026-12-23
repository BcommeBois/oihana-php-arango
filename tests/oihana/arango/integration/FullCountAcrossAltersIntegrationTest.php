<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\clients\cursor\enums\CursorField;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\models\enums\Alter;

use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof that the total and the statistics of a read belong to that read, when its
 * `alter()` reads again through the same connection.
 *
 * The connection keeps the cursor of the last query only. An `Alter::MAP` that
 * enriched each document with a `get()` on another model left that `get()` as the last
 * query : the list then told a total of 0, and the statistics of that `get()`.
 */
#[Group( 'integration' )]
final class FullCountAcrossAltersIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_full_count_alters_it' ;

    private const string AUTHORS = 'authors' ;
    private const string BOOKS   = 'books'   ;
    private const string WROTE   = 'wrote'   ;

    protected static function seed( Database $db ) :void
    {
        $authors = $db->collection( self::AUTHORS ) ;
        $authors->create() ;
        $authors->insert( [ '_key' => 'a1' , 'name' => 'Ada' ] ) ;

        $books = $db->collection( self::BOOKS ) ;
        $books->create() ;
        for ( $i = 0 ; $i < 5 ; $i++ )
        {
            $books->insert( [ '_key' => "b$i" , 'author' => 'a1' ] ) ;
        }

        $wrote = $db->edgeCollection( self::WROTE ) ;
        $wrote->create() ;
        $wrote->insert( [ '_from' => 'authors/a1' , '_to' => 'books/b0' ] ) ;
        $wrote->insert( [ '_from' => 'authors/a1' , '_to' => 'books/b1' ] ) ;
    }

    private function connection() :ArangoDB
    {
        $configDir = dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ;
        $config    = initConfig( basePath: $configDir ) ;
        $arango    = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        return new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;
    }

    private function model( Container $container , ArangoDB $arangodb , string $collection , array $alters = [] ) :Documents
    {
        return new Documents( $container ,
        [
            Arango::DATABASE => $arangodb   ,
            AQL::COLLECTION  => $collection ,
            AQL::ALTERS      => $alters     ,
            AQL::LAZY        => false       ,
        ]);
    }

    public function testAListTellsItsTotalWhenItsAlterReadsAnotherModel() :void
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $arangodb = $this->connection() ;
        $authors  = $this->model( $container , $arangodb , self::AUTHORS ) ;

        $books = $this->model( $container , $arangodb , self::BOOKS ,
        [
            'author' => [ Alter::MAP , fn( $document , $container , $key , $value ) => $authors->get( [ Arango::VALUE => $value ] ) ] ,
        ]) ;

        $rows = $books->list( [ Arango::LIMIT => 2 ] ) ;

        $this->assertCount( 2 , $rows ) ;
        $this->assertSame( 'Ada' , $rows[ 0 ]->author->name ?? null , 'the alter did read the other model' ) ;
        $this->assertSame( 5 , $books->foundRows() ) ;
    }

    /**
     * The books, each one read again with its author : the last query of the connection is a `get()`.
     *
     * @param Documents|null $authors The model of the authors, given back.
     */
    private function booksWithTheirAuthor( ?Documents &$authors = null ) :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $arangodb = $this->connection() ;
        $authors  = $this->model( $container , $arangodb , self::AUTHORS ) ;

        return $this->model( $container , $arangodb , self::BOOKS ,
        [
            'author' => [ Alter::MAP , fn( $document , $container , $key , $value ) => $authors->get( [ Arango::VALUE => $value ] ) ] ,
        ]) ;
    }

    public function testAListTellsItsStatisticsWhenItsAlterReadsAnotherModel() :void
    {
        $books = $this->booksWithTheirAuthor( $authors ) ;

        $books->list( [ Arango::PROFILE => true ] ) ;

        $this->assertSame( 5 , $books->getStats()->scannedFull() , 'the five books of the list' ) ;
        $this->assertSame( 5 , $books->getProfile()->stats()->scannedFull() ) ;
        $this->assertNotEmpty( $books->getProfile()->timings() , 'the list was profiled, the reads of the authors were not' ) ;

        $this->assertSame( 0 , $authors->getStats()->scannedFull() , 'an author is read by its key' ) ;
        $this->assertSame( [] , $authors->getProfile()->timings() ) ;
    }

    /**
     * A single document too : its alter reads the very model that serves it.
     */
    public function testADocumentTellsItsStatisticsWhenItsAlterReadsTheSameModel() :void
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $books = null ;
        $books = $this->model( $container , $this->connection() , self::BOOKS ,
        [
            'author' => [ Alter::MAP , function() use ( &$books ) { return $books->count() ; } ] ,
        ]) ;

        $book = $books->get( [ Arango::VALUE => 'b1' , Arango::PROFILE => true ] ) ;

        $this->assertSame( 5 , $book->author ?? null , 'the alter did read the same model' ) ;
        $this->assertNotEmpty( $books->getProfile()->timings() , 'the read of the book was profiled, the count was not' ) ;
    }

    /**
     * The server sends the statistics of a streaming cursor with its last batch : they are the ones to keep.
     */
    public function testAStreamTellsItsStatisticsAfterItsLoop() :void
    {
        foreach ( [ [] , [ CursorField::STREAM => true ] ] as $options )
        {
            $books = $this->booksWithTheirAuthor( $authors ) ;
            $init  = [ Arango::PROFILE => true , Arango::CURSOR_OPTIONS => [ CursorField::BATCH_SIZE => 2 , ...$options ] ] ;
            $read  = 0 ;

            foreach ( $books->stream( $init ) as $book )
            {
                $authors->count() ;
                $read++ ;
            }

            $this->assertSame( 5 , $read ) ;
            $this->assertSame( 5 , $books->getStats()->scannedFull() , json_encode( $options ) ) ;
            $this->assertNotEmpty( $books->getProfile()->timings()   , json_encode( $options ) ) ;
        }
    }

    /**
     * The same streaming cursor, drained by a list.
     */
    public function testAStreamingListTellsItsStatistics() :void
    {
        $books = $this->booksWithTheirAuthor() ;

        $books->list( [ Arango::PROFILE => true , Arango::CURSOR_OPTIONS => [ CursorField::BATCH_SIZE => 2 , CursorField::STREAM => true ] ] ) ;

        $this->assertSame( 5 , $books->getStats()->scannedFull() ) ;
    }

    /**
     * The vertices of an edge go through the alters of their own model : the edge keeps what it measured.
     */
    public function testAnEdgeTellsTheStatisticsOfItsVertices() :void
    {
        $books = $this->booksWithTheirAuthor( $authors ) ;
        $wrote = new Edges( $books->container ,
        [
            Arango::DATABASE => $books->getDatabase() ,
            AQL::COLLECTION  => self::WROTE ,
            AQL::FROM        => $authors ,
            AQL::TO          => $books ,
            AQL::LAZY        => false ,
        ]) ;

        $vertices = $wrote->getOutboundVertices( 'authors/a1' ) ;

        $this->assertSame( 'Ada' , $vertices[ 0 ]->author->name ?? null , 'the alter did read the other model' ) ;
        $this->assertGreaterThan( $authors->getStats()->scannedIndex() , $wrote->getStats()->scannedIndex() ) ;
    }

    /**
     * What a model keeps is what the server measured, never the documents it read.
     */
    public function testAModelKeepsNoDocument() :void
    {
        $books = $this->booksWithTheirAuthor() ;

        $books->list( [ Arango::PROFILE => true ] ) ;

        $this->assertArrayNotHasKey( CursorField::RESULT , $books->getExtra() ) ;
        $this->assertStringNotContainsString( '"b1"' , json_encode( $books->getExtra() ) ) ;
    }
}
