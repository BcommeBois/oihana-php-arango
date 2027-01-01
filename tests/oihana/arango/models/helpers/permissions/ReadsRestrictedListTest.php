<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\readsRestrictedList;

/**
 * Coverage for {@see readsRestrictedList()} — a path that goes through, ends on, or holds a list shown in part.
 */
final class ReadsRestrictedListTest extends TestCase
{
    /**
     * @return array<string,array{0:bool,1:string}>
     */
    public static function paths() :array
    {
        return
        [
            'a plain attribute'                     => [ false , 'name' ] ,
            'an unknown attribute'                  => [ false , 'size' ] ,
            'a list without a condition'            => [ false , 'tags' ] ,
            'an attribute of its elements'          => [ false , 'orders[*].id' ] ,
            'the list'                              => [ true  , 'addresses' ] ,
            'its elements'                          => [ true  , 'addresses[*]' ] ,
            'an attribute of them'                  => [ true  , 'addresses[*].city' ] ,
            'the same, without the marker'          => [ true  , 'addresses.city' ] ,
            'an attribute the response leaves out'  => [ true  , 'addresses[*].owner.name' ] ,
            'a list inside an object'               => [ true  , 'company.places[*].city' ] ,
            'the object that holds it'              => [ true  , 'company' ] ,
            'another attribute of the object'       => [ false , 'company.name' ] ,
            'an inner list'                         => [ true  , 'orders[*].lines[*].size' ] ,
            'the elements that hold it'             => [ true  , 'orders[*]' ] ,
            'an attribute another field shows'      => [ false , 'stops[*].city' ] ,
            'an attribute no other field shows'     => [ true  , 'stops[*].size' ] ,
        ] ;
    }

    #[DataProvider( 'paths' )]
    public function testReadsRestrictedList( bool $expected , string $path ) :void
    {
        $list = [ Field::FILTER => Filter::MAP , Field::WHERE => [ 'public' , true ] , Field::FIELDS => [ 'city' => [] , 'size' => [] ] ] ;

        $projections =
        [[
            'name'      => [] ,
            'tags'      => [] ,
            'addresses' => $list ,
            'company'   => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'name' => [] , 'places' => $list ] ] ,
            'orders'    => [ Field::FILTER => Filter::MAP , Field::FIELDS => [ 'id' => [] , 'lines' => $list ] ] ,
            // One list, read by two fields : the second one shows the city of every element.
            'open'      => [ ...$list , Field::NAME => 'stops' ] ,
            'cities'    => [ Field::NAME => 'stops' , Field::FILTER => Filter::MAP , Field::FIELDS => [ 'city' => [] ] ] ,
        ]] ;

        $this->assertSame( $expected , readsRestrictedList( $path , $projections ) ) ;
    }

    public function testAModelWithoutAProjectionRestrictsNothing() :void
    {
        $this->assertFalse( readsRestrictedList( 'addresses[*].city' , [] ) ) ;
    }
}
