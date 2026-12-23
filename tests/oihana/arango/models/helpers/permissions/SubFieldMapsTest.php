<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Field;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\subFieldMaps;

/**
 * Coverage for {@see subFieldMaps()} — the sub-fields of a field, in every skin.
 */
final class SubFieldMapsTest extends TestCase
{
    public function testGivesTheFieldsThenEachBucket() :void
    {
        $definition =
        [
            Field::FIELDS    => [ 'zip' => [] ] ,
            AQL::SKIN_FIELDS => [ 'main' => [ 'city' => [] ] , 'raw' => null , 'full' => [ 'street' => [] ] ] ,
        ] ;

        $this->assertSame( [ [ 'zip' => [] ] , [ 'city' => [] ] , [ 'street' => [] ] ] , subFieldMaps( $definition ) ) ;
    }

    public function testAPlainFieldHasNone() :void
    {
        $this->assertSame( [] , subFieldMaps( [] ) ) ;
        $this->assertSame( [] , subFieldMaps( [ Field::REQUIRES => 'geo:read' , AQL::SKIN_FIELDS => 'full' ] ) ) ;
    }
}
