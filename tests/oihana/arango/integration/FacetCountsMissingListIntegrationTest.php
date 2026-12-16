<?php

namespace tests\oihana\arango\integration ;

use oihana\arango\clients\Database ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\enums\Bound ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\traits\queries\BoundsQueryTrait ;
use oihana\arango\models\traits\queries\FacetCountsQueryTrait ;
use oihana\arango\models\traits\queries\ListQueryTrait ;

use PHPUnit\Framework\Attributes\Group ;

/**
 * Live proof that an unwinding facet — the {@see Facet::IN} family and the `[*]`
 * expansion — and a nested bound survive a document where the list is missing,
 * `null` or not an array.
 *
 * A bare `FOR item IN doc.<list>` over such a value is an AQL error (1563,
 * « collection or array expected as operand to FOR loop ») : one document without
 * the list failed the whole facet query, and every facet asked with it. Each loop
 * now walks `IS_ARRAY(x) ? x : []` : the document counts nothing, the others
 * count as before.
 */
#[Group( 'integration' )]
class FacetCountsMissingListIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_facet_missing_list_it' ;

    private const string COLLECTION = 'lines' ;

    protected static function seed( Database $db ) :void
    {
        $lines = $db->collection( self::COLLECTION ) ;
        $lines->create() ;

        // tags            : x → 2 (l1, l2) ; y → 1 (l1)
        // object.category : 2 → 2 (l1, l2) ; 213 → 1 (l1)
        // offers[*].price : 10, 30 (l1) ; 20 (l2) — offers[*].tiers[*].amount : 5 (l1)
        $lines->insert( [ '_key' => 'l1' , 'tags' => [ 'x' , 'y' ] , 'object' => [ 'category' => [ 2 , 213 ] ] , 'offers' => [ [ 'price' => 10 , 'tiers' => [ [ 'amount' => 5 ] ] ] , [ 'price' => 30 ] ] ] ) ;
        $lines->insert( [ '_key' => 'l2' , 'tags' => [ 'x' ]       , 'object' => [ 'category' => [ 2 ] ]       , 'offers' => [ [ 'price' => 20 , 'tiers' => null ] ] ] ) ;

        // Without the list, at every level : nothing to count, and nothing to fail.
        $lines->insert( [ '_key' => 'missing' ] ) ;
        $lines->insert( [ '_key' => 'null'   , 'tags' => null    , 'object' => null                          , 'offers' => null ] ) ;
        $lines->insert( [ '_key' => 'scalar' , 'tags' => 'x'     , 'object' => [ 'category' => 2 ]           , 'offers' => 'none' ] ) ;
        $lines->insert( [ '_key' => 'object' , 'tags' => [ 'a' => 'x' ] , 'object' => [ 'category' => [ 'id' => 2 ] ] , 'offers' => [ 'price' => 99 ] ] ) ;
    }

    private function stub() :object
    {
        return new class
        {
            use ListQueryTrait , FacetCountsQueryTrait , BoundsQueryTrait ;

            public function __construct()
            {
                $this->initializeQueryID( 'q' ) ;
                $this->collection = 'lines' ;
                $this->facets =
                [
                    'tags'     => [ Facet::TYPE => Facet::IN ] ,
                    'category' => [ Facet::TYPE => Facet::LIST_FIELD , Facet::PROPERTY => 'object.category' ] ,
                    'price'    => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'offers[*].price' ] ,
                    'amount'   => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'offers[*].tiers[*].amount' ] ,
                ] ;
                $this->bounds =
                [
                    'price' => [ Bound::PROPERTY => 'offers[*].price' ] ,
                ] ;
            }
        } ;
    }

    /**
     * @param array<int, array{value: mixed, count: int}> $buckets
     *
     * @return array<array-key, int>
     */
    private static function counts( array $buckets ) :array
    {
        $counts = [] ;
        foreach ( $buckets as $bucket ) { $counts[ $bucket[ 'value' ] ] = $bucket[ 'count' ] ; }
        ksort( $counts ) ;
        return $counts ;
    }

    public function testAListFacetCountsOnlyTheDocumentsThatHoldTheList() :void
    {
        $binds = [] ;
        $aql   = $this->stub()->buildFacetCountsQuery( [ Arango::FACET_COUNTS => 'tags,category' ] , $binds ) ;
        $row   = iterator_to_array( self::$db->query( $aql , $binds ) , false )[ 0 ] ;

        $this->assertSame( [ 'x' => 2 , 'y' => 1 ] , self::counts( $row[ 'tags' ] ) ) ;
        $this->assertSame( [ 2 => 2 , 213 => 1 ]   , self::counts( $row[ 'category' ] ) ) ;
    }

    public function testAnExpandedFacetCountsOnlyTheDocumentsThatHoldTheArray() :void
    {
        $binds = [] ;
        $aql   = $this->stub()->buildFacetCountsQuery( [ Arango::FACET_COUNTS => 'price,amount' ] , $binds ) ;
        $row   = iterator_to_array( self::$db->query( $aql , $binds ) , false )[ 0 ] ;

        $this->assertSame( [ 10 => 1 , 20 => 1 , 30 => 1 ] , self::counts( $row[ 'price' ] ) ) ;
        $this->assertSame( [ 5 => 1 ]                       , self::counts( $row[ 'amount' ] ) , 'a null or missing inner array counts nothing' ) ;
    }

    public function testANestedBoundReadsOnlyTheDocumentsThatHoldTheArray() :void
    {
        $binds = [] ;
        $aql   = $this->stub()->buildBoundsQuery( [ Arango::BOUNDS => 'price' ] , $binds ) ;
        $row   = iterator_to_array( self::$db->query( $aql , $binds ) , false )[ 0 ] ;

        $this->assertSame( [ 'min' => 10 , 'max' => 30 , 'count' => 3 ] , $row[ 'price' ] ) ;
    }
}
