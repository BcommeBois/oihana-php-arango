<?php

namespace tests\oihana\arango\models\helpers;

use InvalidArgumentException;

use oihana\arango\enums\Arango;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

use function oihana\arango\models\helpers\assertMatchValue;

/**
 * {@see assertMatchValue()} — an attribute to compare needs a value, and `get()`, `update()`, `updateDate()` and `replace()` ask for it.
 */
final class AssertMatchValueTest extends TestCase
{
    /**
     * @return array<string,array{0:array}>
     */
    public static function accepted() :array
    {
        return
        [
            'an attribute and its value'   => [ [ Arango::KEY => 'nickname' , Arango::VALUE => 'al' ] ] ,
            'an empty text is a value'     => [ [ Arango::KEY => 'nickname' , Arango::VALUE => '' ] ] ,
            'so is false'                  => [ [ Arango::KEY => 'active'   , Arango::VALUE => false ] ] ,
            'so is zero'                   => [ [ Arango::KEY => 'rank'     , Arango::VALUE => 0 ] ] ,
            'the default attribute'        => [ [] ] ,
            'the same, with a null value'  => [ [ Arango::VALUE => null ] ] ,
            'the key, named'               => [ [ Arango::KEY => '_key' ] ] ,
            'the identifier'               => [ [ Arango::KEY => '_id'  , Arango::VALUE => null ] ] ,
            'the revision'                 => [ [ Arango::KEY => '_rev' ] ] ,
            'a null attribute'             => [ [ Arango::KEY => null ] ] ,
        ] ;
    }

    #[DataProvider( 'accepted' )]
    public function testAcceptedCallsPass( array $init ) :void
    {
        $this->expectNotToPerformAssertions() ;
        assertMatchValue( $init , 'update' ) ;
    }

    /**
     * @return array<string,array{0:string,1:array}>
     */
    public static function refused() :array
    {
        $calls = [] ;

        foreach ( [ 'get' , 'update' , 'updateDate' , 'replace' ] as $method )
        {
            $calls[ $method . ' without a value'   ] = [ $method , [ Arango::KEY => 'nickname' ] ] ;
            $calls[ $method . ' with a null value' ] = [ $method , [ Arango::KEY => 'nickname' , Arango::VALUE => null ] ] ;
        }

        return $calls ;
    }

    /**
     * Refused before anything happens : no query leaves, and no listener is told.
     */
    #[DataProvider( 'refused' )]
    public function testTheMethodsRefuseTheCallBeforeAnythingElse( string $method , array $init ) :void
    {
        $users = new MockDocuments( 'users' ) ;
        $users->initializeUpdateSignals() ;
        $users->initializeReplaceSignals() ;

        $told = 0 ;
        $listener = function() use ( &$told ) :void { $told++ ; } ;
        $users->beforeUpdate ->connect( $listener ) ;
        $users->beforeReplace->connect( $listener ) ;

        try
        {
            $users->$method( $method === 'updateDate' ? $init : [ ...$init , Arango::DOC => [ 'city' => 'Lyon' ] ] ) ;
            $this->fail( 'The call must be refused.' ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $this->assertSame( $method . '() failed, the attribute "nickname" is given without a value (Arango::VALUE) : every document that does not have it would match.' , $exception->getMessage() ) ;
        }

        $this->assertSame( 0 , $told ) ;
        $this->assertEmpty( $users->lastQuery ) ;
    }
}
