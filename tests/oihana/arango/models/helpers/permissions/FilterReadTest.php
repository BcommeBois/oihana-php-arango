<?php

namespace tests\oihana\arango\models\helpers\permissions;


use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\filterRead;

/**
 * Coverage for {@see filterRead()} — a presence reads nothing of the value.
 */
final class FilterReadTest extends TestCase
{
    public function testAPresenceReadsNoValue() :void
    {
        $this->assertSame( [ 'address' , false ] , filterRead( 'address' , [ 'val' => null ] ) ) ;
        $this->assertSame( [ 'address' , false ] , filterRead( 'address' , [ 'op' => 'eq' , 'val' => null ] ) ) ;
        $this->assertSame( [ 'address' , false ] , filterRead( 'address' , [ 'op' => 'ne' , 'val' => null ] ) ) ;
    }

    public function testAComparisonReadsTheValue() :void
    {
        $this->assertSame( [ 'address' , true ] , filterRead( 'address' , [ 'val' => 'Paris' ] ) ) ;
        $this->assertSame( [ 'address' , true ] , filterRead( 'address' , [ 'op' => 'gt'     , 'val' => null ] ) ) ;
        $this->assertSame( [ 'address' , true ] , filterRead( 'address' , [ 'op' => 'any.eq' , 'val' => null ] ) ) ;
        $this->assertSame( [ 'salary'  , true ] , filterRead( 'salary'  , [ 'op' => 'between' , 'min' => 1 , 'max' => 2 ] ) ) ;
    }

    public function testAChainIsFollowed() :void
    {
        $this->assertSame( [ 'offers'       , false ] , filterRead( 'offers' , [ 'alt' => 'length' , 'val' => 2 ] ) ) ;
        $this->assertSame( [ 'offers.price' , true  ] , filterRead( 'offers' , [ 'alt' => [ [ 'pluck' , 'price' ] , 'max' ] , 'val' => null ] ) ) ;
    }
}
