<?php

namespace tests\oihana\arango\db\operations;

use PHPUnit\Framework\TestCase;

use oihana\arango\db\enums\Logic;

use function oihana\arango\db\operations\aqlFilter;

class AqlFilterTest extends TestCase
{
    public function testFilterReturnsNullWhenConditionsIsNull(): void
    {
        $this->assertNull( aqlFilter() ) ;
    }

    public function testFilterReturnsNullWhenConditionsIsEmptyArray(): void
    {
        $this->assertNull(aqlFilter([]));
    }

    public function testFilterWithStringCondition(): void
    {
        $result = aqlFilter('age > 18' ) ;
        $this->assertSame('FILTER age > 18' , $result ) ;
    }

    public function testFilterWithSingleArrayCondition(): void
    {
        $result = aqlFilter(['age > 18']);
        $this->assertSame('FILTER age > 18', $result);
    }

    public function testFilterWithMultipleArrayConditionsUsingDefaultAnd(): void
    {
        $conditions = ['age > 18', 'status == "active"'];
        $expected   = 'FILTER age > 18 && status == "active"';

        $result = aqlFilter( $conditions ) ; // , Logic::AND
        $this->assertSame($expected, $result);
    }

    public function testFilterWithMultipleArrayConditionsUsingOr(): void
    {
        $conditions = ['age < 18', 'country == "FR"'];
        $expected   = 'FILTER age < 18 || country == "FR"';

        $result = aqlFilter($conditions, Logic::OR ) ;
        $this->assertSame($expected, $result);
    }

    public function testFilterIgnoresEmptyAndNullConditions(): void
    {
        $conditions = ['age > 18', null, '', 'status == "active"'];
        $expected   = 'FILTER age > 18 && status == "active"';

        $result = aqlFilter($conditions);
        $this->assertSame($expected, $result);
    }

    public function testFilterReturnsNullIfAllConditionsAreEmpty(): void
    {
        $conditions = ['', null, ' '];
        $filter = aqlFilter($conditions) ;

        $this->assertNull( $filter );
    }

    /**
     * `&&` binds tighter than `||` : without parentheses, a condition that holds an "or" let the others go.
     */
    public function testAConditionThatHoldsAnOrIsKeptWholeAmongOthers(): void
    {
        $this->assertSame
        (
            'FILTER doc._key == @key && (doc.x == 1 || doc.y == 1)' ,
            aqlFilter( [ 'doc._key == @key' , 'doc.x == 1 || doc.y == 1' ] )
        ) ;

        $this->assertSame
        (
            'FILTER (doc.x == 1 || doc.y == 1) && doc._key == @key' ,
            aqlFilter( [ 'doc.x == 1 || doc.y == 1' , 'doc._key == @key' ] )
        ) ;

        $this->assertSame
        (
            'FILTER ((a) || (b)) && (c ? d : e)' ,
            aqlFilter( [ '(a) || (b)' , 'c ? d : e' ] )
        ) ;
    }

    public function testAConditionAlreadyBetweenParenthesesReceivesNoOthers(): void
    {
        $this->assertSame( 'FILTER a && (b || c)' , aqlFilter( [ 'a' , '(b || c)' ] ) ) ;
    }

    public function testALoneConditionIsWrittenAsItIs(): void
    {
        $this->assertSame( 'FILTER a || b' , aqlFilter( 'a || b' ) ) ;
        $this->assertSame( 'FILTER a || b' , aqlFilter( [ 'a || b' ] ) ) ;
        $this->assertSame( 'FILTER a || b' , aqlFilter( [ null , 'a || b' , '' ] ) ) ;
        $this->assertSame( 'FILTER (a || b)' , aqlFilter( [ 'a || b' ] , useParentheses : true ) ) ;
    }

    public function testConditionsJoinedByAnOrKeepTheirOwn(): void
    {
        $this->assertSame( 'FILTER a || b || c' , aqlFilter( [ 'a || b' , 'c' ] , Logic::OR ) ) ;
        $this->assertSame( 'FILTER a || (b ? c : d)' , aqlFilter( [ 'a' , 'b ? c : d' ] , Logic::OR ) ) ;
    }
}
