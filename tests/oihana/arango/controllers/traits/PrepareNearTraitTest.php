<?php

namespace tests\oihana\arango\controllers\traits;

use oihana\arango\controllers\traits\PrepareNearTrait;
use oihana\arango\enums\Arango;
use oihana\exceptions\http\Error400;

use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Psr7\Factory\ServerRequestFactory;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PrepareNearHost
{
    use PrepareNearTrait ;

    public function call( ?Request $request , array $args = [] , ?array &$params = null ) :?array
    {
        return $this->prepareNear( $request , $args , $params ) ;
    }
}

/**
 * Unit coverage for {@see PrepareNearTrait}: parses `?near=` JSON into the point a list is ordered from.
 */
final class PrepareNearTraitTest extends TestCase
{
    private const array POINT = [ 'key' => 'geo' , 'latitude' => 48.85 , 'longitude' => 2.35 ] ;

    private function request( array $query ) :Request
    {
        return new ServerRequestFactory()->createServerRequest( 'GET' , '/' )->withQueryParams( $query ) ;
    }

    public function testTheJsonIsDecodedAndEchoedAsItCame() :void
    {
        $json   = json_encode( self::POINT ) ;
        $params = [] ;

        $this->assertSame( self::POINT , new PrepareNearHost()->call( $this->request( [ Arango::NEAR => $json ] ) , [] , $params ) ) ;
        $this->assertSame( [ Arango::NEAR => $json ] , $params ) ;
    }

    public function testTheRequestOverridesThePredefinedPoint() :void
    {
        $args = [ Arango::NEAR => [ 'key' => 'home' ] ] ;
        $host = new PrepareNearHost() ;

        $this->assertSame( self::POINT        , $host->call( $this->request( [ Arango::NEAR => json_encode( self::POINT ) ] ) , $args ) ) ;
        $this->assertSame( [ 'key' => 'home' ] , $host->call( $this->request( [] ) , $args ) ) ;
        $this->assertSame( [ 'key' => 'home' ] , $host->call( null , $args ) ) ;
    }

    /**
     * @return array<string,array{0:array<string,string>}>
     */
    public static function nothing() :array
    {
        return
        [
            'absent'       => [ [] ] ,
            'empty'        => [ [ Arango::NEAR => ''     ] ] ,
            'null'         => [ [ Arango::NEAR => 'null' ] ] ,
            'empty object' => [ [ Arango::NEAR => '{}'   ] ] ,
        ] ;
    }

    #[DataProvider( 'nothing' )]
    public function testNothingGivenIsNoPoint( array $query ) :void
    {
        $params = [] ;

        $this->assertNull( new PrepareNearHost()->call( $this->request( $query ) , [] , $params ) ) ;
        $this->assertSame( [] , $params ) ;
    }

    public function testAPredefinedPointThatIsNotAnArrayIsIgnored() :void
    {
        $this->assertNull( new PrepareNearHost()->call( null , [ Arango::NEAR => 'geo' ] ) ) ;
        $this->assertNull( new PrepareNearHost()->call( null , [ Arango::NEAR => []    ] ) ) ;
    }

    /**
     * @return array<string,array{0:string|array,1:string}>
     */
    public static function unreadable() :array
    {
        return
        [
            'not JSON'      => [ '{"key":"geo"'  , 'The near parameter is not valid JSON.' ] ,
            'a text'        => [ '"geo"'         , 'The near parameter must be a JSON object, string given.' ] ,
            'a number'      => [ '48.85'         , 'The near parameter must be a JSON object, float given.' ] ,
            'a list'        => [ '[48.85,2.35]'  , 'The near parameter must be a JSON object, list given.' ] ,
            'with brackets' => [ [ 'geo' ]       , 'The near parameter takes a single value' ] ,
        ] ;
    }

    #[DataProvider( 'unreadable' )]
    public function testAPointThatCannotBeReadIsRefused( string|array $value , string $message ) :void
    {
        $this->expectException( Error400::class ) ;
        $this->expectExceptionMessage( $message ) ;

        new PrepareNearHost()->call( $this->request( [ Arango::NEAR => $value ] ) ) ;
    }
}
