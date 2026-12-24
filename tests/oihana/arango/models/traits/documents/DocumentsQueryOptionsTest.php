<?php

namespace tests\oihana\arango\models\traits\documents;

use oihana\arango\enums\Arango;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;

use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

/**
 * The options of a write (`Arango::OPTIONS`) : the ones the operation knows reach the query, the others are told.
 */
final class DocumentsQueryOptionsTest extends TestCase
{
    /**
     * @return array<string, array{string, array<string, mixed>}>
     */
    public static function writes() :array
    {
        $doc = [ 'name' => 'Oak' ] ;

        return
        [
            'insert'      => [ 'insert'      , [ Arango::DOC => $doc ]                                                                      ] ,
            'update'      => [ 'update'      , [ Arango::VALUE => 'oak' , Arango::DOC => $doc ]                                             ] ,
            'replace'     => [ 'replace'     , [ Arango::VALUE => 'oak' , Arango::DOC => $doc ]                                             ] ,
            'updateMany'  => [ 'updateMany'  , [ Arango::DOCUMENTS => [ 'oak' => $doc ] ]                                                   ] ,
            'upsert'      => [ 'upsert'      , [ Arango::SEARCH => [ '_key' => 'oak' ] , Arango::INSERT => $doc , Arango::UPDATE => $doc ]  ] ,
            'repsert'     => [ 'repsert'     , [ Arango::SEARCH => [ '_key' => 'oak' ] , Arango::INSERT => $doc , Arango::REPLACE => $doc ] ] ,
            'arrayInsert' => [ 'arrayInsert' , [ Arango::OWNER => 'oak' , Arango::FIELD => 'tags' , Arango::VALUE => 'a' ]                  ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $init
     */
    #[DataProvider( 'writes' )]
    public function testAKnownOptionReachesTheQuery( string $method , array $init ) :void
    {
        $model = $this->model( [] ) ;

        $model->$method( [ ...$init , Arango::OPTIONS => [ 'waitForSync' => true ] ] ) ;

        $this->assertStringContainsString( 'OPTIONS {"waitForSync":true}' , $model->lastQuery ) ;
    }

    /**
     * It is told once by model : an import would write it by thousands.
     *
     * @param array<string, mixed> $init
     */
    #[DataProvider( 'writes' )]
    public function testAnUnknownOptionIsToldOnceAndTheQueryRuns( string $method , array $init ) :void
    {
        $model = $this->model( [ 'shelves : the option "keepNul" is unknown to ' . $this->operation( $method ) . ', it is ignored.' ] ) ;

        $model->$method( [ ...$init , Arango::OPTIONS => [ 'keepNul' => false , 'waitForSync' => true ] ] ) ;
        $model->$method( [ ...$init , Arango::OPTIONS => [ 'keepNul' => false , 'waitForSync' => true ] ] ) ;

        $this->assertStringContainsString( 'OPTIONS {"waitForSync":true}' , $model->lastQuery ) ;
    }

    public function testAModelWithoutLoggerStillWrites() :void
    {
        $model = new MockDocuments( 'shelves' ) ;

        $model->update( [ Arango::VALUE => 'oak' , Arango::DOC => [ 'name' => 'Oak' ] , Arango::OPTIONS => [ 'keepNul' => false ] ] ) ;

        $this->assertStringNotContainsString( 'keepNul' , $model->lastQuery ) ;
    }

    /**
     * @param array<int, string> $warnings The only warnings expected.
     */
    private function model( array $warnings ) :MockDocuments
    {
        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->exactly( count( $warnings ) ) )
               ->method ( 'warning' )
               ->with   ( $warnings[ 0 ] ?? $this->anything() ) ;

        $model = new MockDocuments( 'shelves' ) ;
        $model->initializeLogger( $logger ) ;

        return $model ;
    }

    private function operation( string $method ) :string
    {
        return match ( $method )
        {
            'insert'             => 'INSERT'  ,
            'replace'            => 'REPLACE' ,
            'upsert' , 'repsert' => 'UPSERT'  ,
            default              => 'UPDATE'  ,
        } ;
    }
}
