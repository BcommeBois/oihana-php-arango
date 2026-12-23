<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Filter;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\isRelationFilter;

/**
 * Coverage for {@see isRelationFilter()} — the fields built from other documents.
 */
final class IsRelationFilterTest extends TestCase
{
    public function testARelationIsBuiltFromOtherDocuments() :void
    {
        foreach ( [ Filter::EDGE , Filter::EDGES , Filter::EDGES_COUNT , Filter::JOIN , Filter::JOINS , Filter::JOINS_COUNT ] as $filter )
        {
            $this->assertTrue( isRelationFilter( $filter ) , $filter ) ;
        }
    }

    public function testAStoredValueIsNot() :void
    {
        foreach ( [ Filter::DOCUMENT , Filter::MAP , Filter::WRAP , Filter::ARRAY_COUNT , null ] as $filter )
        {
            $this->assertFalse( isRelationFilter( $filter ) ) ;
        }
    }
}
