<?php

namespace tests\oihana\arango\integration;

use DI\Container;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use Devium\Toml\TomlError;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\Logic;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Search;

use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of the search of a model without a View : `Search::ACCENT` ignores the accents, `Search::ACROSS` finds
 * the words in different fields, and nothing found without them is lost.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class SimpleSearchIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_simple_search_it' ;

    private const string COLLECTION = 'entries' ;

    /**
     * The three options together : each word is required, in any field, whatever its accents.
     */
    private const array ALL =
    [
        Search::ACCENT   => false ,
        Search::ACROSS   => true ,
        Search::OPERATOR => Logic::AND ,
    ] ;

    private const array ENTRIES =
    [
        'oak'    => [ 'name' => 'Chêne massif rustique' , 'code' => 'C16:B-x_y' ] ,
        'beech'  => [ 'name' => 'Hêtre étuvé'           , 'code' => 'c++'       ] ,
        'pine'   => [ 'name' => 'Pin des Landes'        , 'code' => 120         ] ,
        'marie'  => [ 'name' => 'Dupont'                , 'first' => 'Marie'       , 'note' => 'fragile' ] ,
        'rene'   => [ 'name' => 'Lebœuf'                , 'first' => "Rene\u{301}" , 'code' => null ] ,
        'locked' => [ 'name' => null                    , 'note'  => 'Dupont'   ] ,
        'ivory'  => [ 'name' => "Bois d'ivoire"         , 'code'  => null       ] ,
        'trial'  => [ 'name' => 'Vente à l’essai'       , 'code'  => null       ] ,
    ] ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $collection = $db->collection( self::COLLECTION ) ;
        $collection->create() ;

        foreach ( self::ENTRIES as $key => $entry )
        {
            $collection->insert( [ '_key' => $key , ...$entry ] ) ;
        }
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
     * A model searched without a View. The note is locked.
     *
     * @param array $options The options of the search.
     *
     * @return Documents
     *
     * @throws Throwable
     */
    private function model( array $options = self::ALL ) :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container ,
        [
            Arango::DATABASE => $this->arango() ,
            AQL::COLLECTION  => self::COLLECTION ,
            AQL::SEARCHABLE  => [ 'name' , 'first' , 'code' , [ Search::KEY => 'note' , Search::REQUIRES => 'entries:note' ] ] ,
            ...$options ,
        ]) ;
    }

    /**
     * The keys found by a search, sorted : this search does not rank.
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
        $keys = array_map( static fn( array|object $row ) :string => ( (object) $row )->_key , $model->list( [ Arango::SEARCH => $search , ...$init ] ) ) ;

        sort( $keys ) ;

        return $keys ;
    }

    /**
     * The defects, then their correction.
     *
     * @throws Throwable
     */
    public function testTheAccentsTheOrderAndTheFieldsNoLongerMatter() :void
    {
        foreach
        ([
            'chene'          => [ 'oak'   ] , // no accent
            'rustique chene' => [ 'oak'   ] , // another order
            'marie dupont'   => [ 'marie' ] , // two fields
            'rené leboeuf'   => [ 'rene'  ] , // an accent stored apart, two letters for one
        ]
        as $search => $expected )
        {
            $this->assertSame( []        , $this->keys( $this->model( [] ) , $search ) , $search ) ;
            $this->assertSame( $expected , $this->keys( $this->model()     , $search ) , $search ) ;
        }

        $this->assertSame( [] , $this->keys( $this->model() , 'chene landes' ) ) ; // every word is required
    }

    /**
     * @throws Throwable
     */
    public function testEachOptionWorksAlone() :void
    {
        $this->assertSame( [ 'oak' ]   , $this->keys( $this->model( [ Search::ACCENT => false ] ) , 'chene massif' ) ) ;
        $this->assertSame( []          , $this->keys( $this->model( [ Search::ACCENT => false ] ) , 'massif chene' ) ) ;
        $this->assertSame( [ 'marie' ] , $this->keys( $this->model( [ Search::ACROSS => true , Search::OPERATOR => Logic::AND ] ) , 'marie dupont' ) ) ;
        $this->assertSame( []          , $this->keys( $this->model( [ Search::ACROSS => true , Search::OPERATOR => Logic::AND ] ) , 'chene massif' ) ) ;
    }

    /**
     * The two signs of the apostrophe find the same documents, with or without the options.
     *
     * @throws Throwable
     */
    public function testBothSignsOfTheApostropheFindTheSame() :void
    {
        foreach ( [ [] , self::ALL ] as $options )
        {
            $model = $this->model( $options ) ;

            $this->assertSame( [ 'ivory' ] , $this->keys( $model , "bois d'ivoire" ) ) ;
            $this->assertSame( [ 'ivory' ] , $this->keys( $model , 'bois d’ivoire' ) ) ;
            $this->assertSame( [ 'trial' ] , $this->keys( $model , "l'essai"       ) ) ;
            $this->assertSame( [ 'trial' ] , $this->keys( $model , 'l’essai'       ) ) ;
        }

        $this->assertSame( [] , $this->keys( $this->model() , 'chêne d’ivoire' ) ) ; // every word is still required
    }

    /**
     * What was found is still found : a part of a word, a code, a number, signs, two searches in one.
     *
     * @throws Throwable
     */
    public function testNothingIsLost() :void
    {
        foreach
        ([
            'Chêne massif'     => [ 'oak'            ] ,
            'RUST'             => [ 'oak'            ] ,
            'C16:B-x_y'        => [ 'oak'            ] ,
            'x_y'              => [ 'oak'            ] ,
            'c++'              => [ 'beech'          ] ,
            '120'              => [ 'pine'           ] ,
            'Hêtre,Pin'        => [ 'beech' , 'pine' ] ,
        ]
        as $search => $expected )
        {
            $this->assertSame( $expected , $this->keys( $this->model( [] ) , (string) $search ) , (string) $search ) ;
            $this->assertSame( $expected , $this->keys( $this->model()     , (string) $search ) , (string) $search ) ;
        }
    }

    /**
     * A sign is searched as it is written, and a word never starts in a field to end in the next one.
     *
     * @throws Throwable
     */
    public function testASignIsNoCommandAndAWordStaysInItsField() :void
    {
        $this->assertSame( [] , $this->keys( $this->model() , '.*'            ) ) ;
        $this->assertSame( [] , $this->keys( $this->model() , 'ch.ne'         ) ) ;
        $this->assertSame( [] , $this->keys( $this->model() , 'marie pontmar' ) ) ;
    }

    /**
     * A locked field never tells that it holds a word, alone or beside a word of a public one.
     *
     * @throws Throwable
     */
    public function testALockedFieldFindsNothing() :void
    {
        $yes = [ Arango::AUTHORIZER => static fn() :bool => true  ] ;
        $no  = [ Arango::AUTHORIZER => static fn() :bool => false ] ;

        $this->assertSame( [ 'marie' ]            , $this->keys( $this->model() , 'dupont fragile' , $yes ) ) ;
        $this->assertSame( []                     , $this->keys( $this->model() , 'dupont fragile' , $no  ) ) ;
        $this->assertSame( [ 'locked' , 'marie' ] , $this->keys( $this->model() , 'dupont'         , $yes ) ) ;
        $this->assertSame( [ 'marie' ]            , $this->keys( $this->model() , 'dupont'         , $no  ) ) ;
    }

    /**
     * A long text gets an answer, and the count follows the list.
     *
     * @throws Throwable
     */
    public function testALongTextIsAnsweredAndTheCountFollows() :void
    {
        $model = $this->model() ;

        $this->assertSame( [ 'marie' ] , $this->keys( $model , trim( str_repeat( 'marie dupont ' , 20 ) ) ) ) ;
        $this->assertSame( []          , $this->keys( $model , implode( ' ' , array_map( static fn( int $n ) :string => 'mot' . $n , range( 1 , 40 ) ) ) ) ) ;
        $this->assertSame( 1           , $model->count( [ Arango::SEARCH => 'marie dupont' ] ) ) ;
    }
}
