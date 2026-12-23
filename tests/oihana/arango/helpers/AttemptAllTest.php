<?php

namespace tests\oihana\arango\helpers;

use ArrayIterator;
use RuntimeException;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use function oihana\arango\helpers\attemptAll;

/**
 * Unit tests for {@see attemptAll()}.
 *
 * @package tests\oihana\arango\helpers
 * @author  Marc Alcaraz
 */
#[CoversFunction( 'oihana\arango\helpers\attemptAll' )]
final class AttemptAllTest extends TestCase
{
    public function testEveryItemIsHandledInOrder() :void
    {
        $seen = [] ;

        attemptAll( new ArrayIterator( [ 'a' , 'b' , 'c' ] ) , function( string $item ) use ( &$seen ) :void { $seen[] = $item ; } ) ;

        $this->assertSame( [ 'a' , 'b' , 'c' ] , $seen ) ;
    }

    public function testAFailureDoesNotStopTheFollowingItemsAndTheFirstOneIsThrown() :void
    {
        $seen = [] ;

        try
        {
            attemptAll( [ 'a' , 'b' , 'c' , 'd' ] , function( string $item ) use ( &$seen ) :void
            {
                $seen[] = $item ;

                if( $item === 'b' || $item === 'c' )
                {
                    throw new RuntimeException( "$item failed" ) ;
                }
            }) ;

            $this->fail( 'The failure must be thrown.' ) ;
        }
        catch( RuntimeException $exception )
        {
            $this->assertSame( 'b failed' , $exception->getMessage() ) ;
        }

        $this->assertSame( [ 'a' , 'b' , 'c' , 'd' ] , $seen ) ;
    }

    public function testNothingToHandleThrowsNothing() :void
    {
        $this->expectNotToPerformAssertions() ;

        attemptAll( [] , fn() => throw new RuntimeException( 'never called' ) ) ;
    }
}
