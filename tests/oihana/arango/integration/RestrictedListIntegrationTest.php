<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\clients\collection\indexes\PersistentIndex;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Bound;
use oihana\arango\models\enums\Facet;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function oihana\arango\db\binds\aqlBindRef;
use function oihana\init\initConfig;

/**
 * Live proof that the facet counts and the bounds of a list read the elements the response shows (`Field::WHERE`), and no other.
 *
 * An index on the list is declared : it must not bring a hidden element back.
 */
#[Group( 'integration' )]
final class RestrictedListIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_restricted_list_it' ;

    private const string COLLECTION = 'users' ;

    protected static function seed( Database $db ) :void
    {
        $users = $db->collection( self::COLLECTION ) ;
        $users->create() ;
        $users->insert( [ '_key' => 'alice' , 'addresses' => [ [ 'city' => 'Lyon' , 'region' => 'south' , 'size' => 50 ] , [ 'city' => 'Lille' , 'region' => 'north' , 'size' => 900 ] ] ] ) ;
        $users->insert( [ '_key' => 'bob'   , 'addresses' => [ [ 'city' => 'Lyon' , 'region' => 'south' , 'size' => 70 ] ] ] ) ;
        $users->insert( [ '_key' => 'zoe'   , 'addresses' => [ [ 'city' => 'Nantes' , 'region' => 'west' , 'size' => 30 ] ] ] ) ;
        $users->insert( [ '_key' => 'none' ] ) ;
        $users->createIndex( new PersistentIndex( fields : [ 'addresses[*].city' ] ) ) ;
    }

    private function model() :Documents
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container ,
        [
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ,
            AQL::COLLECTION  => self::COLLECTION ,
            AQL::LAZY        => false ,
            AQL::FIELDS      =>
            [
                '_key'      => [] ,
                'addresses' =>
                [
                    Field::FILTER => Filter::MAP ,
                    Field::WHERE  => [ 'region' , 'in' , aqlBindRef( 'regions' ) ] ,
                    Field::FIELDS => [ 'city' => [] ] ,
                ] ,
            ] ,
            AQL::BOUNDS => [ 'size' => [ Bound::PROPERTY => 'addresses[*].size' ] ] ,
            AQL::FACETS => [ 'city' => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'addresses[*].city' ] ] ,
        ] ) ;
    }

    /**
     * @return array<string,array{0:array<int,string>,1:array<string,int>,2:array<string,int|null>}>
     */
    public static function regions() :array
    {
        return
        [
            'one region'   => [ [ 'south' ]                     , [ 'Lyon' => 2 ]                                , [ 'min' => 50   , 'max' => 70   , 'count' => 2 ] ] ,
            'two regions'  => [ [ 'south' , 'west' ]            , [ 'Lyon' => 2 , 'Nantes' => 1 ]                , [ 'min' => 30   , 'max' => 70   , 'count' => 3 ] ] ,
            'every region' => [ [ 'north' , 'south' , 'west' ]  , [ 'Lyon' => 2 , 'Lille' => 1 , 'Nantes' => 1 ] , [ 'min' => 30   , 'max' => 900  , 'count' => 4 ] ] ,
        ] ;
    }

    #[DataProvider( 'regions' )]
    public function testOnlyTheVisibleElementsAreRead( array $regions , array $counts , array $extent ) :void
    {
        $init = [ AQL::BINDS => [ 'regions' => $regions ] ] ;

        $this->assertSame( $counts , $this->model()->facetCount( 'city' , $init ) ) ;
        $this->assertSame( $extent , $this->model()->bounds( [ ...$init , Arango::BOUNDS => 'size' ] )[ 'size' ] ) ;
    }

    public function testNoRegionShowsNothing() :void
    {
        $init = [ AQL::BINDS => [ 'regions' => [] ] ] ;

        $this->assertSame( [] , $this->model()->facetCount( 'city' , $init ) ) ;
        $this->assertNull( $this->model()->bounds( [ ...$init , Arango::BOUNDS => 'size' ] )[ 'size' ][ 'max' ] ) ;
    }

    /**
     * A variable that is missing makes the query fail : it never opens the list.
     */
    public function testAMissingVariableFails() :void
    {
        $this->expectException( ArangoException::class ) ;
        $this->model()->facetCount( 'city' ) ;
    }
}
