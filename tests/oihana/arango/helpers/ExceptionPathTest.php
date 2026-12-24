<?php

namespace tests\oihana\arango\helpers;

use PHPUnit\Framework\TestCase;
use RuntimeException;

use function oihana\arango\helpers\exceptionPath;

/**
 * Where an error comes from, without the values the functions received.
 */
class ExceptionPathTest extends TestCase
{
    public function testThePathStartsFromTheErrorAndHoldsNoValue() :void
    {
        $ignoreArgs = ini_set( 'zend.exception_ignore_args' , '0' ) ;
        $error      = $this->raise( [ 'search' => 'a searched text' ] ) ;
        ini_set( 'zend.exception_ignore_args' , (string) $ignoreArgs ) ;

        $this->assertStringContainsString( 'a searched text' , json_encode( $error->getTrace() , JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR ) ) ;

        $path = exceptionPath( $error ) ;

        $this->assertSame( [ 'class' => RuntimeException::class , 'file' => __FILE__ , 'line' => $error->getLine() ] , $path[ 0 ] ) ;
        $this->assertSame( [ 'file' => __FILE__ , 'function' => 'raise' ] , array_intersect_key( $path[ 1 ] , [ 'file' => 1 , 'function' => 1 ] ) ) ;
        $this->assertCount( count( $error->getTrace() ) + 1 , $path ) ;
        $this->assertSame( [] , array_column( $path , 'args' ) ) ;
        $this->assertStringNotContainsString( 'a searched text' , json_encode( $path , JSON_THROW_ON_ERROR ) ) ;
    }

    /**
     * @param array<string,string> $init
     */
    private function raise( array $init ) :RuntimeException
    {
        return new RuntimeException( 'failed' ) ;
    }
}
