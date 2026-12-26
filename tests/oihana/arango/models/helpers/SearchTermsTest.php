<?php

namespace tests\oihana\arango\models\helpers ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\arango\models\helpers\searchTerms ;

/**
 * The terms of a search : split on the commas, and written with both signs when they hold an apostrophe.
 */
final class SearchTermsTest extends TestCase
{
    /**
     * @return array<string, array{string, string[]}>
     */
    public static function provideTerms() :array
    {
        return
        [
            'one term'                       => [ 'oak'                  , [ 'oak'                                   ] ] ,
            'several terms'                  => [ 'oak,pine'             , [ 'oak' , 'pine'                          ] ] ,
            'the spaces are kept'            => [ ' oak , pine '         , [ ' oak ' , ' pine '                      ] ] ,
            'a blank term keeps its place'   => [ 'oak,,pine'            , [ 'oak' , '' , 'pine'                     ] ] ,
            'nothing'                        => [ ''                     , [ ''                                      ] ] ,
            'the straight sign'              => [ "l'atelier"            , [ "l'atelier" , 'l’atelier'               ] ] ,
            'the curly sign'                 => [ 'l’atelier'            , [ "l'atelier" , 'l’atelier'               ] ] ,
            'the opening quote'              => [ '‘atelier'             , [ "'atelier" , '’atelier'                 ] ] ,
            'both signs in one term'         => [ "l'atelier d’Ana"      , [ "l'atelier d'Ana" , 'l’atelier d’Ana'   ] ] ,
            'only the term that holds one'   => [ 'oak,l’atelier,pine'   , [ 'oak' , "l'atelier" , 'l’atelier' , 'pine' ] ] ,
            'the other signs are left alone' => [ '«oak» "pine" `x` 12″' , [ '«oak» "pine" `x` 12″'                  ] ] ,
        ] ;
    }

    /**
     * @param string   $search   The text of the search.
     * @param string[] $expected The terms.
     *
     * @return void
     */
    #[DataProvider( 'provideTerms' )]
    public function testTheTermsOfASearch( string $search , array $expected ) :void
    {
        $this->assertSame( $expected , searchTerms( $search ) ) ;
    }
}
