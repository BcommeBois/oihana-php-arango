<?php

namespace tests\oihana\arango\models\helpers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\writeCustomFilter;

/**
 * The condition of a filter function : whole, whatever it is joined to.
 */
class WriteCustomFilterTest extends TestCase
{
    /**
     * @return array<string,array{0:string|null,1:string|null}>
     */
    public static function conditions() :array
    {
        return
        [
            'one comparison'             => [ 'doc.a == 1'               , '(doc.a == 1)'                 ] ,
            'several'                    => [ 'doc.a == 1 || doc.b == 1' , '(doc.a == 1 || doc.b == 1)'   ] ,
            'several, each one wrapped'  => [ '(doc.a) || (doc.b)'       , '((doc.a) || (doc.b))'         ] ,

            // Nothing to join, and the refusal a relation reads to answer nothing.
            'nothing'                    => [ null                       , null                           ] ,
            'an empty text'              => [ ''                         , ''                             ] ,
            'a refusal'                  => [ 'false'                    , 'false'                        ] ,
        ] ;
    }

    #[DataProvider( 'conditions' )]
    public function testTheConditionIsWhole( ?string $condition , ?string $expected ) :void
    {
        $binds = [] ;

        $this->assertSame( $expected , writeCustomFilter( fn() => $condition , [] , $binds , 'doc' ) ) ;
    }

    public function testTheFunctionReceivesTheFilterTheBindsAndTheDocument() :void
    {
        $binds  = [ 'kept' => 1 ] ;
        $filter = function( array $init , array &$binds , string $docRef ) :string
        {
            $binds[ 'state' ] = $init[ 'val' ] ;
            return $docRef . '.state == @state' ;
        } ;

        $this->assertSame( '(item.state == @state)' , writeCustomFilter( $filter , [ 'val' => 'open' ] , $binds , 'item' ) ) ;
        $this->assertSame( [ 'kept' => 1 , 'state' => 'open' ] , $binds ) ;
    }
}
