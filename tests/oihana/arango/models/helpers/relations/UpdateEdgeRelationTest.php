<?php

namespace tests\oihana\arango\models\helpers\relations;

use Closure;

use oihana\arango\db\enums\Clause;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\controllers\enums\AQLType;
use oihana\arango\models\Edges;
use oihana\models\enums\NoticeType;
use oihana\models\notices\AfterUpsert;
use oihana\signals\notices\Payload;

use org\schema\helpers\SchemaResolver;

use UnexpectedValueException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

/**
 * Records the edge operations triggered by updateEdgeRelation().
 */
class EdgesSpy extends Edges
{
    public array $calls        = [] ;
    public bool  $existFromRet = false ;
    public bool  $existToRet   = false ;
    public array $stored       = [] ; // the edges of the document, as they are stored

    public function __construct()
    {
        $this->collection = 'rel_edges' ;
        $this->queryId    = 'q' ;
    }

    public function existEdgeFrom( string $from , array $init = [] ) :bool
    {
        $this->calls[] = 'existFrom:' . $from ;
        return $this->existFromRet ;
    }

    public function existEdgeTo( string $to , array $init = [] ) :bool
    {
        $this->calls[] = 'existTo:' . $to ;
        return $this->existToRet ;
    }

    public function deleteEdgeFrom( string $from , array $init = [] ) :array|object|null
    {
        $this->calls[] = 'delFrom:' . $from ;
        return null ;
    }

    public function deleteEdgeTo( string $to , array $init = [] ) :array|object|null
    {
        $this->calls[] = 'delTo:' . $to ;
        return null ;
    }

    public function getDocuments( string $query , array $bindVars = [] , array $options = [] , bool $raw = false , null|SchemaResolver|Closure|string $schema = null , array $context = [] ) :array
    {
        $this->calls[] = isset( $bindVars[ 'from' ] ) ? 'readFrom:' . $bindVars[ 'from' ] : 'readTo:' . $bindVars[ 'to' ] ;
        return $this->stored ;
    }

    public function insertEdge( string $from , string $to , array $doc = [] , array $init = [] ) :?object
    {
        $this->calls[] = 'insert:' . $from . '->' . $to ;
        return (object) [ '_key' => 'e1' ] ;
    }
}

/**
 * Coverage for {@see updateEdgeRelation()} — the per-relation edge sync used by
 * the OnUpdateRelations callback: resolve the Edges model, insert the new edge,
 * and remove the ones it replaces (unique).
 */
final class UpdateEdgeRelationTest extends TestCase
{
    private function spy() :EdgesSpy
    {
        return new EdgesSpy() ;
    }

    public function testOutboundUniqueInsertsThenRemovesTheExistingEdge() :void
    {
        $spy = $this->spy() ;
        $spy->stored = [ (object) [ '_key' => 'e0' , '_from' => 'u1' , '_to' => 'roles/8' ] ] ;

        \oihana\arango\models\helpers\relations\updateEdgeRelation
        (
            'roles' ,
            [ Arango::EDGES => $spy , Arango::VALUE => 'roles/9' ] ,
            (object) [ '_key' => 'u1' ] ,
        ) ;

        $this->assertSame( [ 'readFrom:u1' , 'insert:u1->roles/9' , 'delFrom:u1' ] , $spy->calls ) ;
    }

    public function testInboundUniqueInsertsThenRemovesTheExistingEdge() :void
    {
        $spy = $this->spy() ;
        $spy->stored = [ (object) [ '_key' => 'e0' , '_from' => 'roles/8' , '_to' => 'u1' ] ] ;

        \oihana\arango\models\helpers\relations\updateEdgeRelation
        (
            'roles' ,
            [ Arango::EDGES => $spy , Arango::VALUE => 'roles/9' , Arango::DIRECTION => Traversal::INBOUND ] ,
            (object) [ '_key' => 'u1' ] ,
        ) ;

        $this->assertSame( [ 'readTo:u1' , 'insert:roles/9->u1' , 'delTo:u1' ] , $spy->calls ) ;
    }

    public function testNoExistingEdgeJustInserts() :void
    {
        $spy = $this->spy() ; // nothing is stored

        \oihana\arango\models\helpers\relations\updateEdgeRelation
        (
            'roles' ,
            [ Arango::EDGES => $spy , Arango::VALUE => 'roles/9' ] ,
            (object) [ '_key' => 'u1' ] ,
        ) ;

        $this->assertSame( [ 'readFrom:u1' , 'insert:u1->roles/9' ] , $spy->calls ) ;
    }

    public function testWithoutValueOnlyCleansTheExistingEdge() :void
    {
        $spy = $this->spy() ;
        $spy->existFromRet = true ;

        \oihana\arango\models\helpers\relations\updateEdgeRelation
        (
            'roles' ,
            [ Arango::EDGES => $spy ] , // no VALUE
            (object) [ '_key' => 'u1' ] ,
        ) ;

        $this->assertSame( [ 'existFrom:u1' , 'delFrom:u1' ] , $spy->calls ) ;
    }

    public function testWithoutValueOnlyCleansTheExistingEdgeFromTheOtherSide() :void
    {
        $spy = $this->spy() ;
        $spy->existToRet = true ;

        \oihana\arango\models\helpers\relations\updateEdgeRelation
        (
            'roles' ,
            [ Arango::EDGES => $spy , Arango::VALUE => '' , Arango::DIRECTION => Traversal::INBOUND ] ,
            (object) [ '_key' => 'u1' ] ,
        ) ;

        $this->assertSame( [ 'existTo:u1' , 'delTo:u1' ] , $spy->calls ) ;
    }

    public function testNonUniqueSkipsTheExistenceCheckAndJustInserts() :void
    {
        $spy = $this->spy() ;
        $spy->existFromRet = true ; // would be deleted if checked

        \oihana\arango\models\helpers\relations\updateEdgeRelation
        (
            'roles' ,
            [ Arango::EDGES => $spy , Arango::VALUE => 'roles/9' , Arango::UNIQUE => false ] ,
            (object) [ '_key' => 'u1' ] ,
        ) ;

        $this->assertSame( [ 'insert:u1->roles/9' ] , $spy->calls ) ;
    }

    public function testFallsBackToTheModelEdgeDefinitions() :void
    {
        $spy = $this->spy() ;

        $documents = new MockDocuments( 'users' ) ;
        $documents->edges = [ 'roles' => [ Arango::MODEL => $spy ] ] ;

        \oihana\arango\models\helpers\relations\updateEdgeRelation
        (
            'roles' ,
            [ Arango::VALUE => 'roles/9' ] , // no EDGES → fallback to $documents->edges
            (object) [ '_key' => 'u1' ] ,
            null ,
            $documents ,
        ) ;

        $this->assertSame( [ 'readFrom:u1' , 'insert:u1->roles/9' ] , $spy->calls ) ;
    }

    public function testThrowsWhenNoValidEdgesModelResolved() :void
    {
        $this->expectException( UnexpectedValueException::class ) ;
        \oihana\arango\models\helpers\relations\updateEdgeRelation
        (
            'roles' ,
            [ Arango::VALUE => 'roles/9' ] ,
            (object) [ '_key' => 'u1' ] ,
        ) ;
    }

    public function testThrowsWhenDocumentMissesTheKey() :void
    {
        $this->expectException( UnexpectedValueException::class ) ;
        \oihana\arango\models\helpers\relations\updateEdgeRelation
        (
            'roles' ,
            [ Arango::EDGES => $this->spy() , Arango::KEY => 'absent' ] ,
            (object) [ '_key' => 'u1' ] ,
        ) ;
    }

    /**
     * A value shared by several documents writes all of them : the signal carries their list, and the relations of each one are written.
     */
    public function testTheRelationsOfEveryDocumentOfAListAreWritten() :void
    {
        $alice = (object) [ '_key' => 'alice' ] ;
        $bob   = (object) [ '_key' => 'bob'   ] ;

        $cases =
        [
            [ [ $alice , $bob ]     , [ 'readFrom:alice' , 'insert:alice->roles/9' , 'readFrom:bob' , 'insert:bob->roles/9' ] ] ,
            [ $alice                , [ 'readFrom:alice' , 'insert:alice->roles/9' ] ] ,
            [ [ '_key' => 'alice' ] , [ 'readFrom:alice' , 'insert:alice->roles/9' ] ] , // one document, as an array
            [ null                  , [] ] ,
        ] ;

        $model = new MockDocuments( 'users' ) ;

        foreach ( $cases as [ $data , $calls ] )
        {
            $spy      = $this->spy() ;
            $relation = [ Arango::TYPE => AQLType::EDGE , Arango::EDGES => $spy , Arango::VALUE => 'roles/9' ] ;

            $model->onUpdateRelations( new Payload( type: NoticeType::AFTER_UPDATE , data: $data , target: $model , context: [ Arango::RELATIONS => [ 'roles' => $relation ] ] ) ) ;

            $this->assertSame( $calls , $spy->calls ) ;
        }
    }

    #[DataProvider( 'provideUpsertAnswers' )]
    public function testTheRelationsOfAnUpsertAreWritten( mixed $data , mixed $return ) :void
    {
        $spy   = $this->spy() ;
        $model = new MockDocuments( 'users' ) ;

        $model->onUpdateRelations( new AfterUpsert( data: $data , target: $model , context:
        [
            Arango::RETURN    => $return ,
            Arango::RELATIONS => [ 'roles' => [ Arango::EDGES => $spy , Arango::VALUE => 'roles/9' ] ] ,
        ])) ;

        $this->assertSame( [ 'readFrom:alice' , 'insert:alice->roles/9' ] , $spy->calls ) ;
    }

    public static function provideUpsertAnswers() :array
    {
        $alice = (object) [ '_key' => 'alice' ] ;

        return
        [
            'the document'                => [ $alice                                              , null                ] ,
            'the document, asked for'     => [ $alice                                              , Clause::NEW         ] ,
            'the document and its status' => [ (object) [ 'doc' => $alice , 'type' => 'insert' ]   , Clause::WITH_STATUS ] ,
        ];
    }

    #[DataProvider( 'provideUpsertAnswersWithoutADocument' )]
    public function testAnUpsertWhoseAnswerCarriesNoDocumentThrowsWhenRelationsAreGiven( mixed $data , mixed $return ) :void
    {
        $spy    = $this->spy() ;
        $model  = new MockDocuments( 'users' ) ;
        $notice = static fn( array $relations ) :AfterUpsert => new AfterUpsert
        (
            data: $data , target: $model , context: [ Arango::RETURN => $return , Arango::RELATIONS => $relations ]
        ) ;

        $model->onUpdateRelations( $notice( [] ) ) ; // no edge : nothing to say
        $model->onUpdateRelations( $notice( [ 'photo' => [ Arango::TYPE => 'picture' , Arango::EDGES => $spy , Arango::VALUE => '42' ] ] ) ) ;

        try
        {
            $model->onUpdateRelations( $notice( [ 'roles' => [ Arango::EDGES => $spy , Arango::VALUE => 'roles/9' ] ] ) ) ;
            $this->fail( 'The relations were left out in silence.' ) ;
        }
        catch ( UnexpectedValueException $exception )
        {
            $this->assertStringContainsString( 'its answer does not carry the document written' , $exception->getMessage() ) ;
            $this->assertSame( [] , $spy->calls ) ;
        }
    }

    public static function provideUpsertAnswersWithoutADocument() :array
    {
        return
        [
            'the former document of a new one' => [ null                                     , Clause::OLD         ] ,
            'a status lost by a schema'        => [ (object) [ '_key' => null ]              , Clause::WITH_STATUS ] ,
        ];
    }
}
