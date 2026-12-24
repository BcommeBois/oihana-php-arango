<?php

namespace tests\oihana\arango\db\helpers;

use oihana\exceptions\UnsupportedOperationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use function oihana\arango\db\helpers\aqlValue;

class AqlValueTest extends TestCase
{
    /**
     * @throws UnsupportedOperationException
     */
    public function testStringEscaping()
    {
        $this->assertEquals("'hello'", aqlValue('hello'));
        $this->assertEquals("'it\\'s fine'", aqlValue("it's fine"));
        $this->assertEquals("'a\\'b\\'c'", aqlValue("a'b'c"));
        $this->assertSame( "'back\\\\slash'" , aqlValue( "back\\slash" ) ) ;
        $this->assertSame( "'ends\\\\'"      , aqlValue( "ends\\" ) ) ;
    }

    /**
     * A text that holds an apostrophe before a backslash must not close its own quotes.
     *
     * @throws UnsupportedOperationException
     */
    public function testATextNeverLeavesItsQuotes() :void
    {
        $this->assertSame( "'a\\\\\\' b'"              , aqlValue( "a\\' b"          ) ) ;
        $this->assertSame( "'\\'one\\' and \\'two\\''" , aqlValue( "'one' and 'two'" ) ) ;
        $this->assertSame( "'one'"                     , aqlValue( "'one'"           ) , 'A text already written in AQL stays as it is.' ) ;
    }

    /**
     * @throws UnsupportedOperationException
     */
    public function testAFloatKeepsItsDigits() :void
    {
        $this->assertSame( '1234567890.1234567' , aqlValue( 1234567890.1234567 ) ) ;
        $this->assertSame( '0.1'                , aqlValue( 0.1 ) ) ;
        $this->assertSame( '1.0e+25'            , aqlValue( 1e25 ) ) ;
        $this->assertSame( '12'                 , aqlValue( 12.0 ) ) ;
    }

    #[DataProvider( 'notFinite' )]
    public function testANumberAqlCannotWriteIsRefused( float $value ) :void
    {
        $this->expectException( UnsupportedOperationException::class ) ;

        aqlValue( [ 'x' => [ $value ] ] ) ;
    }

    /**
     * @return array<string,array{0:float}>
     */
    public static function notFinite() :array
    {
        return [ 'infinite' => [ INF ] , 'infinite, negative' => [ -INF ] , 'not a number' => [ NAN ] ] ;
    }

    /**
     * @throws UnsupportedOperationException
     */
    public function testRawValuesAreReturnedAsIs()
    {
        $raws = ['RAW_VAR', 'anotherOne'];
        $this->assertEquals('RAW_VAR', aqlValue('RAW_VAR', $raws));
        $this->assertEquals('anotherOne', aqlValue('anotherOne', $raws));
    }

    /**
     * @throws UnsupportedOperationException
     */
    public function testBooleans()
    {
        $this->assertEquals('true', aqlValue(true));
        $this->assertEquals('false', aqlValue(false));
    }

    /**
     * @throws UnsupportedOperationException
     */
    public function testNull()
    {
        $this->assertEquals('null', aqlValue(null));
    }

    /**
     * @throws UnsupportedOperationException
     */
    public function testNumeric()
    {
        $this->assertEquals('42'   , aqlValue(42));
        $this->assertEquals('3.14' , aqlValue(3.14));
        $this->assertEquals('-7'   , aqlValue(-7));
    }

    /**
     * @throws UnsupportedOperationException
     */
    public function testIndexedArray()
    {
        $arr = [1, 'two', true];
        $this->assertEquals("[1,'two',true]", aqlValue($arr));
    }

    /**
     * @throws UnsupportedOperationException
     */
    public function testAssociativeArray()
    {
        $arr = [
            'name' => "O'Reilly",
            'age' => 42,
            'active' => true
        ];

        $expected = "{name:'O\\'Reilly',age:42,active:true}";
        $this->assertEquals($expected, aqlValue($arr));
    }

    /**
     * @throws UnsupportedOperationException
     */
    public function testNestedArrayAndObject()
    {
        $obj = (object)
        [
            'user' => ['name' => "Alice", 'score' => 10],
            'active' => false
        ];

        $expected = "{user:{name:'Alice',score:10},active:false}";
        $this->assertEquals($expected, aqlValue($obj));
    }

    /**
     * @throws UnsupportedOperationException
     */
    public function testAQLExpressionIsReturnedAsIs()
    {
        $expr = 'CONCAT("user_", doc.id)';
        $this->assertEquals($expr, aqlValue($expr));
    }

    /**
     * @throws UnsupportedOperationException
     */
    public function testUnsupportedTypeThrowsException()
    {
        $this->expectException(UnsupportedOperationException::class);
        aqlValue(tmpfile()); // resource
    }

    /**
     * @throws UnsupportedOperationException
     */
    public function testComplexRawValuesInsideDocument()
    {
        $data = [
            '_key' => 'CONCAT("test")', // auto-detect
            'custom' => 'MY_VAR'         // requires rawValues
        ];

        $raws = ['MY_VAR'];
        $expected = "{_key:CONCAT(\"test\"),custom:MY_VAR}";
        $this->assertEquals($expected, aqlValue($data, $raws));
    }

    /**
     * A numeric string the server would refuse is quoted ; an AQL number stays raw.
     * @throws UnsupportedOperationException
     */
    public function testNumericStringsFollowTheAqlNumberGrammar()
    {
        $this->assertSame( "'007'"   , aqlValue( '007'   ) ) ;
        $this->assertSame( "'01000'" , aqlValue( '01000' ) ) ;
        $this->assertSame( "'5.'"    , aqlValue( '5.'    ) ) ;
        $this->assertSame( "{zip:'01000',n:42}" , aqlValue( [ 'zip' => '01000' , 'n' => '42' ] ) ) ;

        $this->assertSame( '123' , aqlValue( '123' ) ) ;
        $this->assertSame( '+5'  , aqlValue( '+5'  ) ) ;
        $this->assertSame( '0.5' , aqlValue( '0.5' ) ) ;
        $this->assertSame( '1e3' , aqlValue( '1e3' ) ) ;
    }
}
