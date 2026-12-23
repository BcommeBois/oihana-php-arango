<?php

namespace tests\oihana\arango\models\helpers\facets ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\arango\models\helpers\facets\readFacetTerm ;

/**
 * Coverage for {@see readFacetTerm()} — a value of a facet, and whether the request wants it or excludes it.
 */
final class ReadFacetTermTest extends TestCase
{
    /**
     * @return array<string, array{mixed, bool, mixed, bool}>
     */
    public static function terms() :array
    {
        return
        [
            // value , numbers , expected value , excluded
            'a wanted text'                    => [ 'dev'  , false , 'dev' , false ] ,
            'an excluded text'                 => [ '-dev' , false , 'dev' , true  ] ,
            'only the first hyphen is read'    => [ '--5'  , false , '-5'  , true  ] ,
            'a lone hyphen is a text'          => [ '-'    , false , '-'   , false ] ,
            'an empty text'                    => [ ''     , false , ''    , false ] ,
            'a negative number is a value'     => [ -5     , false , -5    , false ] ,
            'a negative number that excludes'  => [ -5     , true  , 5     , true  ] ,
            'a positive number'                => [ 5      , true  , 5     , false ] ,
            'null'                             => [ null   , true  , null  , false ] ,
            'a boolean'                        => [ true   , true  , true  , false ] ,
        ] ;
    }

    #[DataProvider( 'terms' )]
    public function testReadsTheValueAndItsSide( mixed $value , bool $numbers , mixed $expected , bool $excluded ) :void
    {
        $this->assertSame( [ $expected , $excluded ] , readFacetTerm( $value , $numbers ) ) ;
    }
}
