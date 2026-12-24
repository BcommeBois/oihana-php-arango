<?php

namespace tests\oihana\arango\db\helpers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\db\helpers\isAQLString;

/**
 * One text written in AQL, from its first apostrophe to its last.
 */
class IsAQLStringTest extends TestCase
{
    /**
     * @return array<string,array{0:mixed,1:bool}>
     */
    public static function values() :array
    {
        return
        [
            'a text'                        => [ "'hello'"           , true  ] ,
            'an empty text'                 => [ "''"                , true  ] ,
            'an escaped apostrophe'         => [ "'it\\'s'"          , true  ] ,
            'an escaped backslash, last'    => [ "'C:\\\\'"          , true  ] ,
            'several lines'                 => [ "'a\nb'"            , true  ] ,
            'a long text'                   => [ "'" . str_repeat( 'a' , 2_000_000 ) . "'" , true ] ,

            'no quotes'                     => [ 'hello'             , false ] ,
            'double quotes'                 => [ '"hello"'           , false ] ,
            'an apostrophe alone'           => [ "'"                 , false ] ,
            'two texts'                     => [ "'one' and 'two'"   , false ] ,
            'an apostrophe in the middle'   => [ "'it's'"            , false ] ,
            'its last apostrophe escaped'   => [ "'C:\\'"            , false ] ,
            'a line after'                  => [ "'one'\n"           , false ] ,
            'not a string'                  => [ 12                  , false ] ,
        ] ;
    }

    #[DataProvider( 'values' )]
    public function testOneTextFromItsFirstApostropheToItsLast( mixed $value , bool $expected ) :void
    {
        $this->assertSame( $expected , isAQLString( $value ) ) ;
    }
}
