<?php

namespace tests\oihana\arango\models\helpers\facets ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\arango\models\helpers\facets\facetFieldTerm ;

/**
 * Coverage for {@see facetFieldTerm()} — the type a requested value keeps, according to the field it is compared to.
 */
final class FacetFieldTermTest extends TestCase
{
    /**
     * @return array<string, array{string, mixed, mixed}>
     */
    public static function terms() :array
    {
        return
        [
            // field , value , expected
            'a number against a field'          => [ 'area'       , 100    , 100    ] ,
            'a decimal against a field'         => [ 'area'       , 1.5    , 1.5    ] ,
            'a boolean against a field'         => [ 'open'       , false  , false  ] ,
            'a text against a field'            => [ 'area'       , '100'  , '100'  ] ,
            'null against a field'              => [ 'area'       , null   , null   ] ,
            'a number against the key'          => [ '_key'       , 1234   , '1234' ] ,
            'a number against an identifier'    => [ '_id'        , 1234   , '1234' ] ,
            'a number against an edge end'      => [ '_from'      , 1234   , '1234' ] ,
            'a number against a nested key'     => [ 'brand._key' , 1234   , '1234' ] ,
            'a text against the key'            => [ '_key'       , 'dev'  , 'dev'  ] ,
            'null against the key'              => [ '_key'       , null   , null   ] ,
            'a field that only looks like one'  => [ 'my_key'     , 1234   , 1234   ] ,
        ] ;
    }

    #[DataProvider( 'terms' )]
    public function testKeepsTheTypeTheFieldHolds( string $field , mixed $value , mixed $expected ) :void
    {
        $this->assertSame( $expected , facetFieldTerm( $field , $value ) ) ;
    }
}
