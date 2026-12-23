<?php

namespace tests\oihana\arango\models\traits\documents;

use oihana\arango\db\enums\AQL;

use oihana\models\notices\AfterTruncate;
use oihana\models\notices\BeforeTruncate;

use PHPUnit\Framework\TestCase;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

/**
 * Tier-2 coverage for {@see \oihana\arango\models\traits\documents\DocumentsTruncateTrait::truncate()}.
 *
 * truncate() forwards a collection name to collectionTruncate(); the harness
 * captures that name and returns a canned boolean.
 */
final class DocumentsTruncateTraitTest extends TestCase
{
    public function testTruncateUsesTheInstanceCollectionByDefault() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->truncateResult = true ;

        $this->assertTrue( $model->truncate( [] ) ) ;
        $this->assertSame( 'users' , $model->lastTruncatedCollection ) ;
    }

    public function testTruncateHonorsAnExplicitCollectionAndResult() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->truncateResult = false ;

        $this->assertFalse( $model->truncate( [ AQL::COLLECTION => 'sessions' ] ) ) ;
        $this->assertSame( 'sessions' , $model->lastTruncatedCollection ) ;
    }

    public function testTruncateEmitsItsSignals() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->initializeTruncateSignals() ;

        $notices = [] ;

        $model->beforeTruncate?->connect( function( BeforeTruncate $notice ) use ( &$notices ) :void { $notices[] = $notice ; } ) ;
        $model->afterTruncate?->connect ( function( AfterTruncate  $notice ) use ( &$notices ) :void { $notices[] = $notice ; } ) ;

        $init = [ AQL::COLLECTION => 'sessions' ] ;

        $model->truncate( $init ) ;

        $this->assertCount( 2 , $notices ) ;
        $this->assertInstanceOf( BeforeTruncate::class , $notices[ 0 ] ) ;
        $this->assertInstanceOf( AfterTruncate::class  , $notices[ 1 ] ) ;
        $this->assertSame( $model , $notices[ 1 ]->target  ) ;
        $this->assertSame( $init  , $notices[ 1 ]->context ) ;
    }

    public function testATruncateThatFailsEmitsNoAfterSignal() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->truncateResult = false ;
        $model->initializeTruncateSignals() ;

        $calls = 0 ;

        $model->afterTruncate?->connect( function() use ( &$calls ) :void { $calls ++ ; } ) ;

        $this->assertFalse( $model->truncate() ) ;
        $this->assertSame( 0 , $calls , 'The collection still holds its documents : nothing happened.' ) ;
    }
}
