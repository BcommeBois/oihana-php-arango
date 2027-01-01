<?php

namespace tests\oihana\arango\models\traits\aql;

use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterType;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

/**
 * The order of a {@see Facet::LIST_FIELD_SORTED} facet : written in the `SORT` of the query, never in its `FILTER`.
 *
 * It was written in the middle of the conditions : the ones that followed it — another facet, the filter, the search, the
 * conditions of the call — became a part of the sort, and restricted nothing.
 */
final class FacetRankTest extends TestCase
{
    private const string TAGS = '(@tags_0 IN doc.tags || @tags_1 IN doc.tags)' ;

    private const string RANK = 'MIN((doc.tags)[* FILTER POSITION([@tags_0,@tags_1],CURRENT) RETURN POSITION([@tags_0,@tags_1],CURRENT,true)]) ASC' ;

    private function model( array $facet = [] ) :MockDocuments
    {
        $model             = new MockDocuments( 'books' ) ;
        $model->facets     =
        [
            'tags'     => [ Facet::TYPE => Facet::LIST_FIELD_SORTED , ...$facet ] ,
            'category' => [ Facet::TYPE => Facet::FIELD , Facet::OP => FilterComparator::EQ ] ,
        ] ;
        $model->filters    = [ 'category' => FilterType::STRING ] ;
        $model->searchable = [ 'title' ] ;
        $model->sortable   = [ 'title' => 'title' , 'geo' => 'geo' ] ;
        return $model ;
    }

    private function query( MockDocuments $model , array $init ) :string
    {
        $model->list( $init ) ;

        // The name of a filter variable ends with a random number.
        return preg_replace( '/@q_\d+/' , '@q' , $model->lastQuery ) ;
    }

    /**
     * @return array<string,array{0:array,1:string}>
     */
    public static function conditions() :array
    {
        return
        [
            'another facet'              => [ [ Arango::FACETS => [ 'tags' => 'new,sale' , 'category' => 'x' ] ]                                           , '(doc.category == @category_0)'     ] ,
            'the filter'                 => [ [ Arango::FACETS => [ 'tags' => 'new,sale' ] , Arango::FILTER => [ 'key' => 'category' , 'val' => 'x' ] ]    , 'doc.category == @q'                ] ,
            'the search'                 => [ [ Arango::FACETS => [ 'tags' => 'new,sale' ] , Arango::SEARCH => 'x' ]                                        , '(LIKE(doc.title,@search_0,true))'  ] ,
            'the conditions of the call' => [ [ Arango::FACETS => [ 'tags' => 'new,sale' ] , Arango::CONDITIONS => [ 'doc.owner == "alice"' ] ]             , 'doc.owner == "alice"'              ] ,
        ] ;
    }

    /**
     * ⭐ Each condition written after the facet still restricts the list.
     */
    #[DataProvider( 'conditions' )]
    public function testWhatFollowsTheFacetStaysInTheFilter( array $init , string $condition ) :void
    {
        $this->assertSame
        (
            'FOR doc IN @@collection FILTER ' . self::TAGS . ' && ' . $condition . ' SORT ' . self::RANK . ' RETURN doc' ,
            $this->query( $this->model() , $init ) ,
        ) ;
    }

    public function testACountHasNoSort() :void
    {
        $model              = $this->model() ;
        $model->firstResult = 0 ;
        $model->count( [ Arango::FACETS => [ 'tags' => 'new,sale' , 'category' => 'x' ] ] ) ;

        $this->assertSame( 'RETURN LENGTH(FOR doc IN @@collection FILTER ' . self::TAGS . ' && (doc.category == @category_0) RETURN 1)' , $model->lastQuery ) ;
    }

    /**
     * @return array<string,array{0:array,1:string}>
     */
    public static function orders() :array
    {
        $near = [ 'key' => 'geo' , 'latitude' => 48.85 , 'longitude' => 2.35 ] ;

        return
        [
            'before the default sort'             => [ []                                                 , self::RANK . ', doc.title DESC' ] ,
            'a refused sort leaves it in place'   => [ [ Arango::SORT => 'owner' ]                        , self::RANK . ', doc.title DESC' ] ,
            'an unusable point too'               => [ [ Arango::NEAR => [ 'key' => 'home' ] + $near ]    , self::RANK . ', doc.title DESC' ] ,
            'the sort asked for wins'             => [ [ Arango::SORT => 'title' ]                        , 'doc.title ASC'                 ] ,
        ] ;
    }

    #[DataProvider( 'orders' )]
    public function testThePlaceOfTheRank( array $init , string $expected ) :void
    {
        $model              = $this->model() ;
        $model->sortDefault = '-title' ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER ' . self::TAGS . ' SORT ' . $expected . ' RETURN doc' ,
            $this->query( $model , [ Arango::FACETS => [ 'tags' => 'new,sale' ] , ...$init ] ) ,
        ) ;
    }

    public function testAPointWinsOverTheRank() :void
    {
        $near  = [ 'key' => 'geo' , 'latitude' => 48.85 , 'longitude' => 2.35 ] ;
        $query = $this->query( $this->model() , [ Arango::FACETS => [ 'tags' => 'new,sale' ] , Arango::NEAR => $near ] ) ;

        $this->assertStringContainsString( 'SORT DISTANCE(' , $query ) ;
        $this->assertStringNotContainsString( 'POSITION' , $query ) ;
    }

    /**
     * Without an order to give, the facet leaves the default sort alone.
     *
     * @return array<string,array{0:mixed}>
     */
    public static function unranked() :array
    {
        return
        [
            'nothing chosen'     => [ '' ] ,
            'a single value'     => [ 'new' ] ,
            'the same one twice' => [ 'new,new' ] ,
            'all of them'        => [ [ 'op' => 'all.in'  , 'val' => 'new,sale' ] ] ,
            'none of them'       => [ [ 'op' => 'none.in' , 'val' => 'new,sale' ] ] ,
        ] ;
    }

    #[DataProvider( 'unranked' )]
    public function testAFacetWithoutAnOrderRanksNothing( mixed $value ) :void
    {
        $model              = $this->model() ;
        $model->sortDefault = 'title' ;
        $init               = [ Arango::FACETS => [ 'tags' => $value ] ] ;

        $this->assertFalse( $model->hasFacetRank( $init ) ) ;
        $this->assertStringEndsWith( 'SORT doc.title ASC RETURN doc' , $this->query( $model , $init ) ) ;
    }

    /**
     * 🚨 The condition and the rank share their variables : a value asked for twice must not move the next one.
     */
    public function testTheRankSharesTheVariablesOfTheCondition() :void
    {
        $model = $this->model() ;

        $this->assertSame( 'FOR doc IN @@collection FILTER ' . self::TAGS . ' SORT ' . self::RANK . ' RETURN doc' , $this->query( $model , [ Arango::FACETS => [ 'tags' => 'new,new,sale' ] ] ) ) ;
        $this->assertSame( [ 'tags_0' => 'new' , 'tags_1' => 'sale' ] , array_diff_key( $model->lastBinds , [ '@collection' => 0 ] ) ) ;
    }

    public function testTheRankReadsThePropertyAndTheAltOfTheFacet() :void
    {
        $query = $this->query( $this->model( [ Facet::PROPERTY => 'keywords' , Facet::ALT => 'lower' ] ) , [ Arango::FACETS => [ 'tags' => 'new,sale' ] ] ) ;

        $this->assertStringContainsString( 'SORT MIN((doc.keywords)[* FILTER POSITION([@tags_0,@tags_1],LOWER(CURRENT)) RETURN POSITION([@tags_0,@tags_1],LOWER(CURRENT),true)]) ASC' , $query ) ;
    }

    /**
     * The values and the items of the list go through the same functions as in the condition.
     */
    public function testTheRankAltersBothSides() :void
    {
        $query = $this->query( $this->model( [ Facet::ALT => [ 'key' => 'lower' , 'val' => true ] ] ) , [ Arango::FACETS => [ 'tags' => 'NEW,Sale' ] ] ) ;

        $this->assertStringContainsString( 'SORT MIN((doc.tags)[* FILTER POSITION([LOWER(@tags_0),LOWER(@tags_1)],LOWER(CURRENT))' , $query ) ;
    }

    public function testTwoFacetsRankInTheOrderOfTheRequest() :void
    {
        $model                    = $this->model() ;
        $model->facets[ 'shelf' ] = [ Facet::TYPE => Facet::LIST_FIELD_SORTED , Facet::PROPERTY => 'shelves' ] ;

        $this->assertMatchesRegularExpression
        (
            '/SORT MIN\(\(doc\.shelves\).* ASC, MIN\(\(doc\.tags\).* ASC RETURN doc$/' ,
            $this->query( $model , [ Arango::FACETS => [ 'shelf' => 's1,s2' , 'tags' => 'new,sale' ] ] ) ,
        ) ;
    }

    /**
     * A hidden field orders nothing, and none of its values is bound.
     */
    public function testAHiddenFieldRanksNothing() :void
    {
        $model         = $this->model() ;
        $model->fields = [ 'title' => [] , 'tags' => [ Field::REQUIRES => 'books:tags' ] ] ;
        $init          = [ Arango::FACETS => [ 'tags' => 'new,sale' ] , Arango::AUTHORIZER => static fn() :bool => false ] ;

        $this->assertFalse( $model->hasFacetRank( $init ) ) ;
        $this->assertSame( 'FOR doc IN @@collection FILTER false RETURN {title:doc.title}' , $this->query( $model , $init ) ) ;
        $this->assertArrayNotHasKey( 'tags_0' , $model->lastBinds ) ;
    }

    public function testTheOtherFacetsRankNothing() :void
    {
        $this->assertFalse( $this->model()->hasFacetRank( [ Arango::FACETS => [ 'category' => 'x,y' , 'unknown' => 'a,b' ] ] ) ) ;
        $this->assertFalse( $this->model( [ Facet::TYPE => Facet::LIST_FIELD ] )->hasFacetRank( [ Arango::FACETS => [ 'tags' => 'new,sale' ] ] ) ) ;
        $this->assertFalse( $this->model()->hasFacetRank() ) ;
    }
}
