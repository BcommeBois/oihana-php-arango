<?php

namespace tests\oihana\arango\controllers;

use oihana\arango\controllers\EdgesController;
use oihana\arango\controllers\enums\AQLType;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\controllers\enums\ControllerParam;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;

use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;

use tests\oihana\arango\controllers\mocks\RecordingEdges;
use tests\oihana\arango\controllers\mocks\ThrowingEdges;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;
use tests\oihana\arango\models\traits\edges\mocks\MockEdges;

/**
 * Coverage for {@see EdgesController} — the generic two-vertex edge controller
 * (post / delete). Driven with a real Slim app + container; handlers called
 * with null response so `success()` returns raw data and `fail()` returns null.
 *
 * Vertex ids are passed as full `_id`s so the Edges model resolves them without
 * wired from/to vertex models.
 *
 * @package tests\oihana\arango\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( EdgesController::class )]
class EdgesControllerTest extends ControllerTestCase
{
    // ---- post -----------------------------------------------------------

    public function testPostCreatesEdgeWithoutVertexModels() :void
    {
        $edges = new MockEdges( 'user_has_roles' ) ;
        $edges->firstResult  = 0 ; // existEdge() inside insertEdge() → not a duplicate
        $edges->objectResult = (object) [ '_key' => 'e1' , '_from' => 'users/u1' , '_to' => 'roles/r1' ] ;

        $controller = $this->makeEdgesController( $edges ) ;

        $result = $controller->post( null , null , [ Schema::ID => 'users/u1' , EdgesController::TARGET_ID => 'roles/r1' ] ) ;

        $this->assertSame( $edges->objectResult , $result ) ;
    }

    public function testPostValidatesSourceAndTargetVerticesWhenModelsWired() :void
    {
        $edges = new MockEdges( 'user_has_roles' ) ;
        $edges->firstResult  = 0 ;
        $edges->objectResult = (object) [ '_key' => 'e1' ] ;

        $from = new MockDocuments( 'users' ) ;
        $from->firstResult = 1 ; // source exists
        $to = new MockDocuments( 'roles' ) ;
        $to->firstResult = 1 ;   // target exists

        $controller = $this->makeEdgesController( $edges , $from , $to ) ;

        // full _ids so the unwired Edges model resolves the vertices for insertEdge
        $result = $controller->post( null , null , [ Schema::ID => 'users/u1' , EdgesController::TARGET_ID => 'roles/r1' ] ) ;

        $this->assertSame( $edges->objectResult , $result ) ;
    }

    public function testPostReturnsBadRequestWhenIdsMissing() :void
    {
        $controller = $this->makeEdgesController( new MockEdges( 'user_has_roles' ) ) ;

        $this->assertNull( $controller->post( null , null , [ Schema::ID => 'u1' ] ) ) ; // no targetId
    }

    public function testPostReturnsNotFoundWhenSourceMissing() :void
    {
        $from = new MockDocuments( 'users' ) ;
        $from->firstResult = 0 ; // source does not exist

        $controller = $this->makeEdgesController( new MockEdges( 'user_has_roles' ) , $from ) ;

        $this->assertNull( $controller->post( null , null , [ Schema::ID => 'u1' , EdgesController::TARGET_ID => 'r1' ] ) ) ;
    }

    public function testPostReturnsNotFoundWhenTargetMissing() :void
    {
        $from = new MockDocuments( 'users' ) ;
        $from->firstResult = 1 ; // source exists
        $to = new MockDocuments( 'roles' ) ;
        $to->firstResult = 0 ;   // target missing

        $controller = $this->makeEdgesController( new MockEdges( 'user_has_roles' ) , $from , $to ) ;

        $this->assertNull( $controller->post( null , null , [ Schema::ID => 'u1' , EdgesController::TARGET_ID => 'r1' ] ) ) ;
    }

    public function testPostReturnsConflictWhenEdgeAlreadyExists() :void
    {
        $edges = new MockEdges( 'user_has_roles' ) ;
        $edges->firstResult = 1 ; // existEdge() → duplicate → insertEdge throws Error409

        // a real response so fail() returns a 409 Response to assert on
        $controller = $this->makeEdgesController( $edges ) ;

        $result = $controller->post
        (
            null ,
            $this->makeResponse() ,
            [ Schema::ID => 'users/u1' , EdgesController::TARGET_ID => 'roles/r1' ]
        ) ;

        $this->assertSame( HttpStatusCode::CONFLICT , $result->getStatusCode() ) ;
    }

    public function testPostReturnsNullOnGenericFailure() :void
    {
        $controller = $this->makeEdgesController( new ThrowingEdges( 'user_has_roles' ) ) ;

        $this->assertNull( $controller->post( null , null , [ Schema::ID => 'users/u1' , EdgesController::TARGET_ID => 'roles/r1' ] ) ) ;
    }

    /**
     * Only the declared fields of the body reach the edge.
     */
    public function testPostKeepsTheDeclaredFieldsOnly() :void
    {
        $edges = $this->postBody( [ ControllerParam::PAYLOAD => [ HttpMethod::POST => [ 'since' => AQLType::STRING ] ] ] ) ;

        $this->assertSame( [ 'since' => '2026' ] , $edges->doc ) ;
    }

    /**
     * Without a payload the body is ignored, never stored as it is : it could name the key of the edge, or any field.
     */
    public function testPostIgnoresTheBodyWithoutAPayload() :void
    {
        $this->assertSame( [] , $this->postBody()->doc ) ;
        $this->assertSame( [] , $this->postBody( [ ControllerParam::PAYLOAD => [] ] )->doc ) ;
        $this->assertSame( [] , $this->postBody( [ ControllerParam::PAYLOAD => [ Arango::COMPRESS => true ] ] )->doc ) ;
    }

    public function testPostIsRefusedWhenThePayloadDoesNotCoverIt() :void
    {
        $edges = $this->postBody( [ ControllerParam::PAYLOAD => [ HttpMethod::PATCH => [ 'since' => AQLType::STRING ] ] ] , HttpStatusCode::METHOD_NOT_ALLOWED ) ;

        $this->assertNull( $edges->doc ) ;
    }

    /**
     * The rules see the declared fields, as they do for a document.
     */
    public function testPostAppliesTheRulesToTheDeclaredFields() :void
    {
        $edges = $this->postBody
        (
            [
                ControllerParam::PAYLOAD => [ HttpMethod::POST => [ 'since' => AQLType::STRING , 'until' => AQLType::STRING ] ] ,
                ControllerParam::RULES   => [ HttpMethod::POST => [ 'until' => 'required' ] ] ,
            ] ,
            HttpStatusCode::BAD_REQUEST
        ) ;

        $this->assertNull( $edges->doc ) ;
    }

    /**
     * The edge is answered as it is stored, without what the caller may not read — once created as once removed.
     */
    public function testALockedFieldOfTheEdgeIsLeftOutOfTheAnswers() :void
    {
        $edges = new RecordingEdges( 'user_has_roles' ) ;
        $edges->fields   = [ 'since' => [] , 'verified' => [ Field::REQUIRES => 'roles:verify' ] ] ;
        $edges->inserted = (object) [ '_key' => 'e1' , '_from' => 'users/u1' , '_to' => 'roles/r1' , 'since' => '2026' , 'verified' => true , 'other' => 1 ] ;
        $edges->deleted  = [ clone $edges->inserted ] ;

        $controller = $this->makeEdgesController( $edges ) ;
        $args       = [ Schema::ID => 'users/u1' , EdgesController::TARGET_ID => 'roles/r1' ] ;
        $denied     = [ Arango::AUTHORIZER => static fn() :bool => false ] ;
        $open       = [ '_key' => 'e1' , '_from' => 'users/u1' , '_to' => 'roles/r1' , 'since' => '2026' , 'other' => 1 ] ;

        $this->assertSame( $open , (array) $controller->post  ( null , null , $args , $denied ) ) ;
        $this->assertSame( $open , (array) $controller->delete( null , null , $args , $denied )[ 0 ] ) ;

        $this->assertSame( $edges->inserted , $controller->post  ( null , null , $args ) ) ;
        $this->assertSame( $edges->deleted  , $controller->delete( null , null , $args ) ) ;
        $this->assertTrue( $edges->inserted->verified , 'the edge of the model must not change' ) ;

        $edges->deleted = $edges->inserted ; // AQL::FIRST

        $this->assertSame( $open , (array) $controller->delete( null , null , $args , $denied ) ) ;

        $edges->deleted = null ;

        $this->assertNull( $controller->delete( null , null , $args , $denied ) ) ;
    }

    // ---- delete ---------------------------------------------------------

    public function testDeleteRemovesEdge() :void
    {
        $edges = new MockEdges( 'user_has_roles' ) ;
        $edges->firstResult     = 1 ; // existEdge() → true
        $edges->documentsResult = [ (object) [ '_key' => 'e1' ] ] ; // deleteEdge() returns the removed edge

        $controller = $this->makeEdgesController( $edges ) ;

        $result = $controller->delete( null , null , [ Schema::ID => 'users/u1' , EdgesController::TARGET_ID => 'roles/r1' ] ) ;

        $this->assertSame( 'e1' , $result->_key ) ;
    }

    public function testDeleteReturnsBadRequestWhenIdsMissing() :void
    {
        $controller = $this->makeEdgesController( new MockEdges( 'user_has_roles' ) ) ;

        $this->assertNull( $controller->delete( null , null , [] ) ) ;
    }

    public function testDeleteReturnsNotFoundWhenSourceMissing() :void
    {
        $from = new MockDocuments( 'users' ) ;
        $from->firstResult = 0 ;

        $controller = $this->makeEdgesController( new MockEdges( 'user_has_roles' ) , $from ) ;

        $this->assertNull( $controller->delete( null , null , [ Schema::ID => 'u1' , EdgesController::TARGET_ID => 'r1' ] ) ) ;
    }

    public function testDeleteReturnsNotFoundWhenEdgeMissing() :void
    {
        $edges = new MockEdges( 'user_has_roles' ) ;
        $edges->firstResult = 0 ; // existEdge() → false

        $controller = $this->makeEdgesController( $edges ) ;

        $this->assertNull( $controller->delete( null , null , [ Schema::ID => 'users/u1' , EdgesController::TARGET_ID => 'roles/r1' ] ) ) ;
    }

    public function testDeleteReturnsNullOnGenericFailure() :void
    {
        $controller = $this->makeEdgesController( new ThrowingEdges( 'user_has_roles' ) ) ;

        $this->assertNull( $controller->delete( null , null , [ Schema::ID => 'users/u1' , EdgesController::TARGET_ID => 'roles/r1' ] ) ) ;
    }

    // ---- harness --------------------------------------------------------

    /**
     * Posts a body naming a declared field, the key of the edge and an undeclared one.
     *
     * @param array $init   The init of the controller.
     * @param int   $status The expected status.
     *
     * @return RecordingEdges The model that received the call.
     */
    private function postBody( array $init = [] , int $status = HttpStatusCode::CREATED ) :RecordingEdges
    {
        $edges = new RecordingEdges( 'user_has_roles' ) ;
        $edges->inserted = (object) [ '_key' => 'e1' ] ;

        $request  = $this->makeRequest( [] , HttpMethod::POST )->withParsedBody( [ '_key' => 'forced' , 'since' => '2026' , 'verified' => true ] ) ;
        $response = $this->makeEdgesController( $edges , init: $init )->post
        (
            $request ,
            $this->makeResponse() ,
            [ Schema::ID => 'users/u1' , EdgesController::TARGET_ID => 'roles/r1' ]
        ) ;

        $this->assertSame( $status , $response->getStatusCode() ) ;

        return $edges ;
    }
}
