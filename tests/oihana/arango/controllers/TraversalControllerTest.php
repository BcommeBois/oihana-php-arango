<?php

namespace tests\oihana\arango\controllers;

use DI\Container;

use DI\DependencyException;
use DI\NotFoundException;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\TraversalController;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\Documents;
use oihana\arango\controllers\enums\ModelOperation;

use oihana\controllers\enums\ControllerParam;

use oihana\enums\Output;
use oihana\enums\http\HttpStatusCode;

use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;
use oihana\reflect\exceptions\ConstantException;
use org\schema\constants\Schema;

use PHPUnit\Framework\Attributes\CoversClass;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use ReflectionException;
use Slim\Factory\AppFactory;

use tests\oihana\arango\controllers\mocks\RecordingTraversalEdges;

/**
 * Coverage for {@see TraversalController} — the generic self-referential edge
 * navigator. Handlers are called with a null response, so `success()` returns
 * the raw payload and `fail()` returns null.
 *
 * The edge is a hand-written {@see RecordingTraversalEdges} double that records
 * the traversal calls, so we assert both the returned payload and the direction
 * / transitivity / depth each method drives.
 *
 * @package tests\oihana\arango\controllers
 * @author  Marc Alcaraz
 */
#[CoversClass( TraversalController::class )]
final class TraversalControllerTest extends ControllerTestCase
{
    private function makeController( RecordingTraversalEdges $edges ) :TraversalController
    {
        $container = new Container() ;
        AppFactory::setContainer( $container ) ;
        $app = AppFactory::create() ;

        $container->set( 'edge.service'         , $edges ) ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new TraversalController( $container ,
        [
            ControllerParam::APP      => $app ,
            ControllerParam::ROUTER   => $app->getRouteCollector()->getRouteParser() ,
            TraversalController::EDGE => 'edge.service' ,
        ]) ;
    }

    /**
     * A controller wired without the {@see TraversalController::EDGE} model, so
     * `$this->edges` stays null and the "not configured" guards fire.
     */
    private function makeControllerWithoutEdge() :TraversalController
    {
        $container = new Container() ;
        AppFactory::setContainer( $container ) ;
        $app = AppFactory::create() ;

        return new TraversalController( $container ,
        [
            ControllerParam::APP    => $app ,
            ControllerParam::ROUTER => $app->getRouteCollector()->getRouteParser() ,
        ]) ;
    }

    // ---- parent (INBOUND, single) ---------------------------------------

    public function testGetParentReturnsTheInboundVertex() :void
    {
        $parent = (object) [ '_key' => 'root' , 'name' => 'Root' ] ;

        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->firstInbound = $parent ;

        $result = $this->makeController( $edges )->getParent( null , null , [ Schema::ID => '5' ] ) ;

        $this->assertSame( $parent , $result ) ;
        $this->assertSame( [ [ 'getFirstInboundVertex' , '5' , [ Arango::OPERATION => ModelOperation::TRAVERSE_FIRST ] ] ] , $edges->calls ) ;
    }

    public function testGetParentReturnsNullForARoot() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->firstInbound = null ;

        $this->assertNull( $this->makeController( $edges )->getParent( null , null , [ Schema::ID => '5' ] ) ) ;
    }

    // ---- children (OUTBOUND, direct — no depth) -------------------------

    public function testGetChildrenIsOutboundWithoutDepth() :void
    {
        $children = [ [ '_key' => 'a' ] , [ '_key' => 'b' ] ] ;

        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->outbound = $children ;

        $result = $this->makeController( $edges )->getChildren( null , null , [ Schema::ID => '5' ] ) ;

        $this->assertSame( $children , $result ) ;
        $this->assertSame( [ [ 'getOutboundVertices' , '5' , [ Arango::OPERATION => ModelOperation::TRAVERSE ] ] ] , $edges->calls ) ;
    }

    // ---- ancestors (INBOUND, transitive) --------------------------------

    public function testGetAncestorsIsInboundAndTransitive() :void
    {
        $ancestors = [ [ '_key' => 'p' ] , [ '_key' => 'root' ] ] ;

        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->inbound = $ancestors ;

        $result = $this->makeController( $edges )->getAncestors( null , null , [ Schema::ID => '5' ] ) ;

        $this->assertSame( $ancestors , $result ) ;
        $this->assertSame
        (
            [ [ 'getInboundVertices' , '5' , [ AQL::MIN_DEPTH => 1 , AQL::MAX_DEPTH => TraversalController::DEFAULT_MAX_DEPTH , Arango::OPERATION => ModelOperation::TRAVERSE ] ] ] ,
            $edges->calls
        ) ;
    }

    // ---- descendants (OUTBOUND, transitive + ?depth cap) ----------------

    public function testGetDescendantsIsOutboundAndTransitive() :void
    {
        $descendants = [ [ '_key' => 'a' ] , [ '_key' => 'a1' ] ] ;

        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->outbound = $descendants ;

        $result = $this->makeController( $edges )->getDescendants( null , null , [ Schema::ID => '5' ] ) ;

        $this->assertSame( $descendants , $result ) ;
        $this->assertSame
        (
            [ [ 'getOutboundVertices' , '5' , [ AQL::MIN_DEPTH => 1 , AQL::MAX_DEPTH => TraversalController::DEFAULT_MAX_DEPTH , Arango::OPERATION => ModelOperation::TRAVERSE ] ] ] ,
            $edges->calls
        ) ;
    }

    public function testGetDescendantsClampsTheDepthQueryParam() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->outbound = [] ;

        $request = $this->makeRequest( [ TraversalController::DEPTH_PARAM => '2' ] ) ;

        $this->assertSame( [] , $this->makeController( $edges )->getDescendants( $request , null , [ Schema::ID => '5' ] ) ) ;
        $this->assertSame
        (
            [ [ 'getOutboundVertices' , '5' , [ AQL::MIN_DEPTH => 1 , AQL::MAX_DEPTH => 2 , Arango::OPERATION => ModelOperation::TRAVERSE ] ] ] ,
            $edges->calls
        ) ;
    }

    // ---- ?filter= on the traversed vertices -----------------------------

    public function testFilterIsCompiledAgainstTheVertexAndFoldedIntoTheTraversal() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->outbound       = [] ;
        $edges->compiledFilter = 'vertex.status == @f0' ;
        $edges->compiledBinds  = [ 'f0' => 'published' ] ;

        $predicate = [ 'key' => 'status' , 'op' => 'eq' , 'val' => 'published' ] ;
        $request   = $this->makeRequest( [ ControllerParam::FILTER => json_encode( $predicate ) ] ) ;

        $this->makeController( $edges )->getChildren( $request , null , [ Schema::ID => '5' ] ) ;

        // The URL predicate is compiled against the traversed `vertex` variable.
        $this->assertCount( 1 , $edges->filterCalls ) ;
        $this->assertSame( $predicate  , $edges->filterCalls[ 0 ][ 0 ] ) ;
        $this->assertSame( AQL::VERTEX , $edges->filterCalls[ 0 ][ 1 ] ) ;

        // The compiled fragment + its binds are folded into the traversal init.
        $init = $edges->calls[ 0 ][ 2 ] ;
        $this->assertSame( [ 'vertex.status == @f0' ] , $init[ AQL::FILTER ] ?? null ) ;
        $this->assertSame( [ 'f0' => 'published' ] , $init[ AQL::BINDS  ] ?? null ) ;
    }

    public function testFilterAlsoAppliesToTheSingleParent() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->firstInbound   = (object) [ '_key' => 'root' ] ;
        $edges->compiledFilter = 'vertex.active == @f0' ;
        $edges->compiledBinds  = [ 'f0' => true ] ;

        $request = $this->makeRequest( [ ControllerParam::FILTER => json_encode( [ 'key' => 'active' , 'val' => true ] ) ] ) ;

        $this->makeController( $edges )->getParent( $request , null , [ Schema::ID => '5' ] ) ;

        $this->assertSame( 'getFirstInboundVertex' , $edges->calls[ 0 ][ 0 ] ) ;
        $this->assertSame( AQL::VERTEX             , $edges->filterCalls[ 0 ][ 1 ] ) ;
        $this->assertSame( [ 'vertex.active == @f0' ] , $edges->calls[ 0 ][ 2 ][ AQL::FILTER ] ?? null ) ;
    }

    public function testAnUndeclaredAttributeYieldsNoFilter() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->outbound       = [] ;
        $edges->compiledFilter = null ; // the gated engine drops an undeclared attribute

        $request = $this->makeRequest( [ ControllerParam::FILTER => json_encode( [ 'key' => 'secret' , 'val' => 'x' ] ) ] ) ;

        $this->makeController( $edges )->getChildren( $request , null , [ Schema::ID => '5' ] ) ;

        $init = $edges->calls[ 0 ][ 2 ] ;
        $this->assertArrayNotHasKey( AQL::FILTER , $init ) ;
        $this->assertArrayNotHasKey( AQL::BINDS  , $init ) ;
    }

    public function testAnExplicitAuthorizerIsForwardedToTheEngineAndTheProjection() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->outbound       = [] ;
        $edges->compiledFilter = 'vertex.status == @f0' ;
        $edges->compiledBinds  = [ 'f0' => 'x' ] ;

        $authorizer = fn( string $subject ) : bool => false ;

        $request = $this->makeRequest( [ ControllerParam::FILTER => json_encode( [ 'key' => 'status' , 'val' => 'x' ] ) ] ) ;

        $this->makeController( $edges )->getDescendants( $request , null , [ Schema::ID => '5' ] , [ Arango::AUTHORIZER => $authorizer ] ) ;

        // Forwarded to the filter engine (Field::REQUIRES gate on ?filter=) …
        $this->assertTrue( $edges->filterCalls[ 0 ][ 2 ] ) ;
        // … and into the traversal init (Field::REQUIRES gate on the vertex projection).
        $this->assertSame( $authorizer , $edges->calls[ 0 ][ 2 ][ Arango::AUTHORIZER ] ?? null ) ;
    }

    /**
     * Invalid JSON used to degrade to « no filter » : every vertex came back. The
     * reader refuses it now (php-controllers), and the refusal must leave the
     * controller as a `400` — it used to escape the method, and Slim's own error
     * handler answers `500` to an exception it does not know.
     */
    public function testMalformedFilterJsonFailsWithABadRequestOnBothSurfaces() :void
    {
        $edges   = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $request = $this->makeRequest( [ ControllerParam::FILTER => '{ not json' ] ) ;

        $many   = $this->makeController( $edges )->getChildren( $request , $this->makeResponse() , [ Schema::ID => '5' ] ) ;
        $single = $this->makeController( $edges )->getParent  ( $request , $this->makeResponse() , [ Schema::ID => '5' ] ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $many  ->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::BAD_REQUEST , $single->getStatusCode() ) ;
        $this->assertStringContainsString( 'The filter parameter is not valid JSON.' , (string) $many->getBody() ) ;
        $this->assertSame( [] , $edges->filterCalls ) ;
        $this->assertSame( [] , $edges->calls ) ;
    }

    /**
     * A filter the engine refuses — an unknown key, a shape it cannot read — leaves
     * the controller as the engine's own `400`, on both surfaces.
     */
    public function testAFilterTheEngineRefusesFailsWithABadRequestOnBothSurfaces() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->filterThrows = new RequestValidationException( 'The filter key "zzz" is not filterable.' ) ;

        $request = $this->makeRequest( [ ControllerParam::FILTER => json_encode( [ 'key' => 'zzz' , 'val' => 1 ] ) ] ) ;

        $many   = $this->makeController( $edges )->getChildren( $request , $this->makeResponse() , [ Schema::ID => '5' ] ) ;
        $single = $this->makeController( $edges )->getParent  ( $request , $this->makeResponse() , [ Schema::ID => '5' ] ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $many  ->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::BAD_REQUEST , $single->getStatusCode() ) ;
        $this->assertStringContainsString( 'The filter key \"zzz\" is not filterable.' , (string) $single->getBody() ) ;
        $this->assertSame( [] , $edges->calls ) ;
    }

    /**
     * A failure that carries no client status is a server error — answered, not escaped.
     */
    public function testAFailingTraversalFailsWithAServerErrorOnBothSurfaces() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->traversalThrows = new ArangoException( 'the store is down' ) ;

        $many   = $this->makeController( $edges )->getChildren( $this->makeRequest() , $this->makeResponse() , [ Schema::ID => '5' ] ) ;
        $single = $this->makeController( $edges )->getParent  ( $this->makeRequest() , $this->makeResponse() , [ Schema::ID => '5' ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $many  ->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $single->getStatusCode() ) ;
    }

    // ---- ?prune= (cut the branch under a non-matching vertex) -----------

    public function testPruneCompilesToFilterPlusNegatedPruneOnDescendants() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->outbound       = [] ;
        $edges->compiledFilter = 'vertex.status == @f0' ;
        $edges->compiledBinds  = [ 'f0' => 'published' ] ;

        $request = $this->makeRequest( [ TraversalController::PRUNE_PARAM => json_encode( [ 'key' => 'status' , 'op' => 'eq' , 'val' => 'published' ] ) ] ) ;

        $this->makeController( $edges )->getDescendants( $request , null , [ Schema::ID => '5' ] ) ;

        $init = $edges->calls[ 0 ][ 2 ] ;
        // CAS A : the condition excludes the boundary (FILTER) and the negation cuts
        // its sub-tree (PRUNE), so a published node under a draft parent is unreachable.
        $this->assertSame( [ 'vertex.status == @f0' ] , $init[ AQL::FILTER ] ?? null ) ;
        $this->assertSame( '!(vertex.status == @f0)' , $init[ AQL::PRUNE  ] ?? null ) ;
        $this->assertSame( [ 'f0' => 'published' ]   , $init[ AQL::BINDS  ] ?? null ) ;
    }

    public function testFilterAndPruneComposeIntoAnAndedFilter() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->outbound            = [] ;
        // Distinct fragments for the ?filter= call then the ?prune= call.
        $edges->compiledFilterQueue = [ 'vertex.lang == @f0' , 'vertex.status == @f1' ] ;
        $edges->compiledBinds       = [ 'f0' => 'fr' ] ;

        $request = $this->makeRequest
        ([
            ControllerParam::FILTER      => json_encode( [ 'key' => 'lang'   , 'val' => 'fr'        ] ) ,
            TraversalController::PRUNE_PARAM => json_encode( [ 'key' => 'status' , 'val' => 'published' ] ) ,
        ]) ;

        $this->makeController( $edges )->getDescendants( $request , null , [ Schema::ID => '5' ] ) ;

        $init = $edges->calls[ 0 ][ 2 ] ;
        // Both conditions narrow the returned set (they AND in the FILTER) …
        $this->assertSame( [ 'vertex.lang == @f0' , 'vertex.status == @f1' ] , $init[ AQL::FILTER ] ?? null ) ;
        // … but only the prune one also stops the descent.
        $this->assertSame( '!(vertex.status == @f1)' , $init[ AQL::PRUNE ] ?? null ) ;
    }

    public function testPruneIsRejectedOnInboundAncestors() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;

        $request = $this->makeRequest( [ TraversalController::PRUNE_PARAM => json_encode( [ 'key' => 'status' , 'val' => 'published' ] ) ] ) ;

        // fail(400) with a null response returns null ; no traversal is attempted.
        $this->assertNull( $this->makeController( $edges )->getAncestors( $request , null , [ Schema::ID => '5' ] ) ) ;
        $this->assertSame( [] , $edges->calls ) ;
    }

    public function testPruneIsRejectedOnTheInboundSingleParent() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;

        $request = $this->makeRequest( [ TraversalController::PRUNE_PARAM => json_encode( [ 'key' => 'status' , 'val' => 'published' ] ) ] ) ;

        $this->assertNull( $this->makeController( $edges )->getParent( $request , null , [ Schema::ID => '5' ] ) ) ;
        $this->assertSame( [] , $edges->calls ) ;
    }

    /**
     * `?prune=` follows the `?filter=` reader : what cannot be read is refused — it
     * used to degrade to « no prune », and the whole subtree came back.
     */
    public function testUnreadablePruneFailsWithABadRequest() :void
    {
        foreach ( [ [ '{ not json' , 'The prune parameter is not valid JSON.' ] , [ '42' , 'The prune parameter must be a JSON object or list, int given.' ] ] as [ $prune , $message ] )
        {
            $edges    = new RecordingTraversalEdges( 'has_subcategory' ) ;
            $response = $this->makeController( $edges )->getDescendants
            (
                $this->makeRequest( [ TraversalController::PRUNE_PARAM => $prune ] ) ,
                $this->makeResponse() ,
                [ Schema::ID => '5' ]
            ) ;

            $this->assertSame( HttpStatusCode::BAD_REQUEST , $response->getStatusCode() , $prune ) ;
            $this->assertStringContainsString( $message , (string) $response->getBody() ) ;
            $this->assertSame( [] , $edges->calls ) ;
        }
    }

    /**
     * An empty `?prune=` — a form field left blank — and the JSON `null` say « no prune ».
     */
    public function testAnEmptyOrNullPruneIsNoPrune() :void
    {
        foreach ( [ '' , 'null' ] as $prune )
        {
            $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;

            $this->makeController( $edges )->getDescendants( $this->makeRequest( [ TraversalController::PRUNE_PARAM => $prune ] ) , null , [ Schema::ID => '5' ] ) ;

            $this->assertSame( [] , $edges->filterCalls ) ;
            $this->assertArrayNotHasKey( AQL::PRUNE , $edges->calls[ 0 ][ 2 ] ) ;
        }
    }

    // ---- guards ---------------------------------------------------------

    public function testMissingIdReturnsNull() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;

        // fail() with a null response returns null ; no traversal is attempted.
        $this->assertNull( $this->makeController( $edges )->getChildren( null , null , [] ) ) ;
        $this->assertSame( [] , $edges->calls ) ;
    }

    public function testSingleMissingIdReturnsNull() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;

        // single() with a missing id fails before any traversal.
        $this->assertNull( $this->makeController( $edges )->getParent( null , null , [] ) ) ;
        $this->assertSame( [] , $edges->calls ) ;
    }

    public function testManyWithoutEdgeReturnsNull() :void
    {
        $this->assertNull( $this->makeControllerWithoutEdge()->getChildren( null , null , [ Schema::ID => '5' ] ) ) ;
    }

    public function testSingleWithoutEdgeReturnsNull() :void
    {
        $this->assertNull( $this->makeControllerWithoutEdge()->getParent( null , null , [ Schema::ID => '5' ] ) ) ;
    }

    // ---- guards, with a real response -----------------------------------

    /**
     * The three refusals are resolved once, for both surfaces, by the shared
     * traversal entry point : with a real response they must carry the status
     * out of it — the verdict travels through the return value, the response
     * through the by-reference failure slot.
     */
    public function testMissingIdFailsWithABadRequestOnBothSurfaces() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;

        $many   = $this->makeController( $edges )->getChildren( $this->makeRequest() , $this->makeResponse() , [] ) ;
        $single = $this->makeController( $edges )->getParent  ( $this->makeRequest() , $this->makeResponse() , [] ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $many  ->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::BAD_REQUEST , $single->getStatusCode() ) ;
        $this->assertSame( [] , $edges->calls ) ;
    }

    public function testAnUnconfiguredEdgeFailsWithAServerErrorOnBothSurfaces() :void
    {
        $many   = $this->makeControllerWithoutEdge()->getChildren( $this->makeRequest() , $this->makeResponse() , [ Schema::ID => '5' ] ) ;
        $single = $this->makeControllerWithoutEdge()->getParent  ( $this->makeRequest() , $this->makeResponse() , [ Schema::ID => '5' ] ) ;

        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $many  ->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::INTERNAL_SERVER_ERROR , $single->getStatusCode() ) ;
    }

    public function testPruneOnAnInboundTraversalFailsWithABadRequestOnBothSurfaces() :void
    {
        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;

        $params  = [ TraversalController::PRUNE_PARAM => json_encode( [ 'key' => 'status' , 'val' => 'published' ] ) ] ;

        $many   = $this->makeController( $edges )->getAncestors( $this->makeRequest( $params ) , $this->makeResponse() , [ Schema::ID => '5' ] ) ;
        $single = $this->makeController( $edges )->getParent   ( $this->makeRequest( $params ) , $this->makeResponse() , [ Schema::ID => '5' ] ) ;

        $this->assertSame( HttpStatusCode::BAD_REQUEST , $many  ->getStatusCode() ) ;
        $this->assertSame( HttpStatusCode::BAD_REQUEST , $single->getStatusCode() ) ;
        $this->assertSame( [] , $edges->calls ) ;
    }

    // ---- response envelope ----------------------------------------------

    /**
     * @return void
     *
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ArangoException
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     * @throws ConstantException
     */
    public function testManyEnvelopeCarriesCountAndTotal() :void
    {
        $children = [ [ '_key' => 'a' ] , [ '_key' => 'b' ] , [ '_key' => 'c' ] ] ;

        $edges = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->outbound = $children ;

        $result  = $this->makeController( $edges )->getChildren( $this->makeRequest() , $this->makeResponse() , [ Schema::ID => '5' ] ) ;

        $payload = json_decode( (string) $result->getBody() , true ) ;

        // Not paginated : count == total == the number of traversed vertices.
        $this->assertSame( 3 , $payload[ Output::COUNT ] ) ;
        $this->assertSame( 3 , $payload[ Output::TOTAL ] ) ;
    }

    // ---- the locks of the vertices -------------------------------------------

    public function testTheFilterAndThePruneReceiveTheProjectionsOfTheVertices() :void
    {
        $edges       = new RecordingTraversalEdges( 'has_subcategory' ) ;
        $edges->from = new Documents( new Container() , [ AQL::FIELDS => [ 'parent' => [] ] ] ) ;
        $edges->to   = new Documents( new Container() , [ AQL::FIELDS => [ 'child'  => [] ] ] ) ;

        $filter     = json_encode( [ 'key' => 'name' , 'val' => 'x' ] ) ;
        $request    = fn( array $params ) => $this->makeRequest( $params ) ;
        $controller = $this->makeController( $edges ) ;

        $controller->getChildren( $request( [ 'filter' => $filter , 'prune' => $filter ] ) , null , [ Schema::ID => '5' ] ) ;
        $controller->getParent  ( $request( [ 'filter' => $filter ] )                      , null , [ Schema::ID => '5' ] ) ;

        $this->assertSame( [ [ $edges->to->fields ] , [ $edges->to->fields ] , [ $edges->from->fields ] ] , $edges->filterProjections ) ;
    }
}
