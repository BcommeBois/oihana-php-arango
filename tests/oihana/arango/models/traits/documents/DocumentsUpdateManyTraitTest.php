<?php

namespace tests\oihana\arango\models\traits\documents;

use InvalidArgumentException;

use PHPUnit\Framework\TestCase;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\models\enums\ArrayMode;
use oihana\arango\models\interfaces\ArangoDocumentsModel;
use oihana\models\interfaces\UpdateManyModel;

use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

/**
 * Coverage for {@see \oihana\arango\models\traits\documents\DocumentsUpdateManyTrait}.
 */
final class DocumentsUpdateManyTraitTest extends TestCase
{
    public function testTheArangoModelIsAnUpdateManyModel() :void
    {
        $this->assertInstanceOf( UpdateManyModel::class , new MockDocuments( 'shelves' ) ) ;
        $this->assertTrue( is_subclass_of( ArangoDocumentsModel::class , UpdateManyModel::class ) ) ;
    }

    public function testUpdateManyUpdatesEveryDocumentInOneQuery() :void
    {
        $model = new MockDocuments( 'shelves' ) ;
        $model->documentsResult = [ (object) [ '_key' => 'oak' ] , (object) [ '_key' => 'pine' ] ] ;

        $result = $model->updateMany
        ([
            Arango::DOCUMENTS =>
            [
                'oak'  => [ 'order' => 1 ] ,
                'pine' => [ 'order' => 2 ] ,
            ]
        ]) ;

        $this->assertSame( $model->documentsResult , $result ) ;
        $this->assertSame( 'FOR item IN @items UPDATE item IN @@collection RETURN NEW' , $model->lastQuery ) ;
        $this->assertSame( 'shelves' , $model->lastBinds[ '@collection' ] ) ;

        $items = $model->lastBinds[ 'items' ] ;

        $this->assertCount( 2 , $items ) ;
        $this->assertSame( [ 'order' , 'modified' , '_key' ] , array_keys( $items[ 0 ] ) ) ;
        $this->assertSame( 'oak'  , $items[ 0 ][ '_key' ] ) ;
        $this->assertSame( 1      , $items[ 0 ][ 'order' ] ) ;
        $this->assertSame( 'pine' , $items[ 1 ][ '_key' ] ) ;
        $this->assertSame( $items[ 0 ][ 'modified' ] , $items[ 1 ][ 'modified' ] , 'One instant for the whole update.' ) ;
    }

    public function testUpdateManyWithoutTouchWritesTheFieldsGivenOnly() :void
    {
        $model = new MockDocuments( 'shelves' ) ;

        $model->updateMany( [ Arango::DOCUMENTS => [ 'oak' => [ 'order' => 1 ] ] , Arango::TOUCH => false ] ) ;

        $this->assertSame( [ 'order' , '_key' ] , array_keys( $model->lastBinds[ 'items' ][ 0 ] ) ) ;
    }

    /**
     * PHP turns a numeric string key into an integer : the key of the document must come back a string, the type of
     * a `_key`, or the server would match nothing.
     */
    public function testUpdateManyKeepsANumericKeyAString() :void
    {
        $model = new MockDocuments( 'shelves' ) ;

        $model->updateMany( [ Arango::DOCUMENTS => [ '100042' => [ 'order' => 1 ] ] ] ) ;

        $this->assertSame( '100042' , $model->lastBinds[ 'items' ][ 0 ][ '_key' ] ) ;
    }

    /**
     * The key given wins over a `_key` slipped into the change : a change cannot aim at another document.
     */
    public function testUpdateManyKeyWinsOverAKeyInTheChange() :void
    {
        $model = new MockDocuments( 'shelves' ) ;

        $model->updateMany( [ Arango::DOCUMENTS => [ 'oak' => [ '_key' => 'pine' , 'order' => 1 ] ] ] ) ;

        $this->assertSame( 'oak' , $model->lastBinds[ 'items' ][ 0 ][ '_key' ] ) ;
    }

    public function testUpdateManyTakesAnObjectAsAChange() :void
    {
        $model = new MockDocuments( 'shelves' ) ;

        $model->updateMany( [ Arango::DOCUMENTS => [ 'oak' => (object) [ 'order' => 3 ] ] ] ) ;

        $this->assertSame( 3 , $model->lastBinds[ 'items' ][ 0 ][ 'order' ] ) ;
    }

    public function testUpdateManyCountsTheArraysGiven() :void
    {
        $model = new MockDocuments( 'shelves' ) ;
        $model->initializeArrays( [ AQL::ARRAYS => [ 'books' => [ ArrayMode::LIST , Arango::COUNTER => 'numberOfBooks' ] ] ] ) ;

        $model->updateMany( [ Arango::DOCUMENTS => [ 'oak' => [ 'books' => [ 'a' , 'b' ] ] , 'pine' => [ 'order' => 1 ] ] , Arango::TOUCH => false ] ) ;

        $this->assertSame
        (
            [ [ 'books' => [ 'a' , 'b' ] , 'numberOfBooks' => 2 , '_key' => 'oak' ] , [ 'order' => 1 , '_key' => 'pine' ] ] ,
            $model->lastBinds[ 'items' ]
        ) ;
    }

    public function testUpdateManyPassesItsOptions() :void
    {
        $model = new MockDocuments( 'shelves' ) ;

        $model->updateMany( [ Arango::DOCUMENTS => [ 'oak' => [ 'order' => 1 ] ] , Arango::OPTIONS => [ 'waitForSync' => true ] ] ) ;

        $this->assertSame( 'FOR item IN @items UPDATE item IN @@collection OPTIONS {"waitForSync":true} RETURN NEW' , $model->lastQuery ) ;
    }

    public function testUpdateManyRefusesRelationsBeforeItWritesAnything() :void
    {
        $model  = new MockDocuments( 'shelves' ) ;
        $change = [ Arango::DOCUMENTS => [ 'oak' => [ 'order' => 1 ] ] ] ;

        try
        {
            $model->updateMany( [ ...$change , Arango::RELATIONS => [ 'room' => [ Arango::VALUE => 'kitchen' ] ] ] ) ;
            $this->fail( 'The relations were left out in silence.' ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $this->assertStringContainsString( 'it writes no edge' , $exception->getMessage() ) ;
            $this->assertSame( '' , $model->lastQuery ) ;
        }

        foreach ( [ null , [] , [ 'photo' => [ Arango::TYPE => 'picture' , Arango::VALUE => '42' ] ] ] as $none ) // no edge : nothing refused
        {
            $model->updateMany( [ ...$change , Arango::RELATIONS => $none ] ) ;
            $this->assertNotSame( '' , $model->lastQuery ) ;
        }
    }

    public function testUpdateManyWithNoChangeSendsNoQuery() :void
    {
        $model = new MockDocuments( 'shelves' ) ;

        $this->assertSame( [] , $model->updateMany() ) ;
        $this->assertSame( [] , $model->updateMany( [ Arango::DOCUMENTS => [] ] ) ) ;
        $this->assertSame( '' , $model->lastQuery ) ;
    }

    public function testUpdateManyRefusesAnEmptyKey() :void
    {
        $model = new MockDocuments( 'shelves' ) ;

        $this->expectException( InvalidArgumentException::class ) ;

        $model->updateMany( [ Arango::DOCUMENTS => [ '' => [ 'order' => 1 ] ] ] ) ;
    }

    public function testUpdateManyRefusesAChangeThatIsNeitherAnArrayNorAnObject() :void
    {
        $model = new MockDocuments( 'shelves' ) ;

        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( '"oak"' ) ;

        $model->updateMany( [ Arango::DOCUMENTS => [ 'oak' => 1 ] ] ) ;
    }

    /**
     * It writes the fields of the documents and nothing else : no signal, so no relation is touched.
     */
    public function testUpdateManyEmitsNoUpdateSignal() :void
    {
        $model = new MockDocuments( 'shelves' ) ;
        $model->initializeUpdateSignals() ;

        $emitted = 0 ;

        $model->beforeUpdate?->connect( function() use ( &$emitted ) { $emitted++ ; } ) ;
        $model->afterUpdate?->connect ( function() use ( &$emitted ) { $emitted++ ; } ) ;

        $model->updateMany( [ Arango::DOCUMENTS => [ 'oak' => [ 'order' => 1 ] ] ] ) ;

        $this->assertSame( 0 , $emitted ) ;
    }
}
