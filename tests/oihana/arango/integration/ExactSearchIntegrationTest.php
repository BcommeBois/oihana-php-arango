<?php

namespace tests\oihana\arango\integration;

use DI\Container;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use Devium\Toml\TomlError;

use oihana\arango\clients\analyzer\enums\AnalyzerFeature;
use oihana\arango\clients\analyzer\TextAnalyzer;
use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\DiffStatus;
use oihana\arango\db\enums\Logic;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Search;

use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of `Search::EXACT` : the documents that hold the word as it was typed come before the
 * ones that only share its stem, and the documents found stay the same.
 *
 * With `text_fr`, « martinez » and « martin » have the same stem, `martin`.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class ExactSearchIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_exact_it' ;

    private const string COLLECTION = 'exact' ;

    /**
     * The Analyzer that keeps the words whole.
     */
    private const string WORDS = 'it_words' ;

    /**
     * A stemming Analyzer that drops « de », which {@see WORDS} keeps.
     */
    private const string STOP = 'it_stop' ;

    private const array NAMES =
    [
        'Martin'         ,
        'Martin Paul'    ,
        'Martin Martin'  ,
        'Martinez'       ,
        'Martínez Paule' ,
        'Durand de Lyon' ,
    ] ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $collection = $db->collection( self::COLLECTION ) ;
        $collection->create() ;

        foreach ( self::NAMES as $name )
        {
            $collection->insert( [ 'name' => $name , 'contacts' => [ [ 'name' => 'Accueil' ] , [ 'name' => $name ] ] ] ) ;
        }

        $features = [ AnalyzerFeature::FREQUENCY , AnalyzerFeature::NORM , AnalyzerFeature::POSITION ] ;

        $db->analyzer( self::WORDS )->create( new TextAnalyzer( locale : 'fr' , case : 'lower' , accent : false , stemming : false , stopwords : [] ) , $features ) ;
        $db->analyzer( self::STOP  )->create( new TextAnalyzer( locale : 'fr' , case : 'lower' , accent : false , stemming : true  , stopwords : [ 'de' ] ) , $features ) ;
    }

    /**
     * An {@see ArangoDB} façade wired to the disposable database.
     *
     * @throws TomlError
     * @throws Throwable
     */
    private function arango() :ArangoDB
    {
        $configDir = dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ;
        $config    = initConfig( basePath: $configDir ) ;
        $arango    = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        return new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;
    }

    /**
     * A Documents model wired to the disposable database with a given
     * `AQL::VIEW`. Lazy mode is ON so the construction provisions the View.
     *
     * @throws Throwable
     */
    private function model( array $view ) :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container ,
        [
            Arango::DATABASE => $this->arango() ,
            AQL::COLLECTION  => self::COLLECTION ,
            AQL::VIEW        => $view ,
        ]) ;
    }

    /**
     * @throws ArangoException
     */
    private function waitForIndexing( int $expected , string $view ) :void
    {
        for ( $attempt = 0 ; $attempt < 150 ; $attempt++ )
        {
            $rows = iterator_to_array
            (
                self::$db->query( 'FOR d IN ' . $view . ' COLLECT WITH COUNT INTO total RETURN total' ) ,
                false
            ) ;

            if ( ( $rows[0] ?? 0 ) === $expected )
            {
                return ;
            }

            usleep( 100_000 ) ;
        }

        throw new ArangoException( 'The view never reached ' . $expected . ' indexed documents.' ) ;
    }

    /**
     * A searched model, its View indexed.
     *
     * @param string $view    The name of the View.
     * @param array  $field   The options of the field.
     * @param array  $options Extra keys of the `AQL::VIEW` block.
     * @param string $path    The searched field.
     *
     * @return Documents
     *
     * @throws Throwable
     */
    private function searched( string $view , array $field , array $options = [] , string $path = 'name' ) :Documents
    {
        $model = $this->model(
        [
            Search::NAME     => $view ,
            Search::ANALYZER => 'text_fr' ,
            Search::FIELDS   => [ $path => $field ] ,
            ...$options ,
        ]) ;

        $this->waitForIndexing( count( self::NAMES ) , $view ) ;

        return $model ;
    }

    /**
     * The names found by a search, in the order of the answer.
     *
     * @param Documents $model  The model.
     * @param string    $search The text of the search.
     *
     * @return array<int,string>
     *
     * @throws Throwable
     */
    private function names( Documents $model , string $search ) :array
    {
        return array_map( static fn( array|object $row ) :string => ( (object) $row )->name , $model->list( [ Arango::SEARCH => $search ] ) ) ;
    }

    /**
     * @param array<int,string> $names
     *
     * @return array<int,string>
     */
    private function sorted( array $names ) :array
    {
        sort( $names ) ;

        return $names ;
    }

    /**
     * The defect, then its correction, on the same five documents.
     *
     * @throws Throwable
     */
    public function testTheWordAsTypedComesFirstAndTheDocumentsStayTheSame() :void
    {
        $before = $this->names( $this->searched( 'exactOff' , [] ) , 'martinez' ) ;
        $after  = $this->names( $this->searched( 'exactOn'  , [ Search::EXACT => self::WORDS ] ) , 'martinez' ) ;

        $this->assertNotSame( [ 'Martinez' , 'Martínez Paule' ] , $this->sorted( array_slice( $before , 0 , 2 ) ) ) ;

        $this->assertSame( [ 'Martinez' , 'Martínez Paule' ] , $this->sorted( array_slice( $after , 0 , 2 ) ) ) ;
        $this->assertSame( $this->sorted( $before ) , $this->sorted( $after ) ) ;
        $this->assertCount( 5 , $after ) ;
    }

    /**
     * @throws Throwable
     */
    public function testTheCapitalsAndTheAccentsAreIgnored() :void
    {
        $model = $this->searched( 'exactFold' , [ Search::EXACT => self::WORDS ] ) ;

        foreach ( [ 'MARTINEZ' , 'Martínez' ] as $search )
        {
            $this->assertSame( [ 'Martinez' , 'Martínez Paule' ] , $this->sorted( array_slice( $this->names( $model , $search ) , 0 , 2 ) ) , $search ) ;
        }

        $this->assertStringStartsNotWith( 'Martinez' , $this->names( $model , 'martin' )[ 0 ] ) ;
        $this->assertStringStartsNotWith( 'Martínez' , $this->names( $model , 'martin' )[ 0 ] ) ;
    }

    /**
     * Two words, all asked for : « paul » also finds « Paule », and the bonus ranks without bringing anyone.
     *
     * @throws Throwable
     */
    public function testEachExactWordAddsToTheScore() :void
    {
        $options = [ Search::OPERATOR => Logic::AND ] ;
        $before  = $this->names( $this->searched( 'exactAndOff' , [] , $options ) , 'martinez paule' ) ;
        $after   = $this->names( $this->searched( 'exactAndOn'  , [ Search::EXACT => self::WORDS ] , $options ) , 'martinez paule' ) ;

        $this->assertSame( [ 'Martin Paul' , 'Martínez Paule' ] , $this->sorted( $before ) ) ;
        $this->assertSame( [ 'Martínez Paule' , 'Martin Paul' ] , $after ) ;
    }

    /**
     * The phrase bonus compares the stems, and also goes to « Martin » : the exact word still comes first.
     *
     * @throws Throwable
     */
    public function testThePhraseBonusDoesNotHideTheExactWord() :void
    {
        $model = $this->searched( 'exactPhrase' , [ Search::BOOST => 5 , Search::EXACT => self::WORDS ] , [ Search::PHRASE => true ] ) ;

        $this->assertSame( [ 'Martinez' , 'Martínez Paule' ] , $this->sorted( array_slice( $this->names( $model , 'martinez' ) , 0 , 2 ) ) ) ;
    }

    /**
     * @throws Throwable
     */
    public function testTheNamesOfAListAreRankedToo() :void
    {
        $model = $this->searched( 'exactList' , [ Search::EXACT => self::WORDS ] , path : 'contacts[*].name' ) ;

        $this->assertSame( [ 'Martinez' , 'Martínez Paule' ] , $this->sorted( array_slice( $this->names( $model , 'martinez' ) , 0 , 2 ) ) ) ;
    }

    /**
     * The Analyzer of the field drops « de », and the exact one keeps it : the bonus still brings no document.
     *
     * @throws Throwable
     */
    public function testAnAnalyzerThatKeepsMoreWordsBringsNoDocument() :void
    {
        $model = $this->searched( 'exactStop' , [ Search::ANALYZER => self::STOP , Search::EXACT => self::WORDS ] ) ;

        $this->assertSame( [] , $this->names( $model , 'de' ) ) ;
        $this->assertSame( [ 'Durand de Lyon' ] , $this->names( $model , 'lyon' ) ) ;
    }

    /**
     * @throws Throwable
     */
    public function testTheViewIsInSyncAndTheCountFollows() :void
    {
        $model = $this->searched( 'exactSync' , [ Search::EXACT => self::WORDS ] ) ;

        $this->assertSame( DiffStatus::IN_SYNC , $model->viewDiff()->status ) ;
        $this->assertSame( 5 , $model->count( [ Arango::SEARCH => 'martinez' ] ) ) ;
    }
}
