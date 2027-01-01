<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterType;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function oihana\init\initConfig;

/**
 * Live proof that a {@see Facet::LIST_FIELD_SORTED} facet orders the documents by the values asked for, and that the conditions
 * written after it still restrict the list.
 */
#[Group( 'integration' )]
final class FacetRankIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_facet_rank_it' ;

    private const string COLLECTION = 'books' ;

    private const array FACETS = [ 'tags' => 'featured,new,sale' ] ;

    protected static function seed( Database $db ) :void
    {
        $books = $db->collection( self::COLLECTION ) ;
        $books->create() ;
        $books->insert( [ '_key' => 'a' , 'tags' => [ 'new' ]               , 'category' => 'x' , 'pages' => 1 , 'shops' => [ [ 'id' => 's2' ] ] ] ) ;
        $books->insert( [ '_key' => 'b' , 'tags' => [ 'sale' , 'featured' ] , 'category' => 'y' , 'pages' => 2 ] ) ;
        $books->insert( [ '_key' => 'c' , 'tags' => [ 'featured' ]          , 'category' => 'x' , 'pages' => 3 ] ) ;
        $books->insert( [ '_key' => 'd' , 'tags' => [ 'old' ]               , 'category' => 'x' , 'pages' => 4 ] ) ;
        $books->insert( [ '_key' => 'e' , 'tags' => [ 'sale' ]              , 'category' => 'x' , 'pages' => 5 , 'shops' => [ [ 'id' => 's9' ] , [ 'id' => 's1' ] ] ] ) ;
        $books->insert( [ '_key' => 'f' , 'category' => 'x' , 'pages' => 6 ] ) ;
    }

    private function model( array $init = [] ) :Documents
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container , $init +
        [
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ,
            AQL::COLLECTION  => self::COLLECTION ,
            AQL::LAZY        => false ,
            AQL::BOUNDS      => [ 'pages' ] ,
            AQL::FILTERS     => [ 'category' => FilterType::STRING ] ,
            AQL::SEARCHABLE  => [ 'category' ] ,
            AQL::SORTABLE    => [ '_key' ] ,
            AQL::SORT_DEFAULT => '_key' ,
            AQL::FACETS      =>
            [
                'category' => [ Facet::TYPE => Facet::FIELD , Facet::OP => FilterComparator::EQ ] ,
                'shop'     => [ Facet::TYPE => Facet::LIST_FIELD_SORTED , Facet::PROPERTY => 'shops[*].id' ] ,
                'tags'     => [ Facet::TYPE => Facet::LIST_FIELD_SORTED ] ,
            ] ,
        ] ) ;
    }

    private function keys( array $init , array $definition = [] ) :array
    {
        return array_map( static fn( object $book ) :string => $book->_key , $this->model( $definition )->list( $init ) ) ;
    }

    /**
     * @return array<string,array{0:array,1:array<int,string>}>
     */
    public static function lists() :array
    {
        $ranked = [ Arango::FACETS => self::FACETS ] ;

        return
        [
            'the order of the values'         => [ $ranked                                                                       , [ 'b' , 'c' , 'a' , 'e' ] ] ,
            'another order'                   => [ [ Arango::FACETS => [ 'tags' => 'sale,new,featured' ] ]                        , [ 'b' , 'e' , 'a' , 'c' ] ] ,
            'another facet'                   => [ [ Arango::FACETS => [ ...self::FACETS , 'category' => 'x' ] ]                  , [ 'c' , 'a' , 'e' ]       ] ,
            'a filter'                        => [ [ ...$ranked , Arango::FILTER => [ 'key' => 'category' , 'val' => 'x' ] ]      , [ 'c' , 'a' , 'e' ]       ] ,
            'a search'                        => [ [ ...$ranked , Arango::SEARCH => 'x' ]                                         , [ 'c' , 'a' , 'e' ]       ] ,
            'a condition of the call'         => [ [ ...$ranked , Arango::CONDITIONS => [ 'doc.category == "x"' ] ]               , [ 'c' , 'a' , 'e' ]       ] ,
            'the sort asked for'              => [ [ ...$ranked , Arango::SORT => '-_key' ]                                       , [ 'e' , 'c' , 'b' , 'a' ] ] ,
            'the default sort breaks the tie' => [ [ ...$ranked , AQL::SORT_DEFAULT => '-_key' ]                                  , [ 'c' , 'b' , 'a' , 'e' ] ] ,
            'a page'                          => [ [ ...$ranked , Arango::LIMIT => 2 , Arango::OFFSET => 1 ]                      , [ 'c' , 'a' ]             ] ,
            'a transformed value'             => [ [ Arango::FACETS => [ 'tags' => [ 'val' => 'NEW,SALE' , 'alt' => 'upper' ] ] ] , [ 'a' , 'b' , 'e' ]       ] ,
            'a field of a list of objects'    => [ [ Arango::FACETS => [ 'shop' => 's1,s2' ] ]                                    , [ 'e' , 'a' ]             ] ,
            'more values than a lookup takes' => [ [ Arango::FACETS => [ 'tags' => [ ...range( 1 , 150 ) , 'sale' , 'new' ] ] ]   , [ 'b' , 'e' , 'a' ]       ] ,
        ] ;
    }

    #[DataProvider( 'lists' )]
    public function testTheListIsRestrictedThenRanked( array $init , array $expected ) :void
    {
        $this->assertSame( $expected , $this->keys( $init ) ) ;
    }

    public function testTheCountsAndTheBoundsReadTheSameDocuments() :void
    {
        $init = [ Arango::FACETS => [ ...self::FACETS , 'category' => 'x' ] ] ;

        $this->assertSame( 3 , $this->model()->count( $init ) ) ;
        $this->assertSame( 1 , count( $this->model()->facetCounts( [ ...$init , Arango::FACET_COUNTS => 'category' ] )[ 'category' ] ) ) ;
        $this->assertSame( 3 , $this->model()->bounds( [ ...$init , Arango::BOUNDS => 'pages' ] )[ 'pages' ][ 'count' ] ) ;
    }
}
