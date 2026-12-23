<?php

namespace tests\oihana\arango\models\helpers;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\listLookup;

/**
 * The condition « the list holds one of these values », in the spelling an index serves.
 */
class ListLookupTest extends TestCase
{
    public function testOneValue() :void
    {
        $this->assertSame( '@a IN doc.tags' , listLookup( [ '@a' ] , 'doc.tags' ) ) ;
    }

    /**
     * Between parentheses, so that it can be joined to another condition.
     */
    public function testSeveralValues() :void
    {
        $this->assertSame( '(@a IN doc.tags || @b IN doc.tags)' , listLookup( [ '@a' , '@b' ] , 'doc.tags' ) ) ;
    }

    public function testNoValueNamesNoDocument() :void
    {
        $this->assertSame( 'false' , listLookup( [] , 'doc.tags' ) ) ;
    }
}
