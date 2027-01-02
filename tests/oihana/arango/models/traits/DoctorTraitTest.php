<?php

namespace tests\oihana\arango\models\traits;

use DI\Container;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\collection\enums\CollectionType;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\DiffKind;
use oihana\arango\db\enums\DiffStatus;
use oihana\arango\db\options\indexes\IndexOptions;
use oihana\arango\db\options\indexes\PersistentIndexOptions;
use oihana\arango\db\results\DiffReport;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\Search;
use oihana\arango\models\traits\DoctorTrait;

use org\schema\creativeWork\Article;
use org\schema\creativeWork\Book;
use org\schema\helpers\SchemaResolver;

/**
 * Unit coverage for {@see DoctorTrait} — the model-level `diagnose()` /
 * `repair()` pair aggregating the collection / indexes / View reports.
 *
 * @package tests\oihana\arango\models\traits
 * @author  Marc Alcaraz
 */
#[CoversTrait( DoctorTrait::class )]
#[AllowMockObjectsWithoutExpectations]
class DoctorTraitTest extends TestCase
{
    /**
     * A Documents model bound to the given façade, declaring the fixture
     * collection, one index and one View (overridable).
     */
    private function model( ?ArangoDB $facade = null , array $init = [] ) :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container ,
        [
            Arango::DATABASE => $facade ,
            AQL::COLLECTION  => 'places' ,
            AQL::LAZY        => false ,
            AQL::INDEXES     => [ new PersistentIndexOptions( [ IndexOptions::NAME => 'id' , IndexOptions::FIELDS => [ 'id' ] , IndexOptions::UNIQUE => true ] ) ] ,
            AQL::VIEW        => [ Search::NAME => 'placesView' , Search::ANALYZER => 'text_fr' , Search::FIELDS => [ 'name' => 1 ] ] ,
            ...$init ,
        ]) ;
    }

    /**
     * A façade double answering a fully in-sync server.
     */
    private function healthyFacade() :ArangoDB
    {
        $facade = $this->createMock( ArangoDB::class ) ;
        $facade->method( 'collectionDiff'   )->willReturn( new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::COLLECTION ) ) ;
        $facade->method( 'indexesDiff'      )->willReturn( new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::INDEXES ) ) ;
        $facade->method( 'analyzerExists'   )->willReturn( true ) ;
        $facade->method( 'collectionExists' )->willReturn( true ) ;
        $facade->method( 'viewDiff'         )->willReturn( new DiffReport( 'placesView' , DiffStatus::IN_SYNC ) ) ;
        return $facade ;
    }

    // ---------------------------------------------------------------- diagnose

    public function testDiagnoseIsInvalidWithoutCollection() :void
    {
        $reports = $this->model( init : [ AQL::COLLECTION => null , AQL::INDEXES => null , AQL::VIEW => null ] )->diagnose() ;

        $this->assertCount( 1 , $reports ) ;
        $this->assertSame( DiffStatus::INVALID , $reports[0]->status ) ;
        $this->assertContains( 'declaration : no collection' , $reports[0]->changes ) ;
    }

    public function testDiagnoseIsUnreachableWithoutDatabase() :void
    {
        $reports = $this->model()->diagnose() ;

        $this->assertCount( 1 , $reports ) ;
        $this->assertSame( DiffStatus::UNREACHABLE , $reports[0]->status ) ;
        $this->assertSame( 'places' , $reports[0]->name ) ;
    }

    public function testDiagnoseAggregatesCollectionIndexesAndViewInOrder() :void
    {
        $reports = $this->model( $this->healthyFacade() )->diagnose() ;

        $this->assertCount( 3 , $reports ) ;
        $this->assertSame( [ DiffKind::COLLECTION , DiffKind::INDEXES , DiffKind::VIEW ] , array_map( fn( $r ) => $r->kind , $reports ) ) ;
        $this->assertTrue( $reports[0]->inSync() && $reports[1]->inSync() && $reports[2]->inSync() ) ;
    }

    public function testDiagnoseSkipsUndeclaredIndexesAndView() :void
    {
        $reports = $this->model( $this->healthyFacade() , [ AQL::INDEXES => null , AQL::VIEW => null ] )->diagnose() ;

        $this->assertCount( 1 , $reports ) ;
        $this->assertSame( DiffKind::COLLECTION , $reports[0]->kind ) ;
    }

    public function testDiagnosePassesTheDeclaredTypeToTheCollectionDiff() :void
    {
        $facade = $this->healthyFacade() ;
        $facade->expects( $this->once() )
               ->method( 'collectionDiff' )
               ->with( 'places' , CollectionType::DOCUMENT ) ;

        $this->model( $facade , [ AQL::INDEXES => null , AQL::VIEW => null ] )->diagnose() ;
    }

    public function testDiagnosePassesTheEdgeTypeForAnEdgesModel() :void
    {
        $facade = $this->healthyFacade() ;
        $facade->expects( $this->once() )
               ->method( 'collectionDiff' )
               ->with( 'placeHasType' , CollectionType::EDGE ) ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        new Edges( $container ,
        [
            Arango::DATABASE => $facade ,
            AQL::COLLECTION  => 'placeHasType' ,
            AQL::LAZY        => false ,
        ] )->diagnose() ;
    }

    // ---------------------------------------------------------------- repair

    public function testDiagnoseReportsAClassThatDoesNotExist() :void
    {
        $model = $this->model( $this->healthyFacade() , [ AQL::SCHEMA => 'acme\\Gone' , AQL::FIELDS => [ 'name' => null ] ] ) ;

        foreach ( [ $model->diagnose() , $model->repair() ] as $reports )
        {
            $this->assertCount( 4 , $reports ) ;
            $this->assertSame( DiffKind::SCHEMA    , $reports[3]->kind   ) ;
            $this->assertSame( DiffStatus::INVALID , $reports[3]->status ) ;
            $this->assertSame( 'acme\\Gone'         , $reports[3]->name   ) ;
            $this->assertFalse( $reports[3]->applied ) ;
            $this->assertSame( [] , $reports[0]->notes ) ;
        }
    }

    public function testDiagnoseNotesTheFieldsTheClassDoesNotDeclare() :void
    {
        $model = $this->model( $this->healthyFacade() , [ AQL::SCHEMA => Book::class , AQL::FIELDS => [ '@type' => null , 'name' => null , 'shelf' => null , 'row' => null ] ] ) ;

        foreach ( [ $model->diagnose() , $model->repair() ] as $reports )
        {
            $this->assertCount( 3 , $reports ) ;
            $this->assertTrue( $reports[0]->inSync() , 'A note is not a drift.' ) ;
            $this->assertSame( [ Book::class . ' does not declare shelf, row : dropped from every document built with this class' ] , $reports[0]->notes ) ;
        }
    }

    /**
     * Each class a document can get is checked on its own : `isbn` belongs to a book, not to an article.
     */
    public function testDiagnoseChecksEachClassOfAResolver() :void
    {
        $reports = $this->model( $this->healthyFacade() ,
        [
            AQL::SCHEMA => new SchemaResolver( 'type' , [ 'book' => Book::class , 'post' => Article::class , 'game' => 'acme\\Gone' ] ) ,
            AQL::FIELDS => [ 'name' => null , 'isbn' => null ] ,
        ])->diagnose() ;

        $this->assertSame( [ Article::class . ' does not declare isbn : dropped from every document built with this class' ] , $reports[0]->notes ) ;
        $this->assertSame( 'acme\\Gone' , $reports[3]->name ) ;
    }

    public function testDiagnoseNotesATreatmentThatDoesNotExist() :void
    {
        $model = $this->model( $this->healthyFacade() , [ AQL::FIELDS => [ 'name' => 'uper' , 'city' => null ] ] ) ;

        foreach ( [ $model->diagnose() , $model->repair() ] as $reports )
        {
            $this->assertTrue( $reports[0]->inSync() ) ;
            $this->assertSame( [ 'fields.name asks for the treatment "uper", which does not exist : the value is served as it is stored' ] , $reports[0]->notes ) ;
        }
    }

    /**
     * A fault of declaration raises no error : a note names it, and the report stays in sync.
     */
    public function testDiagnoseNotesTheDeclarationsNothingCanRead() :void
    {
        $model = $this->model( $this->healthyFacade() ,
        [
            'sortabel'   => [ 'name' => 'name' ] ,
            AQL::FILTER  => [] ,
            AQL::SORT    => 'name' ,
            AQL::FIELDS  => [ 'cost' => [ 'requirs' => 'places:cost' , 'nam' => 'price' ] , 'owner' => [ Field::FILTER => Filter::EDGE , Field::ALTERS => 'upper' ] ] ,
            AQL::FILTERS => [ 'size' => 'nombre' , 'row' => [ AQL::FILTERS => [] ] ] ,
            AQL::FACETS  => [ 'kind' => [ Facet::TYPE => 'champ' ] ] ,
            AQL::JOINS   => [ 'city' => [ AQL::MODEL => 'cities' ] , 'area' => [ AQL::KEY => 'id' ] ] ,
        ]) ;

        foreach ( [ $model->diagnose() , $model->repair() ] as $reports )
        {
            $this->assertTrue( $reports[0]->inSync() ) ;
            $this->assertSame
            (
                [
                    'fields.owner has the key "alters", which the treatment "edge" does not read' ,
                    'the model has the key "sortabel", which nothing reads' ,
                    'fields.cost has the keys "requirs", "nam", which nothing reads' ,
                    'the model has the keys "filter", "sort", which it does not read' ,
                    'filters.size has the type "nombre", which does not exist' ,
                    'filters.row has no type' ,
                    'facets.kind has the type "champ", which does not exist' ,
                    'joins.city leads to the model "cities", which is not found' ,
                    'joins.area leads to no model' ,
                    'fields.owner asks for a relation that edges does not declare' ,
                ] ,
                $reports[0]->notes
            ) ;
        }
    }

    /**
     * The edges of a deleted document stay when a model is not found : nothing else tells it.
     */
    public function testDiagnoseNotesWhatTheDeletionOfTheEdgesCannotRead() :void
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $links = new Edges( $container ,
        [
            Arango::DATABASE => $this->healthyFacade() ,
            AQL::COLLECTION  => 'places' ,
            AQL::LAZY        => false ,
            AQL::FROM        => 'usres' ,
            AQL::TO          => '' ,
            AQL::PURGE       => 'outbond' ,
        ]) ;

        $expected =
        [
            'from leads to the model "usres", which is not found' ,
            'to leads to no model' ,
            'purge has the value "outbond", which does not exist : nothing is purged' ,
        ] ;

        $this->assertSame( $expected , $links->diagnose()[0]->notes ) ;

        $notes = fn( mixed $resolve ) => $this->model( $this->healthyFacade() , [ AQL::EDGES => [ AQL::RESOLVE => $resolve ] ] )->diagnose()[0]->notes ;

        $this->assertSame( []                                                                         , $notes( [] ) ) ;
        $this->assertSame( [ 'edges.__resolve__.0 leads to the model "links", which is not found' ]   , $notes( [ 'links' ] ) ) ;
        $this->assertSame( [ 'edges.__resolve__ is not a list : the models it names are not read' ]   , $notes( 'links' ) ) ;
        $this->assertSame( [ 'edges.__resolve__ is not a list : the models it names are not read' ]   , $notes( [ 'a' => 'links' ] ) ) ;
    }

    public function testDiagnoseNotesARelationThatForgetsTheConditionsOfItsModel() :void
    {
        $people = $this->model( null , [ AQL::COLLECTION => 'people' , AQL::CONDITIONS => [ 'doc.active == true' ] ] ) ;

        $reports = $this->model( $this->healthyFacade() , [ AQL::JOINS => [ 'owner' => [ AQL::MODEL => $people ] ] ] )->diagnose() ;

        $this->assertTrue( $reports[0]->inSync() ) ;
        $this->assertSame( [ 'joins.owner leads to people, whose model has conditions, and declares none : it may serve documents they leave out' ] , $reports[0]->notes ) ;
    }

    public function testRepairFallsBackToDiagnoseWithoutDatabase() :void
    {
        $reports = $this->model()->repair() ;

        $this->assertCount( 1 , $reports ) ;
        $this->assertSame( DiffStatus::UNREACHABLE , $reports[0]->status ) ;
    }

    public function testRepairCreatesAMissingCollectionWithItsType() :void
    {
        $facade = $this->createMock( ArangoDB::class ) ;
        $facade->method( 'collectionDiff' )->willReturn( new DiffReport( 'places' , DiffStatus::MISSING , kind : DiffKind::COLLECTION ) ) ;
        $facade->expects( $this->once() )
               ->method( 'collectionCreate' )
               ->with( 'places' , [ 'type' => CollectionType::DOCUMENT ] )
               ->willReturn( true ) ;

        $reports = $this->model( $facade , [ AQL::INDEXES => null , AQL::VIEW => null ] )->repair() ;

        $this->assertSame( DiffStatus::MISSING , $reports[0]->status ) ;
        $this->assertTrue( $reports[0]->applied ) ;
    }

    public function testRepairNeverCreatesAnExistingCollection() :void
    {
        $facade = $this->healthyFacade() ;
        $facade->expects( $this->never() )->method( 'collectionCreate' ) ;

        $reports = $this->model( $facade , [ AQL::INDEXES => null , AQL::VIEW => null ] )->repair() ;

        $this->assertTrue( $reports[0]->inSync() ) ;
    }

    public function testRepairDelegatesIndexesSyncWithTheForceFlag() :void
    {
        $synced = new DiffReport( 'places' , DiffStatus::DRIFTED , [] , true , DiffKind::INDEXES ) ;

        $facade = $this->healthyFacade() ;
        $facade->expects( $this->once() )
               ->method( 'indexesSync' )
               ->with( 'places' , $this->callback( is_array( ... ) ) , true )
               ->willReturn( $synced ) ;

        $reports = $this->model( $facade , [ AQL::VIEW => null ] )->repair( force : true ) ;

        $this->assertSame( $synced , $reports[1] ) ;
    }

    public function testRepairDelegatesTheViewSync() :void
    {
        $applied = new DiffReport( 'placesView' , DiffStatus::MISSING , [] , true ) ;

        $facade = $this->createMock( ArangoDB::class ) ;
        $facade->method( 'collectionDiff'   )->willReturn( new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::COLLECTION ) ) ;
        $facade->method( 'analyzerExists'   )->willReturn( true ) ;
        $facade->method( 'collectionExists' )->willReturn( true ) ;
        $facade->method( 'viewDiff' )->willReturn( new DiffReport( 'placesView' , DiffStatus::MISSING ) ) ;
        $facade->expects( $this->once() )->method( 'viewSync' )->willReturn( $applied ) ;

        $reports = $this->model( $facade , [ AQL::INDEXES => null ] )->repair() ;

        $this->assertSame( $applied , $reports[1] ) ;
    }
}
