<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\isReadAuthorized;

/**
 * Coverage for {@see isReadAuthorized()} — the one check of the parameters of a read.
 */
final class IsReadAuthorizedTest extends TestCase
{
    private const array DENIED = [ Arango::AUTHORIZER => 'is_array' ] ;

    private const array LOCK = [ Field::REQUIRES => 'staff:private' ] ;

    public function testALockIsFoundInEveryProjection() :void
    {
        $projections = [ [ 'name' => [] ] , [ 'name' => [] , 'wage' => [ Field::NAME => 'salary' , ...self::LOCK ] ] ] ;

        $this->assertFalse( isReadAuthorized( 'salary' , $projections , self::DENIED ) ) ;
        $this->assertTrue ( isReadAuthorized( 'name'   , $projections , self::DENIED ) ) ;
        $this->assertTrue ( isReadAuthorized( 'other'  , $projections , self::DENIED ) ) ;
        $this->assertTrue ( isReadAuthorized( 'salary' , [] , self::DENIED ) ) ;
    }

    public function testTheMarkersOfAListAndTheQuotesAreLeftOut() :void
    {
        $projections = [ [ 'offers' => [ Field::FILTER => Filter::MAP , Field::FIELDS => [ 'price' => self::LOCK ] ] , 'code' => [ Field::NAME => '`my-code`' , ...self::LOCK ] ] ] ;

        $this->assertFalse( isReadAuthorized( 'offers[*].price' , $projections , self::DENIED ) ) ;
        $this->assertFalse( isReadAuthorized( 'offers[0].price' , $projections , self::DENIED ) ) ;
        $this->assertFalse( isReadAuthorized( 'my-code'         , $projections , self::DENIED ) ) ;
        $this->assertTrue ( isReadAuthorized( 'offers[*].label' , $projections , self::DENIED ) ) ;
    }

    public function testAValueIsRefusedForWhatItHoldsButNotItsPresence() :void
    {
        $projections = [ [ 'address' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'zip' => [] , 'city' => self::LOCK ] ] ] ] ;

        $this->assertFalse( isReadAuthorized( 'address' , $projections , self::DENIED ) ) ;
        $this->assertTrue ( isReadAuthorized( 'address' , $projections , self::DENIED , whole : false ) ) ;
    }

    public function testAWrapperRefusedHoldsItsFields() :void
    {
        $projections = [ [ 'private' => [ Field::FILTER => Filter::WRAP , Field::FIELDS => [ 'code' => [] ] , ...self::LOCK ] ] ] ;

        $this->assertFalse( isReadAuthorized( 'code' , $projections , self::DENIED ) ) ;
    }

    public function testNothingIsGatedWithoutAnAuthorizer() :void
    {
        $this->assertTrue( isReadAuthorized( 'salary' , [ [ 'salary' => self::LOCK ] ] ) ) ;
    }
}
