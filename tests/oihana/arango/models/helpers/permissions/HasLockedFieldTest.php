<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\hasLockedField;

/**
 * Coverage for {@see hasLockedField()} — a lock is found at any depth, and only for a caller it refuses.
 */
final class HasLockedFieldTest extends TestCase
{
    private const array DENIED = [ Arango::AUTHORIZER => 'is_array' ] ;

    public function testFindsALockAtAnyDepth() :void
    {
        $city = [ 'city' => [ Field::REQUIRES => 'geo:read' ] ] ;

        $this->assertTrue( hasLockedField( [ [ 'zip' => [] ] , $city ]                                               , self::DENIED ) ) ;
        $this->assertTrue( hasLockedField( [ [ 'place' => [ Field::FIELDS => [ 'home' => [ Field::FIELDS => $city ] ] ] ] ] , self::DENIED ) ) ;
    }

    public function testNothingIsLockedWithoutARefusal() :void
    {
        $maps = [ [ 'zip' => [] , 'name' => true , 'city' => [ Field::REQUIRES => 'geo:read' ] ] ] ;

        $this->assertFalse( hasLockedField( $maps ) ) ;
        $this->assertFalse( hasLockedField( $maps , [ Arango::AUTHORIZER => static fn( string $subject ) :bool => $subject === 'geo:read' ] ) ) ;
        $this->assertFalse( hasLockedField( [ [ 'zip' => [] , 'name' => true ] ] , self::DENIED ) ) ;
        $this->assertFalse( hasLockedField( [] , self::DENIED ) ) ;
    }
}
