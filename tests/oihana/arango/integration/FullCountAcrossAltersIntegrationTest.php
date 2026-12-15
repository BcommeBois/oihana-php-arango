<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\models\enums\Alter;

use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof that the total of a list belongs to the list, when its `alter()` reads
 * another model through the same connection.
 *
 * The connection keeps the cursor of the last query only. An `Alter::MAP` that
 * enriched each document with a `get()` on another model left that `get()` as the last
 * query : the list then told a total of 0.
 */
#[Group( 'integration' )]
final class FullCountAcrossAltersIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_full_count_alters_it' ;

    private const string AUTHORS = 'authors' ;
    private const string BOOKS   = 'books'   ;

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
}
