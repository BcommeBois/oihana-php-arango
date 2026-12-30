<?php

namespace tests\oihana\arango\integration ;

use DI\Container ;

use PHPUnit\Framework\Attributes\Group ;
use Psr\Log\LoggerInterface ;
use Psr\Log\NullLogger ;
use Throwable ;

use oihana\arango\clients\analyzer\enums\AnalyzerFeature ;
use oihana\arango\clients\analyzer\TextAnalyzer ;
use oihana\arango\clients\Database ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\db\ArangoDB ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\enums\ArangoConfig ;
use oihana\arango\db\enums\DiffStatus ;
use oihana\arango\db\enums\Logic ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\Search ;

use function oihana\init\initConfig ;

/**
 * Live validation of `Search::FUZZY_ANALYZER` : a mistyped word is compared with the whole words, a word written right is still
 * found by its stem.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class FuzzyAnalyzerSearchIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_fuzzy_it' ;

    private const string COLLECTION = 'notes' ;

    /**
     * The Analyzer that keeps the words whole.
     */
    private const string WORDS = 'it_words' ;

    private const array NOTES =
    [
        'quote'  => [ 'text' => 'Le devis part demain' ] ,
        'visit'  => [ 'text' => 'La date de la visite' ] ,
        'shop'   => [ 'text' => 'Un atelier à Rodez'   ] ,
        'basket' => [ 'text' => 'Deux paniers en bois' ] ,
    ] ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $collection = $db->collection( self::COLLECTION ) ;
        $collection->create() ;

        foreach ( self::NOTES as $key => $note )
        {
            $collection->insert( [ '_key' => $key , ...$note ] ) ;
        }

        $db->analyzer( self::WORDS )->create
        (
            new TextAnalyzer( locale : 'fr' , case : 'lower' , accent : false , stemming : false , stopwords : [] ) ,
            [ AnalyzerFeature::FREQUENCY , AnalyzerFeature::NORM , AnalyzerFeature::POSITION ]
        ) ;
    }

    /**
     * A model searched through a View of its own, indexed.
     *
     * @param string $view    The name of the View.
     * @param array  $options Extra keys of the `AQL::VIEW` block.
     *
     * @return Documents
     *
     * @throws Throwable
     */
    private function model( string $view , array $options = [] ) :Documents
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $model = new Documents( $container ,
        [
            Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ,
            AQL::COLLECTION  => self::COLLECTION ,
            AQL::VIEW        =>
            [
                Search::NAME      => $view ,
                Search::ANALYZER  => 'text_fr' ,
                Search::OPERATOR  => Logic::AND ,
                Search::FUZZY     => 1 ,
                Search::FUZZY_MIN => 5 ,
                Search::FIELDS    => [ 'text' => 1 ] ,
                ...$options ,
            ] ,
        ]) ;

        $ready = 'FOR d IN ' . $view . ' SEARCH true OPTIONS { waitForSync : true } COLLECT WITH COUNT INTO total RETURN total' ;

        $this->assertSame( [ count( self::NOTES ) ] , iterator_to_array( self::$db->query( $ready ) , false ) ) ;

        return $model ;
    }

    /**
     * The keys of the notes a search finds.
     *
     * @param Documents $model  The model.
     * @param string    $search The text searched.
     *
     * @return list<string>
     *
     * @throws Throwable
     */
    private function keys( Documents $model , string $search ) :array
    {
        $keys = array_column( $model->list( [ Arango::SEARCH => $search ] ) , '_key' ) ;

        sort( $keys ) ;

        return $keys ;
    }

    /**
     * Compared by their stems, « devis » is `dev`, one edit away from « de » ; and « ateleir » is far from the stem of « atelier ».
     *
     * @throws Throwable
     */
    public function testTheStemsFindTooMuchAndTooLittle() :void
    {
        $model = $this->model( 'stemsView' ) ;

        $this->assertSame( [ 'quote' , 'visit' ] , $this->keys( $model , 'devis'   ) ) ;
        $this->assertSame( []                    , $this->keys( $model , 'ateleir' ) ) ;
    }

    /**
     * @throws Throwable
     */
    public function testTheWholeWordsFindWhatWasMeant() :void
    {
        $model = $this->model( 'wordsView' , [ Search::FUZZY_ANALYZER => self::WORDS ] ) ;

        $this->assertSame( [ 'quote'  ] , $this->keys( $model , 'devis'          ) ) ;
        $this->assertSame( [ 'quote'  ] , $this->keys( $model , 'devsi'          ) ) ;
        $this->assertSame( [ 'shop'   ] , $this->keys( $model , 'ateleir'        ) ) ;
        $this->assertSame( [ 'shop'   ] , $this->keys( $model , 'ATELEIR rodez'  ) ) ;
        $this->assertSame( [ 'basket' ] , $this->keys( $model , 'panier'         ) ) ; // written right : by its stem
        $this->assertSame( []           , $this->keys( $model , 'ateleir panier' ) ) ;
    }

    /**
     * The words may be in different fields, and the View stores what the declaration asks.
     *
     * @throws Throwable
     */
    public function testItGoesWithAcrossAndExact() :void
    {
        $model = $this->model( 'acrossView' ,
        [
            Search::ACROSS         => true ,
            Search::FIELDS         => [ 'text' => [ Search::EXACT => self::WORDS ] , '_key' => [ Search::FUZZY => 0 ] ] ,
            Search::FUZZY_ANALYZER => self::WORDS ,
        ]) ;

        $this->assertSame( [ 'shop' ] , $this->keys( $model , 'ateleir shop' ) ) ;
        $this->assertSame( DiffStatus::IN_SYNC , $model->viewDiff()->status ) ;
    }
}
