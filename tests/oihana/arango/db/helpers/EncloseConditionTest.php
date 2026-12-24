<?php

namespace tests\oihana\arango\db\helpers;

use oihana\arango\db\enums\Logic;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\db\helpers\encloseCondition;

class EncloseConditionTest extends TestCase
{
    /**
     * @return array<string,array{0:string,1:string}> The condition, and what it becomes next to others joined by `&&`.
     */
    public static function conditions() :array
    {
        return
        [
            'an "or"'                         => [ 'doc.x == 1 || doc.y == 1'                 , '(doc.x == 1 || doc.y == 1)'                 ] ,
            'an "or" in words'                => [ 'doc.x == 1 OR doc.y == 1'                 , '(doc.x == 1 OR doc.y == 1)'                 ] ,
            'an "or" in lower case'           => [ 'doc.x == 1 or doc.y == 1'                 , '(doc.x == 1 or doc.y == 1)'                 ] ,
            'an "or" without spaces'          => [ 'doc.x||doc.y'                             , '(doc.x||doc.y)'                             ] ,
            'an "or" on several lines'        => [ "doc.x == 1\nOR\ndoc.y == 1"               , "(doc.x == 1\nOR\ndoc.y == 1)"               ] ,
            'a choice'                        => [ 'doc.x == 1 ? doc.y : doc.z'               , '(doc.x == 1 ? doc.y : doc.z)'               ] ,
            'a default value'                 => [ 'doc.x ?: doc.y'                           , '(doc.x ?: doc.y)'                           ] ,
            'two pairs of parentheses'        => [ '(doc.x == 1) || (doc.y == 1)'             , '((doc.x == 1) || (doc.y == 1))'             ] ,
            'an "or" after a text'            => [ 'doc.x == "a" || doc.y == "b"'             , '(doc.x == "a" || doc.y == "b")'             ] ,
            'an "or" after an escaped quote'  => [ 'doc.x == "a\\"" || doc.y == "b"'          , '(doc.x == "a\\"" || doc.y == "b")'          ] ,

            'no "or"'                         => [ 'doc.x == 1'                               , 'doc.x == 1'                                 ] ,
            'an "and"'                        => [ 'doc.x == 1 && doc.y == 1'                 , 'doc.x == 1 && doc.y == 1'                   ] ,
            'already between parentheses'     => [ '(doc.x == 1 || doc.y == 1)'               , '(doc.x == 1 || doc.y == 1)'                 ] ,
            'an "or" in a call'               => [ 'LENGTH( doc.x || [] ) > 0'                , 'LENGTH( doc.x || [] ) > 0'                  ] ,
            'an "or" in nested parentheses'   => [ '((doc.x || doc.y) && (doc.z)) && doc.t'   , '((doc.x || doc.y) && (doc.z)) && doc.t'     ] ,
            'an "or" in brackets'             => [ 'doc.t[* FILTER CURRENT.a || CURRENT.b]'   , 'doc.t[* FILTER CURRENT.a || CURRENT.b]'     ] ,
            'the question mark of an array'   => [ 'doc.t[? FILTER CURRENT == 1]'             , 'doc.t[? FILTER CURRENT == 1]'               ] ,
            'an "or" in a text'               => [ 'doc.x == "a || b"'                        , 'doc.x == "a || b"'                          ] ,
            'an "or" in a simple quoted text' => [ "doc.x == 'this or that ?'"                , "doc.x == 'this or that ?'"                  ] ,
            'a parenthesis in a text'         => [ '(doc.x == ")" || doc.y)'                  , '(doc.x == ")" || doc.y)'                    ] ,
            'an attribute named "or"'         => [ 'doc.`or` == 1'                            , 'doc.`or` == 1'                              ] ,
            'a word that holds "or"'          => [ 'doc.color == @order'                      , 'doc.color == @order'                        ] ,
        ] ;
    }

    #[DataProvider( 'conditions' )]
    public function testKeepsAConditionWholeNextToOthers( string $condition , string $expected ) :void
    {
        $this->assertSame( $expected , encloseCondition( $condition ) ) ;
    }

    public function testNextToAnOrOnlyAChoiceNeedsParentheses() :void
    {
        $this->assertSame( 'doc.x || doc.y'       , encloseCondition( 'doc.x || doc.y'     , Logic::OR ) ) ;
        $this->assertSame( '(doc.x ? doc.y : 0)'  , encloseCondition( 'doc.x ? doc.y : 0'  , Logic::OR ) ) ;
        $this->assertSame( 'doc.x == 1'           , encloseCondition( 'doc.x == 1'         , Logic::OR ) ) ;
    }

    public function testReadsALongConditionWithoutGivingUp() :void
    {
        $long = 'doc.x == "' . str_repeat( 'a' , 200_000 ) . '"' ;

        $this->assertSame( $long , encloseCondition( $long ) ) ;
        $this->assertSame( "($long || doc.y)" , encloseCondition( "$long || doc.y" ) ) ;
    }
}
