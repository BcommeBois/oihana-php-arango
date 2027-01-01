<?php

namespace tests\oihana\arango\models\traits\queries;

use DI\Container;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\enums\Bound;
use oihana\arango\models\enums\Facet;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

use function oihana\arango\db\binds\aqlBindRef;

/**
 * The counts and the bounds of a list the response restricts (`Field::WHERE`).
 *
 * They gave the values of the elements the response left out : the cities of a hidden address, the highest price of a hidden offer.
 */
final class RestrictedListQueryTest extends TestCase
{
    private const array ADDRESSES =
    [
        Field::FILTER => Filter::MAP ,
        Field::FIELDS => [ 'city' => [] , 'rooms' => [ Field::FILTER => Filter::MAP , Field::WHERE => [ 'public' , true ] , Field::FIELDS => [ 'size' => [] ] ] ] ,
    ] ;

    private function model() :MockDocuments
    {
        $users         = new MockDocuments( 'users' ) ;
        $users->fields = [ 'name' => [] , 'addresses' => [ ...self::ADDRESSES , Field::WHERE => [ 'region' , 'in' , aqlBindRef( 'regions' ) ] ] ] ;
        $users->facets =
        [
            'city'      => [ Facet::TYPE => Facet::IN    , Facet::PROPERTY => 'addresses[*].city' ] ,
            'addresses' => [ Facet::TYPE => Facet::IN    ] ,
            'whole'     => [ Facet::TYPE => Facet::FIELD , Facet::PROPERTY => 'addresses' ] ,
            'homes'     => [ Facet::TYPE => Facet::IN    , Facet::PROPERTY => 'addresses[*].rooms' ] ,
            'size'      => [ Facet::TYPE => Facet::IN    , Facet::PROPERTY => 'addresses[*].rooms[*].size' ] ,
            'tags'      => [ Facet::TYPE => Facet::IN    ] ,
        ] ;
        $users->bounds = [ 'size' => [ Bound::PROPERTY => 'addresses[*].rooms[*].size' ] , 'addresses' , 'age' ] ;
        return $users ;
    }

    /**
     * @return array<string,array{0:string,1:string}>
     */
    public static function counts() :array
    {
        $addresses = 'FOR doc IN @@collection FOR item IN (IS_ARRAY(doc.addresses) ? doc.addresses : []) FILTER item.region IN @regions' ;

        return
        [
            'an attribute of the elements' => [ 'city' , $addresses . ' COLLECT value = item.city' ] ,
            'a list inside the list'       => [ 'size' , $addresses . ' FOR item2 IN (IS_ARRAY(item.rooms) ? item.rooms : []) FILTER item2.public == true COLLECT value = item2.size' ] ,
            'a list without a condition'   => [ 'tags' , 'FOR doc IN @@collection FOR item IN (IS_ARRAY(doc.tags) ? doc.tags : []) COLLECT value = item WITH' ] ,
        ] ;
    }

    #[DataProvider( 'counts' )]
    public function testOnlyTheVisibleElementsAreCounted( string $facet , string $expected ) :void
    {
        $users = $this->model() ;
        $users->facetCounts( [ Arango::FACET_COUNTS => $facet , AQL::BINDS => [ 'regions' => [ 'south' ] ] ] ) ;

        $this->assertStringContainsString( $expected , $users->lastQuery ) ;
        $this->assertSame( str_contains( $expected , '@regions' ) , str_contains( $users->lastQuery , '@regions' ) ) ;
    }

    public function testOnlyTheVisibleElementsAreMeasured() :void
    {
        $users = $this->model() ;
        $users->bounds( [ Arango::BOUNDS => 'size' , AQL::BINDS => [ 'regions' => [ 'south' ] ] ] ) ;

        $this->assertStringContainsString
        (
            'FOR item IN (IS_ARRAY(doc.addresses) ? doc.addresses : []) FILTER item.region IN @regions '
          . 'FOR item2 IN (IS_ARRAY(item.rooms) ? item.rooms : []) FILTER item2.public == true COLLECT AGGREGATE lo = MIN(item2.size)' ,
            $users->lastQuery ,
        ) ;
        $this->assertSame( [ 'south' ] , $users->lastBinds[ 'regions' ] ?? null ) ;
    }

    /**
     * A value that holds the whole list cannot be restricted : it is left out, like a locked one.
     */
    public function testAValueThatHoldsTheListIsLeftOut() :void
    {
        $users = $this->model() ;

        $this->assertSame( '' , $users->buildFacetCountsQuery( [ Arango::FACET_COUNTS => 'whole,homes,addresses' ] ) ) ;

        $query = $users->buildBoundsQuery( [ Arango::BOUNDS => 'addresses,age' ] ) ;

        $this->assertStringContainsString( 'MIN(doc.age)' , $query ) ;
        $this->assertStringNotContainsString( 'addresses' , $query ) ;
    }

    /**
     * A related document follows the rule of its own model.
     */
    public function testALinkedValueThatHoldsTheListIsLeftOut() :void
    {
        $container = new Container() ;
        $container->set( 'users.model' , $this->model() ) ;

        $relation = [ AQL::EDGE => 'members' , AQL::MODEL => 'users.model' ] ;
        $teams    = new class( $container ) extends MockDocuments
        {
            public function __construct( Container $container )
            {
                parent::__construct( 'teams' ) ;
                $this->container = $container ;
            }
        } ;
        $teams->facets =
        [
            'homes' => [ Facet::TYPE => Facet::EDGE , ...$relation , Facet::VALUE => 'addresses' ] ,
            'names' => [ Facet::TYPE => Facet::EDGE , ...$relation , Facet::VALUE => 'name'      ] ,
        ] ;
        $teams->bounds = [ 'homes' => [ ...$relation , Bound::VALUE => 'addresses' ] , 'ages' => [ ...$relation , Bound::VALUE => 'age' ] ] ;

        $this->assertStringEndsWith( 'RETURN {names}'      , $teams->buildFacetCountsQuery( [ Arango::FACET_COUNTS => 'homes,names' ] ) ) ;
        $this->assertStringEndsWith( 'RETURN {ages: ages}' , $teams->buildBoundsQuery( [ Arango::BOUNDS => 'homes,ages' ] ) ) ;
    }
}
