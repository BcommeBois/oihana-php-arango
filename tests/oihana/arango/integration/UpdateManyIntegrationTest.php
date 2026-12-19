<?php

namespace tests\oihana\arango\integration;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use DI\Container;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;

use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation that `updateMany()` writes all the documents or none.
 *
 * The promise is the server's, not this library's : one AQL query is one transaction on a single server, and an
 * `UPDATE` of a key that matches nothing stops it. Only a server can say that the documents updated before the
 * failing one are rolled back — so the seed is renumbered with a missing key placed **last**, after two that exist.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class UpdateManyIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_update_many_it' ;

    private const string SHELVES = 'shelves' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $db->collection( self::SHELVES )->create() ;

        $db->collection( self::SHELVES )->insert( [ '_key' => 'oak'   , 'order' => 1 , 'name' => 'Oak'   ] ) ;
        $db->collection( self::SHELVES )->insert( [ '_key' => 'pine'  , 'order' => 2 , 'name' => 'Pine'  ] ) ;
        $db->collection( self::SHELVES )->insert( [ '_key' => 'birch' , 'order' => 3 , 'name' => 'Birch' ] ) ;
    }

    /**
     * @throws ArangoException
     */
    public function testUpdateManyWritesEveryDocumentAndKeepsTheirOtherFields() :void
    {
        $updated = $this->model()->updateMany
        ([
            Arango::DOCUMENTS =>
            [
                'birch' => [ 'order' => 1 ] ,
                'oak'   => [ 'order' => 2 ] ,
                'pine'  => [ 'order' => 3 ] ,
            ]
        ]) ;

        $this->assertCount( 3 , $updated ) ;
        $this->assertSame( [ 'birch' => 1 , 'oak' => 2 , 'pine' => 3 ] , $this->orders() ) ;
        $this->assertSame( 'Birch' , $this->stored( 'birch' )[ 'name' ] , 'The change merged, it did not replace.' ) ;
        $this->assertArrayHasKey( 'modified' , $this->stored( 'birch' ) ) ;

        $this->model()->updateMany
        ([
            Arango::DOCUMENTS =>
            [
                'oak'   => [ 'order' => 1 ] ,
                'pine'  => [ 'order' => 2 ] ,
                'birch' => [ 'order' => 3 ] ,
            ]
        ]) ;
    }

    /**
     * 🚨 The test the whole method is for : the two existing keys come first, the missing one last — the server has
     * written two documents when it fails, and must give them back.
     *
     * @throws ArangoException
     */
    public function testAMissingKeyWritesNothing() :void
    {
        $before = $this->orders() ;

        try
        {
            $this->model()->updateMany
            ([
                Arango::DOCUMENTS =>
                [
                    'pine'    => [ 'order' => 10 ] ,
                    'oak'     => [ 'order' => 20 ] ,
                    'missing' => [ 'order' => 30 ] ,
                ]
            ]) ;

            $this->fail( 'A key that matches no document must make the call fail.' ) ;
        }
        catch ( ArangoException )
        {
            // expected
        }

        $this->assertSame( $before , $this->orders() , 'A document was written although one key matched nothing.' ) ;
    }

    private function model() :Documents
    {
        $configDir = dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ;
        $config    = initConfig( basePath: $configDir ) ;
        $arango    = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container ,
        [
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ,
            AQL::COLLECTION  => self::SHELVES ,
            AQL::LAZY        => false ,
        ]) ;
    }

    /**
     * @return array<string, int> The order of each shelf, by key.
     *
     * @throws ArangoException
     */
    private function orders() :array
    {
        $cursor = self::$db->query( 'FOR doc IN ' . self::SHELVES . ' SORT doc._key RETURN [ doc._key , doc.order ]' ) ;
        $orders = [] ;

        foreach ( $cursor as [ $key , $order ] )
        {
            $orders[ $key ] = $order ;
        }

        return $orders ;
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ArangoException
     */
    private function stored( string $key ) :array
    {
        $cursor = self::$db->query( 'RETURN DOCUMENT( @@c , @k )' , [ '@c' => self::SHELVES , 'k' => $key ] ) ;
        $rows   = iterator_to_array( $cursor , false ) ;
        return (array) ( $rows[ 0 ] ?? [] ) ;
    }
}
