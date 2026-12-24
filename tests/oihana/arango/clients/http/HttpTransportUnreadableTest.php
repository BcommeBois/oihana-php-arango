<?php

namespace tests\oihana\arango\clients\http ;

use Closure ;

use GuzzleHttp\Client ;
use GuzzleHttp\Handler\MockHandler ;
use GuzzleHttp\HandlerStack ;
use GuzzleHttp\Middleware ;
use GuzzleHttp\Psr7\Response ;

use oihana\enums\http\HttpHeader ;
use oihana\enums\http\HttpMethod ;
use oihana\enums\http\HttpStatusCode ;

use oihana\arango\clients\ArangoClient ;
use oihana\arango\clients\Database ;
use oihana\arango\clients\exceptions\HttpException ;
use oihana\arango\clients\http\HttpTransport ;
use oihana\arango\clients\options\ClientOptions ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * A response that cannot be read is an error, never an empty result.
 */
#[CoversClass( HttpTransport::class )]
class HttpTransportUnreadableTest extends TestCase
{
    /**
     * @var array<int,array<string,mixed>>
     */
    private array $history = [] ;

    private function transport( Response ...$responses ) :HttpTransport
    {
        $stack = HandlerStack::create( new MockHandler( $responses ) ) ;
        $stack->push( Middleware::history( $this->history ) ) ;

        return new HttpTransport( new ClientOptions( endpoints : [ 'http://one' , 'http://two' ] ) , new Client( [ 'handler' => $stack ] ) ) ;
    }

    private function database( Response ...$responses ) :Database
    {
        $transport = $this->transport( ...$responses ) ;

        return new ArangoClient( $transport->options , $transport )->database( 'app' ) ;
    }

    private function assertBadGateway( Closure $call , int $sent = 1 ) :void
    {
        try
        {
            $result = $call() ;
        }
        catch ( HttpException $error )
        {
            // The calls of the library : the ones of the test hold its data set.
            $calls = array_filter( $error->getTrace() , static fn( array $call ) :bool => str_starts_with( $call[ 'class' ] ?? '' , 'oihana\\' ) ) ;

            $this->assertNotEmpty( $calls ) ;
            $this->assertSame( HttpStatusCode::BAD_GATEWAY , $error->getCode() ) ;
            $this->assertSame( HttpStatusCode::BAD_GATEWAY , HttpStatusCode::fromException( $error ) ) ;
            $this->assertStringNotContainsString( 'dupont' , $error->getMessage() . json_encode( $calls , JSON_PARTIAL_OUTPUT_ON_ERROR ) ) ;
            $this->assertCount( $sent , $this->history , 'A write may have been done : the request is not sent again.' ) ;
            return ;
        }

        $this->fail( 'An error was expected, not ' . json_encode( $result ) ) ;
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function unreadable() :array
    {
        return
        [
            'cut'   => [ '{"result":[{"name":"dupont"},{"na' ] ,
            'empty' => [ ''                                  ] ,
            'html'  => [ '<html>dupont</html>'               ] ,
        ] ;
    }

    #[DataProvider( 'unreadable' )]
    public function testARequest( string $body ) :void
    {
        $this->assertBadGateway( fn() => $this->transport( new Response( 200 , [] , $body ) )->request( HttpMethod::GET , '/_api/version' ) ) ;
    }

    #[DataProvider( 'unreadable' )]
    public function testAQuery( string $body ) :void
    {
        $this->assertBadGateway( fn() => $this->database( new Response( 201 , [] , $body ) )->query( 'RETURN 1' )->all() ) ;
    }

    #[DataProvider( 'unreadable' )]
    public function testTheNextBatchOfAQuery( string $body ) :void
    {
        $first = new Response( 201 , [] , '{"result":[1,2],"hasMore":true,"id":"7"}' ) ;

        $this->assertBadGateway( fn() => $this->database( $first , new Response( 200 , [] , $body ) )->query( 'RETURN 1' )->all() , 2 ) ;
    }

    #[DataProvider( 'unreadable' )]
    public function testADocument( string $body ) :void
    {
        $this->assertBadGateway( fn() => $this->database( new Response( 200 , [] , $body ) )->collection( 'books' )->document( '1' )->toArray() ) ;
    }

    #[DataProvider( 'unreadable' )]
    public function testAnInsertion( string $body ) :void
    {
        $this->assertBadGateway( fn() => $this->database( new Response( 201 , [] , $body ) , new Response( 201 , [] , '{}' ) )->collection( 'books' )->insert( [ 'a' => 1 ] ) ) ;
    }

    #[DataProvider( 'unreadable' )]
    public function testALogin( string $body ) :void
    {
        $this->assertBadGateway( fn() => $this->transport( new Response( 200 , [] , $body ) )->login( 'root' , 'secret' ) ) ;
    }

    /**
     * An error of the server stays the one it sent, even with a body that is not JSON.
     */
    public function testAnErrorOfTheServerKeepsItsStatus() :void
    {
        $this->expectException( HttpException::class ) ;
        $this->expectExceptionCode( 503 ) ;

        $this->transport( new Response( 503 , [] , '<html>maintenance</html>' ) )->request( HttpMethod::GET , '/_api/version' ) ;
    }

    /**
     * @return array<string,array{0:string,1:int}>
     */
    public static function withoutBody() :array
    {
        return
        [
            'head'         => [ HttpMethod::HEAD   , 200 ] ,
            'no content'   => [ HttpMethod::DELETE , 204 ] ,
            'not modified' => [ HttpMethod::GET    , 304 ] ,
        ] ;
    }

    #[DataProvider( 'withoutBody' )]
    public function testAResponseThatHasNoBodyIsReadable( string $method , int $status ) :void
    {
        $response = $this->transport( new Response( $status ) )->request( $method , '/_api/document/books/1' ) ;

        $this->assertSame( $status , $response->status ) ;
        $this->assertNull( $response->body ) ;
    }

    /**
     * @return array<string,array{0:array<string,string>}>
     */
    public static function anythingElse() :array
    {
        return
        [
            'text'             => [ [ HttpHeader::ACCEPT => 'text/plain' ] ] ,
            'anything'         => [ [ HttpHeader::ACCEPT => '*/*'        ] ] ,
            'a lowercase name' => [ [ 'accept'           => 'text/plain' ] ] ,
        ] ;
    }

    /**
     * @param array<string,string> $headers
     */
    #[DataProvider( 'anythingElse' )]
    public function testACallerThatAsksForAnotherFormatGetsTheRawText( array $headers ) :void
    {
        $response = $this->transport( new Response( 200 , [] , 'requests_total 12' ) )->request( HttpMethod::GET , '/_admin/metrics/v2' , headers : $headers ) ;

        $this->assertNull( $response->body ) ;
        $this->assertSame( 'requests_total 12' , $response->raw ) ;
    }
}
