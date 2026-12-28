<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof that a read of one property ({@see Arango::IN}) only answers this property.
 *
 * When the skin of the request did not serve it, or when the model did not declare it, the read answered the whole
 * document with every relation of the model.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class NamedPropertyReadIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_named_property_it' ;

    private const string BOOKS = 'books' ;

    private const string GENRES = 'genres' ;

    private const string PEOPLE = 'people' ;

    private const string SUBJECT = 'books:private' ;

    private const string WROTE = 'wrote' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $db->collection( self::BOOKS  )->create() ;
        $db->collection( self::GENRES )->create() ;
        $db->collection( self::PEOPLE )->create() ;
        $db->collection( self::WROTE  )->create( [ 'type' => 3 ] ) ;

        $db->collection( self::GENRES )->insert( [ '_key' => 'g1' , 'name' => 'crime' ] ) ;
        $db->collection( self::PEOPLE )->insert( [ '_key' => 'ann' , 'name' => 'Ann' ] ) ;
        $db->collection( self::WROTE  )->insert( [ '_from' => self::PEOPLE . '/ann' , '_to' => self::BOOKS . '/1' ] ) ;
        $db->collection( self::BOOKS  )->insert
        ([
            '_key'    => '1' ,
            'title'   => 'Novel' ,
            'pages'   => 120 ,
            'salary'  => 9 ,
            'cost'    => 7 ,
            'note'    => 'free' ,
            'my-code' => 'X1' ,
            'nothing' => null ,
            'genre'   => 'g1' ,
        ]) ;
    }

    /**
     * The names asked with the skin `main`, and the whole answer.
     *
     * @return array<string,array{0:string,1:array<string,mixed>}>
     */
    public static function reads() :array
    {
        return
        [
            'a field the skin serves'          => [ 'title'      , [ 'title'   => 'Novel' ]                   ] ,
            'a field the skin does not serve'  => [ 'pages'      , [ 'pages'   => 120 ]                       ] ,
            'an attribute under another name'  => [ 'wage'       , [ 'wage'    => 9 ]                         ] ,
            'an edge the skin does not serve'  => [ 'author'     , [ 'author'  => [ 'name' => 'Ann' ] ]       ] ,
            'a join the skin does not serve'   => [ 'genre'      , [ 'genre'   => [ 'name' => 'crime' ] ]     ] ,
            'a join no field declares'         => [ 'shelf'      , [ 'shelf'   => [ [ 'name' => 'crime' ] ] ] ] ,
            'an attribute nothing declares'    => [ 'note'       , [ 'note'    => 'free' ]                    ] ,
            'a name with a hyphen'             => [ 'my-code'    , [ 'my-code' => 'X1' ]                      ] ,
            'a value stored as null'           => [ 'nothing'    , [ 'nothing' => null ]                      ] ,
            'an attribute that does not exist' => [ 'unknown'    , []                                         ] ,
            'a dotted name'                    => [ 'genre.name' , []                                         ] ,
            'two names'                        => [ 'pages,note' , [ 'note'    => 'free' , 'pages' => 120 ]   ] ,
            'an empty name'                    => [ ''           , []                                         ] ,
        ] ;
    }

    /**
     * @param array<string,mixed> $expected
     */
    #[DataProvider( 'reads' )]
    public function testOnlyTheNamedPropertyIsAnswered( string $in , array $expected ) :void
    {
        $init = [ Arango::SKIN => 'main' , Arango::VALUE => '1' , Arango::IN => $in ] ;

        foreach ( [ null , false , true ] as $granted ) // no check, then without and with the right on another field
        {
            foreach ( [ false , true ] as $perSkin )
            {
                $this->assertEquals( $expected , $this->read( 'get'  , $init , $granted , $perSkin ) ) ;
                $this->assertEquals( $expected , $this->read( 'list' , $init , $granted , $perSkin ) ) ;
            }
        }
    }

    /**
     * The locked field is refused by its name, and given with the right.
     */
    public function testTheLockedPropertyFollowsItsLock() :void
    {
        $init = [ Arango::SKIN => 'main' , Arango::VALUE => '1' , Arango::IN => 'cost' ] ;

        foreach ( [ false , true ] as $perSkin )
        {
            $this->assertSame( []              , $this->read( 'get' , $init , false , $perSkin ) ) ;
            $this->assertSame( [ 'cost' => 7 ] , $this->read( 'get' , $init , true  , $perSkin ) ) ;
        }
    }

    /**
     * The answer does not depend on the skin : the one that serves the property gives the same.
     */
    public function testTheSkinThatServesThePropertyGivesTheSame() :void
    {
        foreach ( [ 'pages' , 'wage' , 'author' , 'genre' ] as $name )
        {
            $init = [ Arango::VALUE => '1' , Arango::IN => $name ] ;
            $full = $this->read( 'get' , [ ...$init , Arango::SKIN => 'full' ] , null ) ;

            $this->assertNotEmpty( $full , $name ) ;
            $this->assertSame( $full , $this->read( 'get' , [ ...$init , Arango::SKIN => 'main'    ] , null ) , $name ) ;
            $this->assertSame( $full , $this->read( 'get' , [ ...$init , Arango::SKIN => 'unknown' ] , null ) , $name ) ;
            $this->assertSame( $full , $this->read( 'get' , $init                                    , null ) , $name ) ; // as after a PATCH
        }
    }

    /**
     * The first document of a read, as a client receives it.
     *
     * @param string              $method  The read.
     * @param array<string,mixed> $init    What it asks for.
     * @param bool|null           $granted Whether the caller holds the right ; `null` without any check.
     * @param bool                $perSkin Whether each skin of the model has its own projection.
     *
     * @return array<string,mixed>
     */
    private function read( string $method , array $init , ?bool $granted , bool $perSkin = false ) :array
    {
        $init   = $granted === null ? $init : [ ...$init , Arango::AUTHORIZER => static fn() :bool => $granted ] ;
        $answer = json_decode( json_encode( $this->books( $perSkin )->$method( $init ) ) , true ) ;

        return $method === 'list' ? $answer[ 0 ] : $answer ;
    }

    /**
     * The books, with fields of the skin `full`, a locked one, and the two kinds of relations.
     *
     * @param bool $perSkin Whether each skin has its own projection, instead of a mark on each field.
     */
    private function books( bool $perSkin = false ) :Documents
    {
        $config    = initConfig( basePath : dirname( __DIR__ , 4 ) . '/configs' , file : 'config.toml' )[ 'arango' ] ?? [] ;
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $base = [ Arango::DATABASE => new ArangoDB( [ ...$config , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) , AQL::LAZY => false ] ;
        $full = [ Field::SKINS => [ 'full' ] ] ;
        $name = [ AQL::FIELDS => [ 'name' => Filter::DEFAULT ] ] ;

        $container->set( self::GENRES , new Documents( $container , [ ...$base , AQL::COLLECTION => self::GENRES ] ) ) ;
        $container->set( self::PEOPLE , new Documents( $container , [ ...$base , AQL::COLLECTION => self::PEOPLE ] ) ) ;
        $container->set( self::WROTE  , new Edges( $container , [ ...$base , AQL::COLLECTION => self::WROTE , AQL::FROM => $container->get( self::PEOPLE ) , AQL::TO => self::BOOKS ] ) ) ;

        $fields =
        [
            'title'  => Filter::DEFAULT ,
            'pages'  => $full ,
            'wage'   => [ Field::NAME     => 'salary'      , ...$full ] ,
            'cost'   => [ Field::REQUIRES => self::SUBJECT , ...$full ] ,
            'author' => [ Field::FILTER   => Filter::EDGE  , ...$full ] ,
            'genre'  => [ Field::FILTER   => Filter::JOIN  , ...$full ] ,
        ] ;

        return new Documents( $container ,
        [
            ...$base ,
            AQL::COLLECTION => self::BOOKS ,
            ...( $perSkin ? [ AQL::SKIN_FIELDS => [ 'main' => [ 'title' => Filter::DEFAULT ] , 'full' => $fields ] ] : [ AQL::FIELDS => $fields ] ) ,
            AQL::EDGES      =>
            [
                'author' => [ AQL::MODEL => self::WROTE , AQL::DIRECTION => Traversal::INBOUND , ...$name ] ,
            ] ,
            AQL::JOINS      =>
            [
                'genre' => [ AQL::MODEL => self::GENRES , ...$name ] ,
                'shelf' => [ AQL::MODEL => self::GENRES , ...$name , Arango::SOURCE => 'genre' ] ,
            ] ,
        ]) ;
    }
}
