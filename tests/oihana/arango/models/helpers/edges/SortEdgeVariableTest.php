<?php

namespace tests\oihana\arango\models\helpers\edges;

use oihana\arango\db\enums\AQL;
use oihana\enums\Order;

use oihana\arango\enums\Scope;
use oihana\exceptions\ValidationException;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\edges\sortEdgeVariable;

/**
 * Characterization coverage for {@see sortEdgeVariable()} — builds the `SORT`
 * clause of an edge sub-traversal.
 *
 * @package tests\oihana\arango\models\helpers\edges
 * @author  Marc Alcaraz
 */
final class SortEdgeVariableTest extends TestCase
{
    public function testNullFallsBackToCreatedDescOnTheEdgeRef() :void
    {
        $this->assertSame( 'SORT edge.created DESC' , sortEdgeVariable( null ) ) ;
    }

    public function testArrayWithoutSortKeyFallsBackToDefault() :void
    {
        $this->assertSame( 'SORT edge.created DESC' , sortEdgeVariable( [ AQL::ORDER => Order::DESC ] ) ) ;
    }

    public function testStringSortDefaultsToAscOnTheVertexRef() :void
    {
        $this->assertSame( 'SORT vertex.name ASC' , sortEdgeVariable( 'name' ) ) ;
    }

    public function testArraySortWithDescOrder() :void
    {
        $this->assertSame
        (
            'SORT vertex.name DESC' ,
            sortEdgeVariable( [ AQL::SORT => 'name' , AQL::ORDER => Order::DESC ] )
        ) ;
    }

    public function testArraySortWithoutOrderDefaultsToAsc() :void
    {
        $this->assertSame
        (
            'SORT vertex.name ASC' ,
            sortEdgeVariable( [ AQL::SORT => 'name' ] )
        ) ;
    }

    public function testHonorsCustomVertexAndEdgeRefs() :void
    {
        $this->assertSame
        (
            'SORT v.name ASC' ,
            sortEdgeVariable( 'name' , 'v' , 'e' )
        ) ;

        $this->assertSame
        (
            'SORT e.created DESC' ,
            sortEdgeVariable( null , 'v' , 'e' )
        ) ;
    }

    public function testHonorsCustomDefaultProperty() :void
    {
        $this->assertSame
        (
            'SORT edge.modified DESC' ,
            sortEdgeVariable( null , AQL::VERTEX , AQL::EDGE , 'modified' )
        ) ;
    }

    public function testAPropertyOnTheEdge() :void
    {
        $this->assertSame( 'SORT edge.rank ASC' , sortEdgeVariable( [ AQL::SORT => [ 'rank' => Scope::EDGE ] ] ) ) ;
    }

    public function testAPropertyOnTheVertexByItsScope() :void
    {
        $this->assertSame( 'SORT vertex.rank ASC' , sortEdgeVariable( [ AQL::SORT => [ 'rank' => Scope::VERTEX ] ] ) ) ;
    }

    public function testTheEdgeOfAqlIsTheEdgeOfScope() :void
    {
        $this->assertSame( 'SORT edge.rank ASC' , sortEdgeVariable( [ AQL::SORT => [ 'rank' => AQL::EDGE ] ] ) ) ;
    }

    public function testSeveralPropertiesOnTheEdge() :void
    {
        $this->assertSame
        (
            'SORT edge.rank ASC, edge.created ASC' ,
            sortEdgeVariable( [ AQL::SORT => [ 'rank' => Scope::EDGE , 'created' => Scope::EDGE ] ] )
        ) ;
    }

    public function testTheEdgeThenTheVertexInTheOrderWritten() :void
    {
        $this->assertSame
        (
            'SORT edge.rank ASC, vertex.name ASC' ,
            sortEdgeVariable( [ AQL::SORT => [ 'rank' => Scope::EDGE , 'name' ] ] )
        ) ;

        $this->assertSame
        (
            'SORT vertex.name ASC, edge.rank ASC' ,
            sortEdgeVariable( [ AQL::SORT => [ 'name' , 'rank' => Scope::EDGE ] ] )
        ) ;
    }

    public function testOneOrderForEveryProperty() :void
    {
        $this->assertSame
        (
            'SORT edge.rank DESC, vertex.name DESC' ,
            sortEdgeVariable( [ AQL::SORT => [ 'rank' => Scope::EDGE , 'name' ] , AQL::ORDER => Order::DESC ] )
        ) ;
    }

    public function testAListStaysOnTheVertex() :void
    {
        $this->assertSame( 'SORT vertex.rank ASC, vertex.name ASC' , sortEdgeVariable( [ AQL::SORT => [ 'rank' , 'name' ] ] ) ) ;
    }

    public function testANestedPropertyOnTheEdge() :void
    {
        $this->assertSame( 'SORT edge.meta.rank ASC' , sortEdgeVariable( [ AQL::SORT => [ 'meta.rank' => Scope::EDGE ] ] ) ) ;
    }

    public function testTheCustomEdgeRefCarriesTheEdgeProperties() :void
    {
        $this->assertSame
        (
            'SORT e_friends.rank ASC, v_friends.name ASC' ,
            sortEdgeVariable( [ AQL::SORT => [ 'rank' => Scope::EDGE , 'name' ] ] , 'v_friends' , 'e_friends' )
        ) ;
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function unreadableSorts() :array
    {
        return
        [
            'an empty list'          => [ [] ] ,
            'an empty name'          => [ '' ] ,
            'an unsafe name'         => [ 'rank || 1==1' ] ,
            'a dashed name'          => [ [ 'my-rank' => Scope::EDGE ] ] ,
            'a name not a string'    => [ [ 42 ] ] ,
            'an unknown scope'       => [ [ 'rank' => 'edges' ] ] ,
            'a scope not a string'   => [ [ 'rank' => true ] ] ,
            'a sort not a name'      => [ 42 ] ,
        ] ;
    }

    #[DataProvider( 'unreadableSorts' )]
    public function testAnUnreadableSortIsRefused( mixed $sort ) :void
    {
        $this->expectException( ValidationException::class ) ;

        sortEdgeVariable( [ AQL::SORT => $sort ] ) ;
    }
}
