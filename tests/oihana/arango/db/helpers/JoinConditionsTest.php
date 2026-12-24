<?php

namespace tests\oihana\arango\db\helpers;

use oihana\arango\db\enums\Logic;

use PHPUnit\Framework\TestCase;

use function oihana\arango\db\helpers\joinConditions;

class JoinConditionsTest extends TestCase
{
    public function testJoinsWithAnAndByDefault() :void
    {
        $this->assertSame( 'a && b' , joinConditions( [ 'a' , 'b' ] ) ) ;
        $this->assertSame( 'a || b' , joinConditions( [ 'a' , 'b' ] , Logic::OR ) ) ;
        $this->assertSame( '(a && b)' , joinConditions( [ 'a' , 'b' ] , useParentheses : true ) ) ;
    }

    public function testKeepsEachConditionWhole() :void
    {
        $this->assertSame( 'a && (b || c)'     , joinConditions( [ 'a' , 'b || c' ] ) ) ;
        $this->assertSame( 'a && (b || c)'     , joinConditions( [ 'a' , '(b || c)' ] ) ) ;
        $this->assertSame( 'a || (b ? c : d)'  , joinConditions( [ 'a' , 'b ? c : d' ] , Logic::OR ) ) ;
        $this->assertSame( '(a && (b || c))'   , joinConditions( [ 'a' , 'b || c' ] , useParentheses : true ) ) ;
    }

    public function testALoneConditionIsWrittenAsItIs() :void
    {
        $this->assertSame( 'a || b' , joinConditions( [ 'a || b' ] ) ) ;
        $this->assertSame( 'a || b' , joinConditions( [ null , 'a || b' , '' ] ) ) ;
    }

    public function testNothingToJoinGivesNull() :void
    {
        $this->assertNull( joinConditions( [] ) ) ;
        $this->assertNull( joinConditions( [ null , '' , ' ' ] ) ) ;
    }
}
