<?php

namespace tests\oihana\arango\db\helpers ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\arango\db\helpers\accentPattern ;

/**
 * A text is found with or without its accents, and every other character is searched as it is written.
 *
 * The patterns are compared by PHP here, and by the server in `SimpleSearchIntegrationTest`.
 */
final class AccentPatternTest extends TestCase
{
    /**
     * @param string $search What is typed.
     * @param string $text   What is stored.
     *
     * @return bool
     */
    private function finds( string $search , string $text ) :bool
    {
        return preg_match( '~' . str_replace( '~' , '\~' , accentPattern( $search ) ) . '~iu' , $text ) === 1 ;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function found() :array
    {
        return
        [
            'without the accent'          => [ 'chene'             , 'Chêne massif'      ] ,
            'with an accent too many'     => [ 'chêne'             , 'CHENE MASSIF'      ] ,
            'in capitals'                 => [ 'ÉTUVÉ'             , 'Hêtre étuvé'       ] ,
            'a part of a word'            => [ 'tuve'              , 'Hêtre étuvé'       ] ,
            'a cedilla and a tilde'       => [ 'facon espana'      , 'Façon España'      ] ,
            'two letters for one'         => [ 'boeuf'             , 'Bœuf'              ] ,
            'one letter for two'          => [ 'bœuf'              , 'BOEUF'             ] ,
            'two joined pairs in a row'   => [ 'paraoesophagien'   , 'Paraœsophagien'    ] ,
            'the same, as it is written'  => [ 'paraœsophagien'    , 'Paraœsophagien'    ] ,
            'the same, letter by letter'  => [ 'paraœsophagien'    , 'Paraoesophagien'   ] ,
            'a sharp s'                   => [ 'strasse'           , 'Straße'            ] ,
            'an accent stored apart'      => [ 'ete'               , "E\u{301}te\u{301}" ] ,
            'an accent typed apart'       => [ "e\u{301}te\u{301}" , 'Été'               ] ,
            'a dotted capital'            => [ 'İzmir'             , 'Izmir'             ] ,
            'another alphabet'            => [ 'чай'               , 'Чай'               ] ,
            'another alphabet with marks' => [ 'हिन्दी'                , 'हिन्दी'                ] ,
            'a code'                      => [ 'c16:b-x_y'         , 'C16:B-x_y'         ] ,
            'signs'                       => [ '\\^$.|?*+()[]{}/#' , 'a\\^$.|?*+()[]{}/#b' ] ,
        ] ;
    }

    #[DataProvider( 'found' )]
    public function testItFindsTheTextWhateverItsAccents( string $search , string $text ) :void
    {
        $this->assertTrue( $this->finds( $search , $text ) ) ;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function notFound() :array
    {
        return
        [
            'another letter'              => [ 'chine' , 'Chêne' ] ,
            'a point is a point'          => [ 'a.b'   , 'axb'   ] ,
            'a star is a star'            => [ 'ab*'   , 'abbb'  ] ,
            'a class is no class'         => [ '[ab]'  , 'a'     ] ,
            'an alternative is no choice' => [ 'a|b'   , 'a'     ] ,
            'one of the two letters'      => [ 'oe'    , 'o'     ] ,
        ] ;
    }

    #[DataProvider( 'notFound' )]
    public function testItFindsNothingElse( string $search , string $text ) :void
    {
        $this->assertFalse( $this->finds( $search , $text ) ) ;
    }

    public function testAnEmptyTextGivesAnEmptyPattern() :void
    {
        $this->assertSame( '' , accentPattern( '' ) ) ;
    }
}
