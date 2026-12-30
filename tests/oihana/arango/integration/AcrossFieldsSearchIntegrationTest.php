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
 * Live validation of `Search::ACROSS` : the words of a term are found in different fields, all of them are
 * required, and the documents found without the option are still there.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class AcrossFieldsSearchIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_across_it' ;

    private const string COLLECTION = 'shops' ;

    private const string VIEW = 'shopsView' ;

    /**
     * The Analyzer that keeps the words whole.
     */
    private const string WORDS = 'it_words' ;

    private const array SHOPS =
    [
        'a' => [ 'name' => 'Menuiserie Durand'  , 'city' => 'Rodez' , 'zip' => '12000' , 'note' => 'fragile' ] ,
        'b' => [ 'name' => 'Durand Rodez Bois'  , 'city' => 'Albi'  , 'zip' => '81000' , 'note' => 'urgent'  ] ,
        'c' => [ 'name' => 'Charpentes Lebrun'  , 'city' => 'Rodez' , 'zip' => '12000' , 'note' => 'urgent'  ] ,
        'd' => [ 'name' => 'Parquets Martin'    , 'city' => 'Lyon'  , 'zip' => '69001' , 'note' => ''        ] ,
        'e' => [ 'name' => 'Parquets Martinez'  , 'city' => 'Lyon'  , 'zip' => '69002' , 'note' => ''        ] ,
        'f' => [ 'name' => "Portes d'Ana"       , 'city' => 'Paris' , 'zip' => '75001' , 'note' => ''        ] ,
        'g' => [ 'name' => 'Portes d’Ana'       , 'city' => 'Nice'  , 'zip' => '06000' , 'note' => ''        ] ,
    ] ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $collection = $db->collection( self::COLLECTION ) ;
        $collection->create() ;

        foreach ( self::SHOPS as $key => $shop )
        {
            $collection->insert( [ '_key' => $key , ...$shop ] ) ;
        }

        $db->analyzer( self::WORDS )->create
        (
            new TextAnalyzer( locale : 'fr' , case : 'lower' , accent : false , stemming : false , stopwords : [] ) ,
            [ AnalyzerFeature::FREQUENCY , AnalyzerFeature::NORM , AnalyzerFeature::POSITION ]
        ) ;
    }

    /**
     * An {@see ArangoDB} façade wired to the disposable database.
     *
     * @throws TomlError
     * @throws Throwable
     */
    private function arango() :ArangoDB
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        return new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;
    }

    /**
     * A model searched through the one View of the test, indexed. Only the query changes from one model to another.
     *
     * @param array $options Extra keys of the `AQL::VIEW` block.
     *
     * @return Documents
     *
     * @throws Throwable
     */
    private function model( array $options = [] ) :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $model = new Documents( $container ,
        [
            Arango::DATABASE => $this->arango() ,
            AQL::COLLECTION  => self::COLLECTION ,
            AQL::VIEW        =>
            [
                Search::NAME      => self::VIEW ,
                Search::ANALYZER  => 'text_fr' ,
                Search::OPERATOR  => Logic::AND ,
                Search::FUZZY     => 1 ,
                Search::FUZZY_MIN => 5 ,
                Search::FIELDS    =>
                [
                    'name' => [ Search::BOOST => 3 , Search::EXACT => self::WORDS ] ,
                    'city' => 2 ,
                    'zip'  => [ Search::FUZZY => 0 ] ,
                    'note' => [ Search::REQUIRES => 'shops:note' ] ,
                ] ,
                ...$options ,
            ] ,
        ]) ;

        for ( $attempt = 0 ; $attempt < 150 ; $attempt++ )
        {
            $rows = iterator_to_array( self::$db->query( 'FOR d IN ' . self::VIEW . ' COLLECT WITH COUNT INTO total RETURN total' ) , false ) ;

            if ( ( $rows[ 0 ] ?? 0 ) === count( self::SHOPS ) )
            {
                return $model ;
            }

            usleep( 100_000 ) ;
        }

        throw new ArangoException( 'The view never reached ' . count( self::SHOPS ) . ' indexed documents.' ) ;
    }

    /**
     * The keys found by a search, in the order of the answer.
     *
     * @param Documents $model  The model.
     * @param string    $search The text of the search.
     * @param array     $init   Extra keys of the request.
     *
     * @return array<int,string>
     *
     * @throws Throwable
     */
    private function keys( Documents $model , string $search , array $init = [] ) :array
    {
        return array_map( static fn( array|object $row ) :string => ( (object) $row )->_key , $model->list( [ Arango::SEARCH => $search , ...$init ] ) ) ;
    }

    /**
     * The two signs of the apostrophe find the same shops, in the same order. The word is too short for a typo to be
     * forgiven, which would hide the defect.
     *
     * @throws Throwable
     */
    public function testBothSignsOfTheApostropheFindTheSame() :void
    {
        $model    = $this->model( [ Search::ACROSS => true ] ) ;
        $straight = $this->keys( $model , "d'Ana" ) ;

        $this->assertEqualsCanonicalizing( [ 'f' , 'g' ] , $straight ) ;

        $this->assertSame( $straight , $this->keys( $model , 'd’Ana'       ) ) ;
        $this->assertSame( [ 'f' ]   , $this->keys( $model , 'd’Ana paris' ) ) ; // the name and the city
        $this->assertSame( [ 'g' ]   , $this->keys( $model , "d'Ana nice"  ) ) ;
    }

    /**
     * The defect, then its correction : « Menuiserie Durand » in Rodez is found, after the shop that has both words
     * in its name, and the shop that only is in Rodez is not.
     *
     * @throws Throwable
     */
    public function testTheWordsAreFoundInDifferentFields() :void
    {
        $this->assertSame( [ 'b' ]       , $this->keys( $this->model() , 'durand rodez' ) ) ;
        $this->assertSame( [ 'b' , 'a' ] , $this->keys( $this->model( [ Search::ACROSS => true ] ) , 'durand rodez' ) ) ;
        $this->assertSame( [ 'b' , 'a' ] , $this->keys( $this->model( [ Search::ACROSS => true ] ) , 'rodez durand' ) ) ;
    }

    /**
     * @throws Throwable
     */
    public function testEveryWordIsRequired() :void
    {
        $model = $this->model( [ Search::ACROSS => true ] ) ;

        $this->assertSame( [ 'a' ] , $this->keys( $model , 'menuiserie durand rodez 12000' ) ) ;
        $this->assertSame( []      , $this->keys( $model , 'durand rodez lyon' ) ) ;
        $this->assertSame( []      , $this->keys( $model , 'durand 12001' ) ) ;
    }

    /**
     * Fewer words are enough when the request says so. The shops that hold more of them come first, the count follows, and
     * a typo is still forgiven.
     *
     * @throws Throwable
     */
    public function testFewerWordsAreEnoughWhenTheRequestSaysSo() :void
    {
        $model = $this->model( [ Search::ACROSS => true ] ) ;
        $two   = [ Arango::SEARCH_WORDS => 2 ] ;
        $one   = [ Arango::SEARCH_WORDS => 1 ] ;

        $this->assertSame( []                  , $this->keys( $model , 'durand rodez inconnu' ) ) ;
        $this->assertSame( [ 'b' , 'a' ]       , $this->keys( $model , 'durand rodez inconnu' , $two ) ) ;
        $this->assertSame( [ 'b' , 'a' , 'c' ] , $this->keys( $model , 'durand rodez inconnu' , $one ) ) ;
        $this->assertSame( [ 'a' ]             , $this->keys( $model , 'menuiserie durnd inconnu' , $two ) ) ;
        $this->assertSame( []                  , $this->keys( $model , 'nulle part' , $one ) ) ;

        $this->assertSame( 2 , $model->count( [ Arango::SEARCH => 'durand rodez inconnu' , ...$two ] ) ) ;
    }

    /**
     * A field that is locked never counts among the words that are found.
     *
     * @throws Throwable
     */
    public function testALockedFieldDoesNotCountAsAWord() :void
    {
        $model = $this->model( [ Search::ACROSS => true ] ) ;
        $two   = [ Arango::SEARCH_WORDS => 2 ] ;

        $this->assertSame( [ 'a' ] , $this->keys( $model , 'durand fragile inconnu' , [ ...$two , Arango::AUTHORIZER => static fn() :bool => true  ] ) ) ;
        $this->assertSame( []      , $this->keys( $model , 'durand fragile inconnu' , [ ...$two , Arango::AUTHORIZER => static fn() :bool => false ] ) ) ;
    }

    /**
     * A comma separates two searches : « durand lyon » finds nothing, and « rodez » does not complete it.
     *
     * @throws Throwable
     */
    public function testTwoTermsStaySeparate() :void
    {
        $model = $this->model( [ Search::ACROSS => true ] ) ;

        $this->assertSame( [] , $this->keys( $model , 'durand lyon,lebrun albi' ) ) ;

        $found = $this->keys( $model , 'durand 12000,martinez lyon' ) ;
        sort( $found ) ;

        $this->assertSame( [ 'a' , 'd' , 'e' ] , $found ) ; // « martin » and « martinez » share their stem
    }

    /**
     * The tolerance is granted word by word, and never to a number.
     *
     * @throws Throwable
     */
    public function testATypoIsToleratedInOneWord() :void
    {
        $model = $this->model( [ Search::ACROSS => true ] ) ;

        $this->assertSame( [ 'a' ] , $this->keys( $model , 'durnd 12000' ) ) ;
        $this->assertSame( []      , $this->keys( $model , 'durand 12002' ) ) ;
    }

    /**
     * « martin » and « martinez » share their stem : the word as it was typed comes first, with a city beside it too.
     *
     * @throws Throwable
     */
    public function testTheExactWordStillComesFirst() :void
    {
        $model = $this->model( [ Search::ACROSS => true ] ) ;

        $this->assertSame( [ 'e' , 'd' ] , $this->keys( $model , 'martinez lyon' ) ) ;
        $this->assertSame( [ 'd' , 'e' ] , $this->keys( $model , 'martin lyon'   ) ) ;
    }

    /**
     * A locked field never tells that it holds a word, even beside a word of a public one.
     *
     * @throws Throwable
     */
    public function testALockedFieldFindsNothing() :void
    {
        $model = $this->model( [ Search::ACROSS => true ] ) ;

        $this->assertSame( [ 'a' ] , $this->keys( $model , 'durand fragile' , [ Arango::AUTHORIZER => static fn() :bool => true  ] ) ) ;
        $this->assertSame( []      , $this->keys( $model , 'durand fragile' , [ Arango::AUTHORIZER => static fn() :bool => false ] ) ) ;
    }

    /**
     * A long text gets an answer : the number of combinations does not grow with the words.
     *
     * @throws Throwable
     */
    public function testALongTextIsAnswered() :void
    {
        $model = $this->model( [ Search::ACROSS => true ] ) ;

        $this->assertSame( []      , $this->keys( $model , implode( ' ' , array_map( static fn( int $n ) :string => 'mot' . chr( 97 + $n % 26 ) . $n , range( 1 , 40 ) ) ) ) ) ;
        $this->assertSame( [ 'a' ] , $this->keys( $model , trim( str_repeat( 'menuiserie rodez ' , 20 ) ) ) ) ;
    }

    /**
     * Only the query changes : the View needs no synchronization, and the count follows the list.
     *
     * @throws Throwable
     */
    public function testTheViewIsInSyncAndTheCountFollows() :void
    {
        $this->model() ;

        $model = $this->model( [ Search::ACROSS => true ] ) ;

        $this->assertSame( DiffStatus::IN_SYNC , $model->viewDiff()->status ) ;
        $this->assertSame( 2 , $model->count( [ Arango::SEARCH => 'durand rodez' ] ) ) ;
    }
}
