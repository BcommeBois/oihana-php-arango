<?php

namespace tests\oihana\arango\models\helpers\edges;

use PHPUnit\Framework\TestCase;

use oihana\arango\db\enums\AQL;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use function oihana\arango\db\binds\aqlBindRef;
use function oihana\arango\models\helpers\edges\resolveEdgeWhere;

/**
 * The condition an edge definition declares on its edges — `AQL::EDGE_WHERE` —, compiled
 * against the traversed edge by {@see resolveEdgeWhere()}, the one door every reader of a
 * relation goes through.
 *
 * @package tests\oihana\arango\models\helpers\edges
 * @author  Marc Alcaraz
 */
final class ResolveEdgeWhereTest extends TestCase
{
    /**
     * A bind is referenced by its name, never inlined.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testABindIsReferencedByItsName() :void
    {
        $this->assertSame
        (
            'pictures_e.slot IN @slots' ,
            resolveEdgeWhere( [ AQL::EDGE_WHERE => [ 'slot' , 'in' , aqlBindRef( 'slots' ) ] ] , 'pictures_e' )
        ) ;
    }

    /**
     * The condition is compiled against the edge reference given — never the vertex.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testTheConditionIsCompiledAgainstTheEdge() :void
    {
        $this->assertSame
        (
            "edge.slot == 'gallery'" ,
            resolveEdgeWhere( [ AQL::EDGE_WHERE => [ 'slot' , 'eq' , 'gallery' ] , AQL::WHERE => [ 'active' , 'eq' , true ] ] , 'edge' )
        ) ;
    }

    /**
     * A malformed condition fails loud, as `AQL::WHERE` does.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAMalformedConditionIsRefused() :void
    {
        $this->expectException( UnsupportedOperationException::class ) ;

        resolveEdgeWhere( [ AQL::EDGE_WHERE => [] ] , 'edge' ) ;
    }

    /**
     * An unsafe attribute name is refused.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAnUnsafeAttributeNameIsRefused() :void
    {
        $this->expectException( ValidationException::class ) ;

        resolveEdgeWhere( [ AQL::EDGE_WHERE => [ 'slot) || true || (x' , 'eq' , 'cover' ] ] , 'edge' ) ;
    }

    /**
     * Without the key — or with a null —, nothing is compiled.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testWithoutTheKeyNothingIsCompiled() :void
    {
        $this->assertNull( resolveEdgeWhere( [] , 'edge' ) ) ;
        $this->assertNull( resolveEdgeWhere( [ AQL::EDGE_WHERE => null ] , 'edge' ) ) ;
        $this->assertNull( resolveEdgeWhere( [ AQL::WHERE => [ 'active' , 'eq' , true ] ] , 'edge' ) ) ;
    }
}
