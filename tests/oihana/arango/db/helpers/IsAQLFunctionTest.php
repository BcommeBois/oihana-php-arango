<?php

namespace tests\oihana\arango\db\helpers;

use PHPUnit\Framework\TestCase;
use function oihana\arango\db\helpers\isAQLFunction;

class IsAQLFunctionTest extends TestCase
{
    public function testReturnsFalseForUnknownFunctions()
    {
        $expression = 'UNKNOWN_FUNC(doc)';
        $this->assertFalse( isAQLFunction( $expression ) ) ;
    }

    public function testReturnsTrueForMultipleFunctionTypes()
    {
        $expression = 'LENGTH(doc.name)';
        $this->assertTrue( isAQLFunction( $expression ) ); // NumericFunction::isFunctionCall
    }

    public function testReturnsFalseWithCaseSensitivityProblem()
    {
        $expression = 'length(doc.name)';
        $this->assertFalse( isAQLFunction( $expression ) );
    }

    public function testReadsTheFunctionsOfEveryFamilyWithSpacesAround() :void
    {
        foreach ( [ 'APPEND([1],2)' , 'TO_NUMBER(doc.n)' , 'IS_ARRAY(doc.a)' , 'DATE_NOW()' , ' DOCUMENT ( "a/b" ) ' , 'GEO_POINT(1,2)' , 'NOT_NULL(1)' , 'ABS(-1)' , 'CONCAT("a","b")' ] as $expression )
        {
            $this->assertTrue( isAQLFunction( $expression ) , $expression ) ;
        }

        foreach ( [ '' , 'ABS' , 'ABSOLUTE(1)' , 'doc.ABS(1)' , '(ABS(1))' ] as $expression )
        {
            $this->assertFalse( isAQLFunction( $expression ) , $expression ) ;
        }
    }

    public function testKeepsNoTextInMemory() :void
    {
        isAQLFunction( 'warm up' ) ;

        $before = memory_get_usage() ;

        for ( $i = 0 ; $i < 5000 ; $i++ )
        {
            isAQLFunction( "text $i" ) ;
        }

        $this->assertLessThan( 50_000 , memory_get_usage() - $before ) ;
    }
}
