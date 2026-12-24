<?php

namespace tests\oihana\arango\models\helpers\facets;

use oihana\arango\models\enums\Facet;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\facets\facetRead;

/**
 * Coverage for {@see facetRead()} — the attribute a facet reads, whatever its name.
 */
final class FacetReadTest extends TestCase
{
    public function testReadsThePropertyOrTheNameOfTheFacet() :void
    {
        $this->assertSame( [ 'salary' , true ] , facetRead( 'salary' , [] ) ) ;
        $this->assertSame( [ 'salary' , true ] , facetRead( 'pay'    , [ Facet::PROPERTY => 'salary' ] ) ) ;
        $this->assertSame( [ 'tags'   , true ] , facetRead( 'labels' , [ Facet::TYPE => Facet::IN   , Facet::PROPERTY => 'tags' ] ) ) ;
        $this->assertSame( [ 'boss'   , true ] , facetRead( 'lead'   , [ Facet::TYPE => Facet::JOIN , Facet::PROPERTY => 'boss' ] ) ) ;
    }

    public function testAnEdgeAndAListOfObjectsReadNoValue() :void
    {
        foreach ( [ Facet::ARRAY_COMPLEX , Facet::EDGE , Facet::EDGE_AGGREGATE , Facet::EDGE_COMPLEX ] as $type )
        {
            $this->assertSame( [ 'offers' , false ] , facetRead( 'offers' , [ Facet::TYPE => $type , Facet::PROPERTY => 'price' ] ) , $type ) ;
        }
    }

    public function testAChainIsFollowed() :void
    {
        $this->assertSame( [ 'offers' , false ] , facetRead( 'size' , [ Facet::PROPERTY => 'offers' ] , 'length' ) ) ;
    }

    /**
     * What its function reads cannot be known : the name of a computed facet stands for it, whatever the chain.
     */
    public function testAComputedFacetReadsItsName() :void
    {
        $facet = [ Facet::EXPRESSION => fn() :string => 'doc.salary' ] ;

        $this->assertSame( [ 'state' , true ] , facetRead( 'state' , $facet ) ) ;
        $this->assertSame( [ 'state' , true ] , facetRead( 'state' , $facet , 'length' ) ) ;
    }
}
