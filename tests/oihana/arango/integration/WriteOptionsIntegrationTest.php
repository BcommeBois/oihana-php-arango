<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\OverwriteMode;
use oihana\arango\db\options\InsertOptions;
use oihana\arango\db\options\UpdateOptions;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of the options of a write (`Arango::OPTIONS`).
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 */
#[Group( 'integration' )]
final class WriteOptionsIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_write_options_it' ;

    protected static function seed( Database $db ) :void
    {
        $db->collection( 'books' )->create() ;
        $db->collection( 'books' )->insert( [ '_key' => 'b1' , 'title' => 'First' , 'pages' => 10 ] ) ;
        $db->collection( 'books_authors' )->create( [ 'type' => 3 ] ) ;
    }

    public function testAnInsertionReplacesTheDocumentWhenItsOptionAsksForIt() :void
    {
        $model = $this->model( Documents::class , 'books' ) ;

        $model->insert( [ Arango::DOC => [ '_key' => 'b1' , 'title' => 'Second' ] , Arango::OPTIONS => [ InsertOptions::OVERWRITE_MODE => OverwriteMode::REPLACE ] ] ) ;

        $stored = self::$db->collection( 'books' )->document( 'b1' ) ;

        $this->assertSame( 'Second' , $stored->get( 'title' ) ) ;
        $this->assertNull( $stored->get( 'pages' ) ) ;
    }

    public function testAnEdgeTakesTheOptionsOfItsInsertion() :void
    {
        $edges = $this->model( Edges::class , 'books_authors' ) ;
        $init  = [ AQL::UNIQUE => false , Arango::OPTIONS => [ InsertOptions::OVERWRITE_MODE => OverwriteMode::UPDATE ] ] ;

        $edges->insertEdge( 'books/b1' , 'people/p1' , [ '_key' => 'e1' , 'role' => 'author' ] , $init ) ;
        $edges->insertEdge( 'books/b1' , 'people/p1' , [ '_key' => 'e1' , 'role' => 'editor' ] , $init ) ;

        $this->assertSame( 'editor' , self::$db->collection( 'books_authors' )->document( 'e1' )->get( 'role' ) ) ;
    }

    public function testAnInsertionThatUpdatesMayRemoveANullAttribute() :void
    {
        self::$db->collection( 'books' )->insert( [ '_key' => 'b2' , 'pages' => 10 , 'format' => [ 'width' => 5 ] ] ) ;

        $this->model( Documents::class , 'books' )->insert
        ([
            Arango::DOC       => [ '_key' => 'b2' , 'pages' => null , 'format' => [ 'height' => 8 ] ] ,
            Arango::OMIT_WHEN => [] ,
            Arango::OPTIONS   =>
            [
                InsertOptions::OVERWRITE_MODE => OverwriteMode::UPDATE ,
                InsertOptions::KEEP_NULL      => false ,
                InsertOptions::MERGE_OBJECTS  => false ,
            ] ,
        ]) ;

        $stored = self::$db->collection( 'books' )->document( 'b2' )->toArray() ;

        $this->assertArrayNotHasKey( 'pages' , $stored ) ;
        $this->assertSame( [ 'height' => 8 ] , $stored[ 'format' ] ) ;
    }

    public function testAnUnknownOptionDoesNotStopTheWrite() :void
    {
        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->once() )->method( 'warning' )->with( 'books : the option "keepNul" is unknown to UPDATE, it is ignored.' ) ;

        $this->model( Documents::class , 'books' , $logger )->update
        ([
            Arango::VALUE   => 'b1' ,
            Arango::DOC     => [ 'title' => 'Third' , 'pages' => null ] ,
            Arango::OPTIONS => [ 'keepNul' => false , UpdateOptions::EXCLUSIVE => true ] ,
        ]) ;

        $this->assertSame( 'Third' , self::$db->collection( 'books' )->document( 'b1' )->get( 'title' ) ) ;
    }

    /**
     * @template T of Documents
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function model( string $class , string $collection , ?LoggerInterface $logger = null ) :Documents
    {
        $config    = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango    = new ArangoDB( [ ...( $config[ 'arango' ] ?? [] ) , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;
        $container = new Container() ;

        $container->set( LoggerInterface::class , $logger ?? new NullLogger() ) ;

        return new $class( $container , [ Arango::DATABASE => $arango , AQL::COLLECTION => $collection , AQL::LAZY => false ] ) ;
    }
}
