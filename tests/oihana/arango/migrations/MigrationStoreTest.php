<?php

namespace tests\oihana\arango\migrations;

use oihana\arango\clients\collection\Collection;
use oihana\arango\clients\cursor\Cursor;
use oihana\arango\clients\Database;
use oihana\arango\clients\document\Document;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\clients\exceptions\ConflictException;
use oihana\arango\clients\exceptions\enums\ErrorCode;
use oihana\arango\clients\exceptions\HttpException;
use oihana\arango\migrations\enums\MigrationKind;
use oihana\arango\migrations\enums\MigrationStatus;
use oihana\arango\migrations\MigrationAction;
use oihana\arango\migrations\MigrationStore;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for {@see MigrationStore} — the tracking persistence, with a
 * mocked low-level {@see Database} client.
 *
 * @package tests\oihana\arango\migrations
 * @author  Marc Alcaraz
 */
#[CoversClass( MigrationStore::class )]
#[AllowMockObjectsWithoutExpectations]
class MigrationStoreTest extends TestCase
{
    /**
     * A Cursor double iterating the given documents.
     */
    private function cursor( array $documents ) :Cursor
    {
        $cursor = $this->createMock( Cursor::class ) ;
        $cursor->method( 'getIterator' )->willReturnCallback( fn() => ( function() use ( $documents ) { yield from $documents ; } )() ) ;
        return $cursor ;
    }

    public function testAppliedReturnsEmptyWhenTheCollectionIsMissing() :void
    {
        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( false ) ;

        $database = $this->createMock( Database::class ) ;
        $database->method( 'collection' )->willReturn( $collection ) ;
        $database->expects( $this->never() )->method( 'query' ) ;

        $this->assertSame( [] , new MigrationStore( $database )->applied() ) ;
    }

    public function testAppliedKeysTheMigrationsByVersion() :void
    {
        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( true ) ;

        $rows =
        [
            [ '_key' => '20260101_a' , 'additionalType' => MigrationKind::MIGRATE , 'actionStatus' => 'completed' ] ,
            [ '_key' => '20260102_b' , 'additionalType' => MigrationKind::MIGRATE , 'actionStatus' => 'completed' ] ,
        ] ;

        $database = $this->createMock( Database::class ) ;
        $database->method( 'collection' )->willReturn( $collection ) ;
        $database->method( 'query' )->willReturn( $this->cursor( $rows ) ) ;

        $applied = new MigrationStore( $database )->applied() ;

        $this->assertSame( [ '20260101_a' , '20260102_b' ] , array_keys( $applied ) ) ;
        $this->assertInstanceOf( MigrationAction::class , $applied[ '20260101_a' ] ) ;
    }

    public function testOnlyTheCompletedMigrationsAreApplied() :void
    {
        $rows =
        [
            [ '_key' => '1_completed' , 'additionalType' => MigrationKind::MIGRATE , 'actionStatus' => MigrationStatus::COMPLETED ] ,
            [ '_key' => '2_failed'    , 'additionalType' => MigrationKind::MIGRATE , 'actionStatus' => MigrationStatus::FAILED    ] ,
            [ '_key' => '3_active'    , 'additionalType' => MigrationKind::MIGRATE , 'actionStatus' => MigrationStatus::ACTIVE    ] ,
            [ '_key' => '4_unknown'   , 'additionalType' => MigrationKind::MIGRATE ] ,
        ] ;

        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( true ) ;

        $database = $this->createMock( Database::class ) ;
        $database->method( 'collection' )->willReturn( $collection ) ;
        $database->method( 'query' )->willReturn( $this->cursor( $rows ) ) ;

        $store = new MigrationStore( $database ) ;

        $this->assertSame( [ '1_completed' ] , array_keys( $store->applied() ) ) ;
        $this->assertSame( [ '1_completed' , '2_failed' , '3_active' , '4_unknown' ] , array_keys( $store->tracked() ) ) ;
    }

    // ---- reserve ----------------------------------------------------------

    public function testReserveInsertsANewVersion() :void
    {
        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( true ) ;
        $collection->expects( $this->once()  )->method( 'insert' )->with( $this->callback( fn( $row ) => $row[ '_key' ] === '1_a' && $row[ 'actionStatus' ] === MigrationStatus::ACTIVE ) ) ;
        $collection->expects( $this->never() )->method( 'replace' ) ;

        $this->assertTrue( $this->reserve( $collection ) ) ;
    }

    public function testReserveTakesOverAFailedVersionOnItsRevision() :void
    {
        $collection = $this->takenCollection( [ '_key' => '1_a' , '_rev' => 'r1' , 'actionStatus' => MigrationStatus::FAILED , 'error' => 'breakdown' ] ) ;
        $collection->expects( $this->once() )
                   ->method( 'replace' )
                   ->with( '1_a' , $this->callback( fn( $row ) => $row[ '_rev' ] === 'r1' && $row[ 'actionStatus' ] === MigrationStatus::ACTIVE && !isset( $row[ 'error' ] ) ) , [ 'ignoreRevs' => false ] ) ;

        $this->assertTrue( $this->reserve( $collection ) ) ;
    }

    public function testReserveLosesAFailedVersionTakenByAnotherRun() :void
    {
        $collection = $this->takenCollection( [ '_key' => '1_a' , '_rev' => 'r1' , 'actionStatus' => MigrationStatus::FAILED ] ) ;
        $collection->method( 'replace' )->willThrowException( new ConflictException() ) ;

        $this->assertFalse( $this->reserve( $collection ) ) ;
    }

    #[DataProvider( 'provideRowsNobodyMayTake' )]
    public function testReserveRefusesAVersionThatIsNotFailed( array $row ) :void
    {
        $collection = $this->takenCollection( [ '_key' => '1_a' , '_rev' => 'r1' , ...$row ] ) ;
        $collection->expects( $this->never() )->method( 'replace' ) ;

        $this->assertFalse( $this->reserve( $collection ) ) ;
    }

    public static function provideRowsNobodyMayTake() :array
    {
        return
        [
            'unfinished'     => [ [ 'actionStatus' => MigrationStatus::ACTIVE    ] ] ,
            'completed'      => [ [ 'actionStatus' => MigrationStatus::COMPLETED ] ] ,
            'without status' => [ [] ] ,
        ] ;
    }

    public function testReserveLetsAnotherErrorThrough() :void
    {
        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( true ) ;
        $collection->method( 'insert' )->willThrowException( new HttpException( 'read only' , errorNum: 1004 , httpStatus: 403 ) ) ;

        $this->expectException( ArangoException::class ) ;
        $this->expectExceptionMessage( 'read only' ) ;

        $this->reserve( $collection ) ;
    }

    /**
     * A collection that already holds a row of the version `1_a`.
     */
    private function takenCollection( array $row ) :Collection
    {
        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists'   )->willReturn( true ) ;
        $collection->method( 'insert'   )->willThrowException( new HttpException( 'unique constraint violated' , errorNum: ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED , httpStatus: 409 ) ) ;
        $collection->method( 'document' )->willReturn( new Document( $row ) ) ;

        return $collection ;
    }

    private function reserve( Collection $collection ) :bool
    {
        $database = $this->createMock( Database::class ) ;
        $database->method( 'collection' )->willReturn( $collection ) ;

        $action = new MigrationAction() ;
        $action->_key         = '1_a' ;
        $action->actionStatus = MigrationStatus::ACTIVE ;

        return new MigrationStore( $database )->reserve( $action ) ;
    }

    // ---- collection / rows ------------------------------------------------

    public function testEnsureCollectionAcceptsOneCreatedMeanwhile() :void
    {
        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( false ) ;
        $collection->expects( $this->once() )->method( 'create' )->willThrowException( new HttpException( 'duplicate name' , errorNum: ErrorCode::ARANGO_DUPLICATE_NAME , httpStatus: 409 ) ) ;

        $database = $this->createMock( Database::class ) ;
        $database->method( 'collection' )->willReturn( $collection ) ;

        new MigrationStore( $database )->ensureCollection() ;
    }

    public function testEnsureCollectionCreatesWhenAbsent() :void
    {
        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( false ) ;
        $collection->expects( $this->once() )->method( 'create' ) ;

        $database = $this->createMock( Database::class ) ;
        $database->method( 'collection' )->willReturn( $collection ) ;

        new MigrationStore( $database )->ensureCollection() ;
    }

    public function testEnsureCollectionSkipsWhenPresent() :void
    {
        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( true ) ;
        $collection->expects( $this->never() )->method( 'create' ) ;

        $database = $this->createMock( Database::class ) ;
        $database->method( 'collection' )->willReturn( $collection ) ;

        new MigrationStore( $database )->ensureCollection() ;
    }

    public function testSaveUpsertsByKey() :void
    {
        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( true ) ;

        $database = $this->createMock( Database::class ) ;
        $database->method( 'collection' )->willReturn( $collection ) ;
        $database->expects( $this->once() )
                 ->method( 'query' )
                 ->with(
                     $this->stringContains( 'UPSERT { _key: @key } INSERT @doc REPLACE @doc' ) ,
                     $this->callback( fn( $binds ) => $binds[ 'key' ] === '20260101_a' && $binds[ '@c' ] === 'migrations' )
                 ) ;

        $action = new MigrationAction() ;
        $action->_key = '20260101_a' ;

        new MigrationStore( $database )->save( $action ) ;
    }

    public function testAppendInsertsAnAuditRow() :void
    {
        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( true ) ;
        $collection->expects( $this->once() )->method( 'insert' ) ;

        $database = $this->createMock( Database::class ) ;
        $database->method( 'collection' )->willReturn( $collection ) ;

        $action = new MigrationAction() ;
        $action->additionalType = MigrationKind::DOCTOR ;

        new MigrationStore( $database )->append( $action ) ;
    }

    public function testRemoveDeletesByKey() :void
    {
        $database = $this->createMock( Database::class ) ;
        $database->expects( $this->once() )
                 ->method( 'query' )
                 ->with(
                     $this->stringContains( 'REMOVE @key IN @@c' ) ,
                     $this->callback( fn( $binds ) => $binds[ 'key' ] === '20260101_a' )
                 ) ;

        new MigrationStore( $database )->remove( '20260101_a' ) ;
    }

    public function testHonoursACustomCollectionName() :void
    {
        $database = $this->createMock( Database::class ) ;
        $this->assertSame( 'audit' , new MigrationStore( $database , 'audit' )->collection ) ;
    }
}
