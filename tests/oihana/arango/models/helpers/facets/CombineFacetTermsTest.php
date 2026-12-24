<?php

namespace tests\oihana\arango\models\helpers\facets ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\arango\models\helpers\facets\combineFacetTerms ;

/**
 * Coverage for {@see combineFacetTerms()} — one of the wanted values, and none of the excluded ones.
 */
final class CombineFacetTermsTest extends TestCase
{
    /**
     * @return array<string, array{array<int, string>, array<int, string>, string}>
     */
    public static function terms() :array
    {
        return
        [
            'nothing'         => [ []            , []              , ''                       ] ,
            'one wanted'      => [ [ 'a' ]       , []              , '(a)'                    ] ,
            'two wanted'      => [ [ 'a' , 'b' ] , []              , '(a || b)'               ] ,
            'one excluded'    => [ []            , [ '!c' ]        , '(!c)'                   ] ,
            'two excluded'    => [ []            , [ '!c' , '!d' ] , '(!c && !d)'             ] ,
            'one and one'     => [ [ 'a' ]       , [ '!c' ]        , '(a && !c)'              ] ,
            'several of each' => [ [ 'a' , 'b' ] , [ '!c' , '!d' ] , '((a || b) && !c && !d)' ] ,

            // Terms that carry their own parentheses still need a pair around them all.
            'one wrapped'         => [ [ '(a)' ]         , []               , '(a)'                      ] ,
            'two wrapped'         => [ [ '(a)' , '(b)' ] , []               , '((a) || (b))'             ] ,
            'two excluded, same'  => [ []                , [ '(c)' , '(d)' ] , '((c) && (d))'            ] ,
            'wrapped of each'     => [ [ '(a)' , '(b)' ] , [ '(c)' ]        , '(((a) || (b)) && (c))'    ] ,
        ] ;
    }

    /**
     * @param array<int, string> $wanted
     * @param array<int, string> $excluded
     */
    #[DataProvider( 'terms' )]
    public function testCombines( array $wanted , array $excluded , string $expected ) :void
    {
        $this->assertSame( $expected , combineFacetTerms( $wanted , $excluded ) ) ;
    }
}
