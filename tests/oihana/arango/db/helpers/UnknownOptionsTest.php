<?php

namespace tests\oihana\arango\db\helpers;

use oihana\arango\db\options\InsertOptions;
use oihana\arango\db\options\ReplaceOptions;
use oihana\arango\db\options\UpdateOptions;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use function oihana\arango\db\helpers\unknownOptions;

/**
 * Unit coverage for {@see unknownOptions()}.
 */
#[CoversFunction( 'oihana\arango\db\helpers\unknownOptions' )]
final class UnknownOptionsTest extends TestCase
{
    public function testAKnownOptionIsNotNamed() :void
    {
        $this->assertSame( [] , unknownOptions( [ 'keepNull' => false , 'mergeObjects' => true , 'exclusive' => true ] , UpdateOptions::class ) ) ;
    }

    public function testAnUnknownOptionIsNamed() :void
    {
        $this->assertSame( [ 'keepNul' , 'fulCount' ] , unknownOptions( [ 'keepNul' => false , 'exclusive' => true , 'fulCount' => true ] , UpdateOptions::class ) ) ;
    }

    /**
     * Each operation has its own options.
     */
    public function testAnOptionOfAnotherOperationIsNamed() :void
    {
        $this->assertSame( [ 'keepNull'      ] , unknownOptions( [ 'keepNull'      => false    ] , ReplaceOptions::class ) ) ;
        $this->assertSame( [ 'overwriteMode' ] , unknownOptions( [ 'overwriteMode' => 'ignore' ] , UpdateOptions::class  ) ) ;
        $this->assertSame( [] , unknownOptions( [ 'overwriteMode' => 'ignore' ] , InsertOptions::class ) ) ;
    }

    /**
     * Only an array is sorted out : an object or a text goes to the server as it is.
     */
    public function testWhatIsNotAnArrayIsNotRead() :void
    {
        foreach ( [ null , '{ keepNul : false }' , (object) [ 'keepNul' => false ] , new UpdateOptions( [ 'keepNull' => false ] ) ] as $options )
        {
            $this->assertSame( [] , unknownOptions( $options , UpdateOptions::class ) ) ;
        }
    }
}
