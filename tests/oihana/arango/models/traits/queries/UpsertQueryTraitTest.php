<?php

namespace tests\oihana\arango\models\traits\queries;

use DateInvalidTimeZoneException;
use DateMalformedStringException;
use ReflectionException;

use PHPUnit\Framework\TestCase;

use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\db\enums\Clause;
use oihana\arango\models\enums\ArrayMode;

use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;
use tests\oihana\arango\models\traits\queries\mocks\UpsertQueryTraitMock;

class UpsertQueryTraitTest extends TestCase
{
    private UpsertQueryTraitMock $tester ;

    protected function setUp(): void
    {
        $this->tester = new UpsertQueryTraitMock() ;
    }

    /**
     * @throws DateMalformedStringException
     * @throws DateInvalidTimeZoneException
     * @throws UnsupportedOperationException
     * @throws BindException
     * @throws ReflectionException
     */
    public function testBuildUpsertQueryUpdateMode(): void
    {
        $binds = [] ;

        $init =
        [
            Arango::SEARCH => [ 'email'  => 'john@doe.com'],
            Arango::INSERT => [ 'name'   => 'John' , 'email' => 'john@doe.com', 'active' => true],
            Arango::UPDATE => [ 'active' => false ] ,
            Arango::RETURN => Clause::NEW
        ];

        $aql = $this->tester->buildUpsertQuery(AQL::UPDATE , $init , $binds ) ;

        // --- AQL checking ---

        $this->assertEquals
        (
            'UPSERT @search INSERT @insert UPDATE @update IN users_test_collection RETURN NEW' ,
            $aql
        );

        $this->assertArrayHasKey('search'  , $binds ) ;
        $this->assertArrayHasKey('insert'  , $binds ) ;
        $this->assertArrayHasKey('update'  , $binds ) ;

        // 1. SEARCH
        $this->assertEquals(['email' => 'john@doe.com'], $binds['search']);

        // 2. INSERT
        $insertData = $binds['insert'];

        // The created/modified dates exists ?
        $this->assertArrayHasKey('created'  , $insertData ) ;
        $this->assertArrayHasKey('modified' , $insertData ) ;

        unset($insertData['created'], $insertData['modified']);

        $expectedInsert = ['name' => 'John', 'email' => 'john@doe.com', 'active' => true];
        $this->assertEquals($expectedInsert, $insertData);

        // 3. UPDATE
        $updateData = $binds['update'];

        // UPDATE -> only the 'modified' property
        $this->assertArrayHasKey('modified', $updateData);
        $this->assertArrayNotHasKey('created', $updateData);

        unset($updateData['modified']);

        $this->assertEquals(['active' => false], $updateData);
    }

    /**
     * The document created and the change carry the counter of their arrays ; the search describes a document to find, and keeps what it is given.
     *
     * @throws DateMalformedStringException
     * @throws DateInvalidTimeZoneException
     * @throws UnsupportedOperationException
     * @throws BindException
     * @throws ReflectionException
     */
    public function testBuildUpsertQueryCountsTheArraysButThoseOfTheSearch() :void
    {
        $model = new MockDocuments( 'posts' ) ;
        $model->initializeArrays( [ AQL::ARRAYS => [ 'tags' => [ ArrayMode::SET , Arango::COUNTER => 'numberOfTags' ] ] ] ) ;

        $binds = [] ;
        $model->buildUpsertQuery( AQL::UPDATE ,
        [
            Arango::SEARCH => [ 'tags' => [ 'a' ] ] ,
            Arango::INSERT => [ 'tags' => [ 'a' , 'b' ] ] ,
            Arango::UPDATE => [ 'tags' => [ 'a' , 'b' , 'c' ] ] ,
            Arango::TOUCH  => false ,
        ] , $binds ) ;

        $this->assertSame( [ 'tags' => [ 'a' ] ] , $binds[ 'search' ] ) ;
        $this->assertSame( [ 'tags' => [ 'a' , 'b' ] , 'numberOfTags' => 2 ] , $binds[ 'insert' ] ) ;
        $this->assertSame( [ 'tags' => [ 'a' , 'b' , 'c' ] , 'numberOfTags' => 3 ] , $binds[ 'update' ] ) ;
    }

    /**
     * With Arango::DEBUG enabled, the query is still built and returned; the
     * debug branch routes through debugQuery() (logger is null on the mock,
     * so the calls safely no-op).
     *
     * @throws DateMalformedStringException
     * @throws DateInvalidTimeZoneException
     * @throws UnsupportedOperationException
     * @throws BindException
     * @throws ReflectionException
     */
    /**
     * 🔑 **`Arango::TOUCH => false` reaches both branches of the upsert.** A
     * replication writes documents whose dates belong to the source system : the
     * insert must not stamp them on the way in, and — the branch that runs on
     * every later pass — the update/replace must not overwrite them either.
     *
     * @throws DateMalformedStringException
     * @throws DateInvalidTimeZoneException
     * @throws UnsupportedOperationException
     * @throws BindException
     * @throws ReflectionException
     */
    public function testBuildUpsertQueryWithoutTouchCarriesTheDatesItWasGiven(): void
    {
        $binds = [] ;

        $init =
        [
            Arango::SEARCH => [ 'email'    => 'iona@fictional.tld' ] ,
            Arango::INSERT => [ 'name'     => 'Iona' , 'created' => '2024-05-12' , 'modified' => '2025-11-03' ] ,
            Arango::UPDATE => [ 'modified' => '2025-11-03' ] ,
            Arango::TOUCH  => false ,
        ];

        $this->tester->buildUpsertQuery( AQL::UPDATE , $init , $binds ) ;

        $this->assertSame( [ 'name' => 'Iona' , 'created' => '2024-05-12' , 'modified' => '2025-11-03' ] , $binds[ 'insert' ] ) ;
        $this->assertSame( [ 'modified' => '2025-11-03' ] , $binds[ 'update' ] ) ;
    }

    /**
     * And the repsert mode — the REPLACE clause — honours it the same way.
     *
     * @throws DateMalformedStringException
     * @throws DateInvalidTimeZoneException
     * @throws UnsupportedOperationException
     * @throws BindException
     * @throws ReflectionException
     */
    public function testBuildRepsertQueryWithoutTouchLeavesTheReplaceUntouched(): void
    {
        $binds = [] ;

        $init =
        [
            Arango::SEARCH  => [ 'email' => 'iona@fictional.tld' ] ,
            Arango::INSERT  => [ 'name'  => 'Iona' , 'created' => '2024-05-12' ] ,
            Arango::REPLACE => [ 'name'  => 'Iona' , 'created' => '2024-05-12' , 'modified' => '2025-11-03' ] ,
            Arango::TOUCH   => false ,
        ];

        $this->tester->buildUpsertQuery( AQL::REPLACE , $init , $binds ) ;

        $this->assertSame( [ 'name' => 'Iona' , 'created' => '2024-05-12' , 'modified' => '2025-11-03' ] , $binds[ 'replace' ] ) ;
    }

    /**
     * The document the write creates keeps the date it gives, as the one it finds does.
     *
     * @throws DateMalformedStringException
     * @throws DateInvalidTimeZoneException
     * @throws UnsupportedOperationException
     * @throws BindException
     * @throws ReflectionException
     */
    public function testTheInsertOfAnUpsertKeepsTheCreationDateItIsGiven(): void
    {
        foreach ( [ AQL::UPDATE => Arango::UPDATE , AQL::REPLACE => Arango::REPLACE ] as $mode => $clause )
        {
            $binds = [] ;
            $copy  = [ 'name' => 'Iona' , 'created' => '2024-05-12' ] ;

            $this->tester->buildUpsertQuery( $mode , [ Arango::SEARCH => [ 'name' => 'Iona' ] , Arango::INSERT => $copy , $clause => $copy ] , $binds ) ;

            $this->assertSame( '2024-05-12' , $binds[ 'insert' ][ 'created' ] ) ;
            $this->assertSame( '2024-05-12' , $binds[ $clause  ][ 'created' ] ) ;
            $this->assertArrayHasKey( 'modified' , $binds[ 'insert' ] ) ;
        }
    }

    public function testBuildUpsertQueryWithDebugStillReturnsQuery(): void
    {
        $binds = [] ;

        $init =
        [
            Arango::SEARCH => [ 'email'  => 'john@doe.com' ] ,
            Arango::INSERT => [ 'name'   => 'John' , 'email' => 'john@doe.com' ] ,
            Arango::UPDATE => [ 'active' => false ] ,
            Arango::RETURN => Clause::NEW ,
            Arango::DEBUG  => true ,
        ];

        $aql = $this->tester->buildUpsertQuery( AQL::UPDATE , $init , $binds ) ;

        $this->assertStringContainsString( 'UPSERT' , $aql ) ;
    }

    /**
     * Teste le mode "REPSERT" (REPLACE au lieu de UPDATE).
     * Vérifie que la clause REPLACE est générée et que la logique de bind suit.
     *
     * @throws DateMalformedStringException
     * @throws DateInvalidTimeZoneException
     * @throws UnsupportedOperationException
     * @throws BindException
     * @throws ReflectionException
     */
    public function testBuildUpsertQueryReplaceMode(): void
    {
        $binds = [];

        $init = [
            Arango::SEARCH  => ['_key' => '12345'],
            Arango::INSERT  => ['_key' => '12345', 'data' => 'A'],
            Arango::REPLACE => ['_key' => '12345', 'data' => 'B'],
        ];

        $aql = $this->tester->buildUpsertQuery(AQL::REPLACE , $init , $binds ) ;

        $this->assertEquals
        (
            'UPSERT @search INSERT @insert REPLACE MERGE(KEEP(OLD,"created"),@replace) IN users_test_collection RETURN NEW',
            $aql
        );

        // --- Binds checking ---
        $this->assertArrayHasKey('search' , $binds);
        $this->assertArrayHasKey('insert' , $binds);
        $this->assertArrayHasKey('replace', $binds, "The bind 'replace' not exist with the REPLACE mode");
        $this->assertArrayNotHasKey('update', $binds, "The bind 'update' not must exist");

        $replaceData = $binds['replace'];

        $this->assertArrayHasKey('modified', $replaceData);
        $this->assertArrayNotHasKey('created', $replaceData);
    }

    /**
     * @throws DateMalformedStringException
     * @throws DateInvalidTimeZoneException
     * @throws UnsupportedOperationException
     * @throws BindException
     * @throws ReflectionException
     */
    public function testBuildUpsertQueryWithFilter(): void
    {
        $binds = [];
        $filterExpr = "doc.age > 18";

        $init =
        [
            Arango::FILTER => $filterExpr,
            Arango::INSERT => ['name' => 'New'],
            Arango::UPDATE => ['name' => 'Updated']
        ];

        $aql = $this->tester->buildUpsertQuery(AQL::UPDATE, $init, $binds);

        $this->assertEquals
        (
            'UPSERT FILTER doc.age > 18 INSERT @insert UPDATE @update IN users_test_collection RETURN NEW',
            $aql
        );

        $this->assertArrayNotHasKey('search' , $binds , "No search bind should be generated with a raw FILTER.");
    }

    /**
     * @throws DateMalformedStringException
     * @throws DateInvalidTimeZoneException
     * @throws UnsupportedOperationException
     * @throws BindException
     * @throws ReflectionException
     */
    public function testReturnWithStatusUpdateMode(): void
    {
        $binds = [];

        $init = [
            Arango::SEARCH => ['id' => 1],
            Arango::INSERT => ['val' => 1],
            Arango::UPDATE => ['val' => 2],
            Arango::RETURN => Clause::WITH_STATUS
        ];

        $aql = $this->tester->buildUpsertQuery(AQL::UPDATE , $init , $binds ) ;

        $expectedReturn = "RETURN { doc: NEW , type: OLD ? 'update' : 'insert' }";

        $this->assertStringContainsString($expectedReturn, $aql);
    }

    /**
     * @throws DateMalformedStringException
     * @throws DateInvalidTimeZoneException
     * @throws UnsupportedOperationException
     * @throws BindException
     * @throws ReflectionException
     */
    public function testReturnWithStatusReplaceMode(): void
    {
        $binds = [];

        $init = [
            Arango::SEARCH  => ['id' => 1],
            Arango::INSERT  => ['val' => 1],
            Arango::REPLACE => ['val' => 2],
            Arango::RETURN  => Clause::WITH_STATUS
        ];

        $aql = $this->tester->buildUpsertQuery(AQL::REPLACE , $init , $binds ) ;

        $expectedReturn = "RETURN { doc: NEW , type: OLD ? 'replace' : 'insert' }";

        $this->assertStringContainsString($expectedReturn, $aql);
    }

    /**
     * The attributes `OMIT_WHEN` drops are dropped from the document created as from the one updated.
     *
     * @throws DateMalformedStringException
     * @throws DateInvalidTimeZoneException
     * @throws UnsupportedOperationException
     * @throws BindException
     * @throws ReflectionException
     */
    public function testOmitWhenAppliesToTheTwoHalves(): void
    {
        $init =
        [
            Arango::SEARCH    => [ '_key' => 'a' ] ,
            Arango::INSERT    => [ '_key' => 'a' , 'name' => '' , 'note' => null , 'rank' => 1 ] ,
            Arango::UPDATE    => [ 'name' => '' , 'note' => null , 'rank' => 1 ] ,
            Arango::OMIT_WHEN => [ static fn( mixed $value ) :bool => $value === '' ] ,
            Arango::TOUCH     => false ,
        ] ;

        $binds = [] ;
        $this->tester->buildUpsertQuery( AQL::UPDATE , $init , $binds ) ;

        $this->assertSame( [ '_key' => 'a' , 'note' => null , 'rank' => 1 ] , $binds[ 'insert' ] ) ;
        $this->assertSame( [ 'note' => null , 'rank' => 1 ] , $binds[ 'update' ] ) ;

        // Nothing to drop : the document is created with its nulls. Without the option, they are left out.
        $binds = [] ;
        $this->tester->buildUpsertQuery( AQL::UPDATE , [ ...$init , Arango::OMIT_WHEN => [] ] , $binds ) ;
        $this->assertSame( [ '_key' => 'a' , 'name' => '' , 'note' => null , 'rank' => 1 ] , $binds[ 'insert' ] ) ;

        unset( $init[ Arango::OMIT_WHEN ] ) ;
        $binds = [] ;
        $this->tester->buildUpsertQuery( AQL::UPDATE , $init , $binds ) ;
        $this->assertSame( [ '_key' => 'a' , 'name' => '' , 'rank' => 1 ] , $binds[ 'insert' ] ) ;
    }
}
