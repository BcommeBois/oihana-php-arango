<?php

namespace tests\oihana\arango\models\helpers\permissions;

use PHPUnit\Framework\Attributes\DataProvider;

use PHPUnit\Framework\TestCase;

use function oihana\arango\db\helpers\requestAlt;
use function oihana\arango\db\helpers\trustedAlt;
use function oihana\arango\models\helpers\permissions\alteredRead;

/**
 * Coverage for {@see alteredRead()} — what a chain reads of the attribute it is applied to.
 */
final class AlteredReadTest extends TestCase
{
    /**
     * @return array<string,array{0:mixed,1:array{0:string,1:bool}}> The chain, and what it reads.
     */
    public static function chains() :array
    {
        return
        [
            'no chain'                        => [ null                                                 , [ 'offers'       , true  ] ] ,
            'a size'                          => [ 'length'                                             , [ 'offers'       , false ] ] ,
            'a count, then a rounding'        => [ [ 'count' , 'abs' ]                                  , [ 'offers'       , false ] ] ,
            'a text'                          => [ 'jsonStringify'                                      , [ 'offers'       , true  ] ] ,
            'the size of a text'              => [ [ 'jsonStringify' , 'length' ]                       , [ 'offers'       , true  ] ] ,
            'one field'                       => [ [ 'pluck' , 'price' ]                                , [ 'offers.price' , true  ] ] ,
            'one field, then the biggest'     => [ [ [ 'pluck' , 'price' ] , 'max' ]                    , [ 'offers.price' , true  ] ] ,
            'one field, once turned around'   => [ [ 'reverse' , [ 'pluck' , 'price' ] ]                , [ 'offers'       , true  ] ] ,
            'a field that is none'            => [ [ [ 'pluck' ] ]                                      , [ 'offers'       , true  ] ] ,
            'an empty chain'                  => [ []                                                   , [ 'offers'       , true  ] ] ,
            'the side of the key'             => [ [ 'key' => 'length' , 'val' => 'lower' ]             , [ 'offers'       , false ] ] ,
            'the side of the value only'      => [ [ 'val' => 'length' ]                                , [ 'offers'       , true  ] ] ,
        ] ;
    }

    #[DataProvider( 'chains' )]
    public function testReadsTheFirstFunction( mixed $chain , array $expected ) :void
    {
        $this->assertSame( $expected , alteredRead( 'offers' , $chain ) ) ;
        $this->assertSame( $expected , alteredRead( 'offers' , requestAlt( $chain ) ) ) ;
        $this->assertSame( $expected , alteredRead( 'offers' , requestAlt( trustedAlt( $chain ) ) ) ) ;
    }
}
