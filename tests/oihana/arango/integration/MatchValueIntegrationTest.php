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

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof that a call that names an attribute without its value touches no document : it used to match every document that does not
 * have the attribute.
 */
#[Group( 'integration' )]
final class MatchValueIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_match_value_it' ;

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
        ] ) ;

        $this->users->truncate() ;

        foreach ( [ 'alice' => [ 'nickname' => 'al' ] , 'bob' => [] , 'zoe' => [] ] as $key => $document )
        {
            $this->users->insert( [ Arango::DOC => [ '_key' => $key , 'city' => 'Nantes' , ...$document ] ] ) ;
        }
    }

    private function stored() :array
    {
        return self::$db->query( 'FOR doc IN users SORT doc._key RETURN UNSET( doc , "_id" )' )->all() ;
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function methods() :array
    {
        return [ 'get' => [ 'get' ] , 'update' => [ 'update' ] , 'updateDate' => [ 'updateDate' ] , 'replace' => [ 'replace' ] ] ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'methods' )]
    public function testAnAttributeWithoutItsValueTouchesNothing( string $method ) :void
    {
        $before = $this->stored() ;
        $init   = $method === 'updateDate' ? [] : [ Arango::DOC => [ 'city' => 'Lyon' ] ] ;

        try
        {
            $this->users->$method( [ ...$init , Arango::KEY => 'nickname' ] ) ;
            $this->fail( 'The call must be refused.' ) ;
        }
        catch ( InvalidArgumentException )
        {
            $this->assertEquals( $before , $this->stored() ) ;
        }
    }

    /**
     * With its value the call reaches one document, and the key without a value still means « not found ».
     *
     * @throws Throwable
     */
    #[DataProvider( 'methods' )]
    public function testTheOtherCallsAnswerAsBefore( string $method ) :void
    {
        $init = $method === 'updateDate' ? [] : [ Arango::DOC => [ 'city' => 'Lyon' ] ] ;

        $before = $this->stored() ;
        $this->assertNull( $this->users->$method( [ ...$init , Arango::KEY => '_key' , Arango::VALUE => null ] ) ) ;
        $this->assertEquals( $before , $this->stored() ) ;

        $this->assertSame( 'alice' , $this->users->$method( [ ...$init , Arango::KEY => 'nickname' , Arango::VALUE => 'al' ] )->_key ) ;
        $this->assertEquals( array_slice( $before , 1 ) , array_slice( $this->stored() , 1 ) , 'The other users are untouched.' ) ;
    }
}
