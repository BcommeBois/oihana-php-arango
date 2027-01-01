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

    /**
     * A part of a list is tested as it is written ; the stored list, tested first, is the one an index serves.
     */
    public function testAPartOfAList() :void
    {
        $this->assertSame( '(@a IN doc.tags && NOOPT(@a IN PART))' , listLookup( [ '@a' ] , 'PART' , 'doc.tags' ) ) ;
        $this->assertSame
        (
            '((@a IN doc.tags || @b IN doc.tags) && NOOPT((@a IN PART || @b IN PART)))' ,
            listLookup( [ '@a' , '@b' ] , 'PART' , 'doc.tags' )
        ) ;
        $this->assertSame( 'false' , listLookup( [] , 'PART' , 'doc.tags' ) ) ;
    }

    public function testNoValueNamesNoDocument() :void
    {
        $this->assertSame( 'false' , listLookup( [] , 'doc.tags' ) ) ;
    }
}
