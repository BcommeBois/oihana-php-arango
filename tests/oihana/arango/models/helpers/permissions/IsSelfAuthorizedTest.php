<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\isSelfAuthorized;

/**
 * Coverage for {@see isSelfAuthorized()} — the right a relation gives on its own.
 */
final class IsSelfAuthorizedTest extends TestCase
{
    public function testOneSubjectIsEnough() :void
    {
        $init = [ Arango::AUTHORIZER => static fn( string $subject ) :bool => $subject === 'people:self' ] ;

        $this->assertTrue ( isSelfAuthorized( [ Field::SELF_REQUIRES => 'people:self' ]                      , $init ) ) ;
        $this->assertTrue ( isSelfAuthorized( [ Field::SELF_REQUIRES => [ 'people:admin' , 'people:self' ] ] , $init ) ) ;
        $this->assertFalse( isSelfAuthorized( [ Field::SELF_REQUIRES => 'people:admin' ]                     , $init ) ) ;
    }

    public function testWithoutASubjectNothingIsGranted() :void
    {
        $init = [ Arango::AUTHORIZER => static fn() :bool => true ] ;

        foreach ( [ [] , [ Field::SELF_REQUIRES => null ] , [ Field::SELF_REQUIRES => [] ] , [ Field::SELF_REQUIRES => [ 42 , null ] ] , [ Field::REQUIRES => 'people:self' ] ] as $definition )
        {
            $this->assertFalse( isSelfAuthorized( $definition , $init ) ) ;
        }
    }

    public function testWithoutAnAuthorizerADeclaredRightIsHeld() :void
    {
        $this->assertTrue( isSelfAuthorized( [ Field::SELF_REQUIRES => 'people:self' ] ) ) ;
    }
}
