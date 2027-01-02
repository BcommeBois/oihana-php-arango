<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\Documents;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function oihana\init\initConfig;

/**
 * Live proof that a point which is not whole is refused : left out, it would answer Alice first to a call that asks who is the
 * nearest to Nantes, where Zoé lives.
 */
#[Group( 'integration' )]
final class UnreadablePointIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_unreadable_point_it' ;

    private const string COLLECTION = 'users' ;

    private const array NANTES = [ 'key' => 'geo' , 'latitude' => 47.2184 , 'longitude' => -1.5536 ] ;

    protected static function seed( Database $db ) :void
    {
        $users = $db->collection( self::COLLECTION ) ;
        $users->create() ;
        $users->insert( [ '_key' => 'alice' , 'geo' => [ 'latitude' => 45.7578 , 'longitude' => 4.8320  ] ] ) ;
        $users->insert( [ '_key' => 'bob'   , 'geo' => [ 'latitude' => 45.7485 , 'longitude' => 4.8467  ] ] ) ;
        $users->insert( [ '_key' => 'zoe'   , 'geo' => [ 'latitude' => 47.2184 , 'longitude' => -1.5536 ] ] ) ;
    }

    /**
     * The keys `list()` and `stream()` answer for this point, in their order.
     *
     * @return array<string, callable():array>
     */
    private function calls( mixed $near , ?string $sort = null ) :array
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $users = new Documents( $container ,
        [
            AQL::DATABASE     => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ,
            AQL::COLLECTION   => self::COLLECTION ,
            AQL::LAZY         => false ,
            AQL::SORTABLE     => [ 'geo' , '_key' ] ,
            AQL::SORT_DEFAULT => '_key' ,
        ]) ;

        $init = [ Arango::NEAR => $near , Arango::SORT => $sort ] ;
        $keys = static fn( iterable $documents ) :array => array_map( static fn( $user ) => $user->_key , [ ...$documents ] ) ;

        return
        [
            'list'   => static fn() => $keys( $users->list( $init ) ) ,
            'stream' => static fn() => $keys( $users->stream( $init ) ) ,
        ] ;
    }

    public function testAWholePointOrdersTheList() :void
    {
        foreach( $this->calls( self::NANTES ) as $method => $call )
        {
            $this->assertSame( [ 'zoe' , 'alice' , 'bob' ] , $call() , $method ) ;
        }
    }

    public function testNoPointAndAKeyThatIsNotSortableLeaveTheDefaultSort() :void
    {
        foreach( [ null , [] , [ ...self::NANTES , 'key' => 'home' ] ] as $near )
        {
            foreach( $this->calls( $near ) as $method => $call )
            {
                $this->assertSame( [ 'alice' , 'bob' , 'zoe' ] , $call() , $method ) ;
            }
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unreadable() :array
    {
        return
        [
            'a JSON text'            => [ json_encode( self::NANTES )                ] ,
            'an object'              => [ (object) self::NANTES                      ] ,
            'an empty key'           => [ [ ...self::NANTES , 'key' => '' ]          ] ,
            'no longitude'           => [ [ 'key' => 'geo' , 'latitude' => 47.2184 ] ] ,
            'a coordinate as a text' => [ [ ...self::NANTES , 'latitude' => '47.2' ] ] ,
        ] ;
    }

    #[DataProvider( 'unreadable' )]
    public function testAPointThatIsNotWholeIsRefused( mixed $near ) :void
    {
        foreach( [ null , '_key' ] as $sort )
        {
            $answers = [] ;

            foreach( $this->calls( $near , $sort ) as $method => $call )
            {
                try
                {
                    $answers[ $method ] = $call() ;
                }
                catch( RequestValidationException $error )
                {
                    $answers[ $method ] = $error->getCode() ;
                }
            }

            $this->assertSame( [ 'list' => 400 , 'stream' => 400 ] , $answers ) ;
        }
    }
}
