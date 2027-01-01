<?php

namespace tests\oihana\arango\models\traits;

use Closure;

use DI\Container;

use Error;

use Generator;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use stdClass;

use oihana\arango\clients\collection\indexes\InvertedIndex;
use oihana\arango\clients\cursor\enums\CursorField;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\binds\AqlBindReference;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\options\indexes\IndexOptions;
use oihana\arango\db\options\indexes\PersistentIndexOptions;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\traits\ArangoTrait;

use oihana\models\enums\Alter;

use function oihana\arango\db\binds\aqlBindRef;

/**
 * Bare host exposing {@see ArangoTrait} for isolated testing. The protected
 * `$arangodb` reference is injected through the constructor so each test can
 * wire a mock ArangoDB (or leave it null to exercise the nullsafe branches).
 */
class ArangoTraitHost
{
    use ArangoTrait ;

    /** Mirrors the FieldsTrait properties the optional-bind derivation reads. */
    public array $fields     = [] ;
    public array $skinFields = [] ;

    /** Mirrors the EdgesTrait / JoinsTrait relation registries the derivation also reads. */
    public ?array $edges = null ;
    public ?array $joins = null ;

    public function __construct( ?ArangoDB $db = null , ?string $collection = null )
    {
        $this->arangodb   = $db ;
        $this->collection = $collection ;
    }

    /** Nullable view on the protected reference (getDatabase() is typed non-nullable). */
    public function rawDatabase() :?ArangoDB
    {
        return $this->arangodb ;
    }
}

/**
 * Characterization coverage for {@see ArangoTrait} — the thin facade the
 * models expose over the ArangoDB client: collection management delegations,
 * the query seams (getDocuments/getFirstResult/getObject/getResult/
 * streamDocuments), prepareAndExecute, registerProperty, and the
 * initializeCollection / initializeDatabase bootstrap helpers.
 */
#[AllowMockObjectsWithoutExpectations]
#[CoversTrait( ArangoTrait::class )]
class ArangoTraitTest extends TestCase
{
    /**
     * Builds a mock ArangoDB whose `prepare()` / `execute()` chain returns the
     * mock itself, so the trait's `prepareAndExecute()` works, and whose fetch
     * methods return the supplied canned values.
     */
    private function makeArango( array $stub = [] ) :ArangoDB
    {
        $methods = array_unique( array_merge
        (
            [ 'prepare' , 'execute' ] ,
            array_keys( $stub )
        ) ) ;

        $db = $this->getMockBuilder( ArangoDB::class )
            ->disableOriginalConstructor()
            ->onlyMethods( $methods )
            ->getMock() ;

        $db->method( 'prepare' )->willReturnSelf() ;
        $db->method( 'execute' )->willReturnSelf() ;

        foreach ( $stub as $name => $value )
        {
            $db->method( $name )->willReturn( $value ) ;
        }

        return $db ;
    }

    // ---------------------------------------------------------------- collection delegations (nullsafe)

    public function testCollectionDelegationsReturnFalseWhenNoDatabase() :void
    {
        $host = new ArangoTraitHost( null ) ;

        $this->assertFalse( $host->collectionCreate  ( 'c' ) ) ;
        $this->assertFalse( $host->collectionDrop    ( 'c' ) ) ;
        $this->assertFalse( $host->collectionExists  ( 'c' ) ) ;
        $this->assertFalse( $host->collectionRename  ( 'a' , 'b' ) ) ;
        $this->assertFalse( $host->collectionTruncate( 'c' ) ) ;
    }

    public function testCollectionDelegationsForwardToTheDatabase() :void
    {
        $db = $this->getMockBuilder( ArangoDB::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'collectionCreate' , 'collectionDrop' , 'collectionExists' , 'collectionRename' , 'collectionTruncate' ])
            ->getMock() ;

        $db->method( 'collectionCreate'   )->willReturn( true ) ;
        $db->method( 'collectionDrop'     )->willReturn( true ) ;
        $db->method( 'collectionExists'   )->willReturn( true ) ;
        $db->method( 'collectionRename'   )->willReturn( true ) ;
        $db->method( 'collectionTruncate' )->willReturn( true ) ;

        $host = new ArangoTraitHost( $db ) ;

        $this->assertTrue( $host->collectionCreate  ( 'c' ) ) ;
        $this->assertTrue( $host->collectionDrop    ( 'c' ) ) ;
        $this->assertTrue( $host->collectionExists  ( 'c' ) ) ;
        $this->assertTrue( $host->collectionRename  ( 'a' , 'b' ) ) ;
        $this->assertTrue( $host->collectionTruncate( 'c' ) ) ;
    }

    // ---------------------------------------------------------------- simple accessors

    public function testCreateIndexForwardsToTheDatabase() :void
    {
        $db   = $this->makeArango([ 'createIndex' => [ 'id' => 'idx/1' ] ]) ;
        $host = new ArangoTraitHost( $db ) ;

        $this->assertSame( [ 'id' => 'idx/1' ] , $host->createIndex( 'things' , [ 'type' => 'persistent' , 'fields' => [ 'x' ] ] ) ) ;
    }

    public function testFoundRowsExtraAndDatabaseAccessors() :void
    {
        $db   = $this->makeArango([ 'getFoundRows' => 42 , 'getExtra' => [ 'stats' => 1 ] ]) ;
        $host = new ArangoTraitHost( $db ) ;

        $this->assertSame( 42 , $host->foundRows() ) ;
        $this->assertSame( [ 'stats' => 1 ] , $host->getExtra() ) ;
        $this->assertSame( $db , $host->getDatabase() ) ;
    }

    // ---------------------------------------------------------------- the full count belongs to the model

    /**
     * Builds a mock ArangoDB that behaves like the shared connection : it keeps the
     * full count of the LAST query prepared, whichever model ran it.
     *
     * @param array<string,int> $counts The full count each query text reports.
     * @param array             $stub   The canned values of the fetch methods.
     */
    private function makeSharedConnection( array $counts , array $stub = [] ) :ArangoDB
    {
        $db = $this->getMockBuilder( ArangoDB::class )
            ->disableOriginalConstructor()
            ->onlyMethods( array_unique( [ 'prepare' , 'execute' , 'getFoundRows' , 'getFirstResult' , ...array_keys( $stub ) ] ) )
            ->getMock() ;

        $last = 0 ;

        $db->method( 'prepare' )->willReturnCallback( function( array $data ) use ( $db , $counts , &$last ) :ArangoDB
        {
            $last = $counts[ $data[ CursorField::QUERY ] ] ?? 0 ;
            return $db ;
        }) ;

        $db->method( 'execute'      )->willReturnSelf() ;
        $db->method( 'getFoundRows' )->willReturnCallback( function() use ( &$last ) :int { return $last ; } ) ;

        foreach ( $stub as $name => $value )
        {
            $db->method( $name )->willReturn( $value ) ;
        }

        return $db ;
    }

    /**
     * A host whose `Alter::MAP` on `a` runs `$read` once per document.
     */
    private function hostReadingOnAlter( ArangoDB $db , Closure $read ) :ArangoTraitHost
    {
        $host            = new ArangoTraitHost( $db ) ;
        $host->container = new Container() ;
        $host->alters    = [ 'a' => [ Alter::MAP , function( $document , $container , $key , $value ) use ( $read )
        {
            $read() ;
            return $value ;
        } ] ] ;

        return $host ;
    }

    public function testAListKeepsItsCountWhenAnAlterQueriesAnotherModel() :void
    {
        $db    = $this->makeSharedConnection( [ 'LIST' => 5 , 'GET' => 0 ] , [ 'getDocuments' => [ [ 'a' => 1 ] , [ 'a' => 2 ] ] ] ) ;
        $other = new ArangoTraitHost( $db ) ;
        $host  = $this->hostReadingOnAlter( $db , fn() => $other->getFirstResult( 'GET' ) ) ;

        $host->getDocuments( 'LIST' ) ;

        $this->assertSame( 0 , $db->getFoundRows() , 'the connection now tells the last get()' ) ;
        $this->assertSame( 5 , $host->foundRows()  , 'the model still tells its list' ) ;
        $this->assertSame( 0 , $other->foundRows() ) ;
    }

    public function testAListKeepsItsCountWhenAnAlterReadsTheSameModel() :void
    {
        $db   = $this->makeSharedConnection( [ 'LIST' => 5 , 'GET' => 0 ] , [ 'getDocuments' => [ [ 'a' => 1 ] ] ] ) ;
        $host = null ;
        $host = $this->hostReadingOnAlter( $db , function() use ( &$host ) { $host->getFirstResult( 'GET' ) ; } ) ;

        $host->getDocuments( 'LIST' ) ;

        $this->assertSame( 5 , $host->foundRows() ) ;
    }

    public function testTheNextQueryOfTheModelTellsItsOwnCount() :void
    {
        $db   = $this->makeSharedConnection( [ 'LIST' => 5 , 'OTHER' => 7 ] , [ 'getDocuments' => [] ] ) ;
        $host = new ArangoTraitHost( $db ) ;

        $host->getDocuments( 'LIST' ) ;
        $host->getDocuments( 'OTHER' ) ;

        $this->assertSame( 7 , $host->foundRows() ) ;
    }

    public function testAStreamKeepsItsCountAcrossReadsInsideItsLoop() :void
    {
        $rows = static function() :Generator
        {
            yield [ 'b' => 1 ] ;
            yield [ 'b' => 2 ] ;
        } ;

        $db    = $this->makeSharedConnection( [ 'STREAM' => 5 , 'GET' => 0 ] , [ 'streamDocuments' => $rows() ] ) ;
        $host  = new ArangoTraitHost( $db ) ;
        $other = new ArangoTraitHost( $db ) ;

        foreach ( $host->streamDocuments( 'STREAM' ) as $row )
        {
            $other->getFirstResult( 'GET' ) ;
            $host->getFirstResult( 'GET' ) ;
        }

        $this->assertSame( 5 , $host->foundRows() ) ;
    }

    // ---------------------------------------------------------------- query seams

    public function testGetDocumentsReturnsAlteredAndRawResults() :void
    {
        $db   = $this->makeArango([ 'getDocuments' => [ [ 'a' => 1 ] ] ]) ;
        $host = new ArangoTraitHost( $db ) ;

        // no alters configured → alter() is a passthrough
        $this->assertSame( [ [ 'a' => 1 ] ] , $host->getDocuments( 'FOR d IN c RETURN d' ) ) ;
        $this->assertSame( [ [ 'a' => 1 ] ] , $host->getDocuments( 'FOR d IN c RETURN d' , [] , [] , true ) ) ;
    }

    public function testGetFirstResultGetObjectGetResultSeams() :void
    {
        $object = (object) [ 'k' => 'v' ] ;

        $host = new ArangoTraitHost( $this->makeArango
        ([
            'getFirstResult' => 'first' ,
            'getObject'      => $object ,
            'getResult'      => [ 1 , 2 , 3 ] ,
        ]) ) ;

        $this->assertSame( 'first'     , $host->getFirstResult( 'Q' ) ) ;
        $this->assertSame( $object     , $host->getObject( 'Q' ) ) ;
        $this->assertSame( [ 1 , 2 , 3 ] , $host->getResult( 'Q' ) ) ;
    }

    public function testStreamDocumentsYieldsAlteredThenRaw() :void
    {
        $makeGen = static function() :Generator
        {
            yield [ 'a' => 1 ] ;
            yield [ 'b' => 2 ] ;
        };

        // a fresh generator is needed per call (generators are single-use)
        $db = $this->getMockBuilder( ArangoDB::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'prepare' , 'execute' , 'streamDocuments' ])
            ->getMock() ;

        $db->method( 'prepare' )->willReturnSelf() ;
        $db->method( 'execute' )->willReturnSelf() ;
        $db->method( 'streamDocuments' )->willReturnOnConsecutiveCalls( $makeGen() , $makeGen() ) ;

        $host = new ArangoTraitHost( $db ) ;

        $altered = iterator_to_array( $host->streamDocuments( 'Q' ) ) ;          // alter loop branch
        $raw     = iterator_to_array( $host->streamDocuments( 'Q' , [] , [] , true ) ) ; // yield-from branch

        $this->assertSame( [ [ 'a' => 1 ] , [ 'b' => 2 ] ] , $altered ) ;
        $this->assertSame( [ [ 'a' => 1 ] , [ 'b' => 2 ] ] , $raw ) ;
    }

    // ---------------------------------------------------------------- $context forwarded to alter()

    /**
     * Each fetch seam forwards its `$context` argument to the real `alter()`, which
     * hands it to the `Alter::MAP` callbacks as their 6th argument.
     */
    public function testQuerySeamsForwardContextToMapCallbacks() :void
    {
        $seen    = [] ;
        $capture = function( $document , $container , $key , $value , $params , $context = [] ) use ( &$seen )
        {
            $seen[] = $context ;
            return $value ;
        } ;
        $alters = [ 'a' => [ Alter::MAP , $capture ] ] ;
        $ctx    = [ Arango::SKIN => 'full' ] ;

        $makeHost = function( array $stub ) use ( $alters ) :ArangoTraitHost
        {
            $host = new ArangoTraitHost( $this->makeArango( $stub ) ) ;
            $host->container = new Container() ;
            $host->alters    = $alters ;
            return $host ;
        } ;

        $makeHost([ 'getDocuments'   => [ [ 'a' => 1 ] ] ] )->getDocuments  ( 'Q' , [] , [] , false , null , $ctx ) ;
        $makeHost([ 'getObject'      => (object) [ 'a' => 1 ] ] )->getObject( 'Q' , [] , [] , false , null , $ctx ) ;
        $makeHost([ 'getFirstResult' => [ 'a' => 1 ] ] )->getFirstResult    ( 'Q' , [] , [] , false , null , $ctx ) ;
        $makeHost([ 'getResult'      => [ [ 'a' => 1 ] ] ] )->getResult      ( 'Q' , [] , [] , false , null , $ctx ) ;

        // streamDocuments must return a Generator (single-use), not an array.
        $gen = ( static function() { yield [ 'a' => 1 ] ; } )() ;
        iterator_to_array( $makeHost([ 'streamDocuments' => $gen ] )->streamDocuments( 'Q' , [] , [] , false , null , $ctx ) ) ;

        // 5 seams × 1 document each → 5 captured contexts, all equal to the passed $ctx.
        $this->assertSame( [ $ctx , $ctx , $ctx , $ctx , $ctx ] , $seen ) ;
    }

    // ---------------------------------------------------------------- prepareAndExecute / registerProperty

    public function testPrepareAndExecuteReturnsSelf() :void
    {
        $host = new ArangoTraitHost( $this->makeArango() ) ;

        $this->assertSame( $host , $host->prepareAndExecute( 'FOR d IN c RETURN d' , [ 'k' => 1 ] ) ) ;
    }

    // ---------------------------------------------------------------- prepareAndExecute : optional binds

    /**
     * Builds a mock ArangoDB whose `prepare()` records the bind variables it
     * receives (into `$captured`) and whose `prepare()/execute()` chain returns
     * the mock itself, so the final bindVars can be asserted after execution.
     */
    private function makeBindCapturingArango( ?array &$captured ) :ArangoDB
    {
        $db = $this->getMockBuilder( ArangoDB::class )
            ->disableOriginalConstructor()
            ->onlyMethods( [ 'prepare' , 'execute' ] )
            ->getMock() ;

        $db->method( 'prepare' )->willReturnCallback( function ( array $params ) use ( &$captured , $db ) : ArangoDB
        {
            $captured = $params[ CursorField::BIND_VARS ] ?? null ;
            return $db ;
        } ) ;
        $db->method( 'execute' )->willReturnSelf() ;

        return $db ;
    }

    public function testOptionalBindReferencedByTheQueryIsKept() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        $host->prepareAndExecute
        (
            'FOR d IN c FILTER d.region IN @allowed RETURN d' ,
            [ 'allowed' => [ 'eu' , 'us' ] ] ,
            [] ,
            [ 'allowed' ] // explicit optional list
        ) ;

        $this->assertSame( [ 'allowed' => [ 'eu' , 'us' ] ] , $captured ) ;
    }

    public function testOptionalBindAbsentFromTheQueryIsDropped() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        // The carrying field was skinned out, so @allowed never made it into the query.
        $host->prepareAndExecute
        (
            'FOR d IN c RETURN d' ,
            [ 'allowed' => [ 'eu' , 'us' ] ] ,
            [] ,
            [ 'allowed' ]
        ) ;

        $this->assertSame( [] , $captured ) ;
    }

    public function testNonOptionalBindIsNeverTouchedEvenWhenUnreferenced() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        // 'k' is not declared optional : the pruning must leave it strictly alone,
        // even though the query does not reference it (bounded, opt-in behaviour).
        $host->prepareAndExecute
        (
            'FOR d IN c RETURN d' ,
            [ 'k' => 1 ] ,
            [] ,
            [ 'allowed' ]
        ) ;

        $this->assertSame( [ 'k' => 1 ] , $captured ) ;
    }

    public function testOptionalBindIsNotKeptByAPrefixCollision() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        // '@offersScope' must NOT keep the optional bind 'offers' : the token match
        // is word-boundary aware.
        $host->prepareAndExecute
        (
            'FOR d IN c FILTER d.scope IN @offersScope RETURN d' ,
            [ 'offers' => [ 1 ] , 'offersScope' => [ 2 ] ] ,
            [] ,
            [ 'offers' , 'offersScope' ]
        ) ;

        $this->assertSame( [ 'offersScope' => [ 2 ] ] , $captured ) ;
    }

    public function testCollectionBindIsUntouchedWhenNotDeclaredOptional() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        // A '@@col' collection bind (key '@col') is never in the optional list, so it
        // is always kept — the '@@' reference is not a value-bind match anyway.
        $host->prepareAndExecute
        (
            'FOR d IN @@col FILTER d.region IN @allowed RETURN d' ,
            [ '@col' => 'things' , 'allowed' => [ 'eu' ] ] ,
            [] ,
            [ 'allowed' ]
        ) ;

        $this->assertSame( [ '@col' => 'things' , 'allowed' => [ 'eu' ] ] , $captured ) ;
    }

    public function testOptionalBindsAreDerivedFromFieldDefinitionsWhenNull() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        // The model declares an aqlBindRef('allowed') inside a Field::WHERE ; with the
        // carrying field skinned out (@allowed absent from the query) and no explicit
        // list, the derivation must find 'allowed' and drop the leftover bind.
        $host->fields =
        [
            'items' =>
            [
                Field::FILTER => Filter::MAP ,
                Field::WHERE  => [ 'region' , 'in' , aqlBindRef( 'allowed' ) ] ,
                Field::FIELDS => [ 'region' => Filter::DEFAULT ] ,
            ],
        ] ;

        $host->prepareAndExecute
        (
            'FOR d IN c RETURN d' ,
            [ 'allowed' => [ 'eu' ] ] ,
        ) ;

        $this->assertSame( [] , $captured ) ;
    }

    public function testOptionalBindsAreDerivedFromSkinFieldsToo() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        $host->skinFields =
        [
            'full' =>
            [
                'items' =>
                [
                    Field::FILTER => Filter::MAP ,
                    Field::WHERE  => [ 'region' , 'in' , aqlBindRef( 'scoped' ) ] ,
                    Field::FIELDS => [ 'region' => Filter::DEFAULT ] ,
                ],
            ],
        ] ;

        $host->prepareAndExecute
        (
            'FOR d IN c RETURN d' ,
            [ 'scoped' => [ 'eu' ] ] ,
        ) ;

        $this->assertSame( [] , $captured ) ;
    }

    /**
     * A relation registry is a definition tree of its own, NOT part of `$fields` :
     * a bind declared inside an edge definition (here in the sub-projection of the
     * traversed vertex) must be derived just the same. Missing it left the bind in
     * `bindVars` while a skin dropped the whole relation from the query text, and
     * ArangoDB rejected the query.
     */
    public function testOptionalBindsAreDerivedFromTheEdgesRegistry() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        $host->edges =
        [
            'roles' =>
            [
                AQL::MODEL  => 'RolesEdge' ,
                AQL::FIELDS =>
                [
                    'tags' =>
                    [
                        Field::FILTER => Filter::MAP ,
                        Field::WHERE  => [ 'region' , 'in' , aqlBindRef( 'edgeScope' ) ] ,
                        Field::FIELDS => [ 'region' => Filter::DEFAULT ] ,
                    ],
                ],
            ],
        ] ;

        $host->prepareAndExecute
        (
            'FOR d IN c RETURN d' , // the skin dropped the relation → @edgeScope never referenced
            [ 'edgeScope' => [ 'eu' ] ] ,
        ) ;

        $this->assertSame( [] , $captured ) ;
    }

    /** Same contract on the joins registry — the other relation tree living outside `$fields`. */
    public function testOptionalBindsAreDerivedFromTheJoinsRegistry() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        $host->joins =
        [
            'owner' =>
            [
                AQL::MODEL  => 'Owners' ,
                AQL::FIELDS =>
                [
                    'tags' =>
                    [
                        Field::FILTER => Filter::MAP ,
                        Field::WHERE  => [ 'region' , 'in' , aqlBindRef( 'joinScope' ) ] ,
                        Field::FIELDS => [ 'region' => Filter::DEFAULT ] ,
                    ],
                ],
            ],
        ] ;

        $host->prepareAndExecute
        (
            'FOR d IN c RETURN d' ,
            [ 'joinScope' => [ 'eu' ] ] ,
        ) ;

        $this->assertSame( [] , $captured ) ;
    }

    /**
     * A registry-derived bind is still kept when the relation IS projected : the
     * derivation only makes the bind *prunable*, it never drops a referenced one.
     */
    public function testRegistryDerivedOptionalBindStillKeptWhenReferenced() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        $host->edges =
        [
            'roles' =>
            [
                AQL::MODEL  => 'RolesEdge' ,
                AQL::FIELDS =>
                [
                    'tags' =>
                    [
                        Field::FILTER => Filter::MAP ,
                        Field::WHERE  => [ 'region' , 'in' , aqlBindRef( 'edgeScope' ) ] ,
                        Field::FIELDS => [ 'region' => Filter::DEFAULT ] ,
                    ],
                ],
            ],
        ] ;

        $host->prepareAndExecute
        (
            'FOR d IN c LET roles = ( FOR v IN OUTBOUND d e RETURN { tags: ( FOR i IN v.tags FILTER i.region IN @edgeScope RETURN i ) } ) RETURN d' ,
            [ 'edgeScope' => [ 'eu' ] ] ,
        ) ;

        $this->assertSame( [ 'edgeScope' => [ 'eu' ] ] , $captured ) ;
    }

    /** A null registry (the EdgesTrait / JoinsTrait default) must not break the derivation. */
    public function testNullRelationRegistriesAreToleratedByTheDerivation() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        $host->edges = null ;
        $host->joins = null ;

        $host->prepareAndExecute( 'FOR d IN c RETURN d' , [ 'kept' => 1 ] ) ;

        $this->assertSame( [ 'kept' => 1 ] , $captured ) ;
    }

    public function testExplicitEmptyOptionalListDisablesPruning() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        // Even though the derivation WOULD flag 'allowed', an explicit [] disables the
        // pruning entirely, so the (leftover) bind is kept verbatim.
        $host->fields =
        [
            'items' =>
            [
                Field::FILTER => Filter::MAP ,
                Field::WHERE  => [ 'region' , 'in' , aqlBindRef( 'allowed' ) ] ,
                Field::FIELDS => [ 'region' => Filter::DEFAULT ] ,
            ],
        ] ;

        $host->prepareAndExecute
        (
            'FOR d IN c RETURN d' ,
            [ 'allowed' => [ 'eu' ] ] ,
            [] ,
            [] // explicit disable
        ) ;

        $this->assertSame( [ 'allowed' => [ 'eu' ] ] , $captured ) ;
    }

    public function testDerivedOptionalBindStillKeptWhenReferenced() :void
    {
        $host = new ArangoTraitHost( $this->makeBindCapturingArango( $captured ) ) ;

        // Same declaration, but this time the field IS projected : @allowed appears in
        // the query, so the derived-optional bind is kept and stays usable.
        $host->fields =
        [
            'items' =>
            [
                Field::FILTER => Filter::MAP ,
                Field::WHERE  => [ 'region' , 'in' , aqlBindRef( 'allowed' ) ] ,
                Field::FIELDS => [ 'region' => Filter::DEFAULT ] ,
            ],
        ] ;

        $host->prepareAndExecute
        (
            'FOR d IN c RETURN ( FOR i IN d.items FILTER i.region IN @allowed RETURN i )' ,
            [ 'allowed' => [ 'eu' ] ] ,
        ) ;

        $this->assertSame( [ 'allowed' => [ 'eu' ] ] , $captured ) ;
    }

    public function testRegisterPropertyAppendsBindAndValueExpression() :void
    {
        $host   = new ArangoTraitHost( null ) ;
        $binds  = [] ;
        $values = [] ;

        $host->registerProperty( 'name' , 'Alice' , $binds , $values ) ;

        $this->assertSame( [ 'name: @name' ] , $values ) ;
        $this->assertSame( [ 'name' => 'Alice' ] , $binds ) ;
    }

    // ---------------------------------------------------------------- bootstrap helpers

    public function testInitializeCollectionLazilyCreatesAndRegistersIndexes() :void
    {
        $db = $this->getMockBuilder( ArangoDB::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'collectionExists' , 'collectionCreate' , 'createIndex' ])
            ->getMock() ;

        $db->method( 'collectionExists' )->willReturn( false ) ;   // not there yet → triggers create
        $db->expects( $this->once() )->method( 'collectionCreate' )->willReturn( true ) ;
        $db->expects( $this->once() )->method( 'createIndex' )->willReturn( [ 'id' => 'idx/1' ] ) ;

        $host = new ArangoTraitHost( $db ) ;

        $result = $host->initializeCollection
        ([
            Arango::COLLECTION => 'things' ,
            Arango::INDEXES    => [ [ 'type' => 'persistent' , 'fields' => [ 'x' ] ] ] ,
        ]) ;

        $this->assertSame( $host , $result ) ;
        $this->assertSame( 'things' , $host->collection ) ;
    }

    public function testInitializeIndexesNormalizesASingleIndexOptionsToAList() :void
    {
        $index = new PersistentIndexOptions([ IndexOptions::NAME => 'id' , IndexOptions::FIELDS => [ 'id' ] , IndexOptions::UNIQUE => true ]) ;

        $host   = new ArangoTraitHost( null ) ;
        $result = $host->initializeIndexes([ Arango::INDEXES => $index ]) ;

        $this->assertSame( $host , $result ) ;
        $this->assertSame( [ $index ] , $host->indexes ) ;
    }

    public function testInitializeIndexesKeepsAListAsIs() :void
    {
        $list = [ [ 'type' => 'persistent' , 'fields' => [ 'x' ] ] ] ;

        $host = new ArangoTraitHost( null ) ;
        $host->initializeIndexes([ Arango::INDEXES => $list ]) ;

        $this->assertSame( $list , $host->indexes ) ;
    }

    /**
     * A server that does not answer says nothing of the collection : the model is built, nothing is created.
     */
    public function testALazyModelIsBuiltWhenTheServerDoesNotAnswer() :void
    {
        $db = $this->getMockBuilder( ArangoDB::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'collectionExists' , 'collectionCreate' , 'createIndex' ])
            ->getMock() ;

        $db->method( 'collectionExists' )->willThrowException( new ArangoException( 'no route' ) ) ;
        $db->expects( $this->never() )->method( 'collectionCreate' ) ;
        $db->expects( $this->never() )->method( 'createIndex' ) ;

        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->once() )->method( 'error' )->with( $this->stringContains( 'no route' ) ) ;

        $host = new ArangoTraitHost( $db ) ;
        $host->setLogger( $logger ) ;

        $host->initializeCollection([ Arango::COLLECTION => 'things' , Arango::INDEXES => [ [ 'type' => 'persistent' , 'fields' => [ 'x' ] ] ] ]) ;

        $this->assertSame( 'things' , $host->collection ) ;
    }

    public function testInitializeCollectionSkipsCreationWhenNotLazy() :void
    {
        $db = $this->getMockBuilder( ArangoDB::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'collectionExists' , 'collectionCreate' ])
            ->getMock() ;

        $db->expects( $this->never() )->method( 'collectionCreate' ) ;

        $host = new ArangoTraitHost( $db ) ;

        $host->initializeCollection([ Arango::COLLECTION => 'things' , Arango::LAZY => false ]) ;

        $this->assertSame( 'things' , $host->collection ) ;
    }

    public function testInitializeDatabaseResolvesTheServiceFromTheContainer() :void
    {
        $db        = $this->makeArango() ;
        $container = new Container() ;
        $container->set( 'arango.db' , $db ) ;

        $host = new ArangoTraitHost( null ) ;

        $result = $host->initializeDatabase( [ Arango::DATABASE => 'arango.db' ] , $container ) ;

        $this->assertSame( $host , $result ) ;
        $this->assertSame( $db , $host->getDatabase() ) ;
    }

    public function testInitializeDatabaseLeavesReferenceUntouchedWhenServiceIsUnknown() :void
    {
        $host = new ArangoTraitHost( null ) ;

        $host->initializeDatabase( [ Arango::DATABASE => 'missing' ] , new Container() ) ;

        $this->assertNull( $host->rawDatabase() ) ;
    }

    /**
     * @return array<string,array{0:array,1:string}> What is declared, and the end of the message.
     */
    public static function withoutDatabase() :array
    {
        return
        [
            'not declared'          => [ []                                     , 'AQL::DATABASE is not declared.' ] ,
            'an empty name'         => [ [ Arango::DATABASE => '' ]             , 'AQL::DATABASE is not declared.' ] ,
            'an unknown name'       => [ [ Arango::DATABASE => 'arngo' ]        , '"arngo" is not in the container.' ] ,
            'the name of a service' => [ [ Arango::DATABASE => 'logger' ]       , '"logger" is not an ArangoDB object in the container.' ] ,
            'another object'        => [ [ Arango::DATABASE => new stdClass() ] , 'AQL::DATABASE is neither an identifier nor an ArangoDB object.' ] ,
        ] ;
    }

    /**
     * The model is built, and every call that needs the database says what is missing.
     */
    #[DataProvider( 'withoutDatabase' )]
    public function testTheFirstQueryNamesTheMissingDatabase( array $init , string $cause ) :void
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;
        $container->set( 'logger'               , new NullLogger() ) ;

        $models =
        [
            new Documents( $container , [ AQL::COLLECTION => 'users' , AQL::LAZY => true , ...$init ] ) ,
            new Edges    ( $container , [ AQL::COLLECTION => 'users' , AQL::LAZY => true , ...$init ] ) ,
        ] ;

        foreach ( $models as $model )
        {
            $calls =
            [
                'createIndex' => fn() => $model->createIndex( 'users' , [ 'type' => 'persistent' , 'fields' => [ 'name' ] ] ) ,
                'explain'     => fn() => $model->explain( 'RETURN 1' ) ,
                'foundRows'   => fn() => $model->foundRows() ,
                'getDatabase' => fn() => $model->getDatabase() ,
                'getExtra'    => fn() => $model->getExtra() ,
                'insert'      => fn() => $model->insert( [ Arango::DOC => [ 'name' => 'Alice' ] ] ) ,
                'list'        => fn() => $model->list() ,
            ] ;

            foreach ( $calls as $name => $call )
            {
                try
                {
                    $call() ;
                    $this->fail( $name . ' needs a database.' ) ;
                }
                catch ( Error $error )
                {
                    $this->assertSame( 'The model of the collection "users" has no database : ' . $cause , $error->getMessage() , $name ) ;
                }
            }
        }
    }

    /**
     * A command uses the trait without a collection : the message names its class.
     */
    public function testWithoutACollectionTheMessageNamesTheClass() :void
    {
        $this->expectException( Error::class ) ;
        $this->expectExceptionMessage( ArangoTraitHost::class . ' has no database : AQL::DATABASE is not declared.' ) ;

        new ArangoTraitHost( null )->getDatabase() ;
    }

    /**
     * A model may declare an index through its client definition — an inverted index
     * has no options class — and the creation forwards it as is.
     */
    public function testCreateIndexForwardsAnIndexDefinition() :void
    {
        $index = new InvertedIndex( fields : [ 'title' ] ) ;

        $db = $this->getMockBuilder( ArangoDB::class )->disableOriginalConstructor()->onlyMethods([ 'createIndex' ])->getMock() ;
        $db->expects( $this->once() )->method( 'createIndex' )->with( 'things' , $index )->willReturn( [ 'id' => 'idx/2' ] ) ;

        $this->assertSame( [ 'id' => 'idx/2' ] , new ArangoTraitHost( $db )->createIndex( 'things' , $index ) ) ;
    }

    public function testInitializeIndexesNormalizesASingleIndexDefinitionToAList() :void
    {
        $index = new InvertedIndex( fields : [ 'title' ] ) ;

        $host = new ArangoTraitHost( null ) ;
        $host->initializeIndexes([ Arango::INDEXES => $index ]) ;

        $this->assertSame( [ $index ] , $host->indexes ) ;
    }

    /**
     * 🚨 An index the server refuses is NAMED, with its collection : the creation
     * answers null, and the collection would otherwise be born without one of its
     * indexes with nothing pointing at it. A named index is named ; an unnamed one is
     * told by its type and its fields.
     */
    public function testALazyIndexTheServerRefusesIsNamed() :void
    {
        $db = $this->getMockBuilder( ArangoDB::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'collectionExists' , 'collectionCreate' , 'createIndex' ])
            ->getMock() ;

        $db->method( 'collectionExists' )->willReturn( false ) ;
        $db->method( 'collectionCreate' )->willReturn( true ) ;
        $db->method( 'createIndex'      )->willReturn( null ) ;

        $messages = [] ;

        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->exactly( 2 ) )->method( 'error' )->willReturnCallback
        (
            function( string $message ) use ( &$messages ) :void { $messages[] = $message ; }
        ) ;

        $host = new ArangoTraitHost( $db ) ;
        $host->setLogger( $logger ) ;

        $host->initializeCollection
        ([
            Arango::COLLECTION => 'things' ,
            Arango::INDEXES    =>
            [
                new PersistentIndexOptions([ IndexOptions::NAME => 'byOwner' , IndexOptions::FIELDS => [ 'owner' ] ]) ,
                [ 'type' => 'persistent' , 'fields' => [ 'x' , 'y' ] ] ,
            ] ,
        ]) ;

        $this->assertStringContainsString( '"byOwner"' , $messages[ 0 ] ) ;
        $this->assertStringContainsString( '"things"'  , $messages[ 0 ] ) ;
        $this->assertStringContainsString( 'persistent(x, y)' , $messages[ 1 ] ) ;
    }

    public function testALazyIndexCreatedSaysNothing() :void
    {
        $db = $this->getMockBuilder( ArangoDB::class )
            ->disableOriginalConstructor()
            ->onlyMethods([ 'collectionExists' , 'collectionCreate' , 'createIndex' ])
            ->getMock() ;

        $db->method( 'collectionExists' )->willReturn( false ) ;
        $db->method( 'collectionCreate' )->willReturn( true ) ;
        $db->method( 'createIndex'      )->willReturn( [ 'id' => 'idx/1' ] ) ;

        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->never() )->method( 'error' ) ;

        $host = new ArangoTraitHost( $db ) ;
        $host->setLogger( $logger ) ;

        $host->initializeCollection([ Arango::COLLECTION => 'things' , Arango::INDEXES => [ new InvertedIndex( fields : [ 'title' ] ) ] ]) ;
    }
}
