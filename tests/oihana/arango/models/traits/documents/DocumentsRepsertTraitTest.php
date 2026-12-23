<?php

namespace tests\oihana\arango\models\traits\documents;

use oihana\arango\enums\Arango;

use oihana\models\notices\AfterUpsert;
use oihana\models\notices\BeforeUpsert;

use PHPUnit\Framework\TestCase;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

/**
 * Tier-2 coverage for {@see \oihana\arango\models\traits\documents\DocumentsRepsertTrait::repsert()}.
 *
 * repsert() mirrors upsert() but selects the REPLACE branch of buildUpsertQuery.
 */
final class DocumentsRepsertTraitTest extends TestCase
{
    public function testRepsertBuildsReplaceModeQueryAndReturnsObject() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;

        $result = $model->repsert
        ([
            Arango::SEARCH  => [ '_key' => '1' ] ,
            Arango::INSERT  => [ 'v' => 1 ] ,
            Arango::REPLACE => [ 'v' => 2 ] ,
        ]) ;

        $this->assertSame( $model->objectResult , $result ) ;
        $this->assertSame( 'UPSERT @search INSERT @insert REPLACE MERGE(KEEP(OLD,"created"),@replace) IN users RETURN NEW' , $model->lastQuery ) ;
    }

    public function testRepsertEmitsItsSignals() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;
        $model->initializeUpsertSignals() ;

        $notices = [] ;

        $model->beforeUpsert?->connect( function( BeforeUpsert $notice ) use ( &$notices ) :void { $notices[] = $notice ; } ) ;
        $model->afterUpsert?->connect ( function( AfterUpsert  $notice ) use ( &$notices ) :void { $notices[] = $notice ; } ) ;

        $init = [ Arango::SEARCH => [ '_key' => '1' ] , Arango::INSERT => [ 'v' => 1 ] , Arango::REPLACE => [ 'v' => 2 ] ] ;

        $model->repsert( $init ) ;

        $this->assertCount( 2 , $notices ) ;
        $this->assertInstanceOf( BeforeUpsert::class , $notices[ 0 ] ) ;
        $this->assertInstanceOf( AfterUpsert::class  , $notices[ 1 ] ) ;
        $this->assertSame( $init                , $notices[ 0 ]->context ) ;
        $this->assertSame( $model->objectResult , $notices[ 1 ]->data    ) ;
        $this->assertSame( $model               , $notices[ 1 ]->target  ) ;
        $this->assertSame( $init                , $notices[ 1 ]->context ) ;
    }
}
