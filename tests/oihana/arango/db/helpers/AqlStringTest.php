<?php

namespace tests\oihana\arango\db\helpers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\db\helpers\aqlString;

/**
 * A text written in AQL, once.
 */
class AqlStringTest extends TestCase
{
    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function texts() :array
    {
        return
        [
            'a text'               => [ 'hello'           , "'hello'"                   ] ,
            'an empty text'        => [ ''                , "''"                        ] ,
            'an apostrophe'        => [ "it's"            , "'it\\'s'"                  ] ,
            'a backslash'          => [ 'C:\\new'         , "'C:\\\\new'"               ] ,
            'a reference'          => [ 'doc.name'        , "'doc.name'"                ] ,
            'a number'             => [ '123'             , "'123'"                     ] ,
            'already written'      => [ "'hello'"         , "'hello'"                   ] ,
            'two texts'            => [ "'one' and 'two'" , "'\\'one\\' and \\'two\\''" ] ,
        ] ;
    }

    #[DataProvider( 'texts' )]
    public function testATextIsWrittenOnce( string $value , string $expected ) :void
    {
        $this->assertSame( $expected , aqlString( $value ) ) ;
    }
}
