<?php

namespace tests\oihana\arango\integration ;

use oihana\arango\clients\Database ;
use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\db\ArangoDB ;
use oihana\arango\db\enums\ArangoConfig ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\Attributes\Group ;
use Psr\Log\NullLogger ;

use function oihana\init\initConfig ;

/**
 * « Does it exist ? » has three answers : yes, no, and no answer. The last one is an error, never a « no ».
 */
#[Group( 'integration' )]
class UnansweredQuestionIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_unanswered_it' ;

    protected static function seed( Database $db ) :void
    {
        $db->collection( 'things' )->create() ;
        $db->view( 'thingsView' )->create( [ 'things' => [ 'includeAllFields' => true ] ] ) ;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function questions() :array
    {
        return
        [
            // method , a name that exists
            'collection' => [ 'collectionExists' , 'things'     ] ,
            'view'       => [ 'viewExists'       , 'thingsView' ] ,
            'analyzer'   => [ 'analyzerExists'   , 'text_fr'    ] ,
        ] ;
    }

    #[DataProvider( 'questions' )]
    public function testAServerThatAnswersTellsYesOrNo( string $method , string $name ) :void
    {
        $this->assertTrue ( $this->arango()->$method( $name     ) ) ;
        $this->assertFalse( $this->arango()->$method( 'nothing' ) ) ;
    }

    #[DataProvider( 'questions' )]
    public function testAServerThatIsStoppedIsAnError( string $method , string $name ) :void
    {
        $this->expectException( ArangoException::class ) ;
        $this->arango( [ ArangoConfig::ENDPOINT => 'http://127.0.0.1:1' ] )->$method( $name ) ;
    }

    #[DataProvider( 'questions' )]
    public function testARefusedAccountIsAnError( string $method , string $name ) :void
    {
        $this->expectException( ArangoException::class ) ;
        $this->arango( [ ArangoConfig::USER => 'nobody' , ArangoConfig::PASSWORD => 'nothing' ] )->$method( $name ) ;
    }

    /**
     * @param array<string,mixed> $init
     */
    private function arango( array $init = [] ) :ArangoDB
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;

        return new ArangoDB( [ ...( $config[ 'arango' ] ?? [] ) , ArangoConfig::DATABASE => static::$database , ...$init ] , new NullLogger() ) ;
    }
}
