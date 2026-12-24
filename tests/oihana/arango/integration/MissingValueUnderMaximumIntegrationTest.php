<?php

namespace tests\oihana\arango\integration ;

use DI\Container ;

use oihana\arango\clients\Database ;
use oihana\arango\clients\collection\indexes\PersistentIndex ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterType ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\Attributes\Group ;
use Psr\Log\LoggerInterface ;
use Psr\Log\NullLogger ;

use tests\oihana\arango\models\traits\aql\FacetTraitStub ;

/**
 * A maximum never answers a document without value.
 *
 * AQL ranks `null` below everything : « at most 1000 pixels wide » was true of a document without width. The seed holds, for
 * each kind of value, a small one, a big one, one stored as `null` and one that is not there.
 */
#[Group( 'integration' )]
class MissingValueUnderMaximumIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_missing_maximum_it' ;

    private const string COLLECTION = 'pictures' ;

    protected static function seed( Database $db ) :void
    {
        $pictures = $db->collection( self::COLLECTION ) ;
        $pictures->create() ;

        $pictures->insert( [ '_key' => 'small'  , 'width' => 800  , 'taken' => '2025-01-01' , 'title' => 'Arch'   , 'active' => false , 'frame' => [ 'width' => 10   ] , 'scores' => [ 1 , 2 ]    , 'crops' => [ [ 'width' => 100  ] ] ] ) ;
        $pictures->insert( [ '_key' => 'big'    , 'width' => 4000 , 'taken' => '2026-06-01' , 'title' => 'Zenith' , 'active' => true  , 'frame' => [ 'width' => 90   ] , 'scores' => [ 8 , 9 ]    , 'crops' => [ [ 'width' => 900  ] ] ] ) ;
        $pictures->insert( [ '_key' => 'null'   , 'width' => null , 'taken' => null         , 'title' => null     , 'active' => null  , 'frame' => [ 'width' => null ] , 'scores' => [ null , 9 ] , 'crops' => [ [ 'width' => null ] ] ] ) ;
        $pictures->insert( [ '_key' => 'absent' ] ) ;

        // Two reviews with a note, one without : the average of the last one is nothing.
        $reviews = $db->collection( 'reviews' ) ;
        $reviews->create() ;
        $reviews->insert( [ 'picture' => 'small' , 'note' => 2 ] ) ;
        $reviews->insert( [ 'picture' => 'big'   , 'note' => 9 ] ) ;
        $reviews->insert( [ 'picture' => 'null'  ] ) ;

        // Ten widths under an index, and four hundred and ninety documents without any.
        $wide = $db->collection( 'wide' ) ;
        $wide->create() ;
        $wide->createIndex( new PersistentIndex( fields : [ 'width' ] ) ) ;
        $db->query( 'FOR i IN 1..500 INSERT ( i <= 10 ? { width : i } : { rank : i } ) INTO wide' ) ;
    }

    /**
     * @param array<string,mixed> $binds
     *
     * @return list<string>
     */
    private function keys( ?string $condition , array $binds ) :array
    {
        $cursor = self::$db->query( 'FOR doc IN ' . self::COLLECTION . ' FILTER ' . $condition . ' SORT doc._key RETURN doc._key' , $binds ) ;

        return iterator_to_array( $cursor , false ) ;
    }

    private function model() :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container ,
        [
            AQL::COLLECTION => self::COLLECTION ,
            AQL::LAZY       => false ,
            AQL::FILTERS    =>
            [
                'width'  => FilterType::NUMBER ,
                'taken'  => FilterType::DATE   ,
                'title'  => FilterType::STRING ,
                'active' => FilterType::BOOL   ,
                'scores' => FilterType::ARRAY  ,
                'frame'  => [ AQL::TYPE => Filter::DOCUMENT        , AQL::FILTERS => [ 'width' => FilterType::NUMBER ] ] ,
                'crops'  => [ AQL::TYPE => Filter::ARRAY_EXPANSION , AQL::FILTERS => [ 'width' => FilterType::NUMBER ] ] ,
            ] ,
        ]) ;
    }

    /**
     * @param array<array-key,mixed> $filter
     * @param list<string>           $expected
     */
    #[DataProvider( 'filters' )]
    public function testAFilter( array $filter , array $expected ) :void
    {
        $binds = [] ;

        $this->assertSame( $expected , $this->keys( $this->model()->prepareFilter( $filter , $binds ) , $binds ) ) ;
    }

    public static function filters() :array
    {
        return
        [
            'number, at most'                  => [ [ 'key' => 'width' , 'op' => 'le' , 'val' => 1000 ] , [ 'small' ] ] ,
            'number, less than'                => [ [ 'key' => 'width' , 'op' => 'lt' , 'val' => 5000 ] , [ 'big' , 'small' ] ] ,
            'number, a range without minimum'  => [ [ 'key' => 'width' , 'op' => 'between' , 'max' => 1000 ] , [ 'small' ] ] ,
            'date'                             => [ [ 'key' => 'taken' , 'op' => 'lt' , 'val' => '2026-01-01' ] , [ 'small' ] ] ,
            'date, now'                        => [ [ 'key' => 'taken' , 'op' => 'le' , 'val' => 'now' ] , [ 'big' , 'small' ] ] ,
            'text'                             => [ [ 'key' => 'title' , 'op' => 'lt' , 'val' => 'M' ] , [ 'small' ] ] ,
            'boolean'                          => [ [ 'key' => 'active' , 'op' => 'lt' , 'val' => true ] , [ 'small' ] ] ,
            'a field of a sub-document'        => [ [ 'key' => 'frame.width' , 'op' => 'le' , 'val' => 50 ] , [ 'small' ] ] ,

            // Nothing is under nothing : `eq` with `null` is what asks for the missing values.
            'at most null'                     => [ [ 'key' => 'width' , 'op' => 'le' , 'val' => null ] , [] ] ,
            'equal to null'                    => [ [ 'key' => 'width' , 'op' => 'eq' , 'val' => null ] , [ 'absent' , 'null' ] ] ,

            // The value an `alt` gives to a missing one is compared like any other.
            'coalesce'                         => [ [ 'key' => 'width' , 'op' => 'le' , 'val' => 1000 , 'alt' => [ [ 'coalesce' , 0 ] ] ] , [ 'absent' , 'null' , 'small' ] ] ,

            // A negation keeps what its condition leaves out.
            'negation'                         => [ [ 'not' , [ 'key' => 'width' , 'op' => 'le' , 'val' => 1000 ] ] , [ 'absent' , 'big' , 'null' ] ] ,

            // A minimum, and an inequality, do not change.
            'number, at least'                 => [ [ 'key' => 'width' , 'op' => 'ge' , 'val' => 1000 ] , [ 'big' ] ] ,
            'number, not equal'                => [ [ 'key' => 'width' , 'op' => 'ne' , 'val' => 800 ] , [ 'absent' , 'big' , 'null' ] ] ,

            // The elements of a simple list, in its two notations.
            'any element, any.lt'              => [ [ 'key' => 'scores' , 'op' => 'any.lt' , 'val' => 5 ] , [ 'small' ] ] ,
            'any element, quant'               => [ [ 'key' => 'scores' , 'op' => 'lt' , 'quant' => 'any' , 'val' => 5 ] , [ 'small' ] ] ,
            'every element, all.le'            => [ [ 'key' => 'scores' , 'op' => 'all.le' , 'val' => 9 ] , [ 'big' , 'small' ] ] ,
            'every element, quant'             => [ [ 'key' => 'scores' , 'op' => 'le' , 'quant' => 'all' , 'val' => 9 ] , [ 'big' , 'small' ] ] ,
            'no element, none.lt'              => [ [ 'key' => 'scores' , 'op' => 'none.lt' , 'val' => 5 ] , [ 'big' , 'null' ] ] ,
            'no element, quant'                => [ [ 'key' => 'scores' , 'op' => 'lt' , 'quant' => 'none' , 'val' => 5 ] , [ 'big' , 'null' ] ] ,
            'at least two elements'            => [ [ 'key' => 'scores' , 'op' => 'le' , 'quant' => 2 , 'val' => 9 ] , [ 'big' , 'small' ] ] ,
            'the first element'                => [ [ 'key' => 'scores' , 'op' => 'lt' , 'at' => 0 , 'val' => 5 ] , [ 'small' ] ] ,

            // The elements of a list of objects.
            'a field of an element'            => [ [ 'key' => 'crops[*].width' , 'op' => 'lt' , 'val' => 500 ] , [ 'small' ] ] ,
            'a match'                          => [ [ 'key' => 'crops[*]' , 'match' => [ 'all'  => [ [ 'key' => 'width' , 'op' => 'lt' , 'val' => 500 ] ] ] ] , [ 'small' ] ] ,
            'a match, none'                    => [ [ 'key' => 'crops[*]' , 'match' => [ 'none' => [ [ 'key' => 'width' , 'op' => 'lt' , 'val' => 500 ] ] ] ] , [ 'big' , 'null' ] ] ,
        ] ;
    }

    /**
     * The elements a `pluck` reads are counted as those of the list : the question used to bear on each of them, and every
     * document answered.
     */
    #[DataProvider( 'pluckedLists' )]
    public function testTheElementsOfAPluckedListAreCounted( array $question , array $expected ) :void
    {
        $binds  = [] ;
        $filter = $this->pluckModel()->prepareFilter( [ 'key' => 'crops' , 'val' => 500 , 'alt' => [ [ 'pluck' , 'width' ] ] , ...$question ] , $binds ) ;

        $this->assertSame( $expected , $this->keys( $filter , $binds ) ) ;
    }

    public static function pluckedLists() :array
    {
        return
        [
            'any.lt'     => [ [ 'op' => 'any.lt' ] , [ 'small' ] ] ,
            'any, quant' => [ [ 'op' => 'lt' , 'quant' => 'any' ] , [ 'small' ] ] ,
            'any, above' => [ [ 'op' => 'gt' , 'quant' => 'any' ] , [ 'big' ] ] ,
        ] ;
    }

    private function pluckModel() :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container , [ AQL::COLLECTION => self::COLLECTION , AQL::LAZY => false , AQL::FILTERS => [ 'crops' => FilterType::ARRAY ] ] ) ;
    }

    /**
     * @param array<string,mixed> $facet
     * @param list<string>        $expected
     */
    #[DataProvider( 'facets' )]
    public function testAFacet( array $facet , mixed $value , array $expected ) :void
    {
        $stub         = new FacetTraitStub() ;
        $stub->facets = [ 'facet' => $facet ] ;

        $binds = [] ;

        $this->assertSame( $expected , $this->keys( $stub->callPrepareFacets( [ Arango::FACETS => [ 'facet' => $value ] ] , $binds ) , $binds ) ) ;
    }

    public static function facets() :array
    {
        $field   = [ Facet::TYPE => Facet::FIELD , Facet::PROPERTY => 'width' ] ;
        $review  = [ AQL::COLLECTION => 'reviews' , AQL::KEY => 'picture' , Facet::PROPERTY => '_key' ] ;
        $joined  = [ Facet::TYPE => Facet::JOIN , AQL::FIELDS => 'note' , ...$review ] ;
        $average = [ Facet::TYPE => Facet::JOIN_AGGREGATE , AQL::FIELDS => 'note' , Facet::AGG => 'avg' , ...$review ] ;

        return
        [
            'field, at most'                    => [ $field , [ 'op' => 'le' , 'val' => 1000 ] , [ 'small' ] ] ,
            'field, less than'                  => [ $field , [ 'op' => 'lt' , 'val' => 5000 ] , [ 'big' , 'small' ] ] ,
            'field, a range without minimum'    => [ $field , [ 'op' => 'between' , 'max' => 1000 ] , [ 'small' ] ] ,
            'field, at least'                   => [ $field , [ 'op' => 'ge' , 'val' => 1000 ] , [ 'big' ] ] ,
            'joined document'                   => [ $joined , [ 'op' => 'lt' , 'val' => 'z' ] , [ 'big' , 'small' ] ] ,
            'joined document, two values'       => [ $joined , [ 'op' => 'lt' , 'val' => [ 'y' , 'z' ] ] , [ 'big' , 'small' ] ] ,
            'joined document, two fields'       => [ [ ...$joined , AQL::FIELDS => 'note,rank' ] , [ 'op' => 'lt' , 'val' => 'z' ] , [ 'big' , 'small' ] ] ,
            'average, less than'                => [ $average , [ 'op' => 'lt' , 'val' => 5 ] , [ 'small' ] ] ,
            'average, at least'                 => [ $average , [ 'op' => 'ge' , 'val' => 5 ] , [ 'big' ] ] ,
            'sum, of nothing is zero'           => [ $average , [ 'agg' => 'sum' , 'op' => 'lt' , 'val' => 5 ] , [ 'null' , 'small' ] ] ,

            // The value comes first in this one : « 1000 is above the property » gives the property a maximum.
            'list, any.gt'                      => [ [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'width' , Facet::OP => 'any.gt' ] , [ 1000 ] , [ 'small' ] ] ,
            'list, all.ge'                      => [ [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'width' , Facet::OP => 'all.ge' ] , [ 1000 , 4000 ] , [ 'small' ] ] ,
        ] ;
    }

    /**
     * Two maximums are two conditions between parentheses : without a pair of its own, `(a) || (b)` lets the second facet
     * bear on the last one alone.
     */
    public function testTwoMaximumsStayTogetherBesideAnotherFacet() :void
    {
        $stub         = new FacetTraitStub() ;
        $stub->facets = [ 'width' => [ Facet::TYPE => Facet::FIELD ] , 'title' => [ Facet::TYPE => Facet::FIELD ] ] ;

        $binds  = [] ;
        $facets = [ 'width' => [ 'op' => 'le' , 'val' => [ 1000 , 900 ] ] , 'title' => 'Zenith' ] ;

        $this->assertSame( [] , $this->keys( $stub->callPrepareFacets( [ Arango::FACETS => $facets ] , $binds ) , $binds ) ) ;
    }

    /**
     * The index is read from the first value above `null` : the missing ones are never walked.
     */
    public function testTheIndexIsReadWithoutTheMissingValues() :void
    {
        $binds  = [] ;
        $filter = $this->model()->prepareFilter( [ 'key' => 'width' , 'op' => 'le' , 'val' => 1000 ] , $binds ) ;
        $cursor = self::$db->query( 'FOR doc IN wide FILTER ' . $filter . ' RETURN doc.width' , $binds ) ;

        $this->assertCount( 10 , iterator_to_array( $cursor , false ) ) ;
        $this->assertSame ( 10 , $cursor->getExtra()[ 'stats' ][ 'scannedIndex' ] ?? null ) ;
    }
}
