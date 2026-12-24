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
use oihana\arango\enums\Arango;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof that a condition that holds an "or" never lets the others go : `&&` binds tighter than `||`.
 *
 * The lamp is red, the vase and the chair are large — the chair is hidden —, and the table is neither red nor large. A
 * write or a read aimed at the table, under the condition "red or large", must find nothing : without parentheses, it
 * reached the vase and the chair.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class OrConditionIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_or_condition_it' ;

    private const string ITEMS = 'items' ;
    private const string LINKS = 'links' ;

    private const string RED_OR_LARGE = 'doc.red == 1 || doc.large == 1' ;
    private const string VISIBLE      = 'doc.hidden != true' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $db->collection( self::ITEMS )->create() ;
        $db->edgeCollection( self::LINKS )->create() ;
    }

    /**
     * Every document leads to the lamp, by a link as red and as large as the document.
     *
     * @throws ArangoException
     */
    protected function setUp() :void
    {
        parent::setUp() ;

        $items = self::$db->collection( self::ITEMS ) ;
        $links = self::$db->collection( self::LINKS ) ;

        $items->truncate() ;
        $links->truncate() ;

        foreach ( [ 'lamp' => [ 1 , 0 , false ] , 'vase' => [ 0 , 1 , false ] , 'chair' => [ 0 , 1 , true ] , 'table' => [ 0 , 0 , false ] ] as $key => [ $red , $large , $hidden ] )
        {
            $items->insert( [ '_key' => $key , 'red' => $red , 'large' => $large , 'hidden' => $hidden , 'state' => 'old' ] ) ;
            $links->insert( [ '_key' => $key , '_from' => self::ITEMS . '/' . $key , '_to' => self::ITEMS . '/lamp' , 'red' => $red , 'large' => $large ] ) ;
        }
    }

    public function testADeleteOnlyRemovesTheDocumentItNames() :void
    {
        $this->items()->delete( [ Arango::VALUE => 'table' , Arango::CONDITIONS => [ self::RED_OR_LARGE ] ] ) ;
        $this->assertSame( [ 'chair' , 'lamp' , 'table' , 'vase' ] , $this->stored( self::ITEMS ) , 'out of the condition' ) ;

        $this->items()->delete( [ Arango::VALUE => 'lamp' , Arango::CONDITIONS => [ self::RED_OR_LARGE ] ] ) ;
        $this->assertSame( [ 'chair' , 'table' , 'vase' ] , $this->stored( self::ITEMS ) , 'in the condition' ) ;
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function writes() :array
    {
        return [ 'update' => [ 'update' ] , 'replace' => [ 'replace' ] ] ;
    }

    #[DataProvider( 'writes' )]
    public function testAWriteOnlyChangesTheDocumentItNames( string $write ) :void
    {
        $init = [ Arango::DOC => [ 'state' => 'new' ] , Arango::CONDITIONS => [ self::RED_OR_LARGE ] ] ;

        $this->items()->$write( [ ...$init , Arango::VALUE => 'table' ] ) ;
        $this->assertSame( [] , $this->stored( self::ITEMS , 'd.state == "new"' ) , 'out of the condition' ) ;

        $this->items()->$write( [ ...$init , Arango::VALUE => 'vase' ] ) ;
        $this->assertSame( [ 'vase' ] , $this->stored( self::ITEMS , 'd.state == "new"' ) , 'in the condition' ) ;
    }

    public function testAReadOnlyFindsTheDocumentItNames() :void
    {
        $init     = [ Arango::CONDITIONS => [ self::RED_OR_LARGE ] ] ;
        $declared = $this->items( [ AQL::CONDITIONS => [ self::RED_OR_LARGE ] ] ) ;

        $this->assertNull ( $this->items()->get( [ ...$init , Arango::VALUE => 'table' ] ) , 'the condition of the read' ) ;
        $this->assertNull ( $declared->get( [ Arango::VALUE => 'table' ] ) , 'the condition of the model' ) ;
        $this->assertFalse( $this->items()->exist( [ ...$init , Arango::VALUE => 'table' ] ) , 'exist' ) ;

        $this->assertSame( 'vase' , $this->items()->get( [ ...$init , Arango::VALUE => 'vase' ] )?->_key ) ;
        $this->assertSame( 'vase' , $declared->get( [ Arango::VALUE => 'vase' ] )?->_key ) ;
    }

    public function testAListKeepsToTheConditionOfTheModel() :void
    {
        $items = $this->items( [ AQL::CONDITIONS => [ self::VISIBLE ] ] ) ;
        $init  = [ Arango::CONDITIONS => [ self::RED_OR_LARGE ] ] ;

        $keys = array_map( fn( object $item ) :string => $item->_key , $items->list( $init ) ) ;
        sort( $keys ) ;

        $this->assertSame( [ 'lamp' , 'vase' ] , $keys , 'the hidden chair is not served' ) ;
        $this->assertSame( 2 , $items->count( $init ) , 'nor counted' ) ;
    }

    public function testTheLinksKeepToTheirTwoEnds() :void
    {
        $init = [ AQL::FILTER => [ self::RED_OR_LARGE ] ] ;

        $this->assertFalse( $this->links()->existEdge ( 'table' , 'lamp' , $init ) , 'existEdge' ) ;
        $this->assertSame ( 0 , $this->links()->countEdges( 'table' , 'lamp' , $init ) , 'countEdges' ) ;
        $this->assertTrue ( $this->links()->existEdge ( 'vase'  , 'lamp' , $init ) , 'existEdge, in the condition' ) ;

        $this->assertFalse
        (
            $this->links()->hasInboundVertex( 'lamp' , 'table' , [ AQL::FILTER => [ 'vertex.red == 1 || vertex.large == 1' ] ] ) ,
            'hasInboundVertex'
        ) ;

        $all = [ 'chair' , 'lamp' , 'table' , 'vase' ] ;

        $this->links()->deleteEdge( 'table' , 'lamp' , $init ) ;
        $this->assertSame( $all , $this->stored( self::LINKS ) , 'deleteEdge' ) ;

        $this->links()->deleteEdges( self::ITEMS . '/table' , $init ) ;
        $this->assertSame( $all , $this->stored( self::LINKS ) , 'deleteEdges' ) ;

        $this->links()->deleteEdge( 'vase' , 'lamp' , $init ) ;
        $this->assertSame( [ 'chair' , 'lamp' , 'table' ] , $this->stored( self::LINKS ) , 'deleteEdge, in the condition' ) ;
    }

    /**
     * @param array<string,mixed> $init
     */
    private function items( array $init = [] ) :Documents
    {
        return new Documents( $this->container() ,
        [
            Arango::DATABASE => $this->arango() ,
            AQL::COLLECTION  => self::ITEMS ,
            AQL::FIELDS      => [ '_key' => Filter::DEFAULT ] ,
            ...$init ,
        ]) ;
    }

    private function links() :Edges
    {
        return new Edges( $this->container() ,
        [
            Arango::DATABASE => $this->arango() ,
            AQL::COLLECTION  => self::LINKS ,
            AQL::FROM        => $this->items() ,
            AQL::TO          => $this->items() ,
        ]) ;
    }

    private function arango() :ArangoDB
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        return new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;
    }

    private function container() :Container
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return $container ;
    }

    /**
     * The keys a collection holds, in order.
     *
     * @return list<string>
     */
    private function stored( string $collection , string $condition = 'true' ) :array
    {
        return iterator_to_array( self::$db->query( "FOR d IN $collection FILTER $condition SORT d._key RETURN d._key" , [] ) , false ) ;
    }
}
