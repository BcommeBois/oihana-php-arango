<?php

namespace tests\oihana\arango\helpers ;

use PHPUnit\Framework\Attributes\CoversFunction ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\arango\helpers\keepJsonObjects ;

/**
 * Tests for {@see keepJsonObjects()}.
 */
#[CoversFunction( 'oihana\arango\helpers\keepJsonObjects' )]
class KeepJsonObjectsTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function texts() :array
    {
        return
        [
            'an empty object'      => [ '{"a":{},"b":[]}'                      ] ,
            'an empty document'    => [ '{}'                                   ] ,
            'in a list'            => [ '{"a":[{},[],{"b":{}}]}'               ] ,
            'numbered keys'        => [ '{"a":{"0":"x","1":{"0":[]}}}'         ] ,
            'an empty key'         => [ '{"":{},"a":{"":1}}'                   ] ,
            'braces in a text'     => [ '{"a":"{}","b":["{\\"0\\":1}"]}'       ] ,
            'nothing to give back' => [ '{"a":[1,2],"b":{"c":null},"d":true}'  ] ,
        ] ;
    }

    #[DataProvider( 'texts' )]
    public function testTheTextIsWrittenAsItWasRead( string $json ) :void
    {
        $this->assertSame( $json , json_encode( keepJsonObjects( json_decode( $json , true ) , $json ) ) ) ;
    }

    public function testAChangedValueKeepsItsChange() :void
    {
        $json   = '{"a":{"b":{},"c":"x"},"d":{}}' ;
        $values = json_decode( $json , true ) ;

        $values[ 'a' ][ 'c' ] = 'masked' ;
        $values[ 'd' ]        = null ;

        $this->assertSame( '{"a":{"b":{},"c":"masked"},"d":null}' , json_encode( keepJsonObjects( $values , $json ) ) ) ;
    }

    public function testValuesWithoutSuchAnObjectAreLeftAsTheyAre() :void
    {
        $values = [ 'a' => [ 'b' => 1 ] ] ;

        $this->assertSame( $values , keepJsonObjects( $values , '{"a":{"b":1}}' ) ) ;
    }
}
