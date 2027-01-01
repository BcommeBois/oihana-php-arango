<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\holdsRestrictedList;

/**
 * Coverage for {@see holdsRestrictedList()} — a value that would show what `Field::WHERE` leaves out.
 */
final class HoldsRestrictedListTest extends TestCase
{
    /**
     * @return array<string,array{0:string,1:bool}>
     */
    public static function paths() :array
    {
        return
        [
            'the list'                        => [ 'addresses'         , true  ] ,
            'its elements'                    => [ 'addresses[*]'      , false ] ,
            'an attribute of its elements'    => [ 'addresses[*].city' , false ] ,
            'the object that holds the list'  => [ 'company'           , true  ] ,
            'the list inside the object'      => [ 'company.places'    , true  ] ,
            'its elements too'                => [ 'company.places[*]' , false ] ,
            'another attribute of the object' => [ 'company.name'      , false ] ,
            'elements that hold a list'       => [ 'orders[*]'         , true  ] ,
            'the list of an element'          => [ 'orders[*].lines'   , true  ] ,
            'its elements again'              => [ 'orders[*].lines[*]' , false ] ,
            'a list inside a wrapper'         => [ 'phones'            , true  ] ,
            'its elements once more'          => [ 'phones[*]'         , false ] ,
            'a relation'                      => [ 'boss'              , false ] ,
            'a plain attribute'               => [ 'name'              , false ] ,
            'an unknown attribute'            => [ 'size'              , false ] ,
        ] ;
    }

    #[DataProvider( 'paths' )]
    public function testWhatAPathHolds( string $path , bool $expected ) :void
    {
        $list = [ Field::FILTER => Filter::MAP , Field::WHERE => [ 'public' , true ] , Field::FIELDS => [ 'city' => [] ] ] ;

        $projections =
        [
            [ 'name' => [] ] ,
            [
                'name'      => [] ,
                'addresses' => $list ,
                'boss'      => [ Field::FILTER => Filter::JOIN , Field::FIELDS => [ 'addresses' => $list ] ] ,
                'company'   => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'name' => [] , 'places' => $list ] ] ,
                'contact'   => [ Field::FILTER => Filter::WRAP , Field::FIELDS => [ 'phones' => $list ] ] ,
                'orders'    => [ Field::FILTER => Filter::MAP , Field::FIELDS => [ 'lines' => $list ] ] ,
            ] ,
        ] ;

        $this->assertSame( $expected , holdsRestrictedList( $path , $projections ) ) ;
    }
}
