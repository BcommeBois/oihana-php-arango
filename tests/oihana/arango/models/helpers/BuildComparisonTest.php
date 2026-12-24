<?php

namespace tests\oihana\arango\models\helpers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\buildComparison;

/**
 * The comparison of a filter or a facet : a maximum leaves the missing values out, everything else is written as it is.
 */
class BuildComparisonTest extends TestCase
{
    /**
     * `> null`, the spelling an index reads as the start of the range, and between parentheses, so that it can be joined to
     * another condition.
     */
    #[DataProvider( 'maximums' )]
    public function testAMaximumAsksForAValue( string $comparator , string $expected ) :void
    {
        $this->assertSame( $expected , buildComparison( 'doc.width' , $comparator , '@v' ) ) ;
    }

    public static function maximums() :array
    {
        return
        [
            '<'  => [ '<'  , '(doc.width > null && doc.width < @v)'  ] ,
            '<=' => [ '<=' , '(doc.width > null && doc.width <= @v)' ] ,
        ] ;
    }

    #[DataProvider( 'others' )]
    public function testAnyOtherComparatorIsWrittenAsItIs( string $comparator ) :void
    {
        $this->assertSame( 'doc.width ' . $comparator . ' @v' , buildComparison( 'doc.width' , $comparator , '@v' ) ) ;
    }

    public static function others() :array
    {
        $comparators = [ '==' , '!=' , '>' , '>=' , 'IN' , 'NOT IN' , 'LIKE' , 'NOT LIKE' , '=~' , '!~' , 'ANY >' , 'ANY ==' ] ;

        return array_combine( $comparators , array_map( static fn( string $comparator ) :array => [ $comparator ] , $comparators ) ) ;
    }

    /**
     * What an `alt` makes of a missing value is a value : the condition bears on the expression, not on the attribute.
     */
    public function testTheConditionBearsOnTheExpressionCompared() :void
    {
        $this->assertSame
        (
            '(NOT_NULL(doc.width,@d) > null && NOT_NULL(doc.width,@d) <= @v)' ,
            buildComparison( 'NOT_NULL(doc.width,@d)' , '<=' , '@v' )
        ) ;
    }

    /**
     * A comparison that starts and ends with a parenthesis is not between them.
     */
    public function testTheConditionIsAlwaysBetweenParentheses() :void
    {
        $this->assertSame
        (
            '((doc.a ? 1 : 2) > null && (doc.a ? 1 : 2) <= ABS(@v))' ,
            buildComparison( '(doc.a ? 1 : 2)' , '<=' , 'ABS(@v)' )
        ) ;
    }
}
