<?php

namespace tests\oihana\arango\controllers;

use DI\DependencyException;
use DI\NotFoundException;
use oihana\arango\controllers\ArrayPropertyController;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\models\enums\ArrayMode;
use oihana\arango\controllers\enums\ModelOperation;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use ReflectionException;
use tests\oihana\arango\controllers\mocks\ThrowingDocuments;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;
use tests\oihana\arango\controllers\mocks\RecordingDocuments;

/**
 * Coverage for {@see ArrayPropertyController} — element-level operations on an
 * embedded array property. Success paths run with a null response so
 * `success()` returns the property value directly; error paths run with a real
 * response so the HTTP status code can be asserted.
 *
 * @package tests\oihana\arango\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( ArrayPropertyController::class )]
class ArrayPropertyControllerTest extends ControllerTestCase
{
    /** The `property` init key (PropertyTrait::PROPERTY, a trait constant). */
    private const string PROPERTY = 'property' ;

    /** A MockDocuments wired with a `tracks` LIST array field and a canned NEW doc. */
    private function model( string $mode = ArrayMode::LIST ) :MockDocuments
    {
        $model = new MockDocuments( 'Playlist' ) ;
        $model->arrays       = [ 'tracks' => [ Arango::MODE => $mode , Arango::COUNTER => null ] ] ;
        $model->firstResult  = 1 ; // exist() → true / arrayContains() → true
        $model->objectResult = (object) [ '_key' => 'p42' , 'tracks' => [ 'A' , 'B' ] ] ;
        return $model ;
    }

    /**
     * A MockDocuments whose `chapters` property is targeted **by key** (`id`), with a
     * canned NEW doc holding the two elements the write is supposed to have returned.
     *
     * They are associative **arrays**, which is the shape a hydrated document really
     * carries for its nested elements — see {@see testUpdateItemAlsoMatchesObjectElements()}
     * for the object shape, which the lookup handles just as well.
     */
    private function keyedModel() :MockDocuments
    {
        $model = new MockDocuments( 'Playlist' ) ;
        $model->arrays       = [ 'chapters' => [ Arango::MODE => ArrayMode::LIST , Arango::COUNTER => null , Arango::ITEM_KEY => 'id' ] ] ;
        $model->firstResult  = 1 ; // exist() → true
        $model->objectResult = (object)
        [
            '_key'     => 'p42' ,
            'chapters' =>
            [
                [ 'id' => 'c1' , 'title' => 'Intro'  , 'rating' => 5 ] ,
                [ 'id' => 'c2' , 'title' => 'Chorus' , 'rating' => 3 ] ,
            ] ,
        ] ;
        return $model ;
    }

    /**
     * @param MockDocuments $model
     * @return ArrayPropertyController
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function controller( MockDocuments $model ) :ArrayPropertyController
    {
        return $this->makeArrayPropertyController( $model , [ self::PROPERTY => 'tracks' ] ) ;
    }

    /**
     * @param MockDocuments $model
     * @return ArrayPropertyController
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function keyedController( MockDocuments $model ) :ArrayPropertyController
    {
        return $this->makeArrayPropertyController( $model , [ self::PROPERTY => 'chapters' ] ) ;
    }

    // ---- success paths --------------------------------------------------

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testAddItemReturnsUpdatedProperty() :void
    {
        $controller = $this->controller( $this->model() ) ;
        $request    = $this->makeRequest( [] , 'POST' )->withParsedBody( [ Arango::VALUE => 'C' ] ) ;

        $this->assertSame( [ 'A' , 'B' ] , $controller->addItem( $request , null , [ Arango::ID => 'p42' ] ) ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testRemoveItemUsesUrlValue() :void
    {
        $controller = $this->controller( $this->model() ) ;

        $this->assertSame
        (
            [ 'A' , 'B' ] ,
            $controller->removeItem( null , null , [ Arango::ID => 'p42' , Arango::VALUE => 'A' ] )
        ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testMoveItemUsesPositionFromBody() :void
    {
        $controller = $this->controller( $this->model() ) ;
        $request    = $this->makeRequest( [] , 'PATCH' )->withParsedBody( [ Arango::POSITION => 1 ] ) ;

        $this->assertSame
        (
            [ 'A' , 'B' ] ,
            $controller->moveItem( $request , null , [ Arango::ID => 'p42' , Arango::VALUE => 'A' ] )
        ) ;
    }

    /**
     * The ordered keys travel in the body under `value`, like {@see addItem()} — the
     * other operation targeting the property rather than one of its elements.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testReorderItemsUsesTheOrderedKeysFromTheBody() :void
    {
        $model      = $this->keyedModel() ;
        $controller = $this->keyedController( $model ) ;
        $request    = $this->makeRequest( [] , 'PUT' )->withParsedBody( [ Arango::VALUE => [ 'c2' , 'c1' ] ] ) ;

        $items = $controller->reorderItems( $request , null , [ Arango::ID => 'p42' ] ) ;

        $this->assertSame( $model->objectResult->chapters , $items ) ;
        $this->assertStringContainsString( 'LET __ord = (FOR __k IN @' , $model->lastQuery ) ;
        $this->assertContains( [ 'c2' , 'c1' ] , $model->lastBinds ) ;
    }

    /**
     * Ordering elements needs an attribute identifying them — the model states the rule,
     * the shared skeleton turns it into a 422.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testReorderItemsWithoutAnItemKeyReturns422() :void
    {
        $response = $this->controller( $this->model() )->reorderItems
        (
            $this->makeRequest( [] , 'PUT' )->withParsedBody( [ Arango::VALUE => [ 'A' ] ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' ]
        ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testReorderItemsOnSortedSetReturns422() :void
    {
        $model = $this->keyedModel() ;
        $model->arrays[ 'chapters' ][ Arango::MODE ] = ArrayMode::SORTED_SET ;

        $response = $this->keyedController( $model )->reorderItems
        (
            $this->makeRequest( [] , 'PUT' )->withParsedBody( [ Arango::VALUE => [ 'c1' ] ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' ]
        ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
    }

    /**
     * A field declared both sortedSet and ranked cannot ever be written: it is the same
     * kind of refusal, so it answers with the same status.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testAddItemOnASortedSetDeclaringAPositionKeyReturns422() :void
    {
        $model = $this->model( ArrayMode::SORTED_SET ) ;
        $model->arrays[ 'tracks' ][ Arango::POSITION_KEY ] = 'position' ;

        $response = $this->controller( $model )->addItem
        (
            $this->makeRequest( [] , 'POST' )->withParsedBody( [ Arango::VALUE => 'A' ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' ]
        ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testHasItemPresentReturnsTrue() :void
    {
        $controller = $this->controller( $this->model() ) ; // firstResult = 1 → present

        $this->assertTrue( $controller->hasItem( null , null , [ Arango::ID => 'p42' , Arango::VALUE => 'A' ] ) ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testUpdateItemMergesTheBodyAsThePatch() :void
    {
        $model      = $this->keyedModel() ;
        $controller = $this->keyedController( $model ) ;
        // the body IS the patch — no envelope
        $request    = $this->makeRequest( [] , 'PUT' )->withParsedBody( [ 'rating' => 5 ] ) ;

        $this->assertSame
        (
            $model->objectResult->chapters ,
            $controller->updateItem( $request , null , [ Arango::ID => 'p42' , Arango::VALUE => 'c1' ] )
        ) ;
    }

    /**
     * The lookup reads an element whichever shape it comes back in.
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testUpdateItemAlsoMatchesObjectElements() :void
    {
        $model = $this->keyedModel() ;
        $model->objectResult = (object) [ '_key' => 'p42' , 'chapters' => [ (object) [ 'id' => 'c1' , 'title' => 'Intro' ] ] ] ;

        $this->assertSame
        (
            $model->objectResult->chapters ,
            $this->keyedController( $model )->updateItem
            (
                $this->makeRequest( [] , 'PUT' )->withParsedBody( [ 'rating' => 5 ] ) ,
                null ,
                [ Arango::ID => 'p42' , Arango::VALUE => 'c1' ]
            )
        ) ;
    }

    /**
     * A value the list does not hold cannot be moved : nothing is written.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testMoveItemOfAnAbsentValueReturns404() :void
    {
        $model = new class( 'Playlist' ) extends RecordingDocuments
        {
            public function arrayContains( array $init = [] ) :bool
            {
                parent::arrayContains( $init ) ;
                return $init[ Arango::VALUE ] !== 'Z' ;
            }
        } ;
        $model->arrays       = [ 'tracks' => [ Arango::MODE => ArrayMode::LIST , Arango::COUNTER => null ] ] ;
        $model->firstResult  = 1 ; // exist() → true
        $model->objectResult = (object) [ '_key' => 'p42' , 'tracks' => [ 'A' , 'B' ] ] ;

        $request = $this->makeRequest( [] , 'PATCH' )->withParsedBody( [ Arango::POSITION => 1 ] ) ;
        $move    = fn( string $value ) => $this->controller( $model )->moveItem( $request , $this->makeResponse() , [ Arango::ID => 'p42' , Arango::VALUE => $value ] ) ;

        $this->assertSame( 404 , $move( 'Z' )->getStatusCode() ) ;
        $this->assertNotContains( 'arrayMove' , array_column( $model->calls , 0 ) ) ;

        $this->assertSame( 200 , $move( 'A' )->getStatusCode() ) ;
        $this->assertContains( 'arrayMove' , array_column( $model->calls , 0 ) ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testMoveItemByKeyReturnsTheUpdatedProperty() :void
    {
        $model      = $this->keyedModel() ;
        $controller = $this->keyedController( $model ) ;
        $request    = $this->makeRequest( [] , 'PATCH' )->withParsedBody( [ Arango::POSITION => 1 ] ) ;

        $this->assertSame
        (
            $model->objectResult->chapters ,
            $controller->moveItem( $request , null , [ Arango::ID => 'p42' , Arango::VALUE => 'c2' ] )
        ) ;
    }

    // ---- error paths ----------------------------------------------------

    /**
     * The model rewrote the array unchanged (the key matches no element), so the
     * returned document is what proves the miss — no second query.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testUpdateItemUnknownKeyReturns404() :void
    {
        $response = $this->keyedController( $this->keyedModel() )->updateItem
        (
            $this->makeRequest( [] , 'PUT' )->withParsedBody( [ 'rating' => 5 ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' , Arango::VALUE => 'nope' ]
        ) ;

        $this->assertSame( 404 , $response->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testMoveItemUnknownKeyReturns404() :void
    {
        $response = $this->keyedController( $this->keyedModel() )->moveItem
        (
            $this->makeRequest( [] , 'PATCH' )->withParsedBody( [ Arango::POSITION => 0 ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' , Arango::VALUE => 'nope' ]
        ) ;

        $this->assertSame( 404 , $response->getStatusCode() ) ;
    }

    /**
     * The comparison is strict, like AQL's `==` on a document attribute: a numeric key
     * requested as a string matches nothing on either side.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testUpdateItemDoesNotMatchAKeyOfAnotherType() :void
    {
        $model = $this->keyedModel() ;
        $model->objectResult = (object) [ '_key' => 'p42' , 'chapters' => [ (object) [ 'id' => 1 , 'title' => 'Intro' ] ] ] ;

        $response = $this->keyedController( $model )->updateItem
        (
            $this->makeRequest( [] , 'PUT' )->withParsedBody( [ 'rating' => 5 ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' , Arango::VALUE => '1' ] // the string from the URL
        ) ;

        $this->assertSame( 404 , $response->getStatusCode() ) ;
    }

    /**
     * An element with no attribute at all can never carry a key.
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testUpdateItemOnScalarElementsReturns404() :void
    {
        $model = $this->keyedModel() ;
        $model->objectResult = (object) [ '_key' => 'p42' , 'chapters' => [ 'A' , 'B' ] ] ;

        $response = $this->keyedController( $model )->updateItem
        (
            $this->makeRequest( [] , 'PUT' )->withParsedBody( [ 'rating' => 5 ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' , Arango::VALUE => 'A' ]
        ) ;

        $this->assertSame( 404 , $response->getStatusCode() ) ;
    }

    /**
     * The write matched no document at all — the owner vanished between the `exist()`
     * probe and the update — so there is no array to look the key up in.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testUpdateItemReturns404WhenTheWriteMatchedNothing() :void
    {
        $model = $this->keyedModel() ;
        $model->objectResult = null ; // RETURN NEW yielded nothing

        $response = $this->keyedController( $model )->updateItem
        (
            $this->makeRequest( [] , 'PUT' )->withParsedBody( [ 'rating' => 5 ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' , Arango::VALUE => 'c1' ]
        ) ;

        $this->assertSame( 404 , $response->getStatusCode() ) ;
    }

    /**
     * A property targeted by value cannot be edited in place: designating its element
     * would need a byte-for-byte copy that the patch itself invalidates.
     *
     * @return void
     */
    public function testUpdateItemWithoutAnItemKeyReturns422() :void
    {
        $response = $this->controller( $this->model() )->updateItem
        (
            $this->makeRequest( [] , 'PUT' )->withParsedBody( [ 'rating' => 5 ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' , Arango::VALUE => 'A' ]
        ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    /**
     * The owner document exists — `exist()` is stubbed true so the scoped
     * existence guard lets the read through — but the value is not in the array.
     * Both answers are 404; this one must come from `arrayContains()`, so the
     * two seams are driven apart rather than sharing the canned first result.
     */
    public function testHasItemAbsentReturns404() :void
    {
        $model = new class( 'Playlist' ) extends MockDocuments
        {
            public function exist( array $init = [] ) :bool
            {
                return true ;
            }
        } ;

        $model->arrays      = [ 'tracks' => [ Arango::MODE => ArrayMode::LIST , Arango::COUNTER => null ] ] ;
        $model->firstResult = 0 ; // arrayContains() → false

        $response = $this->controller( $model )->hasItem
        (
            $this->makeRequest( [] , 'GET' ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' , Arango::VALUE => 'Z' ]
        ) ;

        $this->assertSame( 404 , $response->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testMoveItemOnSortedSetReturns422() :void
    {
        $response = $this->controller( $this->model( ArrayMode::SORTED_SET ) )->moveItem
        (
            $this->makeRequest( [] , 'PATCH' ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' , Arango::VALUE => 'A' ]
        ) ;

        $this->assertSame( 422 , $response->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testRejectsNonArrayPropertyWith400() :void
    {
        $model = $this->model() ;
        $model->arrays = [] ; // 'tracks' is not a declared array field
        $response = $this->controller( $model )->addItem
        (
            $this->makeRequest( [] , 'POST' )->withParsedBody( [ Arango::VALUE => 'C' ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' ]
        ) ;

        $this->assertSame( 400 , $response->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testReturns404WhenDocumentMissing() :void
    {
        $model = $this->model() ;
        $model->firstResult = 0 ; // exist() → false
        $response = $this->controller( $model )->addItem
        (
            $this->makeRequest( [] , 'POST' )->withParsedBody( [ Arango::VALUE => 'C' ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' ]
        ) ;

        $this->assertSame( 404 , $response->getStatusCode() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testModelFailureIsCaught() :void
    {
        $model = new ThrowingDocuments( 'Playlist' ) ;
        $model->arrays = [ 'tracks' => [ Arango::MODE => ArrayMode::LIST , Arango::COUNTER => null ] ] ;
        $controller = $this->makeArrayPropertyController( $model , [ self::PROPERTY => 'tracks' ] ) ;

        // exist() throws (getFirstResult) → catch → fail() → null on a null response
        $this->assertNull
        (
            $controller->addItem
            (
                $this->makeRequest( [] , 'POST' )->withParsedBody( [ Arango::VALUE => 'C' ] ) ,
                null ,
                [ Arango::ID => 'p42' ]
            )
        ) ;
    }

    // ---- the post-write hook --------------------------------------------

    /**
     * The five writes reach the hook, and the read does not.
     *
     * `hasItem()` is the control: it walks the same skeleton, touches nothing, and
     * must therefore leave the hook alone.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testEveryWriteReachesThePostWriteHookAndTheReadDoesNot() :void
    {
        $controller = $this->makeRecordingArrayPropertyController( $this->keyedModel() , [ self::PROPERTY => 'chapters' ] ) ;
        $args       = [ Arango::ID => 'p42' , Arango::VALUE => 'c1' ] ;

        $controller->addItem     ( $this->makeRequest( [] , 'POST' )->withParsedBody( [ Arango::VALUE => [ 'id' => 'c3' ] ] ) , null , [ Arango::ID => 'p42' ] ) ;
        $controller->updateItem  ( $this->makeRequest( [] , 'PUT'  )->withParsedBody( [ 'rating' => 4 ] ) , null , $args ) ;
        $controller->moveItem    ( $this->makeRequest( [] , 'PATCH' )->withParsedBody( [ Arango::POSITION => 1 ] ) , null , $args ) ;
        $controller->removeItem  ( null , null , $args ) ;
        $controller->reorderItems( $this->makeRequest( [] , 'PUT' )->withParsedBody( [ Arango::VALUE => [ 'c2' , 'c1' ] ] ) , null , [ Arango::ID => 'p42' ] ) ;

        $this->assertCount( 5 , $controller->written ) ;

        $controller->hasItem( null , null , $args ) ;

        $this->assertCount( 5 , $controller->written ) ;
    }

    /**
     * The hook receives the document the write returned, not a null.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testThePostWriteHookReceivesTheWrittenDocument() :void
    {
        $controller = $this->makeRecordingArrayPropertyController( $this->model() , [ self::PROPERTY => 'tracks' ] ) ;

        $controller->addItem( $this->makeRequest( [] , 'POST' )->withParsedBody( [ Arango::VALUE => 'C' ] ) , null , [ Arango::ID => 'p42' ] ) ;

        $this->assertSame( 'p42' , $controller->written[ 0 ]?->_key ) ;
    }

    /**
     * 🔑 An item key matching nothing answers 404 **and leaves the hook alone**: the
     * write was guarded into a no-op, so there is nothing to bring up to date.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testAnUnknownItemKeyAnswers404WithoutReachingTheHook() :void
    {
        $controller = $this->makeRecordingArrayPropertyController( $this->keyedModel() , [ self::PROPERTY => 'chapters' ] ) ;

        $response = $controller->updateItem
        (
            $this->makeRequest( [] , 'PUT' )->withParsedBody( [ 'rating' => 4 ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' , Arango::VALUE => 'nope' ]
        ) ;

        $this->assertSame( 404 , $response->getStatusCode() ) ;
        $this->assertSame( [] , $controller->written ) ;
    }

    // ---- the conditions of a write --------------------------------------

    /**
     * The five writes, by the name of the model method each one ends on.
     *
     * @return array<string,array{0:string,1:string,2:string,3:array,4:array}>
     */
    public static function writes() :array
    {
        $item = [ Arango::ID => 'p42' , Arango::VALUE => 'c1' ] ;
        $list = [ Arango::ID => 'p42' ] ;

        return
        [
            'add'     => [ 'addItem'      , 'arrayInsert'  , 'POST'   , $list , [ Arango::VALUE => [ 'id' => 'c3' ] ] ] ,
            'move'    => [ 'moveItem'     , 'arrayMove'    , 'PATCH'  , $item , [ Arango::POSITION => 1 ] ] ,
            'remove'  => [ 'removeItem'   , 'arrayRemove'  , 'DELETE' , $item , [] ] ,
            'reorder' => [ 'reorderItems' , 'arrayReorder' , 'PUT'    , $list , [ Arango::VALUE => [ 'c2' , 'c1' ] ] ] ,
            'update'  => [ 'updateItem'   , 'arrayUpdate'  , 'PUT'    , $item , [ 'rating' => 4 ] ] ,
        ] ;
    }

    /**
     * A recording model whose `chapters` are targeted by key.
     *
     * @param object|null $written What a write returns, or null when it matches nothing.
     *
     * @return RecordingDocuments
     */
    private function recordingModel( ?object $written ) :RecordingDocuments
    {
        $model = new RecordingDocuments( 'Playlist' ) ;
        $model->arrays       = [ 'chapters' => [ Arango::MODE => ArrayMode::LIST , Arango::COUNTER => null , Arango::ITEM_KEY => 'id' ] ] ;
        $model->firstResult  = 1 ; // exist() → true
        $model->objectResult = $written ;
        return $model ;
    }

    /**
     * The condition of the hook reaches the write, and nothing else : the write may change what it tests, so the
     * reading that builds the response would no longer find the document.
     *
     * @param string $operation The operation of the controller.
     * @param string $method    The write of the model.
     * @param string $verb      The HTTP method.
     * @param array  $args      The route placeholders.
     * @param array  $body      The request body.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    #[DataProvider( 'writes' )]
    public function testTheConditionOfTheHookReachesTheWriteAlone( string $operation , string $method , string $verb , array $args , array $body ) :void
    {
        $model      = $this->recordingModel( $this->keyedModel()->objectResult ) ;
        $controller = $this->makeRecordingArrayPropertyController( $model , [ self::PROPERTY => 'chapters' , ArrayPropertyController::RESPOND_WITH_OWNER => true ] ) ;

        $controller->onBeforeWrite = static fn( array $write ) :array =>
        [
            ...$write ,
            Arango::CONDITIONS => [ 'doc.status == @status' ] ,
            Arango::BINDS      => [ 'status' => 'draft' ] ,
        ] ;

        $controller->{ $operation }( $this->makeRequest( [] , $verb )->withParsedBody( $body ) , null , $args ) ;

        $this->assertSame( [ 'doc.status == @status' ] , $model->initOf( $method )[ Arango::CONDITIONS ] ?? null ) ;
        $this->assertSame( [ 'status' => 'draft' ]     , $model->initOf( $method )[ Arango::BINDS      ] ?? null ) ;

        $this->assertSame( [] , $model->initOf( 'exist' )[ Arango::CONDITIONS ] ?? [] ) ;
        $this->assertSame( [] , $model->lastInitOf( 'get' )[ Arango::CONDITIONS ] ?? [] ) ;
        $this->assertSame( [] , $controller->writtenInits[ 0 ][ Arango::CONDITIONS ] ?? [] ) ;
    }

    /**
     * The hook runs last, on the complete write : a condition may rest on what the value was computed from. A reading
     * does not reach it.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testTheHookSeesTheResolvedWriteAndNeverARead() :void
    {
        $controller = $this->makeRecordingArrayPropertyController( $this->keyedModel() , [ self::PROPERTY => 'chapters' ] ) ;
        $args       = [ Arango::ID => 'p42' , Arango::VALUE => 'c1' ] ;

        $controller->updateItem( $this->makeRequest( [] , 'PUT' )->withParsedBody( [ 'rating' => 4 ] ) , null , $args ) ;
        $controller->hasItem( null , null , $args ) ;

        $this->assertCount( 1 , $controller->writes ) ;
        $this->assertSame( 'p42'             , $controller->writes[ 0 ][ Arango::OWNER ] ) ;
        $this->assertSame( 'chapters'        , $controller->writes[ 0 ][ Arango::FIELD ] ) ;
        $this->assertSame( 'c1'              , $controller->writes[ 0 ][ Arango::VALUE ] ) ;
        $this->assertSame( [ 'rating' => 4 ] , $controller->writes[ 0 ][ Arango::PATCH ] ) ;
    }

    /**
     * A write that matched no document answers 404, never a 200 over an empty result. Nothing follows it : neither the
     * post-write hook, nor the reading of the owner.
     *
     * @param string $operation The operation of the controller.
     * @param string $method    The write of the model.
     * @param string $verb      The HTTP method.
     * @param array  $args      The route placeholders.
     * @param array  $body      The request body.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    #[DataProvider( 'writes' )]
    public function testAWriteThatMatchedNothingAnswers404( string $operation , string $method , string $verb , array $args , array $body ) :void
    {
        foreach ( [ false , true ] as $respondWithOwner )
        {
            $model      = $this->recordingModel( null ) ;
            $controller = $this->makeRecordingArrayPropertyController( $model , [ self::PROPERTY => 'chapters' , ArrayPropertyController::RESPOND_WITH_OWNER => $respondWithOwner ] ) ;
            $response   = $controller->{ $operation }( $this->makeRequest( [] , $verb )->withParsedBody( $body ) , $this->makeResponse() , $args ) ;

            $this->assertSame( 404 , $response->getStatusCode() ) ;
            $this->assertStringContainsString( 'does not exist' , (string) $response->getBody() ) ;
            $this->assertContains( $method , $model->methods() ) ;
            $this->assertNotContains( 'get' , $model->methods() ) ;
            $this->assertSame( [] , $controller->written ) ;
        }
    }

    /**
     * A route whose owner is found by a value several documents share writes them all : the hook runs for each of them, and the
     * response keeps showing one list, the one of the first document.
     *
     * @param string $operation The operation of the controller.
     * @param string $method    The write of the model.
     * @param string $verb      The HTTP method.
     * @param array  $args      The route placeholders.
     * @param array  $body      The request body.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    #[DataProvider( 'writes' )]
    public function testAWriteThatMatchedSeveralDocumentsShowsTheFirstOne( string $operation , string $method , string $verb , array $args , array $body ) :void
    {
        $p1 = (object) [ '_key' => 'p1' , 'chapters' => [ [ 'id' => 'c1' , 'title' => 'First'  ] ] ] ;
        $p2 = (object) [ '_key' => 'p2' , 'chapters' => [ [ 'id' => 'c1' , 'title' => 'Second' ] ] ] ;

        $model = $this->recordingModel( null ) ;
        $model->documentsResult = [ $p1 , $p2 ] ;

        $controller = $this->makeRecordingArrayPropertyController( $model , [ self::PROPERTY => 'chapters' ] ) ;
        $response   = $controller->{ $operation }( $this->makeRequest( [] , $verb )->withParsedBody( $body ) , $this->makeResponse() , $args , [ Arango::KEY => 'name' ] ) ;

        $this->assertSame( 200 , $response->getStatusCode() ) ;
        $this->assertStringContainsString   ( 'First'  , (string) $response->getBody() ) ;
        $this->assertStringNotContainsString( 'Second' , (string) $response->getBody() ) ;
        $this->assertContains( $method , $model->methods() ) ;
        $this->assertSame( [ $p1 , $p2 ] , $controller->written ) ;
    }

    /**
     * Among several documents, one without the element was not written : it is neither shown nor handed to the hook. When none
     * carries it, the answer is 404.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testAnItemKeyIsLookedForInEveryDocument() :void
    {
        $p1 = (object) [ '_key' => 'p1' , 'chapters' => [ [ 'id' => 'c9' , 'title' => 'First'  ] ] ] ;
        $p2 = (object) [ '_key' => 'p2' , 'chapters' => [ [ 'id' => 'c1' , 'title' => 'Second' ] ] ] ;

        foreach ( [ 'c1' => [ 200 , [ $p2 ] ] , 'c5' => [ 404 , [] ] ] as $itemKey => [ $status , $written ] )
        {
            $model = $this->recordingModel( null ) ;
            $model->documentsResult = [ $p1 , $p2 ] ;

            $controller = $this->makeRecordingArrayPropertyController( $model , [ self::PROPERTY => 'chapters' ] ) ;
            $response   = $controller->updateItem
            (
                $this->makeRequest( [] , 'PUT' )->withParsedBody( [ 'rating' => 4 ] ) ,
                $this->makeResponse() ,
                [ Arango::ID => 'Mix' , Arango::VALUE => $itemKey ] ,
                [ Arango::KEY => 'name' ]
            ) ;

            $this->assertSame( $status  , $response->getStatusCode() ) ;
            $this->assertSame( $written , $controller->written ) ;
        }
    }

    /**
     * A move by value, whose value is there, but whose owner matched nothing at the moment of the write.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testAMoveByValueThatMatchedNothingAnswers404() :void
    {
        $model = $this->model() ;
        $model->objectResult = null ;

        $response = $this->controller( $model )->moveItem
        (
            $this->makeRequest( [] , 'PATCH' )->withParsedBody( [ Arango::POSITION => 1 ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' , Arango::VALUE => 'A' ]
        ) ;

        $this->assertSame( 404 , $response->getStatusCode() ) ;
    }

    /**
     * A controller that states its own conditions gives the real reason of the refusal.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testAControllerMayGiveItsOwnReason() :void
    {
        $model      = $this->recordingModel( null ) ;
        $controller = new class( ...$this->controllerArgsOf( $model , [ self::PROPERTY => 'chapters' ] ) ) extends ArrayPropertyController
        {
            protected function respondNothingWritten( ?Request $request , ?Response $response , array $args , array $init ) : mixed
            {
                return $this->fail( $request , $response , 409 , 'The playlist ' . $args[ Arango::ID ] . ' is closed' ) ;
            }
        } ;

        $response = $controller->removeItem( null , $this->makeResponse() , [ Arango::ID => 'p42' , Arango::VALUE => 'c1' ] ) ;

        $this->assertSame( 409 , $response->getStatusCode() ) ;
        $this->assertStringContainsString( 'The playlist p42 is closed' , (string) $response->getBody() ) ;
    }

    // ---- responding with the owner document ------------------------------

    /**
     * The default is unchanged, and that is the point: nothing existing moves.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testAWriteStillAnswersTheArrayPropertyByDefault() :void
    {
        $controller = $this->controller( $this->model() ) ;

        $this->assertSame
        (
            [ 'A' , 'B' ] ,
            $controller->removeItem( null , null , [ Arango::ID => 'p42' , Arango::VALUE => 'A' ] )
        ) ;
    }

    /**
     * Under the option, the very same write answers the owner document instead.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testAWriteAnswersTheOwnerDocumentUnderTheOption() :void
    {
        $controller = $this->makeArrayPropertyController
        (
            $this->model() ,
            [ self::PROPERTY => 'tracks' , ArrayPropertyController::RESPOND_WITH_OWNER => true ]
        ) ;

        $owner = $controller->removeItem( null , null , [ Arango::ID => 'p42' , Arango::VALUE => 'A' ] ) ;

        $this->assertIsObject( $owner ) ;
        $this->assertSame( 'p42'          , $owner->_key ) ;
        $this->assertSame( [ 'A' , 'B' ]  , $owner->tracks ) ;
    }

    /**
     * The five writes answer the owner alike — a caller must not have to remember
     * which verb answers what.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testEveryWriteAnswersTheOwnerUnderTheOption() :void
    {
        $controller = $this->makeArrayPropertyController
        (
            $this->keyedModel() ,
            [ self::PROPERTY => 'chapters' , ArrayPropertyController::RESPOND_WITH_OWNER => true ]
        ) ;

        $args = [ Arango::ID => 'p42' , Arango::VALUE => 'c1' ] ;

        $answers =
        [
            $controller->addItem     ( $this->makeRequest( [] , 'POST' )->withParsedBody( [ Arango::VALUE => [ 'id' => 'c3' ] ] ) , null , [ Arango::ID => 'p42' ] ) ,
            $controller->updateItem  ( $this->makeRequest( [] , 'PUT' )->withParsedBody( [ 'rating' => 4 ] ) , null , $args ) ,
            $controller->moveItem    ( $this->makeRequest( [] , 'PATCH' )->withParsedBody( [ Arango::POSITION => 1 ] ) , null , $args ) ,
            $controller->removeItem  ( null , null , $args ) ,
            $controller->reorderItems( $this->makeRequest( [] , 'PUT' )->withParsedBody( [ Arango::VALUE => [ 'c2' , 'c1' ] ] ) , null , [ Arango::ID => 'p42' ] ) ,
        ] ;

        foreach ( $answers as $answer )
        {
            $this->assertIsObject( $answer ) ;
            $this->assertSame( 'p42' , $answer->_key ) ;
        }
    }

    /**
     * 🚨 **The ordering, which is the whole reason the hook exists.** The hook writes
     * to the owner — here by moving the model's canned document — and the response has
     * to carry what it produced, not what stood one write earlier.
     *
     * A response built before the hook would answer `[ 'A' , 'B' ]`.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testTheOwnerIsReadBackAfterTheHookHasRunNotBefore() :void
    {
        $model      = $this->model() ;
        $controller = $this->makeRecordingArrayPropertyController
        (
            $model ,
            [ self::PROPERTY => 'tracks' , ArrayPropertyController::RESPOND_WITH_OWNER => true ]
        ) ;

        // What a real hook does : recompute something on the owner, and store it.
        $controller->onWrite = static function() use ( $model ) :void
        {
            $model->objectResult = (object) [ '_key' => 'p42' , 'tracks' => [ 'A' , 'B' ] , 'count' => 2 ] ;
        } ;

        $owner = $controller->removeItem( null , null , [ Arango::ID => 'p42' , Arango::VALUE => 'A' ] ) ;

        $this->assertSame( 2 , $owner->count ?? null ) ;
    }

    /**
     * The owner is re-read **through the model**, never handed back from the write —
     * so the projection, the scope and the gates all apply to it.
     *
     * The canned document is swapped between the write and the read: what comes back
     * is the read's, which is only possible if a second call really happened.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testTheOwnerComesFromASecondReadNotFromTheWrite() :void
    {
        $model      = $this->model() ;
        $controller = $this->makeRecordingArrayPropertyController
        (
            $model ,
            [ self::PROPERTY => 'tracks' , ArrayPropertyController::RESPOND_WITH_OWNER => true ]
        ) ;

        $controller->onWrite = static function() use ( $model ) :void
        {
            $model->objectResult = (object) [ '_key' => 'p42' , 'tracks' => [ 'A' ] , 'projected' => true ] ;
        } ;

        $owner = $controller->removeItem( null , null , [ Arango::ID => 'p42' , Arango::VALUE => 'B' ] ) ;

        $this->assertTrue( $owner->projected ?? false ) ;
        $this->assertSame( [ 'A' ] , $owner->tracks ) ;

        // …and what the hook was handed is the write's own document, the one before.
        $this->assertSame( [ 'A' , 'B' ] , $controller->written[ 0 ]->tracks ) ;
    }

    /**
     * A failure answers its status and never reloads: a 404 carries no owner.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testAFailedWriteAnswersItsStatusRatherThanTheOwner() :void
    {
        $controller = $this->makeArrayPropertyController
        (
            $this->keyedModel() ,
            [ self::PROPERTY => 'chapters' , ArrayPropertyController::RESPOND_WITH_OWNER => true ]
        ) ;

        $response = $controller->updateItem
        (
            $this->makeRequest( [] , 'PUT' )->withParsedBody( [ 'rating' => 4 ] ) ,
            $this->makeResponse() ,
            [ Arango::ID => 'p42' , Arango::VALUE => 'nope' ]
        ) ;

        $this->assertSame( 404 , $response->getStatusCode() ) ;
    }

    /**
     * An array operation announces `exist` : the hook runs once, before the existence
     * probe, which is where a scope bites first. The conditions it poses then reach the
     * write as well.
     */
    public function testTheHookIsToldItGovernsTheExistenceProbe() :void
    {
        $model = new RecordingDocuments( 'Playlist' ) ;
        $model->arrays      = [ 'tracks' => [ Arango::MODE => ArrayMode::LIST , Arango::COUNTER => null ] ] ;
        $model->firstResult = 1 ;

        $controller = $this->makeArrayPropertyController( $model , [ self::PROPERTY => 'tracks' ] ) ;
        $request    = $this->makeRequest( [] , 'POST' )->withParsedBody( [ Arango::VALUE => 'Model A widget' ] ) ;

        $controller->addItem( $request , null , [ Arango::ID => 'p42' ] ) ;

        $this->assertSame( ModelOperation::EXIST , $model->initOf( 'exist' )[ Arango::OPERATION ] ?? null ) ;
    }

    /**
     * A list the caller may not read : a value is not even looked for, and a write answers a second read, which carries
     * the rights of the caller, never the document it returned.
     */
    public function testALockedListIsNeverAnsweredAsItWasStored() :void
    {
        $model = new RecordingDocuments( 'Playlist' ) ;
        $model->arrays       = [ 'tracks' => [ Arango::MODE => ArrayMode::LIST , Arango::COUNTER => null ] ] ;
        $model->fields       = [ 'tracks' => [ Field::REQUIRES => 'playlist:tracks' ] ] ;
        $model->firstResult  = 1 ;
        $model->objectResult = (object) [ '_key' => 'p42' , 'tracks' => [ 'A' ] ] ;

        $controller = $this->makeArrayPropertyController( $model , [ self::PROPERTY => 'tracks' ] ) ;
        $args       = [ Arango::ID => 'p42' , Arango::VALUE => 'A' ] ;
        $refused    = [ Arango::AUTHORIZER => static fn() :bool => false ] ;

        $this->assertSame( 404 , $controller->hasItem( null , $this->makeResponse() , $args , $refused )->getStatusCode() ) ;
        $this->assertStringNotContainsString( 'POSITION' , $model->lastQuery ) ;

        $controller->removeItem( null , null , $args , $refused ) ;

        $this->assertSame( $refused[ Arango::AUTHORIZER ] , $model->lastInitOf( 'get' )[ Arango::AUTHORIZER ] ?? null ) ;
        $this->assertSame( 'tracks'                       , $model->lastInitOf( 'get' )[ Arango::IN ] ?? null ) ;
    }

    /**
     * With the right, or without any lock, the list comes from the write itself : no second read.
     */
    public function testAReadableListNeedsNoSecondRead() :void
    {
        foreach ( [ [ Arango::AUTHORIZER => static fn() :bool => true ] , [] ] as $init )
        {
            $model = new RecordingDocuments( 'Playlist' ) ;
            $model->arrays       = [ 'tracks' => [ Arango::MODE => ArrayMode::LIST , Arango::COUNTER => null ] ] ;
            $model->fields       = [ 'tracks' => [ Field::REQUIRES => 'playlist:tracks' ] ] ;
            $model->firstResult  = 1 ;
            $model->objectResult = (object) [ '_key' => 'p42' , 'tracks' => [ 'A' ] ] ;

            $controller = $this->makeArrayPropertyController( $model , [ self::PROPERTY => 'tracks' ] ) ;

            $this->assertSame( [ 'A' ] , $controller->removeItem( null , null , [ Arango::ID => 'p42' , Arango::VALUE => 'B' ] , $init ) ) ;
            $this->assertNotContains( 'get' , $model->methods() ) ;
        }
    }
}
