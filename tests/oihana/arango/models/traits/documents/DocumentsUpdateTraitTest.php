<?php

namespace tests\oihana\arango\models\traits\documents;

use PHPUnit\Framework\Attributes\DataProvider;
use oihana\arango\db\enums\Clause;
use oihana\arango\db\enums\Operation;
use oihana\arango\enums\Arango;
use oihana\models\notices\AfterUpdate;
use oihana\models\notices\BeforeUpdate;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

/**
 * Tier-2 coverage for {@see \oihana\arango\models\traits\documents\DocumentsUpdateTrait}:
 * update(), updateDate() and the shared executeWriteOperation() they delegate to.
 */
final class DocumentsUpdateTraitTest extends TestCase
{
    public function testUpdateBuildsFilteredUpdateQuery() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;

        $result = $model->update( [ Arango::VALUE => 'k1' , Arango::DOC => [ 'name' => 'New' ] ] ) ;

        $this->assertSame( $model->objectResult , $result ) ;
        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @key UPDATE doc WITH @update IN @@collection RETURN NEW' ,
            $model->lastQuery ,
        ) ;
        $this->assertSame( 'k1' , $model->lastBinds[ 'key' ] ) ;
        $this->assertSame( [ 'name' , 'modified' ] , array_keys( $model->lastBinds[ 'update' ] ) ) ;
    }

    /**
     * A write is scopeable: the caller's AQL predicates join the FILTER, so an
     * UPDATE aimed at a document outside the scope matches nothing, writes nothing,
     * and `RETURN NEW` yields null. `delete()` already worked this way; update and
     * replace now do too.
     */
    public function testUpdateAppendsTheCallerConditionsToItsFilter() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;

        $model->update
        ([
            Arango::VALUE      => 'k1' ,
            Arango::DOC        => [ 'name' => 'New' ] ,
            Arango::CONDITIONS => [ 'doc.published == @published' ] ,
            Arango::BINDS      => [ 'published' => true ] ,
        ]) ;

        $this->assertStringStartsWith
        (
            'FOR doc IN @@collection FILTER doc._key == @key && doc.published == @published UPDATE' ,
            $model->lastQuery ,
        ) ;
        $this->assertTrue( $model->lastBinds[ 'published' ] ) ;
    }

    public function testUpdateGivesTheNameOfThePrefixToTheDocument() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;

        $model->update
        ([
            Arango::VALUE      => 'k1' ,
            Arango::DOC        => [ 'name' => 'New' ] ,
            Arango::PREFIX     => 'user' ,
            Arango::CONDITIONS => [ 'user.visits == 0' ] ,
        ]) ;

        $this->assertSame
        (
            'FOR doc IN @@collection LET user = doc FILTER user._key == @key && user.visits == 0 UPDATE doc WITH @update IN @@collection RETURN NEW' ,
            $model->lastQuery ,
        ) ;
    }

    public function testReplaceAppendsTheCallerConditionsToItsFilter() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;

        $model->replace
        ([
            Arango::VALUE      => 'k1' ,
            Arango::DOC        => [ 'name' => 'New' ] ,
            Arango::CONDITIONS => [ 'doc.published == @published' ] ,
            Arango::BINDS      => [ 'published' => true ] ,
        ]) ;

        $this->assertStringStartsWith
        (
            'FOR doc IN @@collection FILTER doc._key == @key && doc.published == @published REPLACE' ,
            $model->lastQuery ,
        ) ;
    }

    /**
     * The deprecated write meaning of the same key must not reach the FILTER —
     * `predicates()` joins strings, a Closure there would break the query.
     */
    public function testUpdateKeepsTheDeprecatedCallablesOutOfItsFilter() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;

        $model->update
        ([
            Arango::VALUE      => 'k1' ,
            Arango::DOC        => [ 'name' => 'New' , 'nickname' => null ] ,
            Arango::CONDITIONS => [ static fn( mixed $value ) :bool => $value === null ] ,
        ]) ;

        $this->assertStringStartsWith
        (
            'FOR doc IN @@collection FILTER doc._key == @key UPDATE' ,
            $model->lastQuery ,
        ) ;

        // … and it still compressed the payload, which is what it was asking for
        $this->assertSame( [ 'name' , 'modified' ] , array_keys( $model->lastBinds[ 'update' ] ) ) ;
    }

    /**
     * `Arango::TOUCH => false` writes the fields given and nothing else : a field
     * moved by a maintenance task leaves `modified` as it was.
     */
    public function testUpdateWithoutTouchLeavesModifiedAlone() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;

        $model->update( [ Arango::VALUE => 'k1' , Arango::DOC => [ 'shelf' => 'b' ] , Arango::TOUCH => false ] ) ;

        $this->assertSame( [ 'shelf' ] , array_keys( $model->lastBinds[ 'update' ] ) ) ;
    }

    public function testUpdateWithTouchStampsModified() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;

        $model->update( [ Arango::VALUE => 'k1' , Arango::DOC => [ 'shelf' => 'b' ] , Arango::TOUCH => true ] ) ;

        $this->assertSame( [ 'shelf' , 'modified' ] , array_keys( $model->lastBinds[ 'update' ] ) ) ;
    }

    public function testReplaceWithoutTouchLeavesModifiedAlone() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;

        $model->replace( [ Arango::VALUE => 'k1' , Arango::DOC => [ 'name' => 'New' ] , Arango::TOUCH => false ] ) ;

        $this->assertSame( [ 'name' ] , array_keys( $model->lastBinds[ 'replace' ] ) ) ;
    }

    public function testUpdateCanReturnOld() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;

        $model->update( [ Arango::VALUE => 'k1' , Arango::DOC => [ 'name' => 'New' ] , Arango::RETURN => Clause::OLD ] ) ;

        $this->assertStringEndsWith( 'RETURN OLD' , $model->lastQuery ) ;
    }

    public function testDebugFlagDoesNotAlterTheUpdate() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;

        $model->update( [ Arango::VALUE => 'k1' , Arango::DOC => [ 'name' => 'New' ] , Arango::DEBUG => true ] ) ;

        $this->assertStringStartsWith( 'FOR doc IN @@collection FILTER doc._key == @key UPDATE' , $model->lastQuery ) ;
    }

    public function testUpdateDateStampsTheGivenProperty() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;

        $model->updateDate( [ Arango::VALUE => 'k1' ] ) ;

        $this->assertArrayHasKey( 'modified' , $model->lastBinds[ 'update' ] ) ;
    }

    public function testExecuteWriteOperationRejectsUnsupportedOperation() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        ( new MockDocuments( 'users' ) )->callExecuteWriteOperation( [ Arango::VALUE => 'k1' ] , Operation::INSERT ) ;
    }

    public function testUpdateEmitsBeforeAndAfterSignals() :void
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'k1' ] ;
        $model->initializeUpdateSignals() ;

        $before = [] ;
        $after  = [] ;
        $model->beforeUpdate->connect( function( $event ) use ( &$before ) { $before[] = $event ; } ) ;
        $model->afterUpdate->connect ( function( $event ) use ( &$after  ) { $after[]  = $event ; } ) ;

        $result = $model->update( [ Arango::VALUE => 'k1' , Arango::DOC => [ 'name' => 'New' ] ] ) ;

        $this->assertCount( 1 , $before ) ;
        $this->assertCount( 1 , $after ) ;
        $this->assertInstanceOf( BeforeUpdate::class , $before[ 0 ] ) ;
        $this->assertInstanceOf( AfterUpdate::class , $after[ 0 ] ) ;
        $this->assertSame( $result , $after[ 0 ]->data ) ;
    }

    /**
     * @return array<string,array{0:string,1:?string}>
     */
    public static function writes() :array
    {
        return
        [
            'update'     => [ 'update'     , 'afterUpdate'  ] ,
            'replace'    => [ 'replace'    , 'afterReplace' ] ,
            'updateDate' => [ 'updateDate' , null ] , // tells no listener
        ] ;
    }

    /**
     * One value several documents share writes all of them : they are all returned, and all announced.
     */
    #[DataProvider( 'writes' )]
    public function testASharedValueReturnsAndAnnouncesEveryDocument( string $method , ?string $signal ) :void
    {
        $alice = (object) [ '_key' => 'alice' ] ;
        $bob   = (object) [ '_key' => 'bob'   ] ;

        foreach ( [ [ [ $alice , $bob ] , [ $alice , $bob ] ] , [ [ $alice ] , $alice ] , [ [] , null ] ] as [ $written , $expected ] )
        {
            $model = new MockDocuments( 'users' ) ;
            $model->documentsResult = $written ;
            $model->initializeUpdateSignals() ;
            $model->initializeReplaceSignals() ;

            $announced = [] ;

            if( $signal !== null )
            {
                $model->$signal->connect( function( $notice ) use ( &$announced ) { $announced[] = $notice->data ; } ) ;
            }

            $init   = [ Arango::KEY => 'city' , Arango::VALUE => 'Lyon' ] ;
            $result = $model->$method( $method === 'updateDate' ? $init : [ ...$init , Arango::DOC => [ 'zone' => 'B' ] ] ) ;

            $this->assertSame( $expected , $result ) ;
            $this->assertSame( $signal === null ? [] : [ $expected ] , $announced ) ;
        }
    }
}
