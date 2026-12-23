<?php

namespace tests\oihana\arango\db\helpers\fields;

use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;

use PHPUnit\Framework\TestCase;

use function oihana\arango\db\helpers\fields\conditionReadsDeniedField;

/**
 * Coverage for {@see conditionReadsDeniedField()} — a condition follows the lock of the attribute it reads.
 */
final class ConditionReadsDeniedFieldTest extends TestCase
{
    private const array FIELDS =
    [
        'name' => [] ,
        'wage' => [ Field::NAME => 'salary' , Field::REQUIRES => 'hr:read' ] ,
    ] ;

    private function reads( string $attribute , bool $granted ) :bool
    {
        return conditionReadsDeniedField
        (
            [ Field::WHEN => [ $attribute , 'gt' , 1000 ] ] ,
            self::FIELDS ,
            [ Arango::AUTHORIZER => static fn() :bool => $granted ]
        ) ;
    }

    public function testAnAttributeLockedUnderAnotherNameIsDenied() :void
    {
        $this->assertTrue ( $this->reads( 'salary' , false ) ) ;
        $this->assertFalse( $this->reads( 'salary' , true  ) ) ;
        $this->assertFalse( $this->reads( 'name'   , false ) ) ;
    }
}
