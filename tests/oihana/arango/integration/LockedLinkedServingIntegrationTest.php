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
 * Live proof that a relation never **serves** a locked field of the document it leads to.
 *
 * A team shows its lead, through an edge and through a stored key, with a list of fields of its own. Whatever that
 * list asks for, what the staff model locks stays out of the answer without the right, and comes back with it.
 *
 * The counterpart of {@see LockedLinkedReadParityIntegrationTest}, which covers the parameters of the request.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class LockedLinkedServingIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_locked_serving_it' ;

    private const string LEADS = 'leads' ;

    private const string SELF = 'staff:self' ;

    private const string STAFF = 'staff' ;

    private const string SUBJECT = 'staff:private' ;

    private const string TEAMS = 'teams' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $db->collection( self::LEADS )->create( [ 'type' => 3 ] ) ;
        $db->collection( self::STAFF )->create() ;
        $db->collection( self::TEAMS )->create() ;

        $db->collection( self::STAFF )->insert
        ([
            '_key'    => 'ann' ,
            'name'    => 'ann' ,
            'salary'  => 5000 ,
            'address' => [ 'zip' => '1000' , 'city' => 'Springfield' ] ,
            'phones'  => [ [ 'label' => 'desk' , 'number' => '555-0100' ] ] ,
        ]) ;
        $db->collection( self::TEAMS )->insert( [ '_key' => 'alpha' , 'lead' => 'ann' ] ) ;
        $db->collection( self::LEADS )->insert( [ '_from' => self::STAFF . '/ann' , '_to' => self::TEAMS . '/alpha' ] ) ;
    }

    /**
     * What the relation asks for, what it serves without the right, and what it serves with it.
     *
     * @return array<string,array{0:array<string,mixed>,1:mixed,2:mixed}>
     */
    private static function servings() :array
    {
        $city    = [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'zip' => [] , 'city'   => [] ] ] ;
        $phones  = [ Field::FILTER => Filter::MAP      , Field::FIELDS => [ 'label' => [] , 'number' => [] ] ] ;
        $address = [ 'zip' => '1000' , 'city' => 'Springfield' ] ;
        $desk    = [ 'label' => 'desk' , 'number' => '555-0100' ] ;
        $self    = [ Field::SELF_REQUIRES => self::SELF ] ;
        $paid    = [ 'salary' , 'ge' , 4000 ] ;

        return
        [
            'the field'                   => [ [ 'name' => [] , 'salary' => [] ]                            , [ 'name' => 'ann' ]                    , [ 'name' => 'ann' , 'salary' => 5000 ] ] ,
            'the field, renamed'          => [ [ 'name' => [] , 'pay' => [ Field::NAME => 'salary' ] ]      , [ 'name' => 'ann' ]                    , [ 'name' => 'ann' , 'pay' => 5000 ] ] ,
            'nothing but the field'       => [ [ 'salary' => [] ]                                           , []                                     , [ 'salary' => 5000 ] ] ,
            'an object as a whole'        => [ [ 'name' => [] , 'address' => [] ]                           , [ 'name' => 'ann' ]                    , [ 'name' => 'ann' , 'address' => $address ] ] ,
            'a sub-field'                 => [ [ 'address' => $city ]                                       , [ 'address' => [ 'zip' => '1000' ] ]   , [ 'address' => $address ] ] ,
            'a sub-field, by its path'    => [ [ 'name' => [] , 'city' => [ Field::NAME => 'address.city' ] ] , [ 'name' => 'ann' ]                  , [ 'name' => 'ann' , 'city' => 'Springfield' ] ] ,
            'a list as a whole'           => [ [ 'name' => [] , 'phones' => [] ]                            , [ 'name' => 'ann' ]                    , [ 'name' => 'ann' , 'phones' => [ $desk ] ] ] ,
            'a sub-field of a list'       => [ [ 'phones' => $phones ]                                      , [ 'phones' => [ [ 'label' => 'desk' ] ] ] , [ 'phones' => [ $desk ] ] ] ,
            'a wrapped field'             => [ [ 'card' => [ Field::FILTER => Filter::WRAP , Field::FIELDS => [ 'name' => [] , 'salary' => [] ] ] ] , [ 'card' => [ 'name' => 'ann' ] ] , [ 'card' => [ 'name' => 'ann' , 'salary' => 5000 ] ] ] ,
            'a condition on the field'    => [ [ 'name' => [] , 'rich' => [ Field::NAME => 'name' , Field::WHEN => $paid ] ] , [ 'name' => 'ann' ]   , [ 'name' => 'ann' , 'rich' => 'ann' ] ] ,
            'a condition inside a list'   => [ [ 'name' => [] , 'phones' => [ Field::FILTER => Filter::MAP , Field::FIELDS => [ 'label' => [] ] , Field::WHERE => [ 'number' , 'eq' , '555-0100' ] ] ] , [ 'name' => 'ann' ] , [ 'name' => 'ann' , 'phones' => [ [ 'label' => 'desk' ] ] ] ] ,

            // What stays allowed.
            'an open field'               => [ [ 'name' => [] ]                                             , [ 'name' => 'ann' ]                    , [ 'name' => 'ann' ] ] ,
            'a number of elements'        => [ [ 'phones' => [ Field::FILTER => Filter::ARRAY_COUNT ] ]     , [ 'phones' => 1 ]                      , [ 'phones' => 1 ] ] ,
            'a right of its own'          => [ [ 'salary' => $self , 'address' => $self ]                   , [ 'salary' => 5000 , 'address' => $address ] , [ 'salary' => 5000 , 'address' => $address ] ] ,
        ] ;
    }

    /**
     * The places the locks may be declared, in the model of the staff.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function locks() :array
    {
        $lock  = [ Field::REQUIRES => self::SUBJECT ] ;
        $open  = [ '_key' => [] , 'name' => [] ] ;
        $bound =
        [
            'salary'  => $lock ,
            'address' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'zip'   => [] , 'city'   => $lock ] ] ,
            'phones'  => [ Field::FILTER => Filter::MAP      , Field::FIELDS => [ 'label' => [] , 'number' => $lock ] ] ,
        ] ;

        return
        [
            'the fields' => [ AQL::FIELDS => [ ...$open , ...$bound ] ] ,
            'one skin'   => [ AQL::FIELDS => $open , AQL::SKIN_FIELDS => [ '*' => $open , 'full' => [ ...$open , ...$bound ] ] ] ,
        ] ;
    }

    /**
     * Every serving, for every place of the locks, through an edge and through a join.
     *
     * @return iterable<string,array{0:string,1:string,2:string}>
     */
    public static function cases() :iterable
    {
        foreach ( array_keys( self::locks() ) as $place )
        {
            foreach ( [ Filter::EDGE , Filter::JOIN ] as $relation )
            {
                foreach ( array_keys( self::servings() ) as $serving )
                {
                    yield $serving . ', ' . $relation . ' — locked in ' . $place => [ $place , $relation , $serving ] ;
                }
            }
        }
    }

    #[DataProvider( 'cases' )]
    public function testARelationServesNoLockedField( string $place , string $relation , string $serving ) :void
    {
        [ $fields , $refused ] = self::servings()[ $serving ] ;

        $this->assertSame( $refused , $this->lead( $place , $relation , [ AQL::FIELDS => $fields ] , self::SELF ) ) ;
    }

    #[DataProvider( 'cases' )]
    public function testTheRightToReadServesThem( string $place , string $relation , string $serving ) :void
    {
        [ $fields , , $granted ] = self::servings()[ $serving ] ;

        $this->assertSame( $granted , $this->lead( $place , $relation , [ AQL::FIELDS => $fields ] , self::SUBJECT , self::SELF ) ) ;
    }

    /**
     * A list of fields the skin leaves empty stands for the whole document : not when it holds a locked field.
     */
    public function testAnEmptyListDoesNotServeTheWholeDocument() :void
    {
        $fields = [ AQL::SKIN => 'main' , AQL::FIELDS => [ 'name' => [ Field::SKINS => [ 'other' ] ] ] ] ;

        foreach ( [ Filter::EDGE , Filter::JOIN ] as $relation )
        {
            $this->assertSame( []   , $this->lead( 'the fields' , $relation , $fields ) ) ;
            $this->assertSame( 5000 , $this->lead( 'the fields' , $relation , $fields , self::SUBJECT )[ 'salary' ] ?? null ) ;
        }
    }

    /**
     * A model whose fields are all locked gives an empty document, by itself and through a relation.
     */
    public function testAModelLockedAsAWholeServesNothing() :void
    {
        foreach ( [ Filter::EDGE , Filter::JOIN ] as $relation )
        {
            $this->assertSame( []                   , $this->lead( [ AQL::FIELDS => [ 'salary' => [ Field::REQUIRES => self::SUBJECT ] ] ] , $relation , [] ) ) ;
            $this->assertSame( [ 'salary' => 5000 ] , $this->lead( [ AQL::FIELDS => [ 'salary' => [ Field::REQUIRES => self::SUBJECT ] ] ] , $relation , [] , self::SUBJECT ) ) ;
        }
    }

    /**
     * Without fields of its own, a relation gives those of the model. When the skin keeps none of them, or when only
     * another skin has some, the whole document stays closed too.
     */
    public function testAModelWithoutFieldsForTheSkinDoesNotServeTheWholeDocument() :void
    {
        $salary = [ 'salary' => [ Field::REQUIRES => self::SUBJECT , Field::SKINS => [ 'full' ] ] ] ;

        foreach ( [ [ AQL::FIELDS => $salary ] , [ AQL::SKIN_FIELDS => [ 'full' => $salary ] ] ] as $model )
        {
            foreach ( [ Filter::EDGE , Filter::JOIN ] as $relation )
            {
                $this->assertSame( []   , $this->lead( $model , $relation , [ AQL::SKIN => 'main' ] ) ) ;
                $this->assertSame( 5000 , $this->lead( $model , $relation , [ AQL::SKIN => 'main' ] , self::SUBJECT )[ 'salary' ] ?? null ) ;
            }
        }
    }

    /**
     * An edge that serves one value of the vertex (`AQL::PROPERTY`) follows its lock, unless it carries a right of its own.
     */
    public function testAnEdgeServesNoLockedValue() :void
    {
        $lead = fn( array $more , string ...$rights ) :mixed => $this->lead( 'one skin' , Filter::EDGE , $more , ...$rights ) ;

        $this->assertNull(          $lead( [ AQL::PROPERTY => 'salary'  ] ) ) ;
        $this->assertNull(          $lead( [ AQL::PROPERTY => 'address' ] ) ) ;
        $this->assertSame( 5000   , $lead( [ AQL::PROPERTY => 'salary'  ] , self::SUBJECT ) ) ;
        $this->assertSame( 'ann'  , $lead( [ AQL::PROPERTY => 'name'    ] ) ) ;
        $this->assertSame( 5000   , $lead( [ AQL::PROPERTY => 'salary' , Field::SELF_REQUIRES => self::SELF ] , self::SELF ) ) ;
    }

    /**
     * The lead of the team, as a client reads it.
     *
     * @param string|array<string,mixed> $place     Where the locks are declared, or the fields of the staff model.
     * @param string                     $filter    The kind of relation.
     * @param array<string,mixed>        $relation  What the relation declares.
     * @param string                     ...$rights The subjects the caller holds.
     */
    private function lead( string|array $place , string $filter , array $relation , string ...$rights ) :mixed
    {
        $config    = initConfig( basePath : dirname( __DIR__ , 4 ) . '/configs' , file : 'config.toml' )[ 'arango' ] ?? [] ;
        $config    = [ ...$config , ArangoConfig::DATABASE => self::$database ] ;
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $base  = [ Arango::DATABASE => new ArangoDB( $config , new NullLogger() ) , AQL::LAZY => false ] ;
        $locks = is_array( $place ) ? $place : self::locks()[ $place ] ;
        $staff = new Documents( $container , [ ...$base , AQL::COLLECTION => self::STAFF , ...$locks ] ) ;
        $ends  = new Documents( $container , [ ...$base , AQL::COLLECTION => self::TEAMS ] ) ;

        $container->set( self::STAFF , $staff ) ;
        $container->set( self::LEADS , new Edges( $container , [ ...$base , AQL::COLLECTION => self::LEADS , AQL::FROM => $staff , AQL::TO => $ends ] ) ) ;

        $teams = new Documents( $container ,
        [
            ...$base ,
            AQL::COLLECTION => self::TEAMS ,
            AQL::FIELDS     => [ 'lead' => [ Field::FILTER => $filter ] ] ,
            ...( $filter === Filter::EDGE
                ? [ AQL::EDGES => [ 'lead' => [ AQL::MODEL => self::LEADS , AQL::DIRECTION => Traversal::INBOUND , ...$relation ] ] ]
                : [ AQL::JOINS => [ 'lead' => [ AQL::MODEL => self::STAFF , ...$relation ] ] ] ) ,
        ]) ;

        $rows = $teams->list( [ Arango::AUTHORIZER => static fn( string $subject ) :bool => in_array( $subject , $rights , true ) ] ) ;

        return array_first( json_decode( json_encode( $rows ) , true ) )[ 'lead' ] ?? null ;
    }
}
