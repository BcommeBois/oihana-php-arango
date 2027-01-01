<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\Logic;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Search;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function oihana\arango\db\binds\aqlBindRef;
use function oihana\init\initConfig;

/**
 * Live proof that a View leaves out the lists the response shows in part (`Field::WHERE`) : neither the documents found nor their
 * order depend on them. The other fields of the View are still searched.
 */
#[Group( 'integration' )]
final class RestrictedListViewIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_restricted_view_it' ;

    private const string PEOPLE = 'people' ;
    private const string VIEW   = 'peopleView' ;

    private const array FIELDS = [ 'name' => 3 , 'homes[*].city' => 1 , 'contact.homes[*].city' => 1 ] ;

    protected static function seed( Database $db ) :void
    {
        $people = $db->collection( self::PEOPLE ) ;
        $people->create() ;

        $homes = static fn( array $homes ) :array => array_map( static fn( string $city , string $region ) :array => [ 'city' => $city , 'region' => $region ] , array_keys( $homes ) , $homes ) ;

        foreach
        ([
            'alice'  => [ 'Alice Martin' , [ 'Lyon' => 'south' , 'Lille' => 'north' ] ] ,
            'bob'    => [ 'Bob Martin'   , [ 'Lyon' => 'south' ] ] ,
            'martin' => [ 'Martin'       , [ 'Martin' => 'north' , 'Nice' => 'south' ] ] ,
            'zoe'    => [ 'Zoe Lille'    , [ 'Nantes' => 'west' ] ] ,
        ] as $key => [ $name , $cities ] )
        {
            $people->insert( [ '_key' => $key , 'name' => $name , 'homes' => $homes( $cities ) , 'contact' => [ 'homes' => $homes( $cities ) ] ] ) ;
        }

        // The View is created once, with every field : what a model searches is decided by the query.
        self::model( [] , true ) ;

        for ( $attempt = 0 ; $attempt < 150 ; $attempt++ )
        {
            if ( iterator_to_array( $db->query( 'FOR d IN ' . self::VIEW . ' COLLECT WITH COUNT INTO total RETURN total' ) , false ) === [ 4 ] )
            {
                return ;
            }
            usleep( 100_000 ) ;
        }
    }

    private static function model( array $view = [] , bool $isOpen = false ) :Documents
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $homes =
        [
            Field::FILTER => Filter::MAP ,
            Field::FIELDS => [ 'city' => [] ] ,
            ...( $isOpen ? [] : [ Field::WHERE => [ 'region' , 'in' , aqlBindRef( 'regions' ) ] ] ) ,
        ] ;

        return new Documents( $container ,
        [
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ,
            AQL::COLLECTION  => self::PEOPLE ,
            AQL::FIELDS      => [ '_key' => [] , 'homes' => $homes , 'contact' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'homes' => $homes ] ] ] ,
            AQL::SORTABLE    => [ '_key' ] ,
            AQL::VIEW        => [ Search::NAME => self::VIEW , Search::ANALYZER => 'text_en' , Search::FIELDS => self::FIELDS , ...$view ] ,
        ]) ;
    }

    private function keys( Documents $model , string $search , bool $isOpen = false ) :array
    {
        return array_map
        (
            static fn( object $document ) :string => $document->_key ,
            $model->list( [ Arango::SEARCH => $search , AQL::BINDS => $isOpen ? [] : [ 'regions' => [ 'south' ] ] ] )
        ) ;
    }

    /**
     * @return array<string,array{0:string,1:array}>
     */
    public static function searches() :array
    {
        $searches = [] ;

        foreach ( [ 'Alice' , 'Martin' , 'Lille' , 'Lyon' , 'Alice Lille' , 'Lyon,Zoe' , 'Lile' ] as $search )
        {
            $searches[ $search ]             = [ $search , [] ] ;
            $searches[ $search . ' fuzzy'  ] = [ $search , [ Search::FUZZY    => 1 ] ] ;
            $searches[ $search . ' phrase' ] = [ $search , [ Search::PHRASE   => true ] ] ;
            $searches[ $search . ' every'  ] = [ $search , [ Search::OPERATOR => Logic::AND ] ] ;
            $searches[ $search . ' across' ] = [ $search , [ Search::OPERATOR => Logic::AND , Search::ACROSS => true ] ] ;
        }

        return $searches ;
    }

    /**
     * The same documents, in the same order, as a View that does not declare the lists.
     */
    #[DataProvider( 'searches' )]
    public function testTheListIsLeftOutOfTheSearch( string $search , array $view ) :void
    {
        $without  = self::model( [ ...$view , Search::FIELDS => [ 'name' => 3 ] ] , true ) ;
        $expected = $this->keys( $without , $search , true ) ;

        $this->assertSame( $expected , $this->keys( self::model( $view ) , $search ) ) ;
        $this->assertSame( count( $expected ) , self::model( $view )->count( [ Arango::SEARCH => $search ] ) ) ;
    }

    /**
     * The counterpart of the comparison above : the name still answers, and a model that shows the whole list still searches it.
     */
    public function testTheOtherFieldsStillAnswer() :void
    {
        $this->assertSame( [ 'alice' ] , $this->keys( self::model() , 'Alice' ) ) ;
        $this->assertSame( [ 'zoe' ]   , $this->keys( self::model() , 'Lille' ) ) ;
        $this->assertEqualsCanonicalizing( [ 'alice' , 'zoe' ] , $this->keys( self::model( [] , true ) , 'Lille' , true ) ) ;
    }

    /**
     * A View that searches nothing but such a list finds nothing, and never the whole collection.
     */
    public function testAViewOfSuchListsOnlyFindsNothing() :void
    {
        $model = self::model( [ Search::FIELDS => [ 'homes[*].city' => 1 ] ] ) ;

        $this->assertSame( [] , $this->keys( $model , 'Lyon' ) ) ;
        $this->assertSame( 0  , $model->count( [ Arango::SEARCH => 'Lyon' ] ) ) ;
    }

    /**
     * The index is unchanged : the View of the server still matches its declaration.
     */
    public function testTheViewKeepsItsDeclaration() :void
    {
        $this->assertSame( [] , self::model()->viewDiff()->changes ) ;
    }
}
