<?php

namespace tests\oihana\arango\db\helpers ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\arango\db\helpers\escapeLike ;

/**
 * The characters `LIKE` reads as wildcards are ordinary once escaped, and the escape character itself comes first.
 */
final class EscapeLikeTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function texts() :array
    {
        return
        [
            'an ordinary text'     => [ 'wood'  , 'wood'      ] ,
            'an empty text'        => [ ''      , ''          ] ,
            'any characters'       => [ '100%'  , '100\\%'    ] ,
            'one character'        => [ 'a_b'   , 'a\\_b'     ] ,
            'the escape character' => [ 'a\\b'  , 'a\\\\b'    ] ,
            'an escaped wildcard'  => [ 'a\\_b' , 'a\\\\\\_b' ] ,
        ] ;
    }

    #[DataProvider( 'texts' )]
    public function testItEscapesTheWildcards( string $text , string $expected ) :void
    {
        $this->assertSame( $expected , escapeLike( $text ) ) ;
    }
}
