<?php

namespace tests\oihana\arango\models\helpers\facets ;

use PHPUnit\Framework\TestCase ;

use function oihana\arango\models\helpers\facets\unreadableFacet ;

/**
 * Coverage for {@see unreadableFacet()} — the refusal of a declared facet whose value cannot be read.
 */
final class UnreadableFacetTest extends TestCase
{
    public function testTheRefusalNamesTheFacetAndWhatItExpects() :void
    {
        $error = unreadableFacet( 'price' , 'a value is expected' ) ;

        $this->assertSame( 'The facet "price" cannot be read : a value is expected.' , $error->getMessage() ) ;
        $this->assertSame( 400 , $error->getCode() ) ;
    }
}
