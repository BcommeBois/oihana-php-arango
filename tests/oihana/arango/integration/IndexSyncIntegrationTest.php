<?php

namespace tests\oihana\arango\integration;

use Devium\Toml\TomlError;

use oihana\arango\clients\collection\indexes\InvertedIndex;
use oihana\arango\clients\collection\indexes\enums\IndexType;
use oihana\arango\clients\Database;
use oihana\arango\clients\enums\ArangoRoute;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\DiffStatus;
use oihana\enums\http\HttpHeader;
use oihana\enums\http\HttpMethod;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use Psr\Log\NullLogger;

use function oihana\init\initConfig;

/**
 * Live coverage of {@see ArangoDB::indexesSync()} : an index the server refuses
 * is told, and a rebuild it refuses puts the former index back as it was.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class IndexSyncIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_indexsync_it' ;

    private const string COLLECTION = 'books' ;

    /**
     * Two documents share a code : a unique index on it is refused.
     */
    protected static function seed( Database $db ) :void
    {
        $collection = $db->collection( self::COLLECTION ) ;
        $collection->create() ;
        $collection->import(
        [
            [ 'code' => 1 , 'title' => 'One' , 'place' => [ 43.5 , 1.5 ] , 'expires' => 4102444800 , 'x' => 1 , 'y' => 2 ] ,
            [ 'code' => 1 , 'title' => 'Two' , 'place' => [ 44.5 , 2.5 ] , 'expires' => 4102444800 , 'x' => 3 , 'y' => 4 ] ,
        ]) ;
    }

    /**
     * Drops every index a previous case left.
     */
    protected function setUp() :void
    {
        parent::setUp() ;

        foreach ( $this->indexes() as $index )
        {
            self::$db->collection( self::COLLECTION )->dropIndex( $index[ 'id' ] ) ;
        }
    }

    /**
     * A façade wired to the disposable database.
     *
     * @param array<string, mixed> $options What it changes in the connection.
     *
     * @throws TomlError
     */
    private function facade( array $options = [] ) :ArangoDB
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;

        return new ArangoDB( [ ...( $config[ 'arango' ] ?? [] ) , ArangoConfig::DATABASE => self::$database , ...$options ] , new NullLogger() ) ;
    }

    /**
     * The indexes of the collection, without the primary one, without their identifier nor their
     * measured selectivity, by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function definitions() :array
    {
        $definitions = [] ;

        foreach ( $this->indexes() as $index )
        {
            unset( $index[ 'id' ] , $index[ 'selectivityEstimate' ] ) ;
            $definitions[ $index[ 'name' ] ] = $index ;
        }

        return $definitions ;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function indexes() :array
    {
        return array_values( array_filter
        (
            self::$db->collection( self::COLLECTION )->indexes() ,
            fn( array $index ) => $index[ 'type' ] !== IndexType::PRIMARY
        ) ) ;
    }

    public function testTheRefusedIndexIsToldAndTheOtherOneIsKept() :void
    {
        $report = $this->facade()->indexesSync( self::COLLECTION ,
        [
            [ 'type' => 'persistent' , 'name' => 'byTitle' , 'fields' => [ 'title' ] ] ,
            [ 'type' => 'persistent' , 'name' => 'byCode'  , 'fields' => [ 'code' ] , 'unique' => true ] ,
        ]) ;

        $this->assertSame ( DiffStatus::MISSING , $report->status ) ;
        $this->assertTrue ( $report->applied   ) ;
        $this->assertFalse( $report->settled() ) ;
        $this->assertSame ( [ 'byTitle : created' ] , $report->repaired ) ;
        $this->assertCount( 1 , $report->remaining ) ;
        $this->assertStringStartsWith( 'byCode : missing on the server — not created : ' , $report->remaining[ 0 ] ) ;
        $this->assertStringContainsString( 'unique constraint violated' , $report->remaining[ 0 ] ) ;
        $this->assertSame( [ 'byTitle' ] , array_keys( $this->definitions() ) ) ;
    }

    /**
     * An index of each type, and its new definition, which the server refuses.
     *
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function formerIndexes() :array
    {
        return
        [
            'persistent'               => [ [ 'type' => 'persistent' , 'fields' => [ 'code' ] ] ] ,
            'persistent, every option' => [ [ 'type' => 'persistent' , 'fields' => [ 'code' , 'title' ] , 'sparse' => true , 'estimates' => false , 'cacheEnabled' => true , 'storedValues' => [ 'x' ] , 'deduplicate' => false ] ] ,
            'ttl'                      => [ [ 'type' => 'ttl' , 'fields' => [ 'expires' ] , 'expireAfter' => 3600 ] ] ,
            'geo'                      => [ [ 'type' => 'geo' , 'fields' => [ 'place' ] , 'geoJson' => true ] ] ,
            'mdi'                      => [ [ 'type' => 'mdi' , 'fields' => [ 'x' , 'y' ] , 'fieldValueTypes' => 'double' ] ] ,
            'inverted'                 =>
            [
                new InvertedIndex
                (
                    fields      : [ 'title' , [ 'name' => 'code' ] ] ,
                    name        : 'former' ,
                    primarySort : [ 'fields' => [ [ 'field' => 'title' , 'direction' => 'desc' ] ] ] ,
                    storedValues: [ [ 'fields' => [ 'x' ] ] ]
                )->toArray()
            ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $former The index in place.
     */
    #[DataProvider( 'formerIndexes' )]
    public function testARefusedRebuildPutsTheFormerIndexBack( array $former ) :void
    {
        $facade = $this->facade() ;

        $this->assertNotNull( $facade->createIndex( self::COLLECTION , [ ...$former , 'name' => 'former' ] ) ) ;

        $before = $this->definitions() ;

        $report = $facade->indexesSync
        (
            self::COLLECTION ,
            [ [ 'type' => 'persistent' , 'name' => 'former' , 'fields' => [ 'code' ] , 'unique' => true ] ] ,
            force : true
        ) ;

        $this->assertSame ( DiffStatus::DRIFTED , $report->status ) ;
        $this->assertFalse( $report->applied ) ;
        $this->assertStringEndsWith( 'the former index is back' , $report->remaining[ array_key_last( $report->remaining ) ] ) ;
        $this->assertEquals( $before , $this->definitions() ) ;
    }

    public function testAnAcceptedRebuildReplacesTheIndex() :void
    {
        $facade = $this->facade() ;
        $facade->createIndex( self::COLLECTION , [ 'type' => 'persistent' , 'name' => 'byTitle' , 'fields' => [ 'title' ] ] ) ;

        $report = $facade->indexesSync
        (
            self::COLLECTION ,
            [ [ 'type' => 'persistent' , 'name' => 'byTitle' , 'fields' => [ 'title' ] , 'unique' => true ] ] ,
            force : true
        ) ;

        $this->assertTrue( $report->settled() ) ;
        $this->assertSame( [ 'byTitle : rebuilt' ] , $report->repaired ) ;
        $this->assertTrue( $this->definitions()[ 'byTitle' ][ 'unique' ] ) ;
    }

    /**
     * A façade whose requests are cut long before the server can build an index : a query holds the collection for a second,
     * and the build waits for its turn.
     *
     * @throws TomlError
     */
    private function hurriedFacade() :ArangoDB
    {
        self::$db->request
        (
            method  : HttpMethod::POST ,
            path    : ArangoRoute::CURSOR ,
            body    : [ 'query' => 'FOR book IN ' . self::COLLECTION . ' LIMIT 1 FILTER SLEEP( 1 ) == null UPDATE book WITH { x : 1 } IN ' . self::COLLECTION ] ,
            headers : [ 'x-arango-async' => 'true' , HttpHeader::ACCEPT => '*/*' ]
        ) ;

        usleep( 100_000 ) ; // the query takes the collection first

        return $this->facade( [ ArangoConfig::TIMEOUT => 0.4 ] ) ;
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: string}> The declared name of the index, and its label.
     */
    public static function names() :array
    {
        return
        [
            'named'   => [ [ 'name' => 'byTitle' ] , 'byTitle' ] ,
            'unnamed' => [ []                      , 'persistent(title)' ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $name
     */
    #[DataProvider( 'names' )]
    public function testAnIndexLongerThanTheRequestIsWaitedFor( array $name , string $label ) :void
    {
        $report = $this->hurriedFacade()->indexesSync( self::COLLECTION , [ [ 'type' => 'persistent' , 'fields' => [ 'title' ] , ...$name ] ] ) ;

        $this->assertSame( [] , $report->remaining ) ;
        $this->assertSame( [ $label . ' : created' ] , $report->repaired ) ;
        $this->assertCount( 1 , $this->indexes() ) ;
    }

    /**
     * @param array<string, mixed> $name
     */
    #[DataProvider( 'names' )]
    public function testARebuildLongerThanTheRequestIsWaitedFor( array $name , string $label ) :void
    {
        $this->facade()->createIndex( self::COLLECTION , [ 'type' => 'persistent' , 'fields' => [ 'title' ] , 'estimates' => true , ...$name ] ) ;

        $drifted = [ [ 'type' => 'persistent' , 'fields' => [ 'title' ] , 'estimates' => false , ...$name ] ] ;
        $report  = $this->hurriedFacade()->indexesSync( self::COLLECTION , $drifted , force : true ) ;

        $this->assertSame ( [] , $report->remaining ) ;
        $this->assertSame ( [ $label . ' : rebuilt' ] , $report->repaired ) ;
        $this->assertCount( 1 , $this->indexes() ) ;
        $this->assertFalse( $this->indexes()[ 0 ][ 'estimates' ] ) ;
    }

    public function testAnIndexRefusedAfterTheRequestIsToldWithItsReason() :void
    {
        $report = $this->hurriedFacade()->indexesSync( self::COLLECTION , [ [ 'type' => 'persistent' , 'name' => 'byCode' , 'fields' => [ 'code' ] , 'unique' => true ] ] ) ;

        $this->assertFalse( $report->applied ) ;
        $this->assertStringStartsWith( 'byCode : missing on the server — not created : ' , $report->remaining[ 0 ] ) ;
        $this->assertStringContainsString( 'unique constraint violated' , $report->remaining[ 0 ] ) ;
        $this->assertSame( [] , $this->indexes() ) ;
    }
}
