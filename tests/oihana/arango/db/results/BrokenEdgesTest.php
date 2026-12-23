<?php

namespace tests\oihana\arango\db\results;

use oihana\arango\db\results\BrokenEdges;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for {@see BrokenEdges}.
 */
#[CoversClass( BrokenEdges::class )]
final class BrokenEdgesTest extends TestCase
{
    public function testNothingIsBrokenByDefault() :void
    {
        $this->assertSame( [ 'broken' => 0 , 'from' => 0 , 'to' => 0 , 'total' => 0 ] , get_object_vars( new BrokenEdges() ) ) ;
    }

    public function testTheConstantsNameTheProperties() :void
    {
        $this->assertSame
        (
            [ BrokenEdges::BROKEN => 1 , BrokenEdges::FROM => 2 , BrokenEdges::TO => 3 , BrokenEdges::TOTAL => 4 ] ,
            get_object_vars( new BrokenEdges( 1 , 2 , 3 , 4 ) )
        ) ;
    }
}
