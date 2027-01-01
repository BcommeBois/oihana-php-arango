<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\db\binds\aqlBindRef;
use function oihana\arango\models\helpers\permissions\visibleKey;

/**
 * Coverage for {@see visibleKey()} — the key of a path that reads only the elements the response shows.
 */
final class VisibleKeyTest extends TestCase
{
    private const string ADDRESSES = '(IS_ARRAY(doc.addresses) ? NOOPT(doc.addresses[* FILTER CURRENT.region IN @regions]) : null)' ;

    private static function projections() :array
    {
        $public = [ Field::FILTER => Filter::MAP , Field::WHERE => [ 'public' , true ] , Field::FIELDS => [ 'size' => [] ] ] ;
        $homes  = [ Field::FILTER => Filter::MAP , Field::WHERE => [ 'region' , 'in' , aqlBindRef( 'regions' ) ] , Field::FIELDS => [ 'city' => [] ] ] ;

        return
        [[
            'name'      => [] ,
            'tags'      => [] ,
            'addresses' => $homes ,
            'company'   => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'name' => [] , 'places' => $homes ] ] ,
            'orders'    => [ Field::FILTER => Filter::MAP , Field::FIELDS => [ 'id' => [] , 'lines' => $public ] ] ,
            'offers'    => [ ...$homes , Field::FIELDS => [ 'city' => [] , 'rooms' => $public ] ] ,
            // Two fields read one list, each with its rule.
            'near'      => [ ...$homes , Field::NAME => 'stops' ] ,
            'open'      => [ ...$public , Field::NAME => 'stops' ] ,
        ]] ;
    }

    /**
     * @return array<string,array{0:?string,1:string,2?:string|array,3?:string,4?:string,5?:bool}>
     */
    public static function paths() :array
    {
        $places = '(IS_ARRAY(doc.company.places) ? NOOPT(doc.company.places[* FILTER CURRENT.region IN @regions]) : null)' ;
        $offers = '(IS_ARRAY(doc.offers) ? NOOPT(doc.offers[* FILTER CURRENT.region IN @regions]) : null)' ;
        $stops  = static fn( string $condition ) :string => '(IS_ARRAY(doc.stops) ? NOOPT(doc.stops[* FILTER ' . $condition . ']) : null)' ;

        return
        [
            'a plain attribute'                        => [ 'doc.name'                          , 'name' ] ,
            'an unknown attribute'                     => [ 'doc.size'                          , 'size' ] ,
            'a list without a condition'               => [ 'doc.tags[*]'                       , 'tags[*]' ] ,
            'an attribute of its elements'             => [ 'doc.orders[*].id'                  , 'orders[*].id' ] ,
            'a name that is not one'                   => [ 'doc.tags[*].a b.'                  , 'tags[*].a b.' ] ,
            'the list'                                 => [ self::ADDRESSES                     , 'addresses' ] ,
            'its elements'                             => [ self::ADDRESSES . '[*]'             , 'addresses[*]' ] ,
            'an attribute of its visible elements'     => [ self::ADDRESSES . '[*].city'        , 'addresses[*].city' ] ,
            'a dotted attribute'                       => [ self::ADDRESSES . '[*].owner.name'  , 'addresses[*].owner.name' ] ,
            'one element'                              => [ self::ADDRESSES . '[0].city'        , 'addresses[0].city' ] ,
            'a list inside an object'                  => [ $places . '[*].city'                , 'company.places[*].city' ] ,
            'the object is already the reference'      => [ $places . '[*].city'                , 'places[*].city' , '' , 'doc.company' , 'company' ] ,
            'another attribute of the object'          => [ 'doc.company.name'                  , 'company.name' ] ,
            'the object that holds the list'           => [ null                                , 'company' ] ,
            'its presence'                             => [ 'doc.company'                       , 'company'      , '' , 'doc' , '' , false ] ,
            'an inner list'                            => [ 'NOOPT(FLATTEN(doc.orders[*].lines[*],1)[* FILTER CURRENT.public == true])[*].size' , 'orders[*].lines[*].size' ] ,
            'an inner list under a restricted one'     => [ 'NOOPT(FLATTEN(' . $offers . '[*].rooms[*],1)[* FILTER CURRENT.public == true])[*].size' , 'offers[*].rooms[*].size' ] ,
            'the inner list of each element'           => [ null                                , 'orders[*].lines' ] ,
            'one element of each inner list'           => [ null                                , 'orders[*].lines[0]' ] ,
            'elements that hold a restricted list'     => [ null                                , 'orders[*]' ] ,
            'how many there are'                       => [ 'doc.orders[*]'                     , 'orders[*]'    , '' , 'doc' , '' , false ] ,
            'an attribute of them'                     => [ 'doc.orders[*]'                     , 'orders[*]'    , 'id' ] ,
            'the list they hold'                       => [ null                                , 'orders[*]'    , [ 'id' , 'lines' ] ] ,
            'the same, taken from the value'           => [ null                                , 'orders'       , 'lines' ] ,
            'two fields, the first one gives it'       => [ $stops( 'CURRENT.region IN @regions' )   . '[*].city' , 'stops[*].city' ] ,
            'two fields, the second one gives it'      => [ $stops( 'CURRENT.public == true' )       . '[*].size' , 'stops[*].size' ] ,
            'two attributes, an element shows both'    => [ $stops( 'CURRENT.region IN @regions && CURRENT.public == true' ) . '[*]' , 'stops[*]' , [ 'city' , 'size' ] ] ,
        ] ;
    }

    #[DataProvider( 'paths' )]
    public function testTheKeyOfAPath( ?string $expected , string $path , string|array $leaves = '' , string $docRef = 'doc' , string $parent = '' , bool $whole = true ) :void
    {
        $this->assertSame( $expected , visibleKey( $path , $docRef , self::projections() , [] , $leaves , $parent , $whole ) ) ;
    }

    public function testNoProjectionRestrictsNothing() :void
    {
        $this->assertSame( 'doc.addresses[*].city' , visibleKey( 'addresses[*].city' , 'doc' , [] ) ) ;
    }

    /**
     * The response drops a list whose condition compares a locked attribute : the key reads none of its elements.
     */
    public function testAConditionOnALockedAttributeReadsNothing() :void
    {
        $projections = [ [ 'homes' => [ Field::FILTER => Filter::MAP , Field::WHERE => [ 'region' , 'south' ] , Field::FIELDS => [ 'city' => [] , 'region' => [ Field::REQUIRES => 'geo:read' ] ] ] ] ] ;

        $this->assertSame
        (
            '(IS_ARRAY(doc.homes) ? NOOPT(doc.homes[* FILTER false]) : null)[*].city' ,
            visibleKey( 'homes[*].city' , 'doc' , $projections , [ Arango::AUTHORIZER => static fn() :bool => false ] )
        ) ;
    }
}
