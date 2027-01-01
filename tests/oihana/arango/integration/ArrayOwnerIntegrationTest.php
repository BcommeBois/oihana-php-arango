<?php

namespace tests\oihana\arango\integration;

use InvalidArgumentException;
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
use oihana\models\notices\AfterUpdate;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of the array operations that locate the document by another attribute than its key : without an owner they are
 * refused, and a value several documents share returns and announces all of them.
 *
 * ```
 * alice (Lyon , nickname al) , bob (Lyon) , zoe (Nantes)   —   each one with the steps a , b
 * ```
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 */
#[Group( 'integration' )]
final class ArrayOwnerIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_array_owner_it' ;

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
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ,
            AQL::LAZY        => true ,
            AQL::COLLECTION  => 'users' ,
            AQL::ARRAYS      => [ 'steps' => [ ArrayMode::LIST , Arango::ITEM_KEY => 'id' ] ] ,
        ] ) ;

        $this->users->truncate() ;

        foreach ( [ 'alice' => [ 'city' => 'Lyon' , 'nickname' => 'al' ] , 'bob' => [ 'city' => 'Lyon' ] , 'zoe' => [ 'city' => 'Nantes' ] ] as $key => $document )
        {
            $this->users->insert( [ Arango::DOC => [ '_key' => $key , ...$document , 'steps' => [ [ 'id' => 'a' ] , [ 'id' => 'b' ] ] ] ] ) ;
        }
    }

    /**
     * @return array<string,array{0:string,1:array,2:array}> The method, its options, and the steps it leaves.
     */
    public static function writes() :array
    {
        return
        [
            'arrayInsert'  => [ 'arrayInsert'  , [ Arango::VALUE => [ 'id' => 'c' ] ]                        , [ [ 'id' => 'a' ] , [ 'id' => 'b' ] , [ 'id' => 'c' ] ] ] ,
            'arrayMove'    => [ 'arrayMove'    , [ Arango::VALUE => 'b' , Arango::POSITION => 0 ]            , [ [ 'id' => 'b' ] , [ 'id' => 'a' ] ] ] ,
            'arrayRemove'  => [ 'arrayRemove'  , [ Arango::VALUE => 'a' ]                                    , [ [ 'id' => 'b' ] ] ] ,
            'arrayReorder' => [ 'arrayReorder' , [ Arango::VALUE => [ 'b' , 'a' ] ]                          , [ [ 'id' => 'b' ] , [ 'id' => 'a' ] ] ] ,
            'arrayUpdate'  => [ 'arrayUpdate'  , [ Arango::VALUE => 'a' , Arango::PATCH => [ 'ok' => true ] ] , [ [ 'id' => 'a' , 'ok' => true ] , [ 'id' => 'b' ] ] ] ,
        ] ;
    }

    /**
     * @return string[] The keys of the users whose steps are the given ones.
     *
     * @throws Throwable
     */
    private function holding( array $steps ) :array
    {
        return self::$db->query( 'FOR doc IN users FILTER doc.steps == @steps SORT doc._key RETURN doc._key' , [ 'steps' => $steps ] )->all() ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'writes' )]
    public function testAnAttributeWithoutAnOwnerWritesNothing( string $method , array $init , array $steps ) :void
    {
        try
        {
            $this->users->$method( [ ...$init , Arango::FIELD => 'steps' , Arango::KEY => 'nickname' ] ) ;
            $this->fail( 'The call must be refused, and it wrote : ' . implode( ' , ' , $this->holding( $steps ) ) ) ;
        }
        catch ( InvalidArgumentException )
        {
            $this->assertSame( [] , $this->holding( $steps ) ) ;
        }
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'writes' )]
    public function testASharedValueReturnsAndAnnouncesEveryDocument( string $method , array $init , array $steps ) :void
    {
        $announced = null ;
        $this->users->afterUpdate->connect( function( AfterUpdate $notice ) use ( &$announced ) :void { $announced = $notice->data ; } ) ;

        $written = $this->users->$method( [ ...$init , Arango::FIELD => 'steps' , Arango::KEY => 'city' , Arango::OWNER => 'Lyon' ] ) ;

        $this->assertSame( [ 'alice' , 'bob' ] , $this->holding( $steps ) , 'Both are written.' ) ;
        $this->assertIsArray( $written , 'Only one is returned.' ) ;
        $this->assertEqualsCanonicalizing( [ 'alice' , 'bob' ] , array_column( $written , '_key' ) ) ;
        $this->assertSame( $written , $announced ) ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'writes' )]
    public function testOneDocumentOrNoneAnswersAsBefore( string $method , array $init , array $steps ) :void
    {
        $init[ Arango::FIELD ] = 'steps' ;

        $this->assertNull( $this->users->$method( [ ...$init , Arango::OWNER => 'nobody' ] ) ) ;
        $this->assertNull( $this->users->$method( $init ) , 'The key without an owner matches no document.' ) ;
        $this->assertSame( [] , $this->holding( $steps ) ) ;

        $this->assertSame( 'alice' , $this->users->$method( [ ...$init , Arango::KEY => 'nickname' , Arango::OWNER => 'al' ] )->_key ) ;
        $this->assertSame( [ 'alice' ] , $this->holding( $steps ) ) ;
    }

    /**
     * A document that holds the value but not the element is part of the list, and it does not change.
     *
     * @throws Throwable
     */
    public function testADocumentWithoutTheElementIsReturnedAsItIs() :void
    {
        $this->users->arrayRemove( [ Arango::FIELD => 'steps' , Arango::OWNER => 'bob' , Arango::VALUE => 'a' ] ) ;
        $bob = $this->users->get( [ Arango::VALUE => 'bob' ] ) ;

        foreach ( [ 'arrayMove' => [ Arango::POSITION => 1 ] , 'arrayUpdate' => [ Arango::PATCH => [ 'ok' => true ] ] ] as $method => $init )
        {
            $written = $this->users->$method( [ ...$init , Arango::FIELD => 'steps' , Arango::VALUE => 'a' , Arango::KEY => 'city' , Arango::OWNER => 'Lyon' ] ) ;

            $this->assertEqualsCanonicalizing( [ 'alice' , 'bob' ] , array_column( $written , '_key' ) ) ;

            $after = $this->users->get( [ Arango::VALUE => 'bob' ] ) ;
            $this->assertEquals( $bob->steps    , $after->steps ) ;
            $this->assertSame  ( $bob->modified , $after->modified ) ;
        }
    }

    /**
     * @throws Throwable
     */
    public function testContainsRefusesAnAttributeWithoutAnOwner() :void
    {
        $init = [ Arango::FIELD => 'steps' , Arango::VALUE => 'a' ] ;

        $this->assertTrue ( $this->users->arrayContains( [ ...$init , Arango::KEY => 'nickname' , Arango::OWNER => 'al' ] ) ) ;
        $this->assertFalse( $this->users->arrayContains( $init ) ) ;

        $this->expectException( InvalidArgumentException::class ) ;
        $this->users->arrayContains( [ ...$init , Arango::KEY => 'nickname' ] ) ;
    }
}
