<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Group;

use org\schema\Thing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group as TestGroup;

use function oihana\init\initConfig;

/**
 * Live proof that a grouped row reaches the caller with the values the server
 * computed.
 *
 * ⚠ This has to run against a real database, through the real `list()`, because
 * the damage happened **after** the query: the AQL was always right, and the
 * losses occurred while the rows were being hydrated into the model's schema.
 * `CollectIntegrationTest` runs the built query directly and never touches that
 * step, and the unit doubles return canned results — neither can see it.
 */
#[TestGroup( 'integration' )]
class GroupedRowsIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_grouped_rows_it' ;

    private const string COLLECTION = 'measurements' ;

    private const string OTHER = 'notebooks' ;

    protected static function seed( Database $db ) :void
    {
        $measurements = $db->collection( self::COLLECTION ) ;
        $measurements->create() ;

        // year 2023 → speed.value sums to 150.5, amount sums to 10
        // year 2024 → speed.value sums to  20.5, amount sums to  1
        $measurements->insert( [ '_key' => 'm1' , 'year' => 2023 , 'speed' => [ 'value' => 100.5 ] , 'amount' => 7 ] ) ;
        $measurements->insert( [ '_key' => 'm2' , 'year' => 2023 , 'speed' => [ 'value' =>  50.0 ] , 'amount' => 3 ] ) ;
        $measurements->insert( [ '_key' => 'm3' , 'year' => 2024 , 'speed' => [ 'value' =>  20.5 ] , 'amount' => 1 ] ) ;

        $notebooks = $db->collection( self::OTHER ) ;
        $notebooks->create() ;
        $notebooks->insert( [ '_key' => 'n1' , 'title' => 'Untouched' ] ) ;
    }

    /**
     * A model declaring a schema — the ordinary case, and the one where the loss
     * used to happen.
     */
    private function model( array $init = [ Arango::AGGREGATABLE => [ 'speed.value' , 'amount' ] ] ) :Documents
    {
        $configDir = dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ;
        $config    = initConfig( basePath: $configDir ) ;
        $arango    = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $arangodb  = new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $model = new Documents( $container ,
        [
            Arango::DATABASE  => $arangodb ,
            AQL::COLLECTION   => self::COLLECTION ,
            AQL::LAZY         => false ,
            Arango::GROUPABLE => [ 'year' => 'year' ] ,
            ...$init ,
        ]);

        $model->schema = Thing::class ;

        return $model ;
    }

    /**
     * ⚠ The measurement that matters. `Thing` declares neither `year` nor `total`,
     * and its constructor copies only the keys matching a declared public property
     * — so every row used to come back as a bare `{"@type":"Thing"}`. Not "the
     * aggregate went missing": **everything the query invented went missing**, the
     * grouping dimension included.
     */
    public function testAGroupedListKeepsTheDimensionAndTheAggregate() :void
    {
        $rows = $this->model()->list
        ([
            Arango::GROUP =>
            [
                Group::BY   => 'year' ,
                Group::AGG  => [ 'total' => 'sum:speed.value' ] ,
                Group::SORT => 'year' ,
            ]
        ]) ;

        $this->assertCount( 2 , $rows ) ;

        $this->assertSame( 2023  , $rows[ 0 ]->year  ) ;
        $this->assertSame( 150.5 , $rows[ 0 ]->total ) ;
        $this->assertSame( 2024  , $rows[ 1 ]->year  ) ;
        $this->assertSame( 20.5  , $rows[ 1 ]->total ) ;

        // The rows are no longer dressed as documents of the collection.
        $this->assertObjectNotHasProperty( '@type' , $rows[ 0 ] ) ;
    }

    /**
     * A plain list names each field after itself, and a path after the variable it gives.
     */
    public function testAPlainListOfDimensionsGroupsLikeAMap() :void
    {
        $rows = static fn( Documents $model , string $by ) :array => array_map
        (
            static fn( object $row ) :array => (array) $row ,
            $model->list( [ Arango::GROUP => [ Group::BY => $by , Group::COUNT => true , Group::SORT => '-count' ] ] )
        ) ;

        $list = $this->model( [ Arango::GROUPABLE => [ 'year' , 'speed.value' ] ] ) ;
        $map  = $this->model( [ Arango::GROUPABLE => [ 'year' => 'year' , 'speed_value' => 'speed.value' ] ] ) ;

        $this->assertSame( [ [ 'year' => 2023 , 'count' => 2 ] , [ 'year' => 2024 , 'count' => 1 ] ] , $rows( $list , 'year' ) ) ;
        $this->assertEqualsCanonicalizing( [ 20.5 , 50 , 100.5 ] , array_column( $rows( $list , 'speed.value' ) , 'speed_value' ) ) ;

        foreach ( [ 'year' , 'speed.value' , 'year,speed.value' ] as $by )
        {
            $this->assertEqualsCanonicalizing( $rows( $map , $by ) , $rows( $list , $by ) ) ;
        }

        // The position of a field in the list is not a name.
        $this->expectException( RequestValidationException::class ) ;
        $list->list( [ Arango::GROUP => [ Group::BY => '0' ] ] ) ;
    }

    /**
     * 🚨 The half nobody had seen. When an aggregate is named after a **typed**
     * property of the schema, it was not dropped — it was **coerced**: a sum of
     * `10` reaching `Thing::$active` (`?bool`) came back as `true`, and a sum of
     * `150.5` reaching `Thing::$name` (`string|int|null`) came back as `150`, with
     * a `Deprecated: Implicit conversion from float …` per row. A wrong number is
     * worse than a missing key, because nothing shows.
     */
    public function testAnAggregateNamedAfterASchemaPropertyIsNoLongerCoerced() :void
    {
        $rows = $this->model()->list
        ([
            Arango::GROUP =>
            [
                Group::BY   => 'year' ,
                Group::AGG  => [ 'name' => 'sum:speed.value' , 'active' => 'sum:amount' ] ,
                Group::SORT => 'year' ,
            ]
        ]) ;

        $this->assertSame( 150.5 , $rows[ 0 ]->name   ) ; // was 150 — truncated to int
        $this->assertSame( 10    , $rows[ 0 ]->active ) ; // was true — cast to bool
        $this->assertSame( 20.5  , $rows[ 1 ]->name   ) ;
        $this->assertSame( 1     , $rows[ 1 ]->active ) ;
    }

    /**
     * A count alone groups too, through `COLLECT WITH COUNT INTO`.
     */
    public function testAGroupedListKeepsAStandaloneCount() :void
    {
        $rows = $this->model()->list
        ([
            Arango::GROUP => [ Group::BY => 'year' , Group::COUNT => true , Group::SORT => 'year' ]
        ]) ;

        $this->assertSame( 2 , $rows[ 0 ]->count ) ;
        $this->assertSame( 1 , $rows[ 1 ]->count ) ;
    }

    /**
     * The other half of the contract: an **ungrouped** list is untouched. Its rows
     * are still hydrated into the schema, so they are `Thing` instances carrying
     * the `_key` the class declares.
     */
    public function testAnUngroupedListIsStillHydrated() :void
    {
        $rows = $this->model()->list( [ Arango::SORT => '_key' ] ) ;

        $this->assertCount( 3 , $rows ) ;
        $this->assertInstanceOf( Thing::class , $rows[ 0 ] ) ;
        $this->assertSame( 'm1' , $rows[ 0 ]->_key ) ;
    }

    /**
     * And the boundary: a group spec whose every dimension is closed by the permission emits
     * no `COLLECT`, so the query still returns documents and they are still hydrated.
     */
    public function testAGroupSpecEmittingNoCollectStillHydrates() :void
    {
        $model         = $this->model( [ Arango::GROUPABLE => [ 'amount' => 'amount' ] ] ) ;
        $model->fields = [ '_key' => [] , 'amount' => [ Field::REQUIRES => 'amount:read' ] ] ;

        $rows = $model->list( [ Arango::GROUP => [ Group::BY => 'amount' ] , Arango::AUTHORIZER => static fn() :bool => false ] ) ;

        $this->assertCount( 3 , $rows ) ;
        $this->assertInstanceOf( Thing::class , $rows[ 0 ] ) ;
    }

    /**
     * A locked dimension leaves the table without an error : the other one still groups.
     */
    public function testALockedDimensionLeavesTheOtherOne() :void
    {
        $model         = $this->model( [ Arango::GROUPABLE => [ 'year' => 'year' , 'amount' => 'amount' ] ] ) ;
        $model->fields = [ 'year' => [] , 'amount' => [ Field::REQUIRES => 'amount:read' ] ] ;

        $rows = $model->list
        ([
            Arango::GROUP      => [ Group::BY => 'year,amount' , Group::COUNT => true , Group::SORT => 'year' ] ,
            Arango::AUTHORIZER => static fn() :bool => false ,
        ]) ;

        $this->assertSame( [ [ 'year' => 2023 , 'count' => 2 ] , [ 'year' => 2024 , 'count' => 1 ] ] , array_map( static fn( object $row ) :array => (array) $row , $rows ) ) ;
    }

    /**
     * An undeclared dimension used to leave one line for the whole set : `[ 3 ]` with a count, one total with a sum.
     *
     * @param array<string,mixed> $group
     */
    #[DataProvider( 'undeclared' )]
    public function testAnUndeclaredDimensionIsRefused( array $group ) :void
    {
        $this->expectException( RequestValidationException::class ) ;
        $this->expectExceptionMessage( 'The group key "place" is not groupable.' ) ;

        $this->model()->list( [ Arango::GROUP => $group ] ) ;
    }

    /**
     * @param array<string,mixed> $group
     */
    #[DataProvider( 'undeclared' )]
    public function testAnUndeclaredDimensionIsRefusedByAStream( array $group ) :void
    {
        $this->expectException( RequestValidationException::class ) ;

        iterator_to_array( $this->model()->stream( [ Arango::GROUP => $group ] ) ) ;
    }

    /**
     * @return array<string,array{0:array<string,mixed>}>
     */
    public static function undeclared() :array
    {
        return
        [
            'alone'                 => [ [ Group::BY => 'place' ] ] ,
            'with a count'          => [ [ Group::BY => 'place' , Group::COUNT => true ] ] ,
            'with a sum'            => [ [ Group::BY => 'place' , Group::AGG => [ 'total' => 'sum:amount' ] ] ] ,
            'beside a declared one' => [ [ Group::BY => 'year,place' , Group::COUNT => true ] ] ,
        ] ;
    }

    /**
     * stream() builds the same query, and now reads it the same way.
     */
    public function testAGroupedStreamKeepsItsAggregate() :void
    {
        $rows = iterator_to_array( $this->model()->stream
        ([
            Arango::GROUP =>
            [
                Group::BY   => 'year' ,
                Group::AGG  => [ 'total' => 'sum:speed.value' ] ,
                Group::SORT => 'year' ,
            ]
        ]) , false ) ;

        $this->assertCount( 2 , $rows ) ;
        $this->assertSame( 150.5 , $rows[ 0 ]->total ) ;
        $this->assertSame( 20.5  , $rows[ 1 ]->total ) ;
    }

    /**
     * A maximum returns a whole value of its field : on the parent of a locked field,
     * it would hand over what the projection hides. A model that declares no aggregate
     * serves none, whoever asks.
     */
    public function testAModelWithoutAggregatesNeverHandsOverALockedField() :void
    {
        $model = $this->model
        ([
            AQL::FIELDS =>
            [
                'year'  => [] ,
                'speed' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'value' => [ Field::REQUIRES => 'speed:read' ] ] ] ,
            ]
        ]) ;

        $rows = $model->list
        ([
            Arango::AUTHORIZER => fn() :bool => false ,
            Arango::GROUP      => [ Group::BY => 'year' , Group::AGG => [ 'x' => 'max:speed' ] , Group::COUNT => true , Group::SORT => 'year' ] ,
        ]) ;

        $this->assertSame( [ [ 'year' => 2023 , 'count' => 2 ] , [ 'year' => 2024 , 'count' => 1 ] ] , array_map( get_object_vars( ... ) , $rows ) ) ;
    }

    /**
     * The names a client gives to its count and its aggregates are written in the
     * query. One carrying more than a name is refused before the server sees it, and
     * the collection it aims at keeps its document.
     */
    #[DataProvider( 'provideNamesCarryingAQuery' )]
    public function testANameCarryingAQueryNeverReachesTheServer( array $group ) :void
    {
        try
        {
            $this->model()->list( [ Arango::GROUP => $group ] ) ;
            $this->fail( 'A name that is not an identifier must be refused.' ) ;
        }
        catch ( RequestValidationException )
        {
            $this->assertSame( 1 , self::$db->collection( self::OTHER )->count() ) ;
        }
    }

    public static function provideNamesCarryingAQuery() :array
    {
        $write = 'LET x = ( FOR z IN ' . self::OTHER . ' REMOVE z IN ' . self::OTHER . ' ) RETURN 1 //' ;

        return
        [
            'count'                     => [ [ Group::COUNT => 'n ' . $write ] ] ,
            'aggregate'                 => [ [ Group::AGG => [ 'a = MAX(1) ' . $write => 'max:amount' ] ] ] ,
            'count beside an aggregate' => [ [ Group::AGG => [ 'top' => 'max:amount' ] , Group::COUNT => 'a = MAX(1) ' . $write ] ] ,
        ] ;
    }
}
