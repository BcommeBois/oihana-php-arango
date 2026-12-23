<?php

namespace tests\oihana\arango\models\helpers\facets ;

use PHPUnit\Framework\TestCase ;

use function oihana\arango\models\helpers\facets\unknownFacet ;

/**
 * Coverage for {@see unknownFacet()} — the refusal of a facet, or of a sub-field of a facet, the model does not declare.
 */
final class UnknownFacetTest extends TestCase
{
    public function testTheRefusalNamesTheFacet() :void
    {
        $error = unknownFacet( 'tagg' ) ;

        $this->assertSame( 'The facet "tagg" is not declared.' , $error->getMessage() ) ;
        $this->assertSame( 400 , $error->getCode() ) ;
    }

    public function testTheRefusalNamesTheSubField() :void
    {
        $this->assertSame( 'The facet "author" does not accept the sub-field "rank".' , unknownFacet( 'author' , 'rank' )->getMessage() ) ;
    }
}
