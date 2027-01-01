<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\fieldSource;

/**
 * Coverage for {@see fieldSource()} — the three spellings of a projection entry.
 */
final class FieldSourceTest extends TestCase
{
    public function testTheThreeSpellings() :void
    {
        $places = [ Field::FILTER => Filter::MAP , Field::NAME => '`company`.addresses' ] ;

        $this->assertSame( [ [ 'name' ]                  , null        , []      ] , fieldSource( 0        , 'name'      ) ) ;
        $this->assertSame( [ [ 'name' ]                  , null        , []      ] , fieldSource( 'name'   , null        ) ) ;
        $this->assertSame( [ [ 'tags' ]                  , Filter::MAP , []      ] , fieldSource( 'tags'   , Filter::MAP ) ) ;
        $this->assertSame( [ [ 'company' , 'addresses' ] , Filter::MAP , $places ] , fieldSource( 'places' , $places     ) ) ;
    }
}
