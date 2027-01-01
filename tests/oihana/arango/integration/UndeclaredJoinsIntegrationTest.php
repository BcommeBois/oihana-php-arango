<?php

namespace tests\oihana\arango\integration ;

use DI\Container ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\Attributes\Group ;

use Psr\Log\LoggerInterface ;
use Psr\Log\NullLogger ;

use oihana\arango\clients\Database ;
use oihana\arango\db\ArangoDB ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\ArangoConfig ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\enums\Order ;

use function oihana\init\initConfig ;

/**
 * The relations of a model that declares no field (`AQL::JOINS` without `AQL::FIELDS`).
 *
 * Nothing says there whether an attribute holds a key or a list of keys : the stored value does.
 * Each relation answers a list, whatever the attribute holds.
 */
#[Group( 'integration' )]
class UndeclaredJoinsIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_undeclared_joins_it' ;

    protected static function seed( Database $db ) :void
    {
        $songs = $db->collection( 'songs' ) ;
        $songs->create() ;
        $songs->insert( [ '_key' => 's1' , 'name' => 'Coda'  , 'code' => 'C1' , 'active' => true  ] ) ;
        $songs->insert( [ '_key' => 's2' , 'name' => 'Brisa' , 'code' => 'C2' , 'active' => true  ] ) ;
        $songs->insert( [ '_key' => 's3' , 'name' => 'Alba'  , 'code' => 'C3' , 'active' => false ] ) ;

        $playlists = $db->collection( 'playlists' ) ;
        $playlists->create() ;
        $playlists->insert( [ '_key' => 'full'   , 'tracks' => [ 's1' , 's2' , 's3' ] , 'best' => 's2' , 'codes' => [ 'C1' , 'C3' ] , 'items' => [ [ '_key' => 's1' ] , [ '_key' => 's3' ] ] , 'more' => [ 'tracks' => [ 's2' ] ] ] ) ;
        $playlists->insert( [ '_key' => 'broken' , 'tracks' => [ 's1' , 'gone' ]      , 'best' => 'gone' ] ) ;
        $playlists->insert( [ '_key' => 'empty'  , 'tracks' => []                     , 'best' => null , 'items' => [] ] ) ;
        $playlists->insert( [ '_key' => 'bare'   ] ) ;
        $playlists->insert( [ '_key' => 'other'  , 'tracks' => [ 'a' => 's1' ]        , 'best' => 12 , 'items' => 's1' ] ) ;
    }

    /**
     * @return array<string,array{0:string,1:array,2:string,3:list<string>}>
     */
    public static function relations() :array
    {
        $items = [ Arango::PROPERTY => '[*]._key' ] ;
        return
        [
            'a list of keys'                      => [ 'tracks' , []                                                                       , 'full'   , [ 's3' , 's2' , 's1' ] ] ,
            'a key'                               => [ 'best'   , []                                                                       , 'full'   , [ 's2' ]               ] ,
            'a list of objects'                   => [ 'items'  , $items                                                                   , 'full'   , [ 's3' , 's1' ]        ] ,
            'a list sorted by the definition'     => [ 'tracks' , [ AQL::SORT => 'name' ]                                                  , 'full'   , [ 's3' , 's2' , 's1' ] ] ,
            'a list sorted the other way'         => [ 'tracks' , [ AQL::SORT => 'name' , AQL::ORDER => Order::DESC ]                      , 'full'   , [ 's1' , 's2' , 's3' ] ] ,
            'a list restricted by the definition' => [ 'tracks' , [ Arango::CONDITIONS => fn( string $song ) => [ $song . '.active == true' ] ] , 'full' , [ 's2' , 's1' ]     ] ,
            'a list of another attribute'         => [ 'codes'  , [ AQL::KEY => 'code' ]                                                   , 'full'   , [ 's3' , 's1' ]        ] ,
            'a list read at another place'        => [ 'others' , [ Arango::SOURCE => 'more.tracks' ]                                      , 'full'   , [ 's2' ]               ] ,
            'a list with a missing document'      => [ 'tracks' , []                                                                       , 'broken' , [ 's1' ]               ] ,
            'a key with no document'              => [ 'best'   , []                                                                       , 'broken' , []                     ] ,
            'an empty list'                       => [ 'tracks' , []                                                                       , 'empty'  , []                     ] ,
            'a null key'                          => [ 'best'   , []                                                                       , 'empty'  , []                     ] ,
            'an empty list of objects'            => [ 'items'  , $items                                                                   , 'empty'  , []                     ] ,
            'no attribute'                        => [ 'tracks' , []                                                                       , 'bare'   , []                     ] ,
            'no list of objects'                  => [ 'items'  , $items                                                                   , 'bare'   , []                     ] ,
            'an object is not a list'             => [ 'tracks' , []                                                                       , 'other'  , []                     ] ,
            'a number'                            => [ 'best'   , []                                                                       , 'other'  , []                     ] ,
            'a text is not a list of objects'     => [ 'items'  , $items                                                                   , 'other'  , []                     ] ,
        ] ;
    }

    #[DataProvider( 'relations' )]
    public function testTheWholeDocumentCarriesTheRelation( string $name , array $definition , string $playlist , array $expected ) :void
    {
        $document = $this->playlists( [ $name => $definition ] )->get( [ Arango::VALUE => $playlist ] ) ;

        $this->assertSame( $expected , $this->keys( $document , $name ) ) ;
        $this->assertSame( $playlist , ( (array) $document )[ '_key' ] ) ;
    }

    #[DataProvider( 'relations' )]
    public function testTheRelationIsReadAlone( string $name , array $definition , string $playlist , array $expected ) :void
    {
        $document = $this->playlists( [ $name => $definition ] )->get( [ Arango::VALUE => $playlist , Arango::IN => $name ] ) ;

        $this->assertSame( $expected , $this->keys( $document , $name ) ) ;
    }

    public function testAListOfPlaylistsReadsEachRelation() :void
    {
        $found = [] ;
        foreach ( $this->playlists( [ 'tracks' => [] , 'best' => [] ] )->list() as $document )
        {
            $found[ ( (array) $document )[ '_key' ] ] = [ $this->keys( $document , 'tracks' ) , $this->keys( $document , 'best' ) ] ;
        }

        ksort( $found ) ;
        $this->assertSame
        (
            [
                'bare'   => [ []                     , []       ] ,
                'broken' => [ [ 's1' ]               , []       ] ,
                'empty'  => [ []                     , []       ] ,
                'full'   => [ [ 's3' , 's2' , 's1' ] , [ 's2' ] ] ,
                'other'  => [ []                     , []       ] ,
            ] ,
            $found
        ) ;
    }

    /**
     * @return list<string>
     */
    private function keys( object|array|null $document , string $name ) :array
    {
        return array_map( static fn( object|array $song ) :string => ( (array) $song )[ '_key' ] , ( (array) $document )[ $name ] ) ;
    }

    private function playlists( array $joins ) :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $config   = initConfig( basePath: dirname( __DIR__ , 4 ) . '/configs' ) ;
        $arangodb = new ArangoDB( [ ...$config[ 'arango' ] , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ;

        $songs = new Documents( $container , [ Arango::DATABASE => $arangodb , AQL::COLLECTION => 'songs' , AQL::LAZY => false ] ) ;

        return new Documents( $container ,
        [
            Arango::DATABASE => $arangodb ,
            AQL::COLLECTION  => 'playlists' ,
            AQL::LAZY        => false ,
            AQL::JOINS       => array_map( static fn( array $definition ) :array => [ AQL::MODEL => $songs , ...$definition ] , $joins ) ,
        ] ) ;
    }
}
