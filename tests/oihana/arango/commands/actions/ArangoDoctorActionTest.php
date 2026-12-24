<?php

namespace tests\oihana\arango\commands\actions;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use PHPUnit\Framework\MockObject\Exception;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionException;
use RuntimeException;
use stdClass;

use oihana\arango\clients\analyzer\TextAnalyzer;
use oihana\arango\clients\Database;
use oihana\arango\clients\collection\Collection;
use oihana\arango\clients\document\Document;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\clients\view\View;
use oihana\arango\db\options\analyzers\AnalyzerDefinition;
use oihana\arango\commands\actions\ArangoDoctorAction;
use oihana\arango\commands\options\ArangoCommandOption;
use oihana\arango\commands\traits\ArangoConfigTrait;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\DiffKind;
use oihana\arango\db\enums\DiffStatus;
use oihana\arango\db\options\indexes\IndexOptions;
use oihana\arango\db\options\indexes\PersistentIndexOptions;
use oihana\arango\db\results\BrokenEdges;
use oihana\arango\db\results\DiffReport;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\Search;

use oihana\commands\enums\ExitCode;
use oihana\commands\exceptions\ExitException;

use org\schema\Thing;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Host wiring {@see ArangoDoctorAction::doctor()} for testing — same seams
 * as {@see ArangoViewsActionHost}: the protected {@see buildDatabase()}
 * returns a caller-supplied fake {@see Database} (or null), the models are
 * resolved from a real PHP-DI container supplied by the test.
 */
class ArangoDoctorActionHost
{
    use ArangoDoctorAction ;
    use ArangoConfigTrait ;

    /** When true, the buildDatabase() seam returns null (no client). */
    public bool $returnNullDatabase = false ;

    /** When true, the buildDatabase() seam returns null from the second call on (orphans listed, prune unreachable). */
    public bool $returnNullDatabaseAfterFirst = false ;

    /** Number of buildDatabase() calls made by the action. */
    public int $databaseCalls = 0 ;

    /** The fake database returned by the buildDatabase() seam. */
    public ?Database $fakeDatabase = null ;

    /** The fake façade returned by the resolveFacade() seam (collection-index registry). */
    public ?ArangoDB $fakeFacade = null ;

    /** The exit label of the interactive selections (mirrors ArangoCommand). */
    public string $exit = 'Exit the command.' ;

    /** The DI container the models are resolved from. */
    public Container $container ;

    public function __construct( ?Container $container = null )
    {
        $this->container = $container ?? new Container() ;
        $this->database  = 'mydb' ;
        $this->endpoint  = 'tcp://127.0.0.1:8529' ;
        $this->password  = 'secret' ;
        $this->username  = 'root' ;
    }

    /** The question helper of the interactive selections (mirrors Kernel). */
    public function getQuestionHelper() :QuestionHelper
    {
        return new QuestionHelper() ;
    }

    /**
     * Public proxy to the protected action under test.
     *
     * @param $input
     * @param $output
     *
     * @return int
     *
     * @throws ExitException
     * @throws ReflectionException
     */
    public function run( $input , $output ) :int
    {
        return $this->doctor( $input , $output ) ;
    }

    protected function buildDatabase( string $endpoint , string $username , string $password , string $database ) :?Database
    {
        $this->databaseCalls++ ;

        if ( $this->returnNullDatabase || ( $this->returnNullDatabaseAfterFirst && $this->databaseCalls > 1 ) )
        {
            return null ;
        }

        return $this->fakeDatabase ;
    }

    protected function resolveFacade( $input ) :?ArangoDB
    {
        return $this->fakeFacade ;
    }
}

/**
 * Unit coverage for {@see ArangoDoctorAction}.
 */
#[CoversTrait( ArangoDoctorAction::class )]
#[AllowMockObjectsWithoutExpectations]
class ArangoDoctorActionTest extends TestCase
{
    /**
     * Full option surface read by doctor(), so a plain ArrayInput can
     * answer every getOption() call.
     */
    private function definition() :InputDefinition
    {
        return new InputDefinition
        ([
            new InputOption( ArangoCommandOption::DATABASE , null , InputOption::VALUE_OPTIONAL ) ,
            new InputOption( ArangoCommandOption::ENDPOINT , null , InputOption::VALUE_OPTIONAL ) ,
            new InputOption( ArangoCommandOption::PASSWORD , null , InputOption::VALUE_OPTIONAL ) ,
            new InputOption( ArangoCommandOption::USER     , null , InputOption::VALUE_OPTIONAL ) ,
            new InputOption( ArangoCommandOption::APPLY    , null , InputOption::VALUE_NONE ) ,
            new InputOption( ArangoCommandOption::EDGES    , null , InputOption::VALUE_NONE ) ,
            new InputOption( ArangoCommandOption::FORCE    , null , InputOption::VALUE_NONE ) ,
            new InputOption( ArangoCommandOption::PRUNE    , null , InputOption::VALUE_NONE ) ,
        ]) ;
    }

    private function input( array $options = [] , bool $interactive = false ) :ArrayInput
    {
        $input = new ArrayInput( $options , $this->definition() ) ;
        $input->setInteractive( $interactive ) ;
        return $input ;
    }

    /**
     * A Documents model declaring collection + index + View, bound to the given façade.
     *
     * @param ArangoDB             $facade
     * @param array<string, mixed> $init   The options that replace the ones of the fixture.
     *
     * @throws ContainerExceptionInterface
     * @return Documents
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function model( ArangoDB $facade , array $init = [] ) :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container ,
        [
            Arango::DATABASE => $facade ,
            AQL::COLLECTION  => 'places' ,
            AQL::LAZY        => false ,
            AQL::INDEXES     => [ [ 'type' => 'persistent' , 'name' => 'id' , 'fields' => [ 'id' ] , 'unique' => true ] ] ,
            AQL::VIEW        => [ Search::NAME => 'placesView' , Search::ANALYZER => 'text_fr' , Search::FIELDS => [ 'name' => 1 ] ] ,
            ...$init ,
        ]) ;
    }

    /** A façade double answering the three reports. */
    private function facade( DiffReport $collection , DiffReport $indexes , DiffReport $view ) :ArangoDB
    {
        $facade = $this->createMock( ArangoDB::class ) ;
        $facade->method( 'collectionDiff'   )->willReturn( $collection ) ;
        $facade->method( 'indexesDiff'      )->willReturn( $indexes ) ;
        $facade->method( 'indexesSync'      )->willReturn( $indexes ) ;
        $facade->method( 'analyzerExists'   )->willReturn( true ) ;
        $facade->method( 'collectionExists' )->willReturn( true ) ;
        $facade->method( 'viewDiff'         )->willReturn( $view ) ;
        $facade->method( 'viewSync'         )->willReturn( $view ) ;
        return $facade ;
    }

    /** A fully in-sync façade. */
    private function healthyFacade() :ArangoDB
    {
        return $this->facade
        (
            new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::COLLECTION ) ,
            new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::INDEXES ) ,
            new DiffReport( 'placesView' , DiffStatus::IN_SYNC )
        ) ;
    }

    /** A host whose container maps the given ids to the given models. */
    private function host( array $models = [] ) :ArangoDoctorActionHost
    {
        $container = new Container() ;
        foreach( $models as $id => $model )
        {
            $container->set( $id , $model ) ;
        }

        $host = new ArangoDoctorActionHost( $container ) ;
        $host->models = array_keys( $models ) ;
        return $host ;
    }

    /** A bare collection-like object exposing only getName(). */
    private function namedCollection( string $name ) :object
    {
        return new readonly class( $name )
        {
            public function __construct( private string $name ) {}
            public function getName() :string { return $this->name ; }
        } ;
    }

    // ---- report mode --------------------------------------------------------

    /**
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testDoctorWarnsWithoutConfiguredModels() :void
    {
        $host = new ArangoDoctorActionHost() ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( 'Nothing configured' , $output->fetch() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testDoctorIsGreenWhenEverythingIsInSync() :void
    {
        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( '✓ places [collection] — in sync' , $text ) ;
        $this->assertStringContainsString( '✓ places [indexes] — in sync' , $text ) ;
        $this->assertStringContainsString( '✓ placesView [view] — in sync' , $text ) ;
        $this->assertStringContainsString( '1 model(s) — 3 in sync, 0 missing, 0 drifted, 0 invalid, 0 unreachable ; 0 orphan(s).' , $text ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testDoctorFailsOnAClassThatDoesNotExist() :void
    {
        foreach ( [ [] , [ '--' . ArangoCommandOption::APPLY => true ] ] as $options )
        {
            $host   = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() , [ AQL::SCHEMA => 'acme\\Gone' ] ) ] ) ;
            $output = new BufferedOutput() ;

            $code = $host->run( $this->input( $options ) , $output ) ;
            $text = $output->fetch() ;

            $this->assertSame( ExitCode::FAILURE , $code ) ;
            $this->assertStringContainsString( '! acme\\Gone [schema] — invalid' , $text ) ;
            $this->assertStringContainsString( 'the class does not exist' , $text ) ;
        }
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testDoctorPrintsTheNotesAndStaysGreen() :void
    {
        $host   = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() , [ AQL::SCHEMA => Thing::class , AQL::FIELDS => [ 'name' => null , 'shelf' => null ] ] ) ] ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( '✓ places [collection] — in sync' , $text ) ;
        $this->assertStringContainsString( 'note org\\schema\\Thing does not declare shelf' , $text ) ;
        $this->assertStringContainsString( '1 note(s)' , $text ) ;
        $this->assertStringNotContainsString( 'Edges that lead to' , $text , 'The edges are only read when asked.' ) ;
    }

    /**
     * Two models share a collection, which is counted once ; the one that cannot be read is said and fails nothing.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testDoctorCountsTheBrokenEdgesOnDemand() :void
    {
        $edges = function( string $collection , ?BrokenEdges $count ) :Edges
        {
            $model = $this->getMockBuilder( Edges::class )->disableOriginalConstructor()->onlyMethods( [ '__destruct' , 'countBrokenEdges' , 'diagnose' , 'getViewName' ] )->getMock() ;
            $model->collection = $collection ;
            $model->method( 'diagnose' )->willReturn( [ new DiffReport( $collection , DiffStatus::IN_SYNC , kind : DiffKind::COLLECTION ) ] ) ;
            $count === null ? $model->method( 'countBrokenEdges' )->willThrowException( new RuntimeException( 'no answer' ) ) : $model->method( 'countBrokenEdges' )->willReturn( $count ) ;
            return $model ;
        } ;

        $host = $this->host
        ([
            'edges.likes'       => $edges( 'likes'   , new BrokenEdges( 3 , 1 , 2 , 9 ) ) ,
            'edges.likes.again' => $edges( 'likes'   , new BrokenEdges( 3 , 1 , 2 , 9 ) ) ,
            'edges.follows'     => $edges( 'follows' , new BrokenEdges( total : 4 ) ) ,
            'edges.mute'        => $edges( 'mute'    , null ) ,
        ]) ;

        $output = new BufferedOutput() ;

        $code = $host->run( $this->input( [ '--' . ArangoCommandOption::EDGES => true ] ) , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( '· likes — 3 of 9 (1 by _from, 2 by _to)' , $text ) ;
        $this->assertStringContainsString( '! mute — not counted : no answer' , $text ) ;
        $this->assertStringNotContainsString( '· follows' , $text ) ;
        $this->assertStringContainsString( '3 of 13 edge(s), in 3 collection(s).' , $text ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testDoctorFailsOnDriftInReportMode() :void
    {
        $facade = $this->facade
        (
            new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::COLLECTION ) ,
            new DiffReport( 'places' , DiffStatus::DRIFTED , [ 'id : missing on the server' ] , kind : DiffKind::INDEXES ) ,
            new DiffReport( 'placesView' , DiffStatus::IN_SYNC )
        ) ;

        $host = $this->host( [ 'models.places' => $this->model( $facade ) ] ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::FAILURE , $code ) ;
        $this->assertStringContainsString( '~ places [indexes] — drifted' , $text ) ;
        $this->assertStringContainsString( '· id : missing on the server' , $text ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testDoctorFailsOnMissingInReportMode() :void
    {
        $facade = $this->facade
        (
            new DiffReport( 'places' , DiffStatus::MISSING , kind : DiffKind::COLLECTION ) ,
            new DiffReport( 'places' , DiffStatus::INVALID , [ "collection 'places' not found on the server" ] , kind : DiffKind::INDEXES ) ,
            new DiffReport( 'placesView' , DiffStatus::MISSING )
        ) ;

        $host = $this->host( [ 'models.places' => $this->model( $facade ) ] ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::FAILURE , $code ) ;
        $this->assertStringContainsString( '✗ places [collection] — missing on the server' , $text ) ;
        $this->assertStringContainsString( '! places [indexes] — invalid' , $text ) ;
    }

    /**
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testDoctorSkipsNonDocumentsAndReportsResolutionFailures() :void
    {
        $host = $this->host( [ 'models.alien' => new stdClass() ] ) ;
        $host->models = [ 'models.alien' , 'models.ghost' ] ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::FAILURE , $code ) ;
        $this->assertStringContainsString( 'models.alien — not a Documents model, skipped' , $text ) ;
        $this->assertStringContainsString( '✗ models.ghost' , $text ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testDoctorDisablesTheLazyProvisioningThroughTheContainer() :void
    {
        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $output = new BufferedOutput() ;

        $host->run( $this->input() , $output ) ;

        $this->assertFalse( $host->container->get( Arango::LAZY ) ) ;
    }

    // ---- apply mode ---------------------------------------------------------

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testApplyRendersCreatedAndRepaired() :void
    {
        $facade = $this->facade
        (
            new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::COLLECTION ) ,
            new DiffReport( 'places' , DiffStatus::DRIFTED , [ 'id.unique : server false ≠ declared true (drop + recreate required)' ] , true , DiffKind::INDEXES ) ,
            new DiffReport( 'placesView' , DiffStatus::MISSING , [] , true )
        ) ;

        $host = $this->host( [ 'models.places' => $this->model( $facade ) ] ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input( [ '--' . ArangoCommandOption::APPLY => true ] ) , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( 'Repair the declared structure' , $text ) ;
        $this->assertStringContainsString( '✓ places [indexes] — repaired' , $text ) ;
        $this->assertStringContainsString( '✓ placesView [view] — created' , $text ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws Exception
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testApplyJournalsCreateActionsInTheTrackingCollection() :void
    {
        $facade = $this->facade
        (
            new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::COLLECTION ) ,
            new DiffReport( 'places' , DiffStatus::MISSING , [ 'byName : missing on the server' ] , true , DiffKind::INDEXES ) ,
            new DiffReport( 'placesView' , DiffStatus::MISSING , [] , true )
        ) ;

        // the journal appends one CreateAction per applied report.
        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( true ) ;
        $collection->expects( $this->exactly( 2 ) )->method( 'insert' ) ;

        $db = $this->createMock( Database::class ) ;
        $db->method( 'collection' )->willReturn( $collection ) ;
        $db->method( 'collections' )->willReturn( [] ) ;
        $db->method( 'listViews' )->willReturn( [] ) ;

        $host = $this->host( [ 'models.places' => $this->model( $facade ) ] ) ;
        $host->fakeDatabase = $db ;
        $output = new BufferedOutput() ;

        $host->run( $this->input( [ '--' . ArangoCommandOption::APPLY => true ] ) , $output ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Exception
     */
    public function testApplyJournalSwallowsAWriteFailure() :void
    {
        $facade = $this->facade
        (
            new DiffReport( 'places' , DiffStatus::MISSING , [] , true , DiffKind::COLLECTION ) ,
            new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::INDEXES ) ,
            new DiffReport( 'placesView' , DiffStatus::IN_SYNC )
        ) ;

        $facade->method( 'collectionCreate' )->willReturn( true ) ;

        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( true ) ;
        $collection->method( 'insert' )->willThrowException( new ArangoException( 'boom' ) ) ;

        $db = $this->createMock( Database::class ) ;
        $db->method( 'collection' )->willReturn( $collection ) ;
        $db->method( 'collections' )->willReturn( [] ) ;
        $db->method( 'listViews' )->willReturn( [] ) ;

        $host = $this->host( [ 'models.places' => $this->model( $facade ) ] ) ;
        $host->fakeDatabase = $db ;
        $output = new BufferedOutput() ;

        // the audit journal must never fail the doctor run
        $this->assertSame( ExitCode::SUCCESS , $host->run( $this->input( [ '--' . ArangoCommandOption::APPLY => true ] ) , $output ) ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testApplyFlagsAndFailsOnAnUnrepairedDrift() :void
    {
        $facade = $this->facade
        (
            new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::COLLECTION ) ,
            new DiffReport( 'places' , DiffStatus::DRIFTED , [ 'id.unique : server false ≠ declared true (drop + recreate required)' ] , false , DiffKind::INDEXES ) ,
            new DiffReport( 'placesView' , DiffStatus::IN_SYNC )
        ) ;

        $host = $this->host( [ 'models.places' => $this->model( $facade ) ] ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input( [ '--' . ArangoCommandOption::APPLY => true ] ) , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::FAILURE , $code ) ;
        $this->assertStringContainsString( '~ places [indexes] — drifted (not repaired)' , $text ) ;
    }

    // ---- orphans / prune ----------------------------------------------------

    /** A Database double listing one orphan collection and one orphan view. */
    private function databaseWithOrphans() :Database
    {
        $db = $this->createMock( Database::class ) ;
        $db->method( 'collections' )->willReturn( [ $this->namedCollection( 'places' ) , $this->namedCollection( 'ghost' ) ] ) ;
        $db->method( 'listViews'   )->willReturn( [ [ 'name' => 'placesView' ] , [ 'name' => 'legacyView' ] ] ) ;
        return $db ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testOrphansAreReportedButDoNotFail() :void
    {
        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $host->fakeDatabase = $this->databaseWithOrphans() ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( '· collection : ghost' , $text ) ;
        $this->assertStringContainsString( '· view : legacyView' , $text ) ;
        $this->assertStringNotContainsString( 'collection : places' , $text ) ;
        $this->assertStringNotContainsString( 'view : placesView' , $text ) ;
        $this->assertStringContainsString( '2 orphan(s)' , $text ) ;
    }

    /**
     * The migrations tracking collection is written by `migrate` and
     * `doctor --apply` but declared by no model — it must never be reported
     * as an orphan.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testMigrationsTrackingCollectionIsNeverAnOrphan() :void
    {
        $db = $this->createMock( Database::class ) ;
        $db->method( 'collections' )->willReturn( [ $this->namedCollection( 'places' ) , $this->namedCollection( 'migrations' ) , $this->namedCollection( 'ghost' ) ] ) ;
        $db->method( 'listViews'   )->willReturn( [ [ 'name' => 'placesView' ] ] ) ;

        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $host->fakeDatabase = $db ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( '· collection : ghost' , $text ) ;
        $this->assertStringNotContainsString( 'collection : migrations' , $text ) ;
        $this->assertStringContainsString( '1 orphan(s)' , $text ) ;
    }

    /**
     * The exclusion follows the configured tracking collection name: a
     * renamed tracking collection is honoured, and the default `migrations`
     * then turns back into a regular orphan.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testRenamedMigrationsTrackingCollectionIsHonoured() :void
    {
        $db = $this->createMock( Database::class ) ;
        $db->method( 'collections' )->willReturn( [ $this->namedCollection( 'places' ) , $this->namedCollection( 'audit_log' ) , $this->namedCollection( 'migrations' ) ] ) ;
        $db->method( 'listViews'   )->willReturn( [ [ 'name' => 'placesView' ] ] ) ;

        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $host->fakeDatabase = $db ;
        $host->migrationsCollection = 'audit_log' ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringNotContainsString( 'collection : audit_log' , $text ) ;
        $this->assertStringContainsString( '· collection : migrations' , $text ) ;
        $this->assertStringContainsString( '1 orphan(s)' , $text ) ;
    }

    /**
     * Excluded from the orphans, the tracking collection is also kept out of
     * the interactive `--prune` selection — it can never be dropped.
     *
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws Exception
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testMigrationsTrackingCollectionIsNeverPruned() :void
    {
        $ghost = $this->createMock( Collection::class ) ;
        $ghost->expects( $this->once() )->method( 'drop' ) ;

        $migrations = $this->createMock( Collection::class ) ;
        $migrations->expects( $this->never() )->method( 'drop' ) ;

        $db = $this->createMock( Database::class ) ;
        $db->method( 'collections' )->willReturn( [ $this->namedCollection( 'places' ) , $this->namedCollection( 'migrations' ) , $this->namedCollection( 'ghost' ) ] ) ;
        $db->method( 'listViews'   )->willReturn( [ [ 'name' => 'placesView' ] ] ) ;
        $db->method( 'collection'  )->willReturnCallback( fn( string $name ) => $name === 'migrations' ? $migrations : $ghost ) ;

        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $host->fakeDatabase = $db ;

        $input = $this->input( [ '--' . ArangoCommandOption::PRUNE => true ] , interactive : true ) ;
        $input->setStream( $this->stream( "collection : ghost\n" ) ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $input , $output ) ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( '✓ collection : ghost — dropped' , $output->fetch() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testPruneWarnsWhenNotInteractive() :void
    {
        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $host->fakeDatabase = $this->databaseWithOrphans() ;
        $output = new BufferedOutput() ;

        $host->run( $this->input( [ '--' . ArangoCommandOption::PRUNE => true ] ) , $output ) ;

        $this->assertStringContainsString( 'interactive only' , $output->fetch() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws Exception
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testPruneDropsTheSelectedOrphan() :void
    {
        $ghost = $this->createMock( Collection::class ) ;
        $ghost->expects( $this->once() )->method( 'drop' ) ;

        $view = $this->createMock( View::class ) ;
        $view->expects( $this->never() )->method( 'drop' ) ;

        $db = $this->databaseWithOrphans() ;
        $db->method( 'collection' )->willReturn( $ghost ) ;
        $db->method( 'view' )->willReturn( $view ) ;

        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $host->fakeDatabase = $db ;

        $input = $this->input( [ '--' . ArangoCommandOption::PRUNE => true ] , interactive : true ) ;
        $input->setStream( $this->stream( "collection : ghost\n" ) ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $input , $output ) ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( '✓ collection : ghost — dropped' , $output->fetch() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testPruneExitThrowsTheExitException() :void
    {
        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $host->fakeDatabase = $this->databaseWithOrphans() ;

        $input = $this->input( [ '--' . ArangoCommandOption::PRUNE => true ] , interactive : true ) ;
        $input->setStream( $this->stream( $host->exit . "\n" ) ) ;

        $this->expectException( ExitException::class ) ;

        $host->run( $input , new BufferedOutput() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws Exception
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testDoctorRendersAnUnreachableModelAndFails() :void
    {
        $facade = $this->createMock( ArangoDB::class ) ;
        $facade->method( 'collectionDiff' )->willReturn( new DiffReport( 'places' , DiffStatus::UNREACHABLE , [ 'boom' ] , kind : DiffKind::COLLECTION ) ) ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $model = new Documents( $container , [ Arango::DATABASE => $facade , AQL::COLLECTION => 'places' , AQL::LAZY => false ] ) ;

        $host = $this->host( [ 'models.places' => $model ] ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::FAILURE , $code ) ;
        $this->assertStringContainsString( '! places [collection] — unreachable' , $text ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws Exception
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testOrphansAreSkippedWhenTheListingFails() :void
    {
        $db = $this->createMock( Database::class ) ;
        $db->method( 'collections' )->willThrowException( new ArangoException( 'boom' ) ) ;

        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $host->fakeDatabase = $db ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( '0 orphan(s)' , $output->fetch() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testPruneStopsWhenTheHttpClientVanishes() :void
    {
        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $host->fakeDatabase = $this->databaseWithOrphans() ;
        $host->returnNullDatabaseAfterFirst = true ;

        $input = $this->input( [ '--' . ArangoCommandOption::PRUNE => true ] , interactive : true ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $input , $output ) ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringNotContainsString( 'dropped' , $output->fetch() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws Exception
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testPruneDropsTheSelectedView() :void
    {
        $view = $this->createMock( View::class ) ;
        $view->expects( $this->once() )->method( 'drop' ) ;

        $db = $this->databaseWithOrphans() ;
        $db->method( 'view' )->willReturn( $view ) ;

        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $host->fakeDatabase = $db ;

        $input = $this->input( [ '--' . ArangoCommandOption::PRUNE => true ] , interactive : true ) ;
        $input->setStream( $this->stream( "view : legacyView\n" ) ) ;
        $output = new BufferedOutput() ;

        $host->run( $input , $output ) ;

        $this->assertStringContainsString( '✓ view : legacyView — dropped' , $output->fetch() ) ;
    }

    /**
     * @return void
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws Exception
     * @throws ExitException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function testPruneReportsADropFailure() :void
    {
        $ghost = $this->createMock( Collection::class ) ;
        $ghost->method( 'drop' )->willThrowException( new ArangoException( 'locked' ) ) ;

        $db = $this->databaseWithOrphans() ;
        $db->method( 'collection' )->willReturn( $ghost ) ;

        $host = $this->host( [ 'models.places' => $this->model( $this->healthyFacade() ) ] ) ;
        $host->fakeDatabase = $db ;

        $input = $this->input( [ '--' . ArangoCommandOption::PRUNE => true ] , interactive : true ) ;
        $input->setStream( $this->stream( "collection : ghost\n" ) ) ;
        $output = new BufferedOutput() ;

        $host->run( $input , $output ) ;

        $this->assertStringContainsString( '✗ collection : ghost — locked' , $output->fetch() ) ;
    }

    /** An in-memory stream feeding the interactive question helper. */
    private function stream( string $answer )
    {
        $stream = fopen( 'php://memory' , 'r+' ) ;
        fwrite( $stream , $answer ) ;
        rewind( $stream ) ;
        return $stream ;
    }

    // ---- collection-index registry ------------------------------------------

    /** A collection→indexes registry entry (content irrelevant — the façade double answers). */
    private function registry() :array
    {
        return [ 'places' => [ [ 'type' => 'persistent' , 'name' => 'harvest' , 'fields' => [ 'id' , 'additionalType' ] , 'unique' => false ] ] ] ;
    }

    /** A façade double answering the registry index reports (diff and sync alike). */
    private function registryFacade( DiffReport $report ) :ArangoDB
    {
        $facade = $this->createMock( ArangoDB::class ) ;
        $facade->method( 'indexesDiff' )->willReturn( $report ) ;
        $facade->method( 'indexesSync' )->willReturn( $report ) ;
        return $facade ;
    }

    /**
     * The registry is reconciled even with no model configured — the guard
     * accepts a registry-only run.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testDoctorReconcilesTheCollectionIndexRegistryWithoutAnyModel() :void
    {
        $host = new ArangoDoctorActionHost() ;
        $host->collectionIndexes = $this->registry() ;
        $host->fakeFacade = $this->registryFacade( new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::INDEXES ) ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( '✓ places [indexes] — in sync' , $text ) ;
        $this->assertStringContainsString( '0 model(s) — 1 in sync, 0 missing, 0 drifted, 0 invalid, 0 unreachable ; 0 orphan(s).' , $text ) ;
    }

    /**
     * A drifted registry index fails the report-mode run, exactly like a
     * model-declared one.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testDoctorFailsOnCollectionIndexRegistryDrift() :void
    {
        $host = new ArangoDoctorActionHost() ;
        $host->collectionIndexes = $this->registry() ;
        $host->fakeFacade = $this->registryFacade( new DiffReport( 'places' , DiffStatus::DRIFTED , [ 'harvest : missing on the server' ] , kind : DiffKind::INDEXES ) ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::FAILURE , $code ) ;
        $this->assertStringContainsString( '~ places [indexes] — drifted' , $text ) ;
        $this->assertStringContainsString( '· harvest : missing on the server' , $text ) ;
    }

    /**
     * `--apply` reconciles the registry through indexesSync(); an applied
     * report keeps the run healthy.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testDoctorAppliesTheCollectionIndexRegistry() :void
    {
        $host = new ArangoDoctorActionHost() ;
        $host->collectionIndexes = $this->registry() ;
        $host->fakeFacade = $this->registryFacade( new DiffReport( 'places' , DiffStatus::MISSING , [ 'harvest : missing on the server' ] , true , DiffKind::INDEXES ) ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input( [ '--' . ArangoCommandOption::APPLY => true ] ) , $output ) ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( 'places [indexes]' , $output->fetch() ) ;
    }

    /**
     * A report of two missing indexes, one created and one refused.
     */
    private function partlyRepaired() :DiffReport
    {
        return new DiffReport
        (
            name      : 'places' ,
            status    : DiffStatus::MISSING ,
            changes   : [ 'byName : missing on the server' , 'harvest : missing on the server' ] ,
            applied   : true ,
            kind      : DiffKind::INDEXES ,
            repaired  : [ 'byName : created' ] ,
            remaining : [ 'harvest : missing on the server — not created : unique constraint violated' ]
        ) ;
    }

    /**
     * One index created and one refused : the run fails, names both and gives
     * the reason.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testApplyFailsWhenOnlyAPartIsRepaired() :void
    {
        $host = new ArangoDoctorActionHost() ;
        $host->collectionIndexes = $this->registry() ;
        $host->fakeFacade = $this->registryFacade( $this->partlyRepaired() ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input( [ '--' . ArangoCommandOption::APPLY => true ] ) , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::FAILURE , $code ) ;
        $this->assertStringContainsString( '✗ places [indexes] — partly repaired : 1 done, 1 left' , $text ) ;
        $this->assertStringContainsString( '✓ byName : created' , $text ) ;
        $this->assertStringContainsString( '✗ harvest : missing on the server — not created : unique constraint violated' , $text ) ;
        $this->assertStringNotContainsString( '— created' , $text ) ;
    }

    /**
     * Nothing could be repaired : the reason takes the place of the difference.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testApplyGivesTheReasonWhenNothingIsRepaired() :void
    {
        $report = new DiffReport
        (
            name      : 'places' ,
            status    : DiffStatus::MISSING ,
            changes   : [ 'harvest : missing on the server' ] ,
            kind      : DiffKind::INDEXES ,
            remaining : [ 'harvest : missing on the server — not created : boom' ]
        ) ;

        $host = new ArangoDoctorActionHost() ;
        $host->collectionIndexes = $this->registry() ;
        $host->fakeFacade = $this->registryFacade( $report ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input( [ '--' . ArangoCommandOption::APPLY => true ] ) , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::FAILURE , $code ) ;
        $this->assertStringContainsString( '✗ places [indexes] — missing on the server (not repaired)' , $text ) ;
        $this->assertStringContainsString( '✗ harvest : missing on the server — not created : boom' , $text ) ;
        $this->assertStringNotContainsString( '· harvest' , $text ) ;
    }

    /**
     * The journal of a partial repair only names what was done.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testTheJournalOfAPartialRepairOnlyNamesWhatWasDone() :void
    {
        $saved = [] ;

        $collection = $this->createMock( Collection::class ) ;
        $collection->method( 'exists' )->willReturn( true ) ;
        $collection->method( 'insert' )->willReturnCallback( function( array|object $document ) use ( &$saved )
        {
            $saved[] = json_encode( $document , JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ;
            return new Document( [] ) ;
        } ) ;

        $db = $this->createMock( Database::class ) ;
        $db->method( 'collection' )->willReturn( $collection ) ;

        $host = new ArangoDoctorActionHost() ;
        $host->collectionIndexes = $this->registry() ;
        $host->fakeFacade   = $this->registryFacade( $this->partlyRepaired() ) ;
        $host->fakeDatabase = $db ;

        $host->run( $this->input( [ '--' . ArangoCommandOption::APPLY => true ] ) , new BufferedOutput() ) ;

        $this->assertCount( 1 , $saved ) ;
        $this->assertStringContainsString   ( 'byName : created' , $saved[ 0 ] ) ;
        $this->assertStringNotContainsString( 'harvest'          , $saved[ 0 ] ) ;
    }

    /**
     * A collection covered by the registry is added to the declared set, so it
     * is never reported as an orphan.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testRegistryCollectionIsNeverAnOrphan() :void
    {
        $db = $this->createMock( Database::class ) ;
        $db->method( 'collections' )->willReturn( [ $this->namedCollection( 'places' ) , $this->namedCollection( 'ghost' ) ] ) ;
        $db->method( 'listViews'   )->willReturn( [] ) ;

        $host = new ArangoDoctorActionHost() ;
        $host->collectionIndexes = $this->registry() ;
        $host->fakeFacade   = $this->registryFacade( new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::INDEXES ) ) ;
        $host->fakeDatabase = $db ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( '· collection : ghost' , $text ) ;
        $this->assertStringNotContainsString( 'collection : places' , $text ) ;
        $this->assertStringContainsString( '1 orphan(s)' , $text ) ;
    }

    /**
     * A single IndexOptions value (not wrapped in a list) is normalized to a
     * one-element list and reconciled all the same.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testRegistryAcceptsASingleIndexOptionsValue() :void
    {
        $host = new ArangoDoctorActionHost() ;
        $host->collectionIndexes =
        [
            'places' => new PersistentIndexOptions([ IndexOptions::NAME => 'id' , IndexOptions::FIELDS => [ 'id' ] , IndexOptions::UNIQUE => true ]) ,
        ] ;
        $host->fakeFacade = $this->registryFacade( new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::INDEXES ) ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( '✓ places [indexes] — in sync' , $output->fetch() ) ;
    }

    /**
     * A registry entry with an empty index list is skipped silently — no
     * report is rendered and the collection is not even reconciled.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testRegistrySkipsAnEmptyIndexList() :void
    {
        $host = new ArangoDoctorActionHost() ;
        $host->collectionIndexes = [ 'places' => [] ] ;
        $host->fakeFacade = $this->registryFacade( new DiffReport( 'places' , DiffStatus::IN_SYNC , kind : DiffKind::INDEXES ) ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringNotContainsString( 'places [indexes]' , $text ) ;
        $this->assertStringContainsString( '0 model(s) — 0 in sync, 0 missing, 0 drifted, 0 invalid, 0 unreachable ; 0 orphan(s).' , $text ) ;
    }

    /**
     * When no database is available, each registry collection yields an
     * UNREACHABLE report and the run fails.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testRegistryReportsUnreachableWithoutAFacade() :void
    {
        $host = new ArangoDoctorActionHost() ;
        $host->collectionIndexes = $this->registry() ;
        $host->fakeFacade = null ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::FAILURE , $code ) ;
        $this->assertStringContainsString( '! places [indexes] — unreachable' , $text ) ;
        $this->assertStringContainsString( '· no database available' , $text ) ;
    }

    // ---- custom-analyzer registry (Lot A5) ----------------------------------

    /** A declared analyzer (content irrelevant — the façade double answers). */
    private function analyzerDefinition( string $name = 'az' ) :AnalyzerDefinition
    {
        return new AnalyzerDefinition( $name , new TextAnalyzer( locale: 'en' , stemming: true ) , [] ) ;
    }

    /** A façade double answering the analyzer reports (diff and non-forced sync alike). */
    private function analyzerFacade( DiffReport $report ) :ArangoDB
    {
        $facade = $this->createMock( ArangoDB::class ) ;
        $facade->method( 'analyzerDiff' )->willReturn( $report ) ;
        $facade->method( 'analyzerSync' )->willReturn( $report ) ;
        return $facade ;
    }

    /**
     * The analyzer registry is reconciled even with no model nor index registry
     * configured — the guard accepts an analyzer-only run.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testDoctorReconcilesTheAnalyzerRegistryWithoutAnyModel() :void
    {
        $host = new ArangoDoctorActionHost() ;
        $host->analyzers  = [ $this->analyzerDefinition() ] ;
        $host->fakeFacade = $this->analyzerFacade( new DiffReport( 'az' , DiffStatus::IN_SYNC , kind : DiffKind::ANALYZER ) ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( '✓ az [analyzer] — in sync' , $text ) ;
        $this->assertStringContainsString( '0 model(s) — 1 in sync, 0 missing, 0 drifted, 0 invalid, 0 unreachable ; 0 orphan(s).' , $text ) ;
    }

    /**
     * A drifted analyzer fails the report-mode run and points to the dedicated
     * `arango:analyzers` action (the doctor never repairs it).
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testDoctorFailsOnAnalyzerDriftAndPointsToTheDedicatedAction() :void
    {
        $host = new ArangoDoctorActionHost() ;
        $host->analyzers  = [ $this->analyzerDefinition() ] ;
        $host->fakeFacade = $this->analyzerFacade( new DiffReport( 'az' , DiffStatus::DRIFTED , [ 'az : drop + recreate required (an analyzer is immutable)' ] , kind : DiffKind::ANALYZER ) ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::FAILURE , $code ) ;
        $this->assertStringContainsString( '~ az [analyzer] — drifted' , $text ) ;
        $this->assertStringContainsString( 'arango:analyzers --fix' , $text ) ;
    }

    /**
     * `--apply` creates the missing analyzer through analyzerSync(); an applied
     * report keeps the run healthy.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testDoctorCreatesMissingAnalyzerUnderApply() :void
    {
        $host = new ArangoDoctorActionHost() ;
        $host->analyzers  = [ $this->analyzerDefinition() ] ;
        $host->fakeFacade = $this->analyzerFacade( new DiffReport( 'az' , DiffStatus::MISSING , [] , true , DiffKind::ANALYZER ) ) ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input( [ '--' . ArangoCommandOption::APPLY => true ] ) , $output ) ;

        $this->assertSame( ExitCode::SUCCESS , $code ) ;
        $this->assertStringContainsString( 'az [analyzer] — created' , $output->fetch() ) ;
    }

    /**
     * Even with `--apply --force`, the doctor never force-repairs a drifted
     * analyzer — `--force` is not forwarded to analyzerSync(), so the drift
     * survives and the run fails.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testDoctorNeverForceRepairsADriftedAnalyzer() :void
    {
        $captured = null ;

        $facade = $this->createMock( ArangoDB::class ) ;
        $facade->method( 'analyzerSync' )->willReturnCallback(
            function( AnalyzerDefinition $definition , bool $force = false ) use ( &$captured ) : DiffReport
            {
                $captured = $force ;
                return new DiffReport( 'az' , DiffStatus::DRIFTED , [ 'az : drop + recreate required (an analyzer is immutable)' ] , false , DiffKind::ANALYZER ) ;
            } ) ;

        $host = new ArangoDoctorActionHost() ;
        $host->analyzers  = [ $this->analyzerDefinition() ] ;
        $host->fakeFacade = $facade ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input( [ '--' . ArangoCommandOption::APPLY => true , '--' . ArangoCommandOption::FORCE => true ] ) , $output ) ;

        $this->assertSame( ExitCode::FAILURE , $code ) ;
        $this->assertFalse( $captured , 'The doctor must never forward --force to analyzerSync().' ) ;
        $this->assertStringContainsString( '~ az [analyzer] — drifted (not repaired)' , $output->fetch() ) ;
    }

    /**
     * Without a façade, each declared analyzer yields an UNREACHABLE report and
     * the run fails.
     *
     * @return void
     * @throws ExitException
     * @throws ReflectionException
     */
    public function testDoctorAnalyzerUnreachableWithoutFacade() :void
    {
        $host = new ArangoDoctorActionHost() ;
        $host->analyzers  = [ $this->analyzerDefinition() ] ;
        $host->fakeFacade = null ;
        $output = new BufferedOutput() ;

        $code = $host->run( $this->input() , $output ) ;
        $text = $output->fetch() ;

        $this->assertSame( ExitCode::FAILURE , $code ) ;
        $this->assertStringContainsString( '! az [analyzer] — unreachable' , $text ) ;
        $this->assertStringContainsString( '· no database available' , $text ) ;
    }
}
