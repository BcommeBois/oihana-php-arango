<?php

namespace tests\oihana\arango\models\traits\documents;

use oihana\arango\enums\Arango;
use oihana\models\notices\AfterDelete;
use oihana\models\notices\BeforeDelete;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

/**
 * Tier-2 coverage for {@see \oihana\arango\models\traits\documents\DocumentsDeleteTrait::delete()}.
 *
 * Verifies the REMOVE-clause orchestration: what one value and several values return,
 * a value shared by several documents, the empty short-circuit, extra conditions, the debug
 * flag, and the before/after signal emission (afterDelete carries the OLD result).
 */
final class DocumentsDeleteTraitTest extends TestCase
{
    public function testDeleteSingleValueReturnsTheDocument() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->documentsResult = [ (object) [ '_key' => 'k1' ] ] ;

        $result = $model->delete( [ Arango::VALUE => 'k1' ] ) ;

        $this->assertSame( $model->documentsResult[ 0 ] , $result ) ;
        $this->assertMatchesRegularExpression
        (
            '/^FOR doc IN @@collection FILTER doc\._key IN \[@q_\d+\] REMOVE \{_key:doc\._key\} IN users RETURN OLD$/' ,
            $model->lastQuery ,
        ) ;
    }

    public function testDeleteMultipleValuesReturnsTheList() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->documentsResult = [ (object) [ '_key' => 'k1' ] , (object) [ '_key' => 'k2' ] ] ;

        $result = $model->delete( [ Arango::VALUE => [ 'k1' , 'k2' ] ] ) ;

        $this->assertSame( $model->documentsResult , $result ) ;
        $this->assertMatchesRegularExpression
        (
            '/FILTER doc\._key IN \[@q_\d+,@q_\d+\] REMOVE/' ,
            $model->lastQuery ,
        ) ;
    }

    #[TestWith( [ Arango::DOC_REF ] )]
    #[TestWith( [ Arango::PREFIX  ] )]
    public function testDeleteGivesItsSecondNameToTheDocument( string $option ) :void
    {
        $model = new MockDocuments( 'users' ) ;

        $model->delete( [ Arango::VALUE => 'k1' , $option => 'user' , Arango::CONDITIONS => [ 'user.visits == 0' ] ] ) ;

        $this->assertMatchesRegularExpression
        (
            '/^FOR doc IN @@collection LET user = doc FILTER user\._key IN \[@q_\d+\] && user\.visits == 0 REMOVE \{_key:doc\._key\} IN users RETURN OLD$/' ,
            $model->lastQuery ,
        ) ;
    }

    /**
     * What is deleted decides, not the number of values : a document the caller and the listeners are not told of keeps its links.
     */
    #[DataProvider( 'deletions' )]
    public function testWhatIsReturnedAndAnnounced( array $init , array $removed , null|array|object $expected ) :void
    {
        $model = new MockDocuments( 'books' ) ;
        $model->documentsResult = $removed ;
        $model->initializeDeleteSignals() ;

        $after = [] ;
        $model->afterDelete->connect( function( $event ) use ( &$after ) { $after[] = $event ; } ) ;

        $this->assertSame( $expected , $model->delete( $init ) , 'what the caller gets' ) ;

        $this->assertCount( 1 , $after ) ;
        $this->assertSame( $expected , $after[ 0 ]->data , 'what the listeners get' ) ;
    }

    public static function deletions() :array
    {
        $b1 = (object) [ '_key' => 'b1' , 'shelf' => 's1' ] ;
        $b2 = (object) [ '_key' => 'b2' , 'shelf' => 's1' ] ;

        return
        [
            'one key'                               => [ [ Arango::VALUE => 'b1'                               ] , [ $b1       ] , $b1           ] ,
            'one unknown key'                       => [ [ Arango::VALUE => 'zz'                               ] , []            , null          ] ,
            'one key in a list'                     => [ [ Arango::VALUE => [ 'b1' ]                           ] , [ $b1       ] , $b1           ] ,
            'the same key twice'                    => [ [ Arango::VALUE => [ 'b1' , 'b1' ]                    ] , [ $b1       ] , $b1           ] ,
            'several keys'                          => [ [ Arango::VALUE => [ 'b1' , 'b2' ]                    ] , [ $b1 , $b2 ] , [ $b1 , $b2 ] ] ,
            'several keys, one found'               => [ [ Arango::VALUE => [ 'b1' , 'zz' ]                    ] , [ $b1       ] , [ $b1 ]       ] ,
            'several unknown keys'                  => [ [ Arango::VALUE => [ 'y' , 'z' ]                      ] , []            , []            ] ,
            'one value held by one document'        => [ [ Arango::KEY => 'shelf' , Arango::VALUE => 's1'      ] , [ $b1       ] , $b1           ] ,
            'one value shared by several documents' => [ [ Arango::KEY => 'shelf' , Arango::VALUE => 's1'      ] , [ $b1 , $b2 ] , [ $b1 , $b2 ] ] ,
        ] ;
    }

    public function testDeleteWithNoValuesReturnsNullWithoutQuery() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $this->assertNull( $model->delete( [ Arango::VALUE => [] ] ) ) ;
        $this->assertSame( '' , $model->lastQuery ) ;
    }

    public function testDeleteAppendsExtraConditions() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->documentsResult = [ (object) [ '_key' => 'k1' ] ] ;

        $model->delete( [ Arango::VALUE => 'k1' , Arango::CONDITIONS => [ 'doc.locked == false' ] ] ) ;

        $this->assertStringContainsString( '&& doc.locked == false REMOVE' , $model->lastQuery ) ;
    }

    public function testDebugFlagDoesNotAlterTheDelete() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->documentsResult = [ (object) [ '_key' => 'k1' ] ] ;

        $result = $model->delete( [ Arango::VALUE => 'k1' , Arango::DEBUG => true ] ) ;

        $this->assertSame( $model->documentsResult[ 0 ] , $result ) ;
    }

    public function testDeleteEmitsBeforeAndAfterSignals() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->documentsResult = [ (object) [ '_key' => 'k1' ] ] ;
        $model->initializeDeleteSignals() ;

        $before = [] ;
        $after  = [] ;
        $model->beforeDelete->connect( function( $event ) use ( &$before ) { $before[] = $event ; } ) ;
        $model->afterDelete->connect ( function( $event ) use ( &$after  ) { $after[]  = $event ; } ) ;

        $result = $model->delete( [ Arango::VALUE => 'k1' ] ) ;

        $this->assertCount( 1 , $before ) ;
        $this->assertCount( 1 , $after ) ;
        $this->assertInstanceOf( BeforeDelete::class , $before[ 0 ] ) ;
        $this->assertInstanceOf( AfterDelete::class , $after[ 0 ] ) ;
        $this->assertSame( $result , $after[ 0 ]->data , 'afterDelete must carry the OLD document(s)' ) ;
    }

    public function testDeleteStillEmitsAfterDeleteWhenNothingMatched() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->initializeDeleteSignals() ;

        $after = [] ;
        $model->afterDelete->connect( function( $event ) use ( &$after ) { $after[] = $event ; } ) ;

        $model->delete( [ Arango::VALUE => [] ] ) ;

        $this->assertCount( 1 , $after , 'afterDelete must still fire even when no values were given' ) ;
        $this->assertNull( $after[ 0 ]->data ) ;
    }
}
