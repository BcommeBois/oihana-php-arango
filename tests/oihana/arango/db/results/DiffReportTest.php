<?php

namespace tests\oihana\arango\db\results;

use oihana\arango\db\enums\DiffKind;
use oihana\arango\db\enums\DiffStatus;
use oihana\arango\db\results\DiffReport;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Unit coverage for {@see DiffReport} — the typed result of a
 * declaration ↔ server comparison (collection, indexes or View).
 *
 * @package tests\oihana\arango\db\results
 * @author  Marc Alcaraz
 */
#[CoversClass( DiffReport::class )]
class DiffReportTest extends TestCase
{
    public function testDefaultsAreEmptyChangesNotAppliedAndViewKind() :void
    {
        $report = new DiffReport( 'placesView' , DiffStatus::MISSING ) ;

        $this->assertSame( 'placesView' , $report->name ) ;
        $this->assertSame( DiffStatus::MISSING , $report->status ) ;
        $this->assertSame( [] , $report->changes ) ;
        $this->assertFalse( $report->applied ) ;
        $this->assertSame( DiffKind::VIEW , $report->kind ) ;
    }

    public function testCarriesAnExplicitKind() :void
    {
        $report = new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::INDEXES ) ;

        $this->assertSame( DiffKind::INDEXES , $report->kind ) ;
    }

    public function testANoteDoesNotChangeTheStatus() :void
    {
        $this->assertSame( [] , new DiffReport( 'v' , DiffStatus::IN_SYNC )->notes ) ;

        $report = new DiffReport( 'v' , DiffStatus::IN_SYNC , notes : [ 'worth a look' ] ) ;

        $this->assertSame( [ 'worth a look' ] , $report->notes ) ;
        $this->assertSame( [] , $report->changes ) ;
        $this->assertTrue( $report->inSync() ) ;
    }

    public function testInSyncOnlyForTheInSyncStatus() :void
    {
        $this->assertTrue ( new DiffReport( 'v' , DiffStatus::IN_SYNC )->inSync() ) ;
        $this->assertFalse( new DiffReport( 'v' , DiffStatus::DRIFTED )->inSync() ) ;
        $this->assertFalse( new DiffReport( 'v' , DiffStatus::MISSING )->inSync() ) ;
        $this->assertFalse( new DiffReport( 'v' , DiffStatus::INVALID )->inSync() ) ;
        $this->assertFalse( new DiffReport( 'v' , DiffStatus::UNREACHABLE )->inSync() ) ;
    }

    public function testCarriesChangesAndAppliedFlag() :void
    {
        $report = new DiffReport( 'v' , DiffStatus::DRIFTED , [ 'places.fields.name : not indexed on the server' ] , true ) ;

        $this->assertSame( [ 'places.fields.name : not indexed on the server' ] , $report->changes ) ;
        $this->assertTrue( $report->applied ) ;
    }

    public function testRepairedAndRemainingAreEmptyByDefault() :void
    {
        $report = new DiffReport( 'places' , DiffStatus::MISSING ) ;

        $this->assertSame( [] , $report->repaired  ) ;
        $this->assertSame( [] , $report->remaining ) ;
    }

    public function testSettledWhenNothingIsLeftToRepair() :void
    {
        $this->assertTrue ( new DiffReport( 'v' , DiffStatus::IN_SYNC )->settled() ) ;
        $this->assertTrue ( new DiffReport( 'v' , DiffStatus::MISSING , applied : true )->settled() ) ;
        $this->assertTrue ( new DiffReport( 'v' , DiffStatus::DRIFTED , applied : true )->settled() ) ;
        $this->assertFalse( new DiffReport( 'v' , DiffStatus::MISSING )->settled() ) ;
        $this->assertFalse( new DiffReport( 'v' , DiffStatus::DRIFTED )->settled() ) ;
        $this->assertFalse( new DiffReport( 'v' , DiffStatus::INVALID )->settled() ) ;
        $this->assertFalse( new DiffReport( 'v' , DiffStatus::UNREACHABLE )->settled() ) ;
    }

    public function testNotSettledWhenOnlyAPartIsRepaired() :void
    {
        $report = new DiffReport
        (
            name      : 'places' ,
            status    : DiffStatus::MISSING ,
            applied   : true ,
            repaired  : [ 'a : created' ] ,
            remaining : [ 'b : missing on the server' ]
        ) ;

        $this->assertTrue ( $report->applied   ) ;
        $this->assertFalse( $report->settled() ) ;
    }
}
