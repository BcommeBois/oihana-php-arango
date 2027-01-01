<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\clients\cursor\enums\CursorField;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\ArrayComparator;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Bound;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\arango\models\enums\filters\FilterType;
use oihana\exceptions\ValidationException;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof that every read of a model reads the same documents.
 *
 * The shelf holds two planks of wood, and a more recent bar of metal : a read that forgets the
 * condition — or fails on its variable — shows it at once.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class ReadsAgreeIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_reads_agree_it' ;

    private const string COLLECTION = 'shelf' ;

    private const string WIDTH = 'width' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $shelf = $db->collection( self::COLLECTION ) ;
        $shelf->create() ;

        $shelf->insert( [ '_key' => 'oak'   , 'kind' => 'wood'  , 'active' => 1 , self::WIDTH => 10 , 'modified' => '2026-01-01' ] ) ;
        $shelf->insert( [ '_key' => 'pine'  , 'kind' => 'wood'  , 'active' => 0 , self::WIDTH => 20 , 'modified' => '2026-02-01' ] ) ;
        $shelf->insert( [ '_key' => 'steel' , 'kind' => 'metal' , 'active' => 1 , self::WIDTH => 30 , 'modified' => '2026-03-01' ] ) ;
    }

    /**
     * The same condition and its variable, posed where a consumer may pose them.
     *
     * @return array<string,array{0:array<string,mixed>,1:array<string,mixed>}> The declarations of the model, and the init of each read.
     */
    public static function places() :array
    {
        $condition = [ Arango::CONDITIONS => [ 'doc.kind == @kind' ] ] ;
        $variable  = [ Arango::BINDS      => [ 'kind' => 'wood' ] ] ;

        return
        [
            'both declared by the model'                   => [ [ ...$condition , ...$variable ]                    , [] ] ,
            'both given to the read'                       => [ []                                                  , [ ...$condition , ...$variable ] ] ,
            'the variable of the model, the condition of the read' => [ $variable                                   , $condition ] ,
            'the read has the last word on the variable'   => [ [ Arango::BINDS => [ 'kind' => 'metal' ] ]          , [ ...$condition , ...$variable ] ] ,
        ] ;
    }

    /**
     * @param array<string,mixed> $model
     * @param array<string,mixed> $init
     *
     * @throws ArangoException
     */
    #[DataProvider( 'places' )]
    public function testEveryReadKeepsToTheCondition( array $model , array $init ) :void
    {
        $shelf = $this->shelf( $model ) ;

        $this->assertSame( [ 'oak' , 'pine' ] , $this->keys( $shelf->list( $init ) ) , 'list' ) ;
        $this->assertSame( [ 'oak' , 'pine' ] , $this->keys( iterator_to_array( $shelf->stream( $init ) , false ) ) , 'stream' ) ;
        $this->assertSame( 2 , $shelf->count( $init ) , 'count' ) ;
        $this->assertSame( 'pine' , $shelf->last( $init )?->_key , 'last' ) ;

        $this->assertSame( 'oak' , $shelf->get( [ ...$init , Arango::VALUE => 'oak' ] )?->_key , 'get' ) ;
        $this->assertNull( $shelf->get( [ ...$init , Arango::VALUE => 'steel' ] ) , 'get, out of the condition' ) ;

        $this->assertTrue ( $shelf->existIn( [ 'oak' , 'pine' ]  , ArrayComparator::ALL , $init ) , 'exist' ) ;
        $this->assertFalse( $shelf->existIn( [ 'oak' , 'steel' ] , ArrayComparator::ALL , $init ) , 'exist, out of the condition' ) ;

        $facets = $shelf->facetCounts( [ ...$init , Arango::FACET_COUNTS => 'kind' ] ) ;
        $this->assertCount( 1 , $facets[ 'kind' ] , 'facetCounts' ) ;

        $bounds = (array) $shelf->bounds( [ ...$init , Arango::BOUNDS => self::WIDTH ] )[ self::WIDTH ] ;
        $this->assertEquals( [ 10 , 20 ] , [ $bounds[ 'min' ] , $bounds[ 'max' ] ] , 'bounds' ) ;

        $this->assertNotEmpty( $shelf->explainList( $init )->plan() , 'explainList' ) ;
    }

    /**
     * The fast count is the size of the collection : the count of the model only when the model keeps every document.
     *
     * @throws ArangoException
     */
    public function testTheFastCountKeepsToTheConditionsOfTheModel() :void
    {
        $fast   = [ Arango::OPTIMIZED => true ] ;
        $wooden = $this->shelf( [ Arango::CONDITIONS => [ 'doc.kind == @kind' ] , Arango::BINDS => [ 'kind' => 'wood' ] ] ) ;

        $this->assertSame( 2 , $wooden->count() ) ;
        $this->assertSame( 2 , $wooden->count( $fast ) , 'a condition of the model' ) ;
        $this->assertSame( 3 , $this->shelf()->count( $fast ) , 'no condition' ) ;
    }

    /**
     * ArangoDB refuses a variable the query never names. One declared by the model is a default :
     * a read that has no use for it leaves it out.
     *
     * @throws ArangoException
     */
    public function testAnUnusedVariableOfTheModelIsLeftOut() :void
    {
        $shelf = $this->shelf( [ Arango::BINDS => [ 'spare' => 1 ] ] ) ;

        $this->assertCount( 3 , $shelf->list() ) ;
        $this->assertCount( 3 , iterator_to_array( $shelf->stream() , false ) ) ;
        $this->assertSame ( 3 , $shelf->count() ) ;
        $this->assertSame ( 3 , $shelf->count( [ Arango::OPTIMIZED => true ] ) ) ;
        $this->assertSame ( 'steel' , $shelf->last()?->_key ) ;
        $this->assertSame ( 'oak' , $shelf->get( [ Arango::VALUE => 'oak' ] )?->_key ) ;
        $this->assertTrue ( $shelf->existByKey( 'oak' ) ) ;
        $this->assertCount( 2 , $shelf->facetCounts( [ Arango::FACET_COUNTS => 'kind' ] )[ 'kind' ] ) ;
        $this->assertNotEmpty( $shelf->bounds( [ Arango::BOUNDS => self::WIDTH ] ) ) ;
        $this->assertNotEmpty( $shelf->explainList()->plan() ) ;
    }

    /**
     * A variable **given** to a read that never names it is a mistake : it stays an error.
     */
    public function testAnUnusedVariableOfTheCallIsStillRefused() :void
    {
        $this->expectException( ArangoException::class ) ;

        $this->shelf()->list( [ Arango::BINDS => [ 'typo' => 1 ] ] ) ;
    }

    /**
     * `last()` is the last document of the list asked for.
     *
     * @throws ArangoException
     */
    public function testLastFollowsTheRequestOfTheList() :void
    {
        $shelf  = $this->shelf( [ Arango::ACTIVABLE => true ] ) ;
        $wood   = [ FilterParam::KEY => 'kind' , FilterParam::VAL => 'wood' ] ;

        $this->assertSame( 'steel' , $shelf->last()?->_key ) ;
        $this->assertSame( 'pine'  , $shelf->last( [ Arango::FILTER => $wood ] )?->_key ) ;
        $this->assertSame( 'pine'  , $shelf->last( [ Arango::FACETS => [ 'kind' => 'wood' ] ] )?->_key ) ;
        $this->assertSame( 'pine'  , $shelf->last( [ Arango::SEARCH => 'pin' ] )?->_key ) ;
        $this->assertSame( 'oak'   , $shelf->last( [ Arango::FILTER => $wood , Arango::ACTIVE => true ] )?->_key ) ;
        $this->assertNull( $shelf->last( [ Arango::SEARCH => 'nothing' ] ) ) ;
    }

    /**
     * An option the server does not know runs as if absent : the read refuses it.
     *
     * @throws ArangoException
     */
    #[DataProvider( 'probes' )]
    public function testLastAndExistRefuseAnUnknownCursorOption( string $read ) :void
    {
        $this->expectException( ValidationException::class ) ;

        $this->shelf()->{ $read }( [ Arango::VALUE => 'oak' , Arango::CURSOR_OPTIONS => [ 'unknown' => 1 ] ] ) ;
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function probes() :array
    {
        return [ 'last' => [ 'last' ] , 'exist' => [ 'exist' ] ] ;
    }

    /**
     * @throws ArangoException
     */
    public function testLastAndExistTakeACursorOption() :void
    {
        $options = [ Arango::CURSOR_OPTIONS => [ CursorField::MAX_RUNTIME => 10.0 ] ] ;

        $this->assertSame( 'steel' , $this->shelf()->last( $options )?->_key ) ;
        $this->assertTrue( $this->shelf()->existByKey( 'oak' , $options ) ) ;
    }

    /**
     * @param array<int,mixed> $documents
     *
     * @return array<int,string>
     */
    private function keys( array $documents ) :array
    {
        $keys = array_map( fn( mixed $document ) :string => (string) ( (array) $document )[ '_key' ] , $documents ) ;

        sort( $keys ) ;

        return $keys ;
    }

    /**
     * @param array<string,mixed> $init
     */
    private function shelf( array $init = [] ) :Documents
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
            AQL::BOUNDS      => [ self::WIDTH => [ Bound::MAX => 1000 ] ] ,
            AQL::FACETS      => [ 'kind' => [ Facet::TYPE => Facet::FIELD ] ] ,
            AQL::FILTERS     => [ 'kind' => FilterType::STRING ] ,
            AQL::SEARCHABLE  => [ '_key' ] ,
            ...$init ,
        ]) ;
    }
}
