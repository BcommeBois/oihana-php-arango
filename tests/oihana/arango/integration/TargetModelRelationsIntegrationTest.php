<?php

namespace tests\oihana\arango\integration;

use Throwable;
use UnexpectedValueException;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use PHPUnit\Framework\Attributes\Group;

use function oihana\arango\db\binds\aqlBindRef;
use function oihana\init\initConfig;

/**
 * Live validation of a relation that reaches a model with declarations of its own : its relations are projected with
 * it, and the binds only it declares do not stop the read.
 *
 * ```
 * note n1 ── brand b1 ── maker m1 ── (favorite) note n1
 * shop s1 ══ brand b1
 * ```
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class TargetModelRelationsIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_target_relations_it' ;

    private const string BRANDS = 'brands' ;

    private const string MAKERS = 'makers' ;

    private const string NOTES = 'notes' ;

    private const string SHOPS = 'shops' ;

    private const string SHOPS_BRANDS = 'shops_brands' ;

    private const int EDGE_TYPE = 3 ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $documents =
        [
            self::BRANDS => [ '_key' => 'b1' , 'name' => 'Brand' , 'maker' => 'm1' ] ,
            self::MAKERS => [ '_key' => 'm1' , 'name' => 'Maker' , 'favorite' => 'n1' ] ,
            self::NOTES  => [ '_key' => 'n1' , 'brand' => 'b1' , 'brands' => [ 'b1' ] ] ,
            self::SHOPS  => [ '_key' => 's1' ] ,
        ] ;

        foreach ( $documents as $name => $document )
        {
            $collection = $db->collection( $name ) ;
            $collection->create() ;
            $collection->insert( $document ) ;
        }

        $edges = $db->collection( self::SHOPS_BRANDS ) ;
        $edges->create( [ 'type' => self::EDGE_TYPE ] ) ;
        $edges->insert( [ '_from' => 'shops/s1' , '_to' => 'brands/b1' ] ) ;
    }

    /**
     * The models, each with the relations it declares for itself.
     *
     * @param array $favorite What the maker declares of its favorite note, besides the model.
     *
     * @throws Throwable
     */
    private function container( array $favorite = [] ) :Container
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $base =
        [
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ,
            AQL::LAZY        => false ,
        ] ;

        $model = static fn( string $collection , array $init ) :Documents => new Documents( $container , [ ...$base , AQL::COLLECTION => $collection , ...$init ] ) ;

        $container->set( self::MAKERS , $model( self::MAKERS ,
        [
            AQL::FIELDS => [ '_key' => [] , 'name' => [] , ...( $favorite === [] ? [] : [ 'favorite' => [ Field::FILTER => Filter::JOIN ] ] ) ] ,
            AQL::JOINS  => [ 'favorite' => [ AQL::MODEL => self::NOTES , ...$favorite ] ] ,
        ])) ;

        $container->set( self::BRANDS , $model( self::BRANDS ,
        [
            AQL::FIELDS      => [ '_key' => [] , 'name' => [] , 'maker' => [ Field::FILTER => Filter::JOIN ] ] ,
            AQL::JOINS       => [ 'maker' => [ AQL::MODEL => self::MAKERS ] ] ,
            AQL::SKIN_FIELDS =>
            [
                'full' =>
                [
                    '_key' => [] ,
                    'mine' => [ Field::NAME => 'name' , Field::FILTER => Field::DEFAULT , Field::WHEN => [ 'name' , 'eq' , aqlBindRef( 'me' ) ] ] ,
                ] ,
            ] ,
        ])) ;

        $container->set( self::NOTES , $model( self::NOTES ,
        [
            AQL::FIELDS => [ '_key' => [] , 'brand' => [ Field::FILTER => Filter::JOIN ] , 'brands' => [ Field::FILTER => Filter::JOINS ] ] ,
            AQL::JOINS  => [ 'brand' => [ AQL::MODEL => self::BRANDS ] , 'brands' => [ AQL::MODEL => self::BRANDS ] ] ,
        ])) ;

        $container->set( self::SHOPS , $model( self::SHOPS , [ AQL::FIELDS => [ '_key' => [] ] ] ) ) ;

        $container->set( self::SHOPS_BRANDS , new Edges( $container ,
        [
            ...$base ,
            AQL::COLLECTION => self::SHOPS_BRANDS ,
            AQL::FROM       => self::SHOPS ,
            AQL::TO         => self::BRANDS ,
        ])) ;

        return $container ;
    }

    private function toArray( mixed $value ) :mixed
    {
        return json_decode( json_encode( $value ) , true ) ;
    }

    /**
     * @throws Throwable
     */
    public function testAJoinProjectsTheRelationsOfTheModelItReaches() :void
    {
        $brand = [ '_key' => 'b1' , 'name' => 'Brand' , 'maker' => [ '_key' => 'm1' , 'name' => 'Maker' ] ] ;

        $this->assertEquals
        (
            [ '_key' => 'n1' , 'brand' => $brand , 'brands' => [ $brand ] ] ,
            $this->toArray( $this->container()->get( self::NOTES )->get( [ Arango::VALUE => 'n1' ] ) )
        ) ;
    }

    /**
     * Two models that lead to each other : a clear refusal, never a projection without end.
     *
     * @throws Throwable
     */
    public function testTwoModelsThatLeadToEachOtherAreRefused() :void
    {
        $this->expectException( UnexpectedValueException::class ) ;
        $this->expectExceptionMessage( 'leads back to itself' ) ;

        $this->container( [ AQL::SKIN => null ] )->get( self::NOTES )->get( [ Arango::VALUE => 'n1' ] ) ;
    }

    /**
     * One of the two pins its fields : the pair is projected.
     *
     * @throws Throwable
     */
    public function testARelationThatPinsItsFieldsEndsTheChain() :void
    {
        $note = $this->toArray( $this->container( [ AQL::FIELDS => [ '_key' => [] ] ] )->get( self::NOTES )->get( [ Arango::VALUE => 'n1' ] ) ) ;

        $this->assertSame( [ '_key' => 'n1' ] , $note[ 'brand' ][ 'maker' ][ 'favorite' ] ) ;
    }

    /**
     * A bind only the target declares, on a field the read does not serve.
     *
     * @throws Throwable
     */
    public function testABindOnlyTheTargetDeclaresDoesNotStopTheRead() :void
    {
        $container = $this->container() ;
        $edges     = $container->get( self::SHOPS_BRANDS ) ;
        $binds     = [ AQL::BINDS => [ 'me' => 'Brand' ] ] ;

        $this->assertSame( 'b1' , $this->toArray( $edges->getOutboundVertices( 's1' , $binds ) )[ 0 ][ '_key' ] ) ;
        $this->assertSame( 'b1' , $this->toArray( $edges->getOutboundVertices( 's1' , [ ...$binds , AQL::RAW => true ] ) )[ 0 ][ '_key' ] ) ;
        $this->assertSame( 1 , $edges->countOutboundVertices( 's1' , $binds ) ) ;
    }

    /**
     * The plan of a list takes the binds the list takes.
     *
     * @throws Throwable
     */
    public function testThePlanOfAListTakesTheBindsOfTheList() :void
    {
        $brands = $this->container()->get( self::BRANDS ) ;
        $init   = [ Arango::BINDS => [ 'me' => 'Brand' ] ] ;

        $this->assertCount( 1 , $brands->list( $init ) ) ;
        $this->assertNotEmpty( $brands->explainList( $init )->plan() ) ;
        $this->assertNotEmpty( $brands->explainList( [ ...$init , Arango::SKIN => 'full' ] )->plan() ) ;
    }

    /**
     * A bind no model declares stays an error : it is a mistake of the caller.
     *
     * @throws Throwable
     */
    public function testABindNoModelDeclaresIsStillRefused() :void
    {
        $this->expectException( ArangoException::class ) ;

        $this->container()->get( self::SHOPS_BRANDS )->getOutboundVertices( 's1' , [ AQL::BINDS => [ 'unknown' => 1 ] ] ) ;
    }
}
