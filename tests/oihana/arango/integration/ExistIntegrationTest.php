<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\ArrayComparator;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof of what `exist()` and `existByKey()` answer.
 *
 * The question is about **values** : a value two documents hold is found once. Counting the
 * documents instead answered « no » for such a value, and « yes » for a list where a value held
 * twice made up for a missing one.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class ExistIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_exist_it' ;

    private const string COLLECTION = 'readers' ;

    private const string EMAIL = 'email' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $readers = $db->collection( self::COLLECTION ) ;
        $readers->create() ;

        $readers->insert( [ '_key' => '1' , self::EMAIL => 'shared@example.com' , 'active' => 1 ] ) ;
        $readers->insert( [ '_key' => '2' , self::EMAIL => 'shared@example.com' , 'active' => 0 ] ) ;
        $readers->insert( [ '_key' => '3' , self::EMAIL => 'alone@example.com'  , 'active' => 0 ] ) ;
    }

    /**
     * @return array<string,array{0:array<int,string>,1:string,2:bool}>
     */
    public static function questions() :array
    {
        $all = ArrayComparator::ALL ;
        $any = ArrayComparator::ANY ;

        return
        [
            'a value one document holds'             => [ [ 'alone@example.com' ]                        , $all , true  ] ,
            'a value two documents hold'             => [ [ 'shared@example.com' ]                       , $all , true  ] ,
            'both values'                            => [ [ 'shared@example.com' , 'alone@example.com' ] , $all , true  ] ,
            'a value held twice, and a missing one'  => [ [ 'shared@example.com' , 'none@example.com' ]  , $all , false ] ,
            'a missing value'                        => [ [ 'none@example.com' ]                         , $all , false ] ,
            'any, one of them found'                 => [ [ 'shared@example.com' , 'none@example.com' ]  , $any , true  ] ,
            'any, none of them found'                => [ [ 'none@example.com' , 'nobody@example.com' ]  , $any , false ] ,
        ] ;
    }

    /**
     * @param array<int,string> $values
     *
     * @throws ArangoException
     */
    #[DataProvider( 'questions' )]
    public function testTheValuesAreCountedNotTheDocuments( array $values , string $match , bool $expected ) :void
    {
        $this->assertSame( $expected , $this->model()->existIn( $values , $match , [ Arango::KEY => self::EMAIL ] ) ) ;
    }

    /**
     * 🚨 `existByKey( '3' )` answered « no » for every document : the key was taken for the name of an attribute.
     *
     * @throws ArangoException
     */
    public function testTheDocumentOfAKeyExists() :void
    {
        $model = $this->model() ;

        $this->assertTrue ( $model->existByKey( '3' ) ) ;
        $this->assertFalse( $model->existByKey( '4' ) ) ;
    }

    /**
     * @throws ArangoException
     */
    public function testAConditionStillNarrowsTheProbe() :void
    {
        $model  = $this->model() ;
        $active = [ Arango::CONDITIONS => [ 'doc.active == @active' ] , Arango::BINDS => [ 'active' => 1 ] ] ;

        $this->assertTrue ( $model->existByKey( '1' , $active ) ) ;
        $this->assertFalse( $model->existByKey( '3' , $active ) ) ;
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
            AQL::COLLECTION  => self::COLLECTION ,
            AQL::LAZY        => false ,
        ]) ;
    }
}
