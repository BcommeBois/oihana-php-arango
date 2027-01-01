<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\db\binds\aqlBindRef;
use function oihana\arango\models\helpers\permissions\visibleItems;

/**
 * Coverage for {@see visibleItems()} — which elements of a list the response shows.
 */
final class VisibleItemsTest extends TestCase
{
    private static function list( mixed $where = null , array $fields = [ 'city' => [] ] , array $more = [] ) :array
    {
        return [ Field::FILTER => Filter::MAP , Field::FIELDS => $fields , ...( $where === null ? [] : [ Field::WHERE => $where ] ) , ...$more ] ;
    }

    /**
     * @return array<string,array{0:array,1:string,2:string,3:?string}>
     */
    public static function projections() :array
    {
        $south  = [ 'region' , 'south' ] ;
        $bound  = [ 'region' , 'in' , aqlBindRef( 'regions' ) ] ;
        $public = [ 'public' , true ] ;
        $list   = self::list( $south ) ;

        return
        [
            'no projection'                           => [ []                                                                , 'addresses'         , 'city' , null ] ,
            'a list nothing gives'                    => [ [ [ 'name' => [] ] ]                                              , 'addresses'         , 'city' , null ] ,
            'a list without a condition'              => [ [ [ 'addresses' => self::list() ] ]                               , 'addresses'         , 'city' , '' ] ,
            'the condition of the list'               => [ [ [ 'addresses' => $list ] ]                                      , 'addresses'         , 'city' , "i.region == 'south'" ] ,
            'a bound value'                           => [ [ [ 'addresses' => self::list( $bound ) ] ]                       , 'addresses'         , 'city' , 'i.region IN @regions' ] ,
            'an attribute the response does not give' => [ [ [ 'addresses' => $list ] ]                                      , 'addresses'         , 'size' , "i.region == 'south'" ] ,
            'the element itself'                      => [ [ [ 'addresses' => $list ] ]                                      , 'addresses'         , ''     , "i.region == 'south'" ] ,
            'another name'                            => [ [ [ 'places' => [ ...$list , Field::NAME => 'addresses' ] ] ]     , 'addresses'         , 'city' , "i.region == 'south'" ] ,
            'the name is not the stored path'         => [ [ [ 'places' => [ ...$list , Field::NAME => 'addresses' ] ] ]     , 'places'            , 'city' , null ] ,
            'a dotted name'                           => [ [ [ 'places' => [ ...$list , Field::NAME => 'company.places' ] ] ] , 'company.places'   , 'city' , "i.region == 'south'" ] ,
            'inside an object'                        => [ [ [ 'company' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'places' => $list ] ] ] ] , 'company.places' , 'city' , "i.region == 'south'" ] ,
            'inside a wrapper'                        => [ [ [ 'contact' => [ Field::FILTER => Filter::WRAP , Field::FIELDS => [ 'addresses' => $list ] ] ] ]  , 'addresses'      , 'city' , "i.region == 'south'" ] ,
            'inside another list'                     => [ [ [ 'orders' => self::list( null , [ 'lines' => self::list( $public ) ] ) ] ]                       , 'orders.lines'   , 'city' , 'i.public == true' ] ,
            'inside a skin of the field'              => [ [ [ 'company' => [ AQL::SKIN_FIELDS => [ 'full' => [ 'places' => $list ] ] ] ] ]                    , 'company.places' , 'city' , "i.region == 'south'" ] ,
            'every skin counts'                       => [ [ [ 'addresses' => $list ] , [ 'addresses' => self::list( $public ) ] ]                            , 'addresses'      , 'city' , "(i.region == 'south' && i.public == true)" ] ,
            'an open skin lifts nothing'              => [ [ [ 'addresses' => $list ] , [ 'addresses' => self::list() ] ]                                     , 'addresses'      , 'city' , "i.region == 'south'" ] ,
            'the same condition twice'                => [ [ [ 'addresses' => $list ] , [ 'addresses' => $list ] ]                                            , 'addresses'      , 'city' , "i.region == 'south'" ] ,
            'two fields read one list'                => [ [ [ 'here' => [ ...$list , Field::NAME => 'addresses' ] , 'open' => [ ...self::list( $public ) , Field::NAME => 'addresses' ] ] ] , 'addresses' , 'city' , "(i.region == 'south' || i.public == true)" ] ,
            'only the field that gives the attribute' => [ [ [ 'addresses' => $list , 'sizes' => [ ...self::list( $public , [ 'size' => [] ] ) , Field::NAME => 'addresses' ] ] ] , 'addresses' , 'size' , 'i.public == true' ] ,
            'the whole list beside it'                => [ [ [ 'addresses' => $list , 'raw' => [ Field::NAME => 'addresses' ] ] ]                             , 'addresses'      , 'city' , '' ] ,
            'its parent given whole'                  => [ [ [ 'company' => [] ] ]                                                                            , 'company.places' , 'city' , '' ] ,
            'another attribute of the whole list'     => [ [ [ 'addresses' => $list , 'ids' => [ ...self::list( null , [ 'id' => [] ] ) , Field::NAME => 'addresses' ] ] ] , 'addresses' , 'city' , "i.region == 'south'" ] ,
            'a count shows no element'                => [ [ [ 'addresses' => $list , 'total' => [ Field::FILTER => Filter::ARRAY_COUNT , Field::NAME => 'addresses' ] ] ] , 'addresses' , 'city' , "i.region == 'south'" ] ,
            'a transformation shows no element'       => [ [ [ 'addresses' => $list , 'total' => [ Field::ALTERS => [ 'count' ] , Field::NAME => 'addresses' ] ] ] , 'addresses' , 'city' , "i.region == 'south'" ] ,
            'a relation gives other documents'        => [ [ [ 'addresses' => $list , 'homes' => [ Field::FILTER => Filter::JOINS , Field::NAME => 'addresses' ] ] ] , 'addresses' , 'city' , "i.region == 'south'" ] ,
        ] ;
    }

    #[DataProvider( 'projections' )]
    public function testWhichElementsTheResponseShows( array $projections , string $list , string $leaf , ?string $expected ) :void
    {
        $this->assertSame( $expected , visibleItems( $list , $leaf , $projections , 'i' ) ) ;
    }

    /**
     * The response drops a list whose condition compares a locked attribute : nothing of it may be read.
     */
    public function testAConditionOnALockedAttributeHidesTheList() :void
    {
        $projections = [ [ 'addresses' => self::list( [ 'region' , 'south' ] , [ 'city' => [] , 'region' => [ Field::REQUIRES => 'geo:read' ] ] ) ] ] ;

        $this->assertSame( 'false'               , visibleItems( 'addresses' , 'city' , $projections , 'i' , [ Arango::AUTHORIZER => static fn() :bool => false ] ) ) ;
        $this->assertSame( "i.region == 'south'" , visibleItems( 'addresses' , 'city' , $projections , 'i' , [ Arango::AUTHORIZER => static fn() :bool => true  ] ) ) ;
    }
}
