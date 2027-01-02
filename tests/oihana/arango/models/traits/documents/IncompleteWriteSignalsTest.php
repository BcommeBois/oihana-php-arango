<?php

namespace tests\oihana\arango\models\traits\documents;

use InvalidArgumentException;

use oihana\arango\enums\Arango;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use stdClass;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

/**
 * A `before…` signal announces a write : a call that gives nothing to write is refused before its listeners are told.
 */
final class IncompleteWriteSignalsTest extends TestCase
{
    private const string NO_DOCUMENT = '%s failed, the `doc` option must be a non-empty string, an object, or an associative array.' ;

    /**
     * @return array<string,array{0:string,1:array,2:string}> The method, its input, and the message of the refusal.
     */
    public static function incompleteCalls() :array
    {
        $calls = [] ;

        foreach( [ 'nothing' => [] , 'null' => [ Arango::DOC => null ] , 'an empty text' => [ Arango::DOC => '' ] , 'a number' => [ Arango::DOC => 3 ] ] as $case => $init )
        {
            foreach( [ 'insert' , 'update' , 'replace' ] as $method )
            {
                $calls[ $method . '() with ' . $case ] = [ $method , [ Arango::VALUE => 'alice' , ...$init ] , sprintf( self::NO_DOCUMENT , strtoupper( $method ) ) ] ;
            }
        }

        $search = [ Arango::SEARCH => [ 'name' => 'Alice' ] ] ;
        $insert = [ Arango::INSERT => [ 'name' => 'Alice' ] ] ;

        foreach( [ 'upsert' => Arango::UPDATE , 'repsert' => Arango::REPLACE ] as $method => $key )
        {
            $change = [ $key => [ 'city' => 'Lyon' ] ] ;

            $calls[ $method . '() with nothing'          ] = [ $method , []                                            , sprintf( self::NO_DOCUMENT , 'INSERT' ) ] ;
            $calls[ $method . '() without the document'  ] = [ $method , [ ...$search , ...$change ]                   , sprintf( self::NO_DOCUMENT , 'INSERT' ) ] ;
            $calls[ $method . '() without the change'    ] = [ $method , [ ...$search , ...$insert ]                   , sprintf( self::NO_DOCUMENT , strtoupper( $key ) ) ] ;
            $calls[ $method . '() without the search'    ] = [ $method , [ ...$insert , ...$change ]                   , 'Either FILTER or SEARCH option is required.' ] ;
            $calls[ $method . '() with a wrong search'   ] = [ $method , [ Arango::SEARCH => 3 , ...$insert , ...$change ] , sprintf( self::NO_DOCUMENT , 'SEARCH' ) ] ;
            $calls[ $method . '() with two searches'     ] = [ $method , [ ...$search , ...$insert , ...$change , Arango::FILTER => [ '$CURRENT.name == "Alice"' ] ] , 'FILTER and SEARCH cannot be defined at the same time.' ] ;
        }

        return $calls ;
    }

    #[DataProvider( 'incompleteCalls' )]
    public function testAnIncompleteCallIsRefusedBeforeTheListenersAreTold( string $method , array $init , string $message ) :void
    {
        [ $model , $told ] = $this->model() ;

        try
        {
            $model->$method( $init ) ;
            $this->fail( 'The call should be refused.' ) ;
        }
        catch( InvalidArgumentException $error )
        {
            $this->assertSame( $message , $error->getMessage() ) ;
        }

        $this->assertSame( [] , $told->signals ) ;
        $this->assertSame( '' , $model->lastQuery ) ;
    }

    /**
     * @return array<string,array{0:string,1:array,2:array}> The method, its input, and the signals it emits.
     */
    public static function completeCalls() :array
    {
        $calls = [] ;

        foreach( [ 'an array' => [ 'name' => 'Alice' ] , 'an empty array' => [] , 'an object' => (object) [ 'name' => 'Alice' ] , 'an expression' => '{ name : "Alice" }' ] as $case => $doc )
        {
            foreach( [ 'insert' => 'Insert' , 'update' => 'Update' , 'replace' => 'Replace' ] as $method => $signal )
            {
                $calls[ $method . '() with ' . $case ] = [ $method , [ Arango::VALUE => 'alice' , Arango::DOC => $doc ] , [ 'before' . $signal , 'after' . $signal ] ] ;
            }
        }

        foreach( [ 'upsert' => Arango::UPDATE , 'repsert' => Arango::REPLACE ] as $method => $key )
        {
            $parts = [ Arango::INSERT => [ 'name' => 'Alice' ] , $key => '{ visits : 1 }' ] ;

            $calls[ $method . '() with a search' ] = [ $method , [ Arango::SEARCH => [ 'name' => 'Alice' ]              , ...$parts ] , [ 'beforeUpsert' , 'afterUpsert' ] ] ;
            $calls[ $method . '() with a filter' ] = [ $method , [ Arango::FILTER => [ '$CURRENT.name == "Alice"' ] , ...$parts ] , [ 'beforeUpsert' , 'afterUpsert' ] ] ;
        }

        return $calls ;
    }

    #[DataProvider( 'completeCalls' )]
    public function testACompleteCallTellsItsListeners( string $method , array $init , array $signals ) :void
    {
        [ $model , $told ] = $this->model() ;

        $model->$method( $init ) ;

        $this->assertSame( $signals , $told->signals ) ;
        $this->assertNotSame( '' , $model->lastQuery ) ;
    }

    /**
     * A model, and the names of the signals it emits.
     *
     * @return array{0:MockDocuments,1:stdClass}
     */
    private function model() :array
    {
        $model = new MockDocuments( 'users' ) ;
        $model->objectResult = (object) [ '_key' => 'alice' ] ;

        $told = (object) [ 'signals' => [] ] ;

        foreach( [ 'Insert' , 'Update' , 'Replace' , 'Upsert' ] as $operation )
        {
            $model->{ 'initialize' . $operation . 'Signals' }() ;

            foreach( [ 'before' . $operation , 'after' . $operation ] as $signal )
            {
                $model->$signal->connect( static function() use ( $told , $signal ) :void { $told->signals[] = $signal ; } ) ;
            }
        }

        return [ $model , $told ] ;
    }
}
