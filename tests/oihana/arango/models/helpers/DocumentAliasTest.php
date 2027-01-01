<?php

namespace tests\oihana\arango\models\helpers;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\documentAlias;

#[CoversFunction( 'oihana\arango\models\helpers\documentAlias' )]
final class DocumentAliasTest extends TestCase
{
    #[TestWith( [ 'user' , 'LET user = doc' ] )]
    #[TestWith( [ 'doc'  , ''               ] )]
    #[TestWith( [ ''     , ''               ] )]
    #[TestWith( [ null   , ''               ] )]
    public function testAddsTheSecondNameOfTheDocument( ?string $alias , string $expected ) :void
    {
        $this->assertSame( $expected , documentAlias( $alias ) ) ;
    }
}
