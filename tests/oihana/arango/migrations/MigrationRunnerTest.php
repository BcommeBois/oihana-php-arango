<?php

namespace tests\oihana\arango\migrations;

use RuntimeException;

use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\migrations\enums\MigrationKind;
use oihana\arango\migrations\enums\MigrationStatus;
use oihana\arango\migrations\MigrationAction;
use oihana\arango\migrations\MigrationRunner;
use oihana\arango\migrations\MigrationStore;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use tests\oihana\arango\migrations\fixtures\ok\Version20260101000000_Alpha;
use tests\oihana\arango\migrations\fixtures\ok\Version20260102000000_Beta;
use tests\oihana\arango\migrations\fixtures\boom\Version20260101000000_Gamma;
use tests\oihana\arango\migrations\fixtures\boom\Version20260102000000_Boom;
use tests\oihana\arango\migrations\fixtures\boom\Version20260103000000_Delta;
use tests\oihana\arango\migrations\fixtures\InMemoryMigrationStore;
use tests\oihana\arango\migrations\fixtures\retry\Version20260701000000_First;

/**
 * Unit coverage for {@see MigrationRunner} — discovery, status, pending,
 * apply (with the stop-on-failure), down and forget, driven by committed
 * fixture migrations and a mocked {@see MigrationStore}.
 *
 * @package tests\oihana\arango\migrations
 * @author  Marc Alcaraz
 */
#[CoversClass( MigrationRunner::class )]
#[AllowMockObjectsWithoutExpectations]
class MigrationRunnerTest extends TestCase
{
    private const string OK_NS    = 'tests\\oihana\\arango\\migrations\\fixtures\\ok' ;
    private const string BOOM_NS  = 'tests\\oihana\\arango\\migrations\\fixtures\\boom' ;
    private const string RETRY_NS = 'tests\\oihana\\arango\\migrations\\fixtures\\retry' ;

    private const string FIRST  = '20260701000000_First' ;
    private const string SECOND = '20260702000000_Second' ;

    private string $okDir ;
    private string $boomDir ;

    protected function setUp() :void
    {
        $base = dirname( __DIR__ ) . '/migrations/fixtures' ;
        $this->okDir   = __DIR__ . '/fixtures/ok' ;
        $this->boomDir = __DIR__ . '/fixtures/boom' ;

        Version20260101000000_Alpha::$ran = [] ;
        Version20260102000000_Beta::$ran  = [] ;
        Version20260101000000_Gamma::$ran = [] ;
        Version20260102000000_Boom::$ran  = [] ;
        Version20260103000000_Delta::$ran = [] ;

        Version20260701000000_First::$during = null ;
        Version20260701000000_First::$ran    = [] ;
    }

    /**
     * A runner of the `retry` versions, on a store that remembers from one run to the next.
     */
    private function retry( InMemoryMigrationStore $store ) :MigrationRunner
    {
        return $this->runner( __DIR__ . '/fixtures/retry' , self::RETRY_NS , $store ) ;
    }

    private function memory( MigrationAction ...$rows ) :InMemoryMigrationStore
    {
        $store = new InMemoryMigrationStore( $this->createMock( Database::class ) ) ;

        foreach ( $rows as $row )
        {
            $store->save( $row ) ;
        }

        return $store ;
    }

    /**
     * @param array<int, MigrationAction> $actions
     *
     * @return array<string, string|null> The status of each action, by version.
     */
    private function statuses( array $actions ) :array
    {
        return array_column( array_map( fn( MigrationAction $a ) => [ $a->_key , $a->actionStatus ?? null ] , $actions ) , 1 , 0 ) ;
    }

    private function runner( string $dir , string $namespace , MigrationStore $store ) :MigrationRunner
    {
        return new MigrationRunner
        (
            db        : $this->createMock( ArangoDB::class ) ,
            store     : $store ,
            path      : $dir ,
            namespace : $namespace ,
            gitCommit : 'commit42' ,
            agent     : 'marc@host' ,
        ) ;
    }

    private function storeApplied( array $applied = [] ) :MigrationStore
    {
        $store = $this->createMock( MigrationStore::class ) ;
        $store->method( 'applied' )->willReturn( $applied ) ;
        $store->method( 'tracked' )->willReturn( $applied ) ;
        $store->method( 'reserve' )->willReturn( true ) ;
        return $store ;
    }

    // ---- discover / pending ----------------------------------------------

    public function testDiscoverLoadsAndOrdersByVersion() :void
    {
        $discovered = $this->runner( $this->okDir , self::OK_NS , $this->storeApplied() )->discover() ;

        $this->assertSame( [ '20260101000000_Alpha' , '20260102000000_Beta' ] , array_keys( $discovered ) ) ;
    }

    public function testDiscoverReturnsEmptyWhenTheDirectoryIsMissing() :void
    {
        $runner = $this->runner( $this->okDir . '/nope' , self::OK_NS , $this->storeApplied() ) ;
        $this->assertSame( [] , $runner->discover() ) ;
    }

    public function testPendingExcludesTheAppliedVersions() :void
    {
        $applied = [ '20260101000000_Alpha' => new MigrationAction() ] ;

        $pending = $this->runner( $this->okDir , self::OK_NS , $this->storeApplied( $applied ) )->pending() ;

        $this->assertSame( [ '20260102000000_Beta' ] , array_keys( $pending ) ) ;
    }

    // ---- status -----------------------------------------------------------

    public function testStatusCrossesFilesWithTracking() :void
    {
        $applied = [ '20260101000000_Alpha' => $this->action( '20260101000000_Alpha' , MigrationStatus::COMPLETED ) ] ;

        $rows = $this->runner( $this->okDir , self::OK_NS , $this->storeApplied( $applied ) )->status() ;

        $this->assertCount( 2 , $rows ) ;
        $this->assertTrue ( $rows[0][ 'applied' ] ) ;
        $this->assertFalse( $rows[1][ 'applied' ] ) ;
        $this->assertFalse( $rows[0][ 'missingFile' ] ) ;
    }

    public function testStatusFlagsAnAppliedVersionWithNoFile() :void
    {
        $applied = [ '20990101000000_Ghost' => $this->action( '20990101000000_Ghost' , MigrationStatus::COMPLETED ) ] ;

        $rows = $this->runner( $this->okDir , self::OK_NS , $this->storeApplied( $applied ) )->status() ;

        $ghost = array_values( array_filter( $rows , fn( $r ) => $r[ 'version' ] === '20990101000000_Ghost' ) )[0] ;
        $this->assertTrue( $ghost[ 'missingFile' ] ) ;
        $this->assertTrue( $ghost[ 'applied' ] ) ;
    }

    // ---- apply ------------------------------------------------------------

    public function testApplyRunsPendingInOrderAndRecordsCompleted() :void
    {
        $saved = [] ;
        $store = $this->storeApplied() ;
        $store->method( 'save' )->willReturnCallback( function( MigrationAction $a ) use ( &$saved ) { $saved[] = $a->actionStatus ; } ) ;

        $recorded = $this->runner( $this->okDir , self::OK_NS , $store )->apply( '2026-06-12T09:00:00+00:00' ) ;

        $this->assertSame( [ 'alpha.up' ] , Version20260101000000_Alpha::$ran ) ;
        $this->assertSame( [ 'beta.up' ] , Version20260102000000_Beta::$ran ) ;
        $this->assertCount( 2 , $recorded ) ;
        $this->assertSame( MigrationStatus::COMPLETED , $recorded[0]->actionStatus ) ;
        $this->assertSame( 'commit42' , $recorded[0]->gitCommit ) ;
        $this->assertSame( 'marc@host' , $recorded[0]->agent ) ;
        // The `active` row is written by the reservation : only the outcome is saved.
        $this->assertSame( [ MigrationStatus::COMPLETED , MigrationStatus::COMPLETED ] , $saved ) ;
    }

    public function testApplyStopsAtTheFirstFailure() :void
    {
        $store = $this->storeApplied() ;

        $recorded = $this->runner( $this->boomDir , self::BOOM_NS , $store )->apply() ;

        $this->assertSame( [ 'gamma.up' ] , Version20260101000000_Gamma::$ran ) ;
        $this->assertSame( [ 'boom.up' ] , Version20260102000000_Boom::$ran ) ;
        $this->assertSame( [] , Version20260103000000_Delta::$ran , 'Delta must never run after Boom failed.' ) ;

        $this->assertCount( 2 , $recorded ) ;
        $this->assertSame( MigrationStatus::COMPLETED , $recorded[0]->actionStatus ) ;
        $this->assertSame( MigrationStatus::FAILED , $recorded[1]->actionStatus ) ;
        $this->assertSame( 'kaboom' , $recorded[1]->error ) ;
    }

    public function testApplyDoesNothingWhenUpToDate() :void
    {
        $applied =
        [
            '20260101000000_Alpha' => $this->action( '20260101000000_Alpha' , MigrationStatus::COMPLETED ) ,
            '20260102000000_Beta'  => $this->action( '20260102000000_Beta'  , MigrationStatus::COMPLETED ) ,
        ] ;

        $recorded = $this->runner( $this->okDir , self::OK_NS , $this->storeApplied( $applied ) )->apply() ;

        $this->assertSame( [] , $recorded ) ;
    }

    // ---- a second run -----------------------------------------------------

    public function testAFailedMigrationRunsAgainAndTheNextOnesWait() :void
    {
        Version20260701000000_First::$during = fn() => throw new RuntimeException( 'breakdown' ) ;

        $store = $this->memory() ;

        foreach ( [ 1 , 2 ] as $run )
        {
            $recorded = $this->retry( $store )->apply() ;

            $this->assertSame( [ self::FIRST => MigrationStatus::FAILED ] , $this->statuses( $recorded ) , 'run ' . $run ) ;
        }

        $this->assertSame( [ 'first.up' , 'first.up' ] , Version20260701000000_First::$ran , 'The second version never runs.' ) ;
        $this->assertSame( [ self::FIRST , self::SECOND ] , array_keys( $this->retry( $store )->pending() ) ) ;
    }

    public function testOnceRepairedAFailedMigrationLetsTheNextOnesPass() :void
    {
        Version20260701000000_First::$during = fn() => throw new RuntimeException( 'breakdown' ) ;

        $store = $this->memory() ;
        $this->retry( $store )->apply() ;

        Version20260701000000_First::$during = null ;
        $this->retry( $store )->apply() ;

        $this->assertSame( [ self::FIRST => MigrationStatus::COMPLETED , self::SECOND => MigrationStatus::COMPLETED ] , $this->statuses( $store->tracked() ) ) ;
        $this->assertNull( $store->tracked()[ self::FIRST ]->error ?? null , 'The error of the failed run leaves the row.' ) ;
        $this->assertSame( [] , $this->retry( $store )->apply() ) ;
    }

    /**
     * Nothing tells a migration cut short from one still at work.
     */
    public function testAnUnfinishedMigrationStopsTheRunBeforeAnyWrite() :void
    {
        // The second version is the unfinished one : the first, still pending, must not run either.
        $store = $this->memory( $this->action( self::SECOND , MigrationStatus::ACTIVE ) ) ;

        $runner = $this->retry( $store ) ;

        $this->assertSame( self::SECOND , $runner->unfinished()?->_key ) ;
        $this->assertSame( [ self::SECOND => MigrationStatus::ACTIVE ] , $this->statuses( $runner->apply() ) ) ;
        $this->assertSame( [] , Version20260701000000_First::$ran ) ;
        $this->assertCount( 1 , $store->tracked() ) ;
    }

    public function testARowWithoutAStatusCountsAsUnfinished() :void
    {
        $row = new MigrationAction() ;
        $row->_key = self::FIRST ;

        $this->assertSame( self::FIRST , $this->retry( $this->memory( $row ) )->unfinished()?->_key ) ;
    }

    public function testForgettingAnUnfinishedMigrationMakesItPending() :void
    {
        $store  = $this->memory( $this->action( self::FIRST , MigrationStatus::ACTIVE ) ) ;
        $runner = $this->retry( $store ) ;

        $runner->forget( self::FIRST ) ;

        $this->assertNull( $runner->unfinished() ) ;
        $this->assertCount( 2 , $runner->apply() ) ;
    }

    public function testASecondRunStartedMeanwhileRunsNothing() :void
    {
        $store = $this->memory() ;
        $other = null ;

        Version20260701000000_First::$during = function() use ( $store , &$other ) { $other = $this->retry( $store )->apply() ; } ;

        $recorded = $this->retry( $store )->apply() ;

        $this->assertSame( [ self::FIRST => MigrationStatus::ACTIVE ] , $this->statuses( $other ) ) ;
        $this->assertSame( [ self::FIRST => MigrationStatus::COMPLETED , self::SECOND => MigrationStatus::COMPLETED ] , $this->statuses( $recorded ) ) ;
        $this->assertSame( [ 'first.up' , 'second.up' ] , Version20260701000000_First::$ran ) ;
    }

    /**
     * The other run took a version between the moment this one listed it and the moment it reserves it.
     */
    #[DataProvider( 'provideWhatTheOtherRunDid' )]
    public function testAVersionTakenByAnotherRunIsNeverRunTwice( string $status , array $expected , array $ran ) :void
    {
        $store = $this->memory() ;
        $taken = $this->action( self::SECOND , $status ) ;

        Version20260701000000_First::$during = fn() => $store->save( $taken ) ;

        $this->assertSame( $expected , $this->statuses( $this->retry( $store )->apply() ) ) ;
        $this->assertSame( $ran , Version20260701000000_First::$ran ) ;
    }

    public static function provideWhatTheOtherRunDid() :array
    {
        return
        [
            'finished it'      => [ MigrationStatus::COMPLETED , [ self::FIRST => MigrationStatus::COMPLETED ] , [ 'first.up' ] ] ,
            'is still running' => [ MigrationStatus::ACTIVE    , [ self::FIRST => MigrationStatus::COMPLETED , self::SECOND => MigrationStatus::ACTIVE ] , [ 'first.up' ] ] ,
        ] ;
    }

    public function testStatusTellsWhatIsAppliedFailedOrUnfinished() :void
    {
        $failed = $this->action( self::FIRST , MigrationStatus::FAILED ) ;
        $failed->error = 'breakdown' ;

        $rows = array_column( $this->retry( $this->memory( $failed , $this->action( self::SECOND , MigrationStatus::ACTIVE ) ) )->status() , null , 'version' ) ;

        $this->assertFalse( $rows[ self::FIRST ][ 'applied' ] ) ;
        $this->assertSame( MigrationStatus::FAILED , $rows[ self::FIRST ][ 'status' ] ) ;
        $this->assertSame( 'breakdown' , $rows[ self::FIRST ][ 'error' ] ) ;

        $this->assertFalse( $rows[ self::SECOND ][ 'applied' ] ) ;
        $this->assertSame( MigrationStatus::ACTIVE , $rows[ self::SECOND ][ 'status' ] ) ;
    }

    public function testDownLeavesAFailedMigrationAlone() :void
    {
        $store = $this->memory( $this->action( self::FIRST , MigrationStatus::COMPLETED ) , $this->action( self::SECOND , MigrationStatus::FAILED ) ) ;

        $this->assertSame( [ self::FIRST ] , $this->retry( $store )->down() ) ;
        $this->assertSame( [ 'first.down' ] , Version20260701000000_First::$ran ) ;
        $this->assertSame( [ self::SECOND ] , array_keys( $store->tracked() ) ) ;
    }

    // ---- down / forget ----------------------------------------------------

    public function testDownRollsBackTheLastAppliedLifo() :void
    {
        $applied =
        [
            '20260101000000_Alpha' => new MigrationAction() ,
            '20260102000000_Beta'  => new MigrationAction() ,
        ] ;

        $removed = [] ;
        $store = $this->storeApplied( $applied ) ;
        $store->method( 'remove' )->willReturnCallback( function( $v ) use ( &$removed ) { $removed[] = $v ; } ) ;

        $rolledBack = $this->runner( $this->okDir , self::OK_NS , $store )->down( 1 ) ;

        $this->assertSame( [ '20260102000000_Beta' ] , $rolledBack ) ;
        $this->assertSame( [ '20260102000000_Beta' ] , $removed ) ;
        $this->assertSame( [ 'beta.down' ] , Version20260102000000_Beta::$ran ) ;
        $this->assertSame( [] , Version20260101000000_Alpha::$ran , 'Alpha must not be rolled back when count is 1.' ) ;
    }

    /**
     * Nothing is undone, not even the migrations that still have their file : the order matters.
     */
    public function testDownStopsOnAMigrationWithoutItsFile() :void
    {
        $store = $this->storeApplied( [ '20260102000000_Beta' => new MigrationAction() , '20260101500000_Gone' => new MigrationAction() ] ) ;
        $store->expects( $this->never() )->method( 'remove' ) ;

        try
        {
            $this->runner( $this->okDir , self::OK_NS , $store )->down( 2 ) ;
            $this->fail( 'A migration without its file was rolled back.' ) ;
        }
        catch ( RuntimeException $exception )
        {
            $this->assertStringContainsString( '20260101500000_Gone' , $exception->getMessage() ) ;
            $this->assertStringContainsString( '--forget=20260101500000_Gone' , $exception->getMessage() ) ;
        }

        $this->assertSame( [] , Version20260102000000_Beta::$ran ) ;
    }

    public function testDownIsNoOpWhenNothingApplied() :void
    {
        $this->assertSame( [] , $this->runner( $this->okDir , self::OK_NS , $this->storeApplied() )->down( 3 ) ) ;
    }

    public function testForgetRemovesTheTrackingRow() :void
    {
        $store = $this->createMock( MigrationStore::class ) ;
        $store->expects( $this->once() )->method( 'remove' )->with( '20260102000000_Beta' ) ;

        $this->runner( $this->okDir , self::OK_NS , $store )->forget( '20260102000000_Beta' ) ;
    }

    // ---- guards -----------------------------------------------------------

    public function testDiscoverThrowsOnAFileThatIsNotAMigration() :void
    {
        $dir = sys_get_temp_dir() . '/oihana_badmig_' . uniqid() ;
        mkdir( $dir ) ;
        file_put_contents( $dir . '/Version20260101000000_NotOne.php' , "<?php\n" ) ;

        try
        {
            $this->expectException( RuntimeException::class ) ;
            $this->runner( $dir , 'tests\\nope' , $this->storeApplied() )->discover() ;
        }
        finally
        {
            @unlink( $dir . '/Version20260101000000_NotOne.php' ) ;
            @rmdir( $dir ) ;
        }
    }

    /**
     * A tracking action with a version and status.
     */
    private function action( string $version , string $status ) :MigrationAction
    {
        $action = new MigrationAction() ;
        $action->_key         = $version ;
        $action->actionStatus = $status ;
        $action->description  = 'x' ;
        return $action ;
    }
}
