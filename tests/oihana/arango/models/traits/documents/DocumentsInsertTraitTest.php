<?php

namespace tests\oihana\arango\models\traits\documents;

use oihana\arango\enums\Arango;
use oihana\arango\models\enums\ArrayMode;
use oihana\models\notices\AfterInsert;
use oihana\models\notices\BeforeInsert;

use PHPUnit\Framework\TestCase;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

/**
 * Tier-2 coverage for {@see \oihana\arango\models\traits\documents\DocumentsInsertTrait::insert()}.
 *
 * Verifies the orchestration around the INSERT clause (created/modified stamping
 * via prepareDocumentClause), the getObject() return, and the before/after signal
 * emission.
 */
final class DocumentsInsertTraitTest extends TestCase
{
    private function playlists() :MockDocuments
    {
        $model = new MockDocuments( 'Playlist' ) ;
        $model->objectResult = (object) [ '_key' => 'p1' ] ;
        $model->arrays = [ 'tracks' => [ Arango::MODE => ArrayMode::LIST , Arango::COUNTER => 'numberOfTracks' ] ] ;

        return $model ;
    }

    public function testInsertBuildsMergeClauseForStringDocument() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'new1' , 'name' => 'Marc' ] ;

        $result = $model->insert( [ Arango::DOC => 'doc' ] ) ;

        $this->assertSame( $model->objectResult , $result ) ;
        $this->assertSame
        (
            'INSERT MERGE({created:DATE_ISO8601(DATE_NOW())},doc,{modified:DATE_ISO8601(DATE_NOW())}) INTO @@collection RETURN NEW' ,
            $model->lastQuery ,
        ) ;
    }

    public function testInsertBindsArrayDocumentWithCreatedAndModifiedKeys() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'new1' ] ;

        $model->insert( [ Arango::DOC => [ 'name' => 'Marc' ] ] ) ;

        $this->assertSame( 'INSERT @insert INTO @@collection RETURN NEW' , $model->lastQuery ) ;
        $this->assertSame( [ 'name' , 'created' , 'modified' ] , array_keys( $model->lastBinds[ 'insert' ] ) ) ;
    }

    /**
     * `Arango::TOUCH => false` : the document carries its own dates, and its embedded arrays still receive their defaults.
     */
    public function testInsertWithoutTouchStampsNoDate() :void
    {
        $model = $this->playlists() ;

        $model->insert( [ Arango::DOC => [ 'name' => 'Marc' ] , Arango::TOUCH => false ] ) ;

        $this->assertSame( 'INSERT @insert INTO @@collection RETURN NEW' , $model->lastQuery ) ;
        $this->assertEquals( [ 'name' => 'Marc' , 'tracks' => [] , 'numberOfTracks' => 0 ] , $model->lastBinds[ 'insert' ] ) ;

        $model->insert( [ Arango::DOC => [ 'name' => 'Marc' , 'modified' => '2020-01-01' ] , Arango::TOUCH => false ] ) ;

        $this->assertSame( '2020-01-01' , $model->lastBinds[ 'insert' ][ 'modified' ] ) ;
        $this->assertArrayNotHasKey( 'created' , $model->lastBinds[ 'insert' ] ) ;

        $model->insert( [ Arango::DOC => 'doc' , Arango::TOUCH => false ] ) ;

        $this->assertStringNotContainsString( 'DATE_NOW' , $model->lastQuery ) ;

        $model->insert( [ Arango::DOC => [ 'name' => 'Marc' ] , Arango::TOUCH => null ] ) ;

        $this->assertArrayHasKey( 'modified' , $model->lastBinds[ 'insert' ] ) ; // null chooses nothing
    }

    public function testInsertSeedsDeclaredArrayFieldsToEmpty() :void
    {
        $model = new MockDocuments( 'Playlist' ) ;
        $model->objectResult = (object) [ '_key' => 'p1' ] ;
        $model->arrays =
        [
            'tags'   => [ Arango::MODE => ArrayMode::SET  , Arango::COUNTER => null ] ,
            'tracks' => [ Arango::MODE => ArrayMode::LIST , Arango::COUNTER => 'numberOfTracks' ] ,
        ] ;

        $model->insert( [ Arango::DOC => [ 'name' => 'Marc' , 'tags' => [ 'jazz' ] ] ] ) ;

        $insert = $model->lastBinds[ 'insert' ] ;
        $this->assertSame( [ 'jazz' ] , $insert[ 'tags' ] ) ;   // provided field kept, not overwritten
        $this->assertSame( [] , $insert[ 'tracks' ] ) ;         // missing array field seeded to []
        $this->assertSame( 0 , $insert[ 'numberOfTracks' ] ) ;  // its counter seeded to 0
        $this->assertSame( 'Marc' , $insert[ 'name' ] ) ;
    }

    /**
     * With the mode `update`, what only a new document receives travels apart from what the document gives.
     */
    public function testInsertThatUpdatesKeepsTheDefaultsOfANewDocumentApart() :void
    {
        $model = $this->playlists() ;

        $model->insert( [ Arango::DOC => [ '_key' => 'p1' , 'name' => 'Jazz' ] , Arango::OPTIONS => [ 'overwriteMode' => 'update' ] ] ) ;

        $this->assertSame( 1 , preg_match
        (
            '/^INSERT MERGE\(DOCUMENT\(@@collection,@insert\._key\) == null \? @(q\w*) : \{\},@insert\) INTO @@collection OPTIONS \{"overwriteMode":"update"\} RETURN NEW$/' ,
            $model->lastQuery ,
            $matches
        ) , $model->lastQuery ) ;

        $this->assertSame( [ '_key' , 'name' , 'modified' ]               , array_keys( $model->lastBinds[ 'insert' ] ) ) ;
        $this->assertSame( [ 'created' , 'tracks' , 'numberOfTracks' ]    , array_keys( $model->lastBinds[ $matches[ 1 ] ] ) ) ;
    }

    public function testInsertThatReplacesKeepsTheCreationOnly() :void
    {
        $model = $this->playlists() ;

        $model->insert( [ Arango::DOC => [ '_key' => 'p1' ] , Arango::OPTIONS => [ 'overwriteMode' => 'replace' ] ] ) ;

        $this->assertSame( 1 , preg_match
        (
            '/^INSERT MERGE\(KEEP\(NOT_NULL\(DOCUMENT\(@@collection,@insert\._key\),@(q\w*)\),"created"\),@insert\) INTO @@collection OPTIONS \{"overwriteMode":"replace"\} RETURN NEW$/' ,
            $model->lastQuery ,
            $matches
        ) , $model->lastQuery ) ;

        $this->assertSame( [ '_key' , 'modified' , 'tracks' , 'numberOfTracks' ] , array_keys( $model->lastBinds[ 'insert' ] ) ) ;
        $this->assertSame( [ 'created' ] , array_keys( $model->lastBinds[ $matches[ 1 ] ] ) ) ;
    }

    /**
     * A document that gives everything leaves nothing to look for : the query is the usual one.
     */
    public function testInsertThatUpdatesReadsNothingWhenTheDocumentIsComplete() :void
    {
        $model = $this->playlists() ;

        $model->insert
        ([
            Arango::DOC     => [ '_key' => 'p1' , 'tracks' => [ 'a' ] , 'created' => '2024-05-12T00:00:00.000Z' ] ,
            Arango::OPTIONS => [ 'overwriteMode' => 'update' ] ,
        ]) ;

        $this->assertSame( 'INSERT @insert INTO @@collection OPTIONS {"overwriteMode":"update"} RETURN NEW' , $model->lastQuery ) ;
    }

    public function testInsertThatUpdatesReadsAnAqlTextOnce() :void
    {
        $model = $this->playlists() ;

        $model->insert( [ Arango::DOC => '{_key:UUID()}' , Arango::OPTIONS => [ 'overwriteMode' => 'update' ] ] ) ;

        $this->assertSame
        (
            'LET __doc = {_key:UUID()} INSERT MERGE(DOCUMENT(@@collection,__doc._key) == null ? {created:DATE_ISO8601(DATE_NOW())} : {},__doc,{modified:DATE_ISO8601(DATE_NOW())}) INTO @@collection OPTIONS {"overwriteMode":"update"} RETURN NEW' ,
            $model->lastQuery
        ) ;
    }

    public function testInsertThatIgnoresOrRefusesReadsNothing() :void
    {
        foreach ( [ 'ignore' , 'conflict' ] as $mode )
        {
            $model = $this->playlists() ;

            $model->insert( [ Arango::DOC => [ '_key' => 'p1' ] , Arango::OPTIONS => [ 'overwriteMode' => $mode ] ] ) ;

            $this->assertSame( 'INSERT @insert INTO @@collection OPTIONS {"overwriteMode":"' . $mode . '"} RETURN NEW' , $model->lastQuery ) ;
        }
    }

    public function testDebugFlagLogsButDoesNotAlterTheInsert() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'new1' ] ;

        $result = $model->insert( [ Arango::DOC => 'doc' , Arango::DEBUG => true ] ) ;

        $this->assertSame( $model->objectResult , $result ) ;
        $this->assertSame
        (
            'INSERT MERGE({created:DATE_ISO8601(DATE_NOW())},doc,{modified:DATE_ISO8601(DATE_NOW())}) INTO @@collection RETURN NEW' ,
            $model->lastQuery ,
        ) ;
    }

    public function testInsertEmitsBeforeAndAfterSignals() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'new1' ] ;
        $model->initializeInsertSignals() ;

        $before = [] ;
        $after  = [] ;
        $model->beforeInsert->connect( function( $event ) use ( &$before ) { $before[] = $event ; } ) ;
        $model->afterInsert->connect ( function( $event ) use ( &$after  ) { $after[]  = $event ; } ) ;

        $result = $model->insert( [ Arango::DOC => 'doc' ] ) ;

        $this->assertCount( 1 , $before ) ;
        $this->assertCount( 1 , $after ) ;
        $this->assertInstanceOf( BeforeInsert::class , $before[ 0 ] ) ;
        $this->assertInstanceOf( AfterInsert::class , $after[ 0 ] ) ;
        $this->assertSame( $model , $before[ 0 ]->target ) ;
        $this->assertSame( $model , $after[ 0 ]->target ) ;
        $this->assertSame( $result , $after[ 0 ]->data , 'afterInsert must carry the inserted document' ) ;
    }
}
