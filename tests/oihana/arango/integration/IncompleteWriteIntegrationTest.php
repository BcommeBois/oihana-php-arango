<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use InvalidArgumentException;

use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use PHPUnit\Framework\Attributes\Group;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use stdClass;
use Throwable;

use function oihana\init\initConfig;

/**
 * Live proof that the listeners of a model are told of the writes that take place, and of none of the calls that give nothing to
 * write. Each complete call is the same as the refused one, with the part it missed.
 */
#[Group( 'integration' )]
final class IncompleteWriteIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_incomplete_write_it' ;

    private Documents $users ;

    private Edges $follows ;

    private stdClass $told ;

    protected static function seed( Database $db ) :void
    {
        $db->collection( 'users' )->create() ;
        $db->collection( 'follows' )->create( [ 'type' => 3 ] ) ;
    }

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

        $database = new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) ;

        $this->users   = new Documents( $container , [ AQL::DATABASE => $database , AQL::COLLECTION => 'users' ] ) ;
        $this->follows = new Edges( $container , [ AQL::DATABASE => $database , AQL::COLLECTION => 'follows' , AQL::FROM => $this->users , AQL::TO => $this->users ] ) ;

        $this->users->truncate() ;
        $this->follows->truncate() ;

        foreach( [ 'alice' , 'bob' ] as $key )
        {
            $this->users->insert( [ Arango::DOC => [ '_key' => $key , 'city' => 'Lyon' ] ] ) ;
        }

        $this->follows->insertEdge( 'alice' , 'bob' ) ;

        $this->told = (object) [ 'signals' => [] ] ;

        foreach( [ 'beforeInsert' , 'afterInsert' , 'beforeUpdate' , 'afterUpdate' , 'beforeReplace' , 'afterReplace' , 'beforeUpsert' , 'afterUpsert' , 'beforeDelete' , 'afterDelete' ] as $signal )
        {
            foreach( [ $this->users , $this->follows ] as $model )
            {
                $model->$signal->connect( function() use ( $signal ) :void { $this->told->signals[] = $signal ; } ) ;
            }
        }
    }

    public function testTheListenersAreToldOfTheWritesOnly() :void
    {
        $alice  = [ Arango::VALUE => 'alice' ] ;
        $zoe    = [ '_key' => 'zoe' , 'city' => 'Nantes' ] ;
        $change = [ 'city' => 'Paris' ] ;
        $upsert = [ Arango::SEARCH => [ '_key' => 'zoe' ] , Arango::INSERT => $zoe ] ;

        $calls =
        [
            'Insert'  => [ fn() => $this->users->insert( [] )         , fn() => $this->users->insert ( [ Arango::DOC => [ '_key' => 'paul' ] ] )      ] ,
            'Update'  => [ fn() => $this->users->update( $alice )     , fn() => $this->users->update ( [ ...$alice , Arango::DOC => $change ] )       ] ,
            'Replace' => [ fn() => $this->users->replace( $alice )    , fn() => $this->users->replace( [ ...$alice , Arango::DOC => $change ] )       ] ,
            'Upsert'  => [ fn() => $this->users->upsert( $upsert )    , fn() => $this->users->upsert ( [ ...$upsert , Arango::UPDATE => $change ] )   ] ,
            'Delete'  => [ fn() => $this->follows->deleteEdges( [] )  , fn() => $this->follows->deleteEdges( [ 'alice' ] )                            ] ,
        ] ;

        $state = fn() :array => [ $this->users->count() , $this->follows->count() , $this->users->get( $alice )->city ] ;

        foreach( $calls as $operation => [ $incomplete , $complete ] )
        {
            $before = $state() ;

            try
            {
                $incomplete() ;
                $this->fail( $operation . ' : the call should be refused.' ) ;
            }
            catch( InvalidArgumentException )
            {
                $this->assertSame( [] , $this->told->signals , $operation ) ;
                $this->assertSame( $before , $state() , $operation ) ;
            }

            $complete() ;

            $this->assertSame( [ 'before' . $operation , 'after' . $operation ] , $this->told->signals , $operation ) ;

            $this->told->signals = [] ;
        }

        // repsert() shares the signals of upsert().
        $this->assertThrowsWithoutSignal( fn() => $this->users->repsert( $upsert ) ) ;
        $this->users->repsert( [ ...$upsert , Arango::REPLACE => $zoe ] ) ;
        $this->assertSame( [ 'beforeUpsert' , 'afterUpsert' ] , $this->told->signals ) ;

        $this->assertSame( [ 4 , 0 , 'Paris' ] , $state() ) ;
    }

    private function assertThrowsWithoutSignal( callable $call ) :void
    {
        try
        {
            $call() ;
            $this->fail( 'The call should be refused.' ) ;
        }
        catch( InvalidArgumentException )
        {
            $this->assertSame( [] , $this->told->signals ) ;
        }
    }
}
