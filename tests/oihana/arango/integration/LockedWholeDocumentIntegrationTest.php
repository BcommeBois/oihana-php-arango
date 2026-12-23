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
 * Live proof that a model does not serve its **whole document** when it holds a locked field.
 *
 * A read without any field to project — the skin keeps none, only another skin has some — answers the stored document.
 * It would give the locked fields with the others : without the right, the document stays closed.
 *
 * The counterpart of {@see LockedLinkedServingIntegrationTest}, which covers what a relation serves.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class LockedWholeDocumentIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_locked_whole_it' ;

    private const string LEADS = 'leads' ;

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

        $db->collection( self::STAFF )->insert( [ '_key' => 'ann' , 'name' => 'ann' , 'salary' => 5000 , 'team' => 'alpha' ] ) ;
        $db->collection( self::TEAMS )->insert( [ '_key' => 'alpha' , 'name' => 'alpha' ] ) ;
        $db->collection( self::LEADS )->insert( [ '_from' => self::TEAMS . '/alpha' , '_to' => self::STAFF . '/ann' ] ) ;
    }

    /**
     * The declarations that leave the skin `main` without any field, though the model locks one.
     *
     * @return array<string,array{0:array<string,mixed>}>
     */
    public static function models() :array
    {
        $salary = [ 'salary' => [ Field::REQUIRES => self::SUBJECT ] ] ;

        return
        [
            'a field of another skin'       => [ [ AQL::FIELDS      => [ 'salary' => [ ...$salary[ 'salary' ] , Field::SKINS => [ 'full' ] ] ] ] ] ,
            'the fields of another skin'    => [ [ AQL::SKIN_FIELDS => [ 'full' => $salary ] ] ] ,
            'an empty skin'                 => [ [ AQL::FIELDS      => $salary , AQL::SKIN_FIELDS => [ 'main' => [] ] ] ] ,
        ] ;
    }

    #[DataProvider( 'models' )]
    public function testTheWholeDocumentStaysClosedWithoutTheRight( array $model ) :void
    {
        $staff = $this->staff( $model ) ;
        $init  = [ Arango::SKIN => 'main' , Arango::VALUE => 'ann' ] ;

        foreach ( [ 'list' , 'get' , 'last' ] as $read )
        {
            $this->assertSame( []   , $this->read( $staff , $read , $init , false ) , $read ) ;
            $this->assertSame( 5000 , $this->read( $staff , $read , $init , true  )[ 'salary' ] , $read ) ;
            $this->assertSame( 5000 , $this->read( $staff , $read , $init , null  )[ 'salary' ] , $read ) ;
        }
    }

    /**
     * A read of one property ({@see Arango::IN}) gives it, unless it is the locked one.
     */
    #[DataProvider( 'models' )]
    public function testAPropertyReadAloneFollowsItsOwnLock( array $model ) :void
    {
        $staff = $this->staff( $model ) ;
        $init  = [ Arango::SKIN => 'main' , Arango::VALUE => 'ann' ] ;

        $this->assertSame( []                    , $this->read( $staff , 'get' , [ ...$init , Arango::IN     => 'salary'      ] , false ) ) ;
        $this->assertSame( [ 'name' => 'ann' ]   , $this->read( $staff , 'get' , [ ...$init , Arango::IN     => 'name'        ] , false ) ) ;
        $this->assertSame( [ 'name' => 'ann' ]   , $this->read( $staff , 'get' , [ ...$init , Arango::FIELDS => 'name,salary' ] , false ) ) ;
        $this->assertSame( 5000                  , $this->read( $staff , 'get' , [ ...$init , Arango::IN     => 'salary'      ] , true  )[ 'salary' ] ) ;
    }

    /**
     * The relations of the model carry their own locks : an open one still comes with the closed document.
     */
    public function testTheOpenRelationsAreStillServed() :void
    {
        $team  = static fn( array $more ) :array => [ AQL::MODEL => self::TEAMS , AQL::FIELDS => [ 'name' => [] ] , Arango::SOURCE => 'team' , ...$more ] ;
        $model =
        [
            AQL::SKIN_FIELDS => [ 'full' =>
            [
                'salary' => [ Field::REQUIRES => self::SUBJECT ] ,
                'hidden' => [ Field::REQUIRES => self::SUBJECT , Field::FILTER => Filter::JOIN ] ,
            ]] ,
            AQL::JOINS =>
            [
                'group'  => $team( [] ) ,
                'closed' => $team( [ AQL::REQUIRES => self::SUBJECT ] ) , // locked by its definition
                'hidden' => $team( [] ) ,                                 // locked by its field
            ] ,
        ] ;

        $this->assertSame( [ 'group' => [ [ 'name' => 'alpha' ] ] ] , $this->read( $this->staff( $model ) , 'get' , [ Arango::SKIN => 'main' , Arango::VALUE => 'ann' ] , false ) ) ;
    }

    /**
     * The vertices of a traversal are read as the related model reads itself.
     */
    public function testATraversalKeepsTheWholeDocumentClosed() :void
    {
        [ $base , $container ] = $this->context() ;

        $staff = $this->staff( [ AQL::SKIN_FIELDS => [ 'full' => [ 'salary' => [ Field::REQUIRES => self::SUBJECT ] ] ] ] ) ;
        $teams = new Documents( $container , [ ...$base , AQL::COLLECTION => self::TEAMS ] ) ;
        $edges = new Edges( $container , [ ...$base , AQL::COLLECTION => self::LEADS , AQL::FROM => $teams , AQL::TO => $staff ] ) ;
        $read  = fn( bool $granted ) :array => json_decode( json_encode( $edges->getVertices( Traversal::OUTBOUND , 'alpha' , [ Arango::AUTHORIZER => static fn() :bool => $granted ] ) ) , true ) ;

        $this->assertSame( [ [] ] , $read( false ) ) ;
        $this->assertSame( 5000   , $read( true )[ 0 ][ 'salary' ] ) ;
    }

    /**
     * Without a locked field, the whole document is still what a model without fields serves.
     */
    public function testADocumentWithoutALockIsServedAsAWhole() :void
    {
        foreach ( [ [] , [ AQL::SKIN_FIELDS => [ 'full' => [ 'salary' => [] ] ] ] ] as $model )
        {
            $this->assertSame( 5000 , $this->read( $this->staff( $model ) , 'get' , [ Arango::SKIN => 'main' , Arango::VALUE => 'ann' ] , false )[ 'salary' ] ) ;
        }
    }

    /**
     * What every model of the test shares, and its container.
     *
     * @return array{0:array<string,mixed>,1:Container}
     */
    private function context() :array
    {
        $config    = initConfig( basePath : dirname( __DIR__ , 4 ) . '/configs' , file : 'config.toml' )[ 'arango' ] ?? [] ;
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return [ [ Arango::DATABASE => new ArangoDB( [ ...$config , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) , AQL::LAZY => false ] , $container ] ;
    }

    /**
     * The first document of a read, as a client receives it.
     *
     * @param Documents           $model   The model.
     * @param string              $method  The read.
     * @param array<string,mixed> $init    What it asks for.
     * @param bool|null           $granted Whether the caller holds the right ; `null` without any check.
     *
     * @return array<string,mixed>
     */
    private function read( Documents $model , string $method , array $init , ?bool $granted ) :array
    {
        $init   = $granted === null ? $init : [ ...$init , Arango::AUTHORIZER => static fn() :bool => $granted ] ;
        $answer = json_decode( json_encode( $model->$method( $init ) ) , true ) ;

        return $method === 'list' ? $answer[ 0 ] : $answer ;
    }

    /**
     * The staff model, with the fields and the relations given.
     *
     * @param array<string,mixed> $declared
     */
    private function staff( array $declared ) :Documents
    {
        [ $base , $container ] = $this->context() ;

        $container->set( self::TEAMS , new Documents( $container , [ ...$base , AQL::COLLECTION => self::TEAMS ] ) ) ;

        return new Documents( $container , [ ...$base , AQL::COLLECTION => self::STAFF , ...$declared ] ) ;
    }
}
