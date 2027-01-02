<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Facet;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function oihana\init\initConfig;

/**
 * Live proof, for a call written in PHP, that facets which are not given by name are refused by every method that reads
 * them : left out, they would answer Zoé, who lives in Nantes, to a call that asks for Lyon.
 */
#[Group( 'integration' )]
final class UnreadableFacetsIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_unreadable_facets_it' ;

    private const string COLLECTION = 'users' ;

    protected static function seed( Database $db ) :void
    {
        $users = $db->collection( self::COLLECTION ) ;
        $users->create() ;
        $users->insert( [ '_key' => 'alice' , 'city' => 'Lyon'   , 'age' => 30 , 'modified' => '2026-01-01T00:00:00.000Z' ] ) ;
        $users->insert( [ '_key' => 'bob'   , 'city' => 'Lyon'   , 'age' => 40 , 'modified' => '2026-01-02T00:00:00.000Z' ] ) ;
        $users->insert( [ '_key' => 'zoe'   , 'city' => 'Nantes' , 'age' => 50 , 'modified' => '2026-01-03T00:00:00.000Z' ] ) ;
    }

    private function users() :Documents
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container ,
        [
            AQL::DATABASE   => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ,
            AQL::COLLECTION => self::COLLECTION ,
            AQL::LAZY       => false ,
            AQL::BOUNDS     => [ 'age' => 'age' ] ,
            AQL::SORTABLE   => [ 'city' , '_key' ] ,
            Arango::FACETS  => [ 'city' => [ Facet::TYPE => Facet::FIELD ] ] ,
        ]) ;
    }

    /**
     * What each method answers for these facets.
     *
     * @return array<string, callable():mixed>
     */
    private function calls( mixed $facets ) :array
    {
        $users = $this->users() ;
        $init  = [ Arango::FACETS => $facets , Arango::SORT => '_key' ] ;
        $keys  = static fn( iterable $documents ) :array => array_map( static fn( $user ) => $user->_key , [ ...$documents ] ) ;

        return
        [
            'list'        => static fn() => $keys( $users->list( $init ) ) ,
            'stream'      => static fn() => $keys( $users->stream( $init ) ) ,
            'count'       => static fn() => $users->count( $init ) ,
            'last'        => static fn() => $users->last( $init )->_key ,
            'bounds'      => static fn() => $users->bounds( [ ...$init , Arango::BOUNDS => [ 'age' ] ] )[ 'age' ][ 'max' ] ,
            'facetCounts' => static fn() => count( $users->facetCounts( [ ...$init , Arango::FACET_COUNTS => [ 'city' ] ] )[ 'city' ] ) ,
        ] ;
    }

    public function testFacetsGivenByNameNarrowEveryMethod() :void
    {
        $answers = array_map( static fn( callable $call ) => $call() , $this->calls( [ 'city' => 'Lyon' ] ) ) ;

        $this->assertSame( [ 'list' => [ 'alice' , 'bob' ] , 'stream' => [ 'alice' , 'bob' ] , 'count' => 2 , 'last' => 'bob' , 'bounds' => 40 , 'facetCounts' => 1 ] , $answers ) ;
    }

    public function testNothingChosenAnswersEveryDocument() :void
    {
        foreach( [ null , [] ] as $nothing )
        {
            $answers = array_map( static fn( callable $call ) => $call() , $this->calls( $nothing ) ) ;

            $this->assertSame( [ 'list' => [ 'alice' , 'bob' , 'zoe' ] , 'stream' => [ 'alice' , 'bob' , 'zoe' ] , 'count' => 3 , 'last' => 'zoe' , 'bounds' => 50 , 'facetCounts' => 2 ] , $answers ) ;
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unreadable() :array
    {
        return
        [
            'a JSON text' => [ '{"city":"Lyon"}'             ] ,
            'an object'   => [ (object) [ 'city' => 'Lyon' ] ] ,
            'a boolean'   => [ false                         ] ,
        ] ;
    }

    #[DataProvider( 'unreadable' )]
    public function testFacetsThatAreNotGivenByNameAreRefusedByEveryMethod( mixed $facets ) :void
    {
        $answers = [] ;

        foreach( $this->calls( $facets ) as $method => $call )
        {
            try
            {
                $answers[ $method ] = $call() ;
            }
            catch( RequestValidationException $error )
            {
                $answers[ $method ] = $error->getCode() ;
            }
        }

        $this->assertSame( array_fill_keys( [ 'list' , 'stream' , 'count' , 'last' , 'bounds' , 'facetCounts' ] , 400 ) , $answers ) ;
    }
}
