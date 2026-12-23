<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\clients\collection\indexes\PersistentIndex;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterType;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof that « the list holds this value », asked on a simple list (`tags`) by a filter
 * or by a facet, is answered through an index on that list — and that it answers what the
 * array comparison operator answered, which reads every document.
 *
 * The seed holds every shape a list may have : empty, absent, `null`, a string where a list
 * is expected, a `null` inside, numbers, numbers written as strings, a list of lists.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class SimpleListIndexIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_simple_list_index_it' ;

    private const string COLLECTION = 'articles' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $articles = $db->collection( self::COLLECTION ) ;
        $articles->create() ;

        $lists =
        [
            'two'     => [ 'a' , 'b' ] ,
            'twice'   => [ 'a' , 'a' ] ,
            'empty'   => [] ,
            'none'    => null ,
            'string'  => 'a' ,
            'hole'    => [ null , 'a' ] ,
            'numbers' => [ 1 , 2 ] ,
            'digits'  => [ '1' ] ,
            'nested'  => [ [ 'a' ] ] ,
            'boolean' => [ true ] ,
        ] ;

        foreach ( $lists as $key => $tags )
        {
            $articles->insert( [ '_key' => $key , 'tags' => $tags , 'labels' => $tags ] ) ;
        }

        $articles->insert( [ '_key' => 'absent' ] ) ;

        // Enough documents for a full read and a lookup to tell apart in a plan.
        for ( $i = 0 ; $i < 200 ; $i++ )
        {
            $articles->insert( [ '_key' => "f$i" , 'tags' => [ "F$i" ] , 'labels' => [ "F$i" ] ] ) ;
        }

        $articles->createIndex( new PersistentIndex( fields : [ 'tags[*]' ] ) ) ;
        $articles->createIndex( new PersistentIndex( fields : [ 'labels[*]' ] , sparse : true ) ) ;
    }

    /**
     * @return array<string,array{0:array<string,mixed>,1:string}>
     */
    public static function questions() :array
    {
        return
        [
            'any.eq'                   => [ [ Arango::FILTER => [ 'key' => 'tags'   , 'op' => 'any.eq' , 'val' => 'a'           ] ] , 'tags[*]'   ] ,
            'any.in'                   => [ [ Arango::FILTER => [ 'key' => 'tags'   , 'op' => 'any.in' , 'val' => [ 'a' , 'b' ] ] ] , 'tags[*]'   ] ,
            'quant any'                => [ [ Arango::FILTER => [ 'key' => 'tags'   , 'val' => 'a'     , 'quant' => 'any'       ] ] , 'tags[*]'   ] ,
            'any.in, a sparse index'   => [ [ Arango::FILTER => [ 'key' => 'labels' , 'op' => 'any.in' , 'val' => [ 'a' , 'b' ] ] ] , 'labels[*]' ] ,
            'a facet'                  => [ [ Arango::FACETS => [ 'tags'   => 'a,b' ] ] , 'tags[*]'   ] ,
            'a facet, a sparse index'  => [ [ Arango::FACETS => [ 'labels' => 'a'   ] ] , 'labels[*]' ] ,
        ] ;
    }

    /**
     * 🚨 The point of the batch : the list is looked up in its index, no document is read to be tested.
     *
     * @param array<string,mixed> $init
     *
     * @throws ArangoException
     */
    #[DataProvider( 'questions' )]
    public function testTheListIsLookedUpInItsIndex( array $init , string $field ) :void
    {
        $indexes = $this->model()->explainList( $init )->indexesUsed() ;

        $this->assertNotSame( [] , $indexes , 'the list should be looked up in its index' ) ;
        $this->assertSame( [ $field ] , $indexes[ 0 ]->fields ) ;
    }

    /**
     * The reason the batch exists, kept in sight : the array operator reads no index. The day
     * ArangoDB learns to, this turns red and says the other spelling is no longer needed.
     *
     * @throws ArangoException
     */
    public function testTheArrayOperatorReadsNoIndex() :void
    {
        foreach ( [ 'doc.tags ANY == @v' , 'TO_ARRAY([@v]) ANY IN doc.tags' ] as $condition )
        {
            $plan = $this->model()->explain( 'FOR doc IN ' . self::COLLECTION . ' FILTER ' . $condition . ' RETURN doc' , [ 'v' => 'a' ] ) ;

            $this->assertSame( [] , $plan->indexesUsed() , $condition ) ;
        }
    }

    /**
     * @return array<string,array{0:mixed}>
     */
    public static function values() :array
    {
        return
        [
            'a string'           => [ 'a'    ] ,
            'another string'     => [ 'b'    ] ,
            'a number'           => [ 1      ] ,
            'a digit'            => [ '1'    ] ,
            'a boolean'          => [ true   ] ,
            'a null'             => [ null   ] ,
            'carried by none'    => [ 'z'    ] ,
            'an empty string'    => [ ''     ] ,
        ] ;
    }

    /**
     * Whatever the index does, the documents are those the array operator names — on every shape
     * of the seed, with the two indexes.
     *
     * @throws ArangoException
     */
    #[DataProvider( 'values' )]
    public function testTheListAnswersWhatTheArrayOperatorAnswers( mixed $value ) :void
    {
        $expected = $this->keys( self::$db->query( 'FOR doc IN ' . self::COLLECTION . ' FILTER doc.tags ANY == @v RETURN doc._key' , [ 'v' => $value ] ) ) ;

        foreach ( [ 'tags' , 'labels' ] as $key )
        {
            foreach
            (
                [
                    'any.eq'    => [ Arango::FILTER => [ 'key' => $key , 'op' => 'any.eq' , 'val' => $value         ] ] ,
                    'any.in'    => [ Arango::FILTER => [ 'key' => $key , 'op' => 'any.in' , 'val' => [ $value ]     ] ] ,
                    'quant any' => [ Arango::FILTER => [ 'key' => $key , 'val' => $value  , 'quant' => 'any'        ] ] ,
                    'a facet'   => [ Arango::FACETS => [ $key => [ $value ] ] ] ,
                ]
                as $label => $init
            )
            {
                $this->assertSame( $expected , $this->keys( $this->model()->list( $init ) ) , $key . ' ' . $label ) ;
            }
        }
    }

    /**
     * Named once, so that the comparison above is not one of two empty lists : a list that holds
     * the value twice comes back once ; a string and a list of lists do not come back.
     *
     * @throws ArangoException
     */
    public function testTheDocumentsHoldingTheValueComeBackOnce() :void
    {
        $model = $this->model() ;
        $init  = [ Arango::FILTER => [ 'key' => 'tags' , 'op' => 'any.in' , 'val' => [ 'a' , 'b' ] ] ] ;

        $this->assertSame( [ 'hole' , 'twice' , 'two' ] , $this->keys( $model->list( $init ) ) ) ;
        $this->assertSame( 3 , $model->count( $init ) ) ;
    }

    /**
     * The sorted names of what a read answered — documents or bare keys.
     *
     * @param iterable<mixed> $rows
     *
     * @return array<int,string>
     */
    private function keys( iterable $rows ) :array
    {
        $keys = [] ;

        foreach ( $rows as $row )
        {
            $keys[] = (string) ( is_object( $row ) ? $row->_key : ( is_array( $row ) ? $row[ '_key' ] : $row ) ) ;
        }

        sort( $keys ) ;

        return $keys ;
    }

    private function model() :Documents
    {
        $configDir = dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ;
        $config    = initConfig( basePath: $configDir ) ;
        $arango    = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container ,
        [
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ,
            AQL::COLLECTION  => self::COLLECTION ,
            AQL::LAZY        => false ,
            AQL::FILTERS     => [ 'tags' => FilterType::ARRAY , 'labels' => FilterType::ARRAY ] ,
            Arango::FACETS   => [ 'tags' => [ Facet::TYPE => Facet::IN ] , 'labels' => [ Facet::TYPE => Facet::LIST_FIELD ] ] ,
        ]) ;
    }
}
