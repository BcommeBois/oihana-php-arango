<?php

namespace tests\oihana\arango\models\helpers\edges;

use PHPUnit\Framework\TestCase;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;

use tests\oihana\arango\models\traits\edges\mocks\MockEdges;

use function oihana\arango\models\helpers\edges\buildEdgeCountVariable;
use function oihana\arango\models\helpers\edges\buildEdgeGroupExpression;
use function oihana\arango\models\helpers\edges\filterVertexExists;

/**
 * The filter that leaves out the vertices that are gone — {@see filterVertexExists()} — and the start of the traversal
 * the count and the grouped dimension share with the list.
 *
 * @package tests\oihana\arango\models\helpers\edges
 * @author  Marc Alcaraz
 */
final class FilterVertexExistsTest extends TestCase
{
    public function testItIsAFilterOfItsOwn() :void
    {
        $this->assertSame( 'FILTER vertex != null'  , filterVertexExists( AQL::VERTEX ) ) ;
        $this->assertSame( 'FILTER roles_v != null' , filterVertexExists( 'roles_v'   ) ) ;
    }

    /**
     * The condition of the definition keeps its own `FILTER`, after it.
     */
    public function testTheConditionOfTheDefinitionComesAfter() :void
    {
        $this->assertStringContainsString
        (
            'FILTER terms_v != null FILTER terms_v.active == true RETURN terms_v' ,
            buildEdgeCountVariable( 'terms' , [ AQL::MODEL => new MockEdges( 'term_narrower' ) , AQL::WHERE => [ 'active' , true ] ] )
        ) ;
    }

    public function testTheCountStartsFromTheSourceOfTheRelation() :void
    {
        $this->assertStringContainsString
        (
            'IN OUTBOUND doc.author user_has_roles' ,
            buildEdgeCountVariable( 'roles' , [ AQL::MODEL => new MockEdges( 'user_has_roles' ) , Arango::SOURCE => 'author' ] )
        ) ;
    }

    public function testTheGroupedDimensionStartsFromTheSourceOfTheRelation() :void
    {
        $this->assertStringContainsString
        (
            'IN OUTBOUND doc.author user_has_roles' ,
            buildEdgeGroupExpression( 'roles' , [ AQL::MODEL => new MockEdges( 'user_has_roles' ) , Arango::SOURCE => 'author' ] , 'name' )
        ) ;
    }
}
