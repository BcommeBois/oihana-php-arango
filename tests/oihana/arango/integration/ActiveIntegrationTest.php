<?php

namespace tests\oihana\arango\integration;

use Throwable;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of `Arango::ACTIVE` : for the server, `true` and `1` are two different values, and both are active here.
 *
 * ```
 * true , one , false , zero   —   the `active` of each document   ·   null , text , absent   —   neither active nor inactive
 * ```
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 */
#[Group( 'integration' )]
final class ActiveIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_active_it' ;

    /**
     * @throws Throwable
     */
    protected static function seed( Database $db ) :void
    {
        $db->collection( 'users' )->create() ;
        $db->query
        ( '
            FOR doc IN
            [
                { _key : "true"  , active : true  } , { _key : "one"  , active : 1 } ,
                { _key : "false" , active : false } , { _key : "zero" , active : 0 } ,
                { _key : "null"  , active : null  } , { _key : "text" , active : "1" } , { _key : "absent" }
            ]
            INSERT doc INTO users
        ' ) ;
    }

    private function users( bool $activable = true ) :Documents
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container ,
        [
            Arango::DATABASE  => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ,
            AQL::LAZY         => true ,
            AQL::COLLECTION   => 'users' ,
            Arango::ACTIVABLE => $activable ,
        ] ) ;
    }

    /**
     * @return array<string,array{0:bool,1:string[],2:string[]}> The option, the keys it finds, and the ones it does not.
     */
    public static function options() :array
    {
        return
        [
            'the active ones'   => [ true  , [ 'one'   , 'true' ] , [ 'false' , 'zero' , 'null' , 'text' , 'absent' ] ] ,
            'the inactive ones' => [ false , [ 'false' , 'zero' ] , [ 'true'  , 'one'  , 'null' , 'text' , 'absent' ] ] ,
        ] ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'options' )]
    public function testEveryReadAgrees( bool $active , array $found , array $missed ) :void
    {
        $users = $this->users() ;
        $init  = [ Arango::ACTIVE => $active ] ;

        $this->assertEqualsCanonicalizing( $found , array_column( $users->list( $init ) , '_key' ) ) ;
        $this->assertSame( 2 , $users->count( $init ) ) ;

        foreach ( $found as $key )
        {
            $this->assertSame( $key , $users->get( [ ...$init , Arango::VALUE => $key ] )?->_key ) ;
        }

        foreach ( $missed as $key )
        {
            $this->assertNull( $users->get( [ ...$init , Arango::VALUE => $key ] ) , $key ) ;
        }
    }

    /**
     * @throws Throwable
     */
    public function testWithoutTheOptionOrTheDeclarationEveryDocumentIsRead() :void
    {
        $this->assertSame( 7 , $this->users()->count() ) ;
        $this->assertSame( 7 , $this->users( false )->count( [ Arango::ACTIVE => true ] ) ) ;
    }
}
