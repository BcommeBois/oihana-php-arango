<?php

namespace tests\oihana\arango\models\helpers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use oihana\arango\models\enums\filters\FilterLookup;

use function oihana\arango\models\helpers\distinctLookupValues;

/**
 * The values a list may be looked up for, one by one, and the lists that are refused.
 */
class DistinctLookupValuesTest extends TestCase
{
    /**
     * @return array<string,array{0:array<array-key,mixed>,1:array<int,mixed>|null}>
     */
    public static function lists() :array
    {
        return
        [
            'an empty list'                 => [ []                        , []                        ] ,
            'distinct values'               => [ [ 'a' , 'b' ]             , [ 'a' , 'b' ]             ] ,
            'every scalar'                  => [ [ 'a' , 1 , 1.5 , false ] , [ 'a' , 1 , 1.5 , false ] ] ,
            'a value twice'                 => [ [ 'a' , 'b' , 'a' ]       , [ 'a' , 'b' ]             ] ,
            'a string and an integer'       => [ [ '1' , 1 , true ]        , [ '1' , 1 , true ]        ] ,
            'the keys of the list are lost' => [ [ 'x' => 'a' , 7 => 'b' ] , [ 'a' , 'b' ]             ] ,
            'a null'                        => [ [ 'a' , null ]            , null                      ] ,
            'a list'                        => [ [ 'a' , [ 'b' ] ]         , null                      ] ,
        ] ;
    }

    /**
     * @param array<array-key,mixed>  $values
     * @param array<int,mixed>|null   $expected
     */
    #[DataProvider( 'lists' )]
    public function testTheValuesOfAList( array $values , ?array $expected ) :void
    {
        $this->assertSame( $expected , distinctLookupValues( $values ) ) ;
    }

    /**
     * The bound counts the distinct values.
     */
    public function testAListBeyondItsBoundIsRefused() :void
    {
        $values = range( 1 , FilterLookup::MAX_VALUES ) ;

        $this->assertSame( $values , distinctLookupValues( $values ) ) ;
        $this->assertSame( $values , distinctLookupValues( [ ...$values , 1 ] ) ) ;
        $this->assertNull( distinctLookupValues( [ ...$values , 0 ] ) ) ;
    }
}
