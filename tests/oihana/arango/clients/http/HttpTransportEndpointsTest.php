<?php

namespace tests\oihana\arango\clients\http ;

use GuzzleHttp\Client ;
use GuzzleHttp\Exception\ConnectException ;
use GuzzleHttp\Handler\MockHandler ;
use GuzzleHttp\HandlerStack ;
use GuzzleHttp\Middleware ;
use GuzzleHttp\Psr7\Request ;
use GuzzleHttp\Psr7\Response ;

use oihana\enums\http\HttpMethod ;

use oihana\arango\clients\exceptions\ArangoException ;
use oihana\arango\clients\exceptions\ConflictException ;
use oihana\arango\clients\exceptions\NetworkException ;
use oihana\arango\clients\http\HttpTransport ;
use oihana\arango\clients\http\RetryPolicy ;
use oihana\arango\clients\options\ClientOptions ;

use PHPUnit\Framework\Attributes\CoversClass ;
use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * The next endpoint of the ring is tried when a request never left, and only then : a server that received it may have
 * written the document, whatever it answered.
 */
#[CoversClass( HttpTransport::class )]
class HttpTransportEndpointsTest extends TestCase
{
    private const string DEAD = 'http://127.0.0.1:1' ;

    /**
     * @var array<int,array<string,mixed>>
     */
    private array $history = [] ;

    /**
     * @param array<int,mixed>  $responses
     * @param array<int,string> $endpoints
     */
    private function mocked( array $responses , array $endpoints , int $maxAttempts = 3 ) :HttpTransport
    {
        $stack = HandlerStack::create( new MockHandler( $responses ) ) ;
        $stack->push( Middleware::history( $this->history ) ) ;

        return new HttpTransport
        (
            options     : new ClientOptions( endpoints : $endpoints ) ,
            httpClient  : new Client( [ 'handler' => $stack ] ) ,
            retryPolicy : new RetryPolicy( maxAttempts : $maxAttempts , baseDelayMs : 0 , maxDelayMs : 0 ) ,
        ) ;
    }

    /**
     * @param array<string,mixed> $context What curl tells of the transfer.
     */
    private function refused( array $context = [ 'request_size' => 0 ] ) :ConnectException
    {
        return new ConnectException( 'Failed to connect' , new Request( HttpMethod::POST , '/' ) , null , $context ) ;
    }

    /**
     * @param array<int,string> $endpoints
     */
    private function real( array $endpoints ) :HttpTransport
    {
        return new HttpTransport( new ClientOptions( endpoints : $endpoints , requestTimeout : 0.4 , connectTimeout : 0.4 ) ) ;
    }

    /**
     * @return array<int,string> The hosts the requests were sent to.
     */
    private function hosts() :array
    {
        return array_map( static fn( array $sent ) :string => $sent[ 'request' ]->getUri()->getHost() , $this->history ) ;
    }

    public function testTheNextEndpointIsTriedWhenTheRequestNeverLeft() :void
    {
        $transport = $this->mocked( [ $this->refused() , new Response( 200 , [] , '{"ok":1}' ) , new Response( 200 , [] , '{"ok":2}' ) ] , [ 'http://one' , 'http://two' ] ) ;

        $this->assertSame( [ 'ok' => 1 ] , $transport->request( HttpMethod::POST , '/' , [ 'a' => 1 ] )->body ) ;
        $this->assertSame( [ 'ok' => 2 ] , $transport->request( HttpMethod::POST , '/' , [ 'a' => 1 ] )->body ) ;

        $this->assertSame( [ 'one' , 'two' , 'two' ] , $this->hosts() , 'The endpoint that answered is kept.' ) ;
    }

    public function testEachEndpointIsTriedOnce() :void
    {
        $transport = $this->mocked( [ $this->refused() , $this->refused() , $this->refused() , $this->refused() ] , [ 'http://one' , 'http://two' , 'http://three' ] ) ;

        try
        {
            $transport->request( HttpMethod::GET , '/' ) ;
            $this->fail( 'Every endpoint is dead.' ) ;
        }
        catch ( NetworkException )
        {
            $this->assertSame( [ 'one' , 'two' , 'three' ] , $this->hosts() ) ;
        }
    }

    public function testASingleEndpointIsTriedOnce() :void
    {
        $transport = $this->mocked( [ $this->refused() , $this->refused() ] , [ 'http://one' ] ) ;

        try
        {
            $transport->request( HttpMethod::GET , '/' ) ;
            $this->fail( 'The endpoint is dead.' ) ;
        }
        catch ( NetworkException )
        {
            $this->assertSame( [ 'one' ] , $this->hosts() ) ;
        }
    }

    /**
     * @return array<string,array{0:array<string,mixed>}>
     */
    public static function mayHaveLeft() :array
    {
        return
        [
            'sent, no answer'           => [ [ 'request_size' => 212 ] ] ,
            'the handler does not tell' => [ []                        ] ,
        ] ;
    }

    /**
     * @param array<string,mixed> $context
     */
    #[DataProvider( 'mayHaveLeft' )]
    public function testARequestThatMayHaveLeftIsNotSentAgain( array $context ) :void
    {
        $transport = $this->mocked( [ $this->refused( $context ) , new Response( 201 , [] , '{}' ) ] , [ 'http://one' , 'http://two' ] ) ;

        try
        {
            $transport->request( HttpMethod::POST , '/' , [ 'a' => 1 ] ) ;
            $this->fail( 'The document may have been written.' ) ;
        }
        catch ( NetworkException )
        {
            $this->assertSame( [ 'one' ] , $this->hosts() ) ;
        }
    }

    /**
     * An endpoint that is down does not use up the attempts of the retry policy.
     */
    public function testTheEndpointsLeaveTheRetryPolicyItsAttempts() :void
    {
        $conflict  = new Response( 409 , [] , '{"error":true,"errorNum":1200,"errorMessage":"conflict"}' ) ;
        $transport = $this->mocked( [ $this->refused() , $conflict , $this->refused() , $conflict , $conflict ] , [ 'http://one' , 'http://two' ] , 2 ) ;

        try
        {
            $transport->request( HttpMethod::POST , '/' , [ 'a' => 1 ] ) ;
            $this->fail( 'Two conflicts use the policy up.' ) ;
        }
        catch ( ConflictException )
        {
            $this->assertSame( [ 'one' , 'two' , 'one' , 'two' ] , $this->hosts() ) ;
        }
    }

    public function testTheLoginTriesTheNextEndpoint() :void
    {
        $transport = $this->mocked( [ $this->refused() , new Response( 200 , [] , '{"jwt":"fictional"}' ) ] , [ 'http://one' , 'http://two' ] ) ;

        $this->assertSame( 'fictional' , $transport->login( 'root' , 'secret' ) ) ;
        $this->assertSame( [ 'one' , 'two' ] , $this->hosts() ) ;
    }

    // =========================================================================
    // Real sockets : what curl tells, rather than what a test writes for it
    // =========================================================================

    /**
     * @return array<string,array{0:string}>
     */
    public static function unreachable() :array
    {
        return
        [
            'connection refused' => [ self::DEAD                   ] ,
            'unknown name'       => [ 'http://absent.invalid:8529' ] ,
        ] ;
    }

    #[DataProvider( 'unreachable' )]
    public function testARealEndpointThatCannotBeReachedGivesWayToTheNext( string $endpoint ) :void
    {
        [ $server , $address ] = $this->listen() ;

        try
        {
            $this->real( [ $endpoint , $address ] )->request( HttpMethod::POST , '/' , [ 'a' => 1 ] ) ;
            $this->fail( 'The second endpoint never answers.' ) ;
        }
        catch ( ArangoException )
        {
            $this->assertTrue( $this->wasCalled( $server ) ) ;
        }
    }

    public function testARealServerThatReceivesAndNeverAnswersIsTheOnlyOneCalled() :void
    {
        [ $silent , $first ] = $this->listen() ;
        [ $second , $spare ] = $this->listen() ;

        try
        {
            $this->real( [ $first , $spare ] )->request( HttpMethod::POST , '/' , [ 'a' => 1 ] ) ;
            $this->fail( 'The first endpoint never answers.' ) ;
        }
        catch ( NetworkException )
        {
            $this->assertTrue ( $this->wasCalled( $silent ) ) ;
            $this->assertFalse( $this->wasCalled( $second ) ) ;
        }
    }

    /**
     * The first request opens the connection, the second goes through it and gets no answer.
     */
    public function testTheSameServerOnAConnectionAlreadyOpen() :void
    {
        [ $second , $spare ] = $this->listen() ;

        $code = '$s = stream_socket_server( "tcp://127.0.0.1:0" ) ; echo stream_socket_get_name( $s , false ) , "\n" ;'
              . '$c = stream_socket_accept( $s , 5 ) ; fread( $c , 8192 ) ;'
              . 'fwrite( $c , "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 2\r\nConnection: keep-alive\r\n\r\n{}" ) ;'
              . 'stream_set_timeout( $c , 5 ) ; echo strlen( fread( $c , 8192 ) ) > 0 ? "again\n" : "nothing\n" ; sleep( 5 ) ;' ;

        $process = proc_open( [ PHP_BINARY , '-n' , '-r' , $code ] , [ 1 => [ 'pipe' , 'w' ] ] , $pipes ) ;

        try
        {
            $transport = $this->real( [ 'http://' . trim( (string) fgets( $pipes[ 1 ] ) ) , $spare ] ) ;

            $this->assertSame( [] , $transport->request( HttpMethod::GET , '/' )->body ) ;

            try
            {
                $transport->request( HttpMethod::POST , '/' , [ 'a' => 1 ] ) ;
                $this->fail( 'The second request gets no answer.' ) ;
            }
            catch ( NetworkException )
            {
                $this->assertSame( 'again' , trim( (string) fgets( $pipes[ 1 ] ) ) , 'The open connection was used again.' ) ;
                $this->assertFalse( $this->wasCalled( $second ) ) ;
            }
        }
        finally
        {
            proc_terminate( $process ) ;
            proc_close( $process ) ;
        }
    }

    /**
     * A server that takes the calls and never answers.
     *
     * @return array{0:resource,1:string} The server and its address.
     */
    private function listen() :array
    {
        $server = stream_socket_server( 'tcp://127.0.0.1:0' ) ;

        $this->assertIsResource( $server ) ;

        return [ $server , 'http://' . stream_socket_get_name( $server , false ) ] ;
    }

    /**
     * @param resource $server
     */
    private function wasCalled( mixed $server ) :bool
    {
        $read = [ $server ] ;
        $none = null ;

        return stream_select( $read , $none , $none , 0 , 50000 ) === 1 ;
    }
}
