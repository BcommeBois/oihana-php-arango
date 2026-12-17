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
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\enums\Scope;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\filters\FilterType;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

use function oihana\init\initConfig;

/**
 * Live validation of `AQL::EDGE_WHERE` : one edge collection, `shop_has_picture`, serves two
 * relations of the shops — the cover and the gallery —, each keeping the edges of its `slot`.
 * The list, the count and the filter on the relation run on a real server and agree.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class EdgeWhereIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_edge_where_it' ;

    private const string EDGES    = 'shop_has_picture' ;
    private const string PICTURES = 'pictures' ;
    private const string SHOPS    = 'shops' ;

    /**
     * Seeds s1 : cover p1, gallery p3 then p2 ; s2 : gallery p1 ; s3 : cover p1, gallery p1 then p2 — one picture
     * joined by two edges of different slots.
     *
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $db->collection( self::SHOPS    )->create() ;
        $db->collection( self::PICTURES )->create() ;
        $db->edgeCollection( self::EDGES )->create() ;

        foreach ( [ 's1' , 's2' , 's3' ] as $key )
        {
            $db->collection( self::SHOPS )->insert( [ '_key' => $key ] ) ;
        }

        foreach ( [ 'p1' => 'Front' , 'p2' => 'Counter' , 'p3' => 'Window' ] as $key => $name )
        {
            $db->collection( self::PICTURES )->insert( [ '_key' => $key , 'name' => $name ] ) ;
        }

        foreach
        (
            [
                [ 's1' , 'p1' , 'cover'   , 0 ] ,
                [ 's1' , 'p2' , 'gallery' , 1 ] ,
                [ 's1' , 'p3' , 'gallery' , 0 ] ,
                [ 's2' , 'p1' , 'gallery' , 0 ] ,
                [ 's3' , 'p1' , 'cover'   , 0 ] ,
                [ 's3' , 'p1' , 'gallery' , 0 ] ,
                [ 's3' , 'p2' , 'gallery' , 1 ] ,
            ]
            as [ $shop , $picture , $slot , $position ]
        )
        {
            $db->edgeCollection( self::EDGES )->insert( [ '_from' => 'shops/' . $shop , '_to' => 'pictures/' . $picture , 'slot' => $slot , 'position' => $position ] ) ;
        }
    }

    /**
     * Each relation holds the pictures of its slot — the gallery in the order of its edges —,
     * and the count agrees with the list. A picture that is the cover and in the gallery is in
     * both : walked once by path, the edge of the gallery is not hidden behind the cover's.
     *
     * @throws Throwable
     */
    public function testEachRelationHoldsThePicturesOfItsSlot() :void
    {
        $binds = [] ;
        $query = $this->shops()->buildListQuery( [] , $binds ) ;
        $rows  = $this->rows( $query , $binds ) ;

        $this->assertSame
        (
            [
                's1' => [ 'cover' => 'p1' , 'gallery' => [ 'p3' , 'p2' ] , 'galleryCount' => 2 ] ,
                's2' => [ 'cover' => null , 'gallery' => [ 'p1' ]        , 'galleryCount' => 1 ] ,
                's3' => [ 'cover' => 'p1' , 'gallery' => [ 'p1' , 'p2' ] , 'galleryCount' => 2 ] ,
            ] ,
            $rows
        ) ;
    }

    /**
     * The filter on the gallery reads the gallery's edges only : p1 is the cover of s1, not one
     * of its gallery — s2 is retained, and s3, where p1 is both.
     *
     * @throws Throwable
     */
    public function testTheFilterReadsTheEdgesOfTheRelation() :void
    {
        $this->assertSame( [ 's2' , 's3' ] , $this->retained( [ 'key' => 'gallery[*].name' , 'val' => 'Front'  ] ) ) ;
        $this->assertSame( [ 's1' ] , $this->retained( [ 'key' => 'gallery[*].name' , 'val' => 'Window' ] ) ) ;
        $this->assertSame( [ 's1' , 's3' ] , $this->retained( [ 'key' => 'cover[*].name'   , 'val' => 'Front'  ] ) ) ;
    }

    // ---- helpers -----------------------------------------------------------

    /**
     * The live database, or a skip when none is reachable.
     *
     * @return Database
     */
    private function db() :Database
    {
        if ( self::$db === null )
        {
            $this->markTestSkipped( 'No ArangoDB reachable.' ) ;
        }

        return self::$db ;
    }

    /**
     * The keys a query returns, sorted.
     *
     * @param string             $query The AQL query, returning keys.
     * @param array<mixed,mixed> $binds The bind variables.
     *
     * @return array<int,string>
     *
     * @throws Throwable
     */
    private function keys( string $query , array $binds ) :array
    {
        $keys = [] ;

        foreach ( $this->db()->query( $query , $this->named( $binds ) ) as $key )
        {
            $keys[] = is_string( $key ) ? $key : '' ;
        }

        sort( $keys ) ;

        return $keys ;
    }

    /**
     * The bind variables, keyed by their names.
     *
     * @param array<mixed,mixed> $binds The bind variables.
     *
     * @return array<string,mixed>
     */
    private function named( array $binds ) :array
    {
        $named = [] ;

        foreach ( $binds as $name => $value )
        {
            $named[ (string) $name ] = $value ;
        }

        return $named ;
    }

    /**
     * Each shop the list query returns, by key : the key of its cover, the keys of its gallery
     * in order, and its count.
     *
     * @param string            $query The list query.
     * @param array<mixed,mixed> $binds The bind variables.
     *
     * @return array<string,array{cover:?string,gallery:array<int,mixed>,galleryCount:mixed}>
     *
     * @throws Throwable
     */
    private function rows( string $query , array $binds ) :array
    {
        $rows = [] ;

        foreach ( $this->db()->query( $query , $this->named( $binds ) ) as $row )
        {
            $row     = (array) $row ;
            $cover   = $row[ 'cover' ] ?? null ;
            $cover   = is_array( $cover ) || is_object( $cover ) ? ( (array) $cover )[ '_key' ] ?? null : null ;
            $gallery = is_array( $row[ 'gallery' ] ?? null ) ? array_values( $row[ 'gallery' ] ) : [] ;

            $rows[ is_string( $row[ '_key' ] ?? null ) ? $row[ '_key' ] : '' ] =
            [
                'cover'        => is_string( $cover ) ? $cover : null ,
                'gallery'      => array_map( fn( mixed $picture ) => ( (array) $picture )[ '_key' ] ?? null , $gallery ) ,
                'galleryCount' => $row[ 'galleryCount' ] ?? null ,
            ] ;
        }

        ksort( $rows ) ;

        return $rows ;
    }

    /**
     * The sorted keys of the shops a filter retains.
     *
     * @param array<string,mixed> $filter The filter.
     *
     * @return array<int,string>
     *
     * @throws Throwable
     */
    private function retained( array $filter ) :array
    {
        $binds = [] ;
        $aql   = $this->shops()->prepareFilter( $filter , $binds ) ;

        return $this->keys( 'FOR doc IN ' . self::SHOPS . ' FILTER ' . $aql . ' RETURN doc._key' , $binds ?? [] ) ;
    }

    /**
     * A shops model : `cover`, `gallery` and `galleryCount` on the same `shop_has_picture` edges.
     *
     * @return Documents
     *
     * @throws Throwable
     */
    private function shops() :Documents
    {
        $configDir = dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ;
        $config    = initConfig( basePath: $configDir ) ;
        $arango    = [] ;

        foreach ( is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] as $key => $value )
        {
            $arango[ (string) $key ] = $value ;
        }

        $arangodb  = new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $shops    = new Documents( $container , [ Arango::DATABASE => $arangodb , AQL::COLLECTION => self::SHOPS    , AQL::LAZY => false ] ) ;
        $pictures = new Documents( $container , [ Arango::DATABASE => $arangodb , AQL::COLLECTION => self::PICTURES , AQL::LAZY => false , AQL::FIELDS => [ '_key' => [] , 'name' => [] ] , AQL::FILTERS => [ 'name' => FilterType::STRING ] ] ) ;

        $container->set( 'PicturesEdge' , new Edges( $container ,
        [
            Arango::DATABASE => $arangodb ,
            AQL::COLLECTION  => self::EDGES ,
            AQL::FROM        => $shops ,
            AQL::TO          => $pictures ,
            AQL::LAZY        => false ,
        ]) ) ;

        $cover   = [ AQL::MODEL => 'PicturesEdge' , AQL::DIRECTION => Traversal::OUTBOUND , AQL::EDGE_WHERE => [ 'slot' , 'eq' , 'cover' ] ] ;
        $gallery = [ AQL::MODEL => 'PicturesEdge' , AQL::DIRECTION => Traversal::OUTBOUND , AQL::EDGE_WHERE => [ 'slot' , 'eq' , 'gallery' ] , AQL::SORT => [ 'position' => Scope::EDGE ] ] ;
        $named   = [ AQL::TYPE => Filter::EDGES , AQL::FILTERS => [ 'name' => FilterType::STRING ] ] ;

        return new Documents( $container ,
        [
            Arango::DATABASE => $arangodb ,
            AQL::COLLECTION  => self::SHOPS ,
            AQL::LAZY        => false ,
            AQL::FIELDS      =>
            [
                '_key'         => [] ,
                'cover'        => [ Field::FILTER => Filter::EDGE ] ,
                'gallery'      => [ Field::FILTER => Filter::EDGES ] ,
                'galleryCount' => [ Field::FILTER => Filter::EDGES_COUNT ] ,
            ] ,
            AQL::FILTERS => [ 'cover' => $named , 'gallery' => $named ] ,
            AQL::EDGES   => [ 'cover' => $cover , 'gallery' => $gallery , 'galleryCount' => $gallery ] ,
        ]) ;
    }
}
