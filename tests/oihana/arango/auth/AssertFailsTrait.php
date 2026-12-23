<?php

namespace tests\oihana\arango\auth;

use Throwable;

/**
 * Asserts a failure without ending the test, for the operations that must throw **and** do the rest of their work.
 *
 * @package tests\oihana\arango\auth
 * @author  Marc Alcaraz
 */
trait AssertFailsTrait
{
    /**
     * Asserts that an operation throws the given failure, so that the test can go on and look at what was done.
     *
     * @param string   $message   The message of the expected failure.
     * @param callable $operation The operation.
     *
     * @return void
     */
    protected function assertFails( string $message , callable $operation ) :void
    {
        $thrown = null ;

        try
        {
            $operation() ;
        }
        catch( Throwable $exception )
        {
            $thrown = $exception->getMessage() ;
        }

        $this->assertSame( $message , $thrown ) ;
    }
}
