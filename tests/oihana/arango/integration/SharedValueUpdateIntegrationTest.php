<?php

namespace tests\oihana\arango\integration;

use Throwable;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\controllers\enums\AQLType;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live validation of an `update()`, a `replace()` or an `updateDate()` by a value several documents share : they are all returned,
 * all announced, and the relation given with the write is written for each one.
 *
 * ```
 * b1 (shelf s1) , b2 (shelf s1) , b3 (shelf s2)
 * ```
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 */
#[Group( 'integration' )]
final class SharedValueUpdateIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_shared_value_update_it' ;

    private Documents $books ;

    private Edges $links ;

    /**
     * @throws Throwable
     */
    protected function setUp() :void
    {
        parent::setUp() ; // skips when no server is reachable

        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $base = [ Arango::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) , AQL::LAZY => true ] ;

        $authors     = new Documents( $container , [ ...$base , AQL::COLLECTION => 'authors' ] ) ;
        $this->books = new Documents( $container , [ ...$base , AQL::COLLECTION => 'books'   ] ) ;
        $this->links = new Edges    ( $container , [ ...$base , AQL::COLLECTION => 'book_has_author' , AQL::FROM => $this->books , AQL::TO => $authors ] ) ;

        foreach ( [ $authors , $this->books , $this->links ] as $model )
        {
            $model->truncate() ;
        }

        $authors->insert( [ Arango::DOC => [ '_key' => 'alice' ] ] ) ;

        foreach ( [ 'b1' => 's1' , 'b2' => 's1' , 'b3' => 's2' ] as $key => $shelf )
        {
            $this->books->insert( [ Arango::DOC => [ '_key' => $key , 'shelf' => $shelf ] ] ) ;
        }
    }

    /**
     * @return array<string,array{0:string,1:?string}>
     */
    public static function methods() :array
    {
        return [ 'update' => [ 'update' , 'afterUpdate' ] , 'replace' => [ 'replace' , 'afterReplace' ] , 'updateDate' => [ 'updateDate' , null ] ] ;
    }

    /**
     * @throws Throwable
     */
    private function write( string $method , ?string $signal , string $shelf , mixed &$announced ) :null|array|object
    {
        $init = [ Arango::KEY => 'shelf' , Arango::VALUE => $shelf ] ;

        if( $signal !== null )
        {
            $this->books->$signal->connect( function( $notice ) use ( &$announced ) :void { $announced = $notice->data ; } ) ;

            $init[ Arango::DOC       ] = [ 'shelf' => $shelf , 'checked' => true ] ;
            $init[ Arango::RELATIONS ] = [ 'author' => [ Arango::TYPE => AQLType::EDGE , Arango::EDGES => $this->links , Arango::VALUE => 'alice' ] ] ;
        }

        return $this->books->$method( $init ) ;
    }

    /**
     * @throws Throwable
     */
    private function linked() :array
    {
        return self::$db->query( 'FOR link IN book_has_author SORT link._from RETURN [ link._from , link._to ]' )->all() ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'methods' )]
    public function testEveryDocumentIsReturnedAnnouncedAndLinked( string $method , ?string $signal ) :void
    {
        $announced = null ;
        $written   = $this->write( $method , $signal , 's1' , $announced ) ;

        $this->assertIsArray( $written ) ;
        $this->assertEqualsCanonicalizing( [ 'b1' , 'b2' ] , array_column( $written , '_key' ) ) ;
        $this->assertContainsOnlyObject( $written ) ;

        if( $signal !== null )
        {
            $this->assertSame( $written , $announced ) ;
            $this->assertSame( [ [ 'books/b1' , 'authors/alice' ] , [ 'books/b2' , 'authors/alice' ] ] , $this->linked() ) ;
            $this->assertSame( [ 'b1' , 'b2' ] , self::$db->query( 'FOR doc IN books FILTER doc.checked SORT doc._key RETURN doc._key' )->all() ) ;
        }
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'methods' )]
    public function testOneDocumentOrNoneAnswersAsBefore( string $method , ?string $signal ) :void
    {
        $announced = null ;
        $written   = $this->write( $method , $signal , 's2' , $announced ) ;

        $this->assertIsObject( $written ) ;
        $this->assertSame( 'b3' , $written->_key ) ;

        if( $signal !== null )
        {
            $this->assertSame( $written , $announced ) ;
            $this->assertSame( [ [ 'books/b3' , 'authors/alice' ] ] , $this->linked() ) ;
        }

        $announced = 'untouched' ;

        $this->assertNull( $this->write( $method , $signal , 's9' , $announced ) ) ;
        $this->assertSame( $signal === null ? 'untouched' : null , $announced ) ;
    }
}
