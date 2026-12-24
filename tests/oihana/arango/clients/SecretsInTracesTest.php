<?php

namespace tests\oihana\arango\clients;

use Closure;
use Generator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use SensitiveParameter;
use Throwable;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use oihana\arango\clients\ArangoClient;
use oihana\arango\clients\commands\tests\ArangoTestClientsCommand;
use oihana\arango\clients\Database;
use oihana\arango\clients\http\HttpTransport;
use oihana\arango\clients\options\ClientOptions;
use oihana\arango\commands\ArangoCommand;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\commands\tests\ArangoFacadeTestCommand;

/**
 * The credentials of the database never show in the trace of an error.
 */
class SecretsInTracesTest extends TestCase
{
    private const string DEAD   = 'http://127.0.0.1:1' ;
    private const string SECRET = 'fictional-0123456789' ;

    private const array HOLDERS =
    [
        ArangoClient::class             ,
        ArangoCommand::class            ,
        ArangoDB::class                 ,
        ArangoFacadeTestCommand::class  ,
        ArangoTestClientsCommand::class ,
        ClientOptions::class            ,
        Database::class                 ,
        HttpTransport::class            ,
    ] ;

    /**
     * The arguments of the calls are kept in the traces, as PHP does without a `php.ini`.
     */
    protected function setUp() :void
    {
        $this->ignoreArgs = (string) ini_set( 'zend.exception_ignore_args' , '0' ) ;
    }

    protected function tearDown() :void
    {
        ini_set( 'zend.exception_ignore_args' , $this->ignoreArgs ) ;
    }

    private string $ignoreArgs = '' ;

    /**
     * The secret is read inside : an argument of the test would show in the trace too.
     *
     * @return array<string,array{0:Closure():mixed}>
     */
    public static function failures() :array
    {
        $config = static fn( array $more = [] ) :array => [ 'endpoint' => self::DEAD , 'database' => 'app' , 'user' => 'root' , 'password' => self::SECRET , ...$more ] ;

        return
        [
            'login, connection refused'    => [ static fn() => new ArangoDB( $config() )->login( 'root' , self::SECRET )                 ] ,
            'wrong configuration'          => [ static fn() => new ArangoDB( $config( [ 'timeout' => 'x' ] ) )                           ] ,
            'wrong configuration, a token' => [ static fn() => new ArangoDB( $config( [ 'timeout' => 'x' , 'token' => self::SECRET ] ) ) ] ,
            'no endpoint'                  => [ static fn() => new ArangoClient( new ClientOptions( password: self::SECRET ) )           ] ,
        ] ;
    }

    #[DataProvider( 'failures' )]
    public function testTheTraceOfAFailureHoldsNoSecret( Closure $fail ) :void
    {
        try
        {
            $fail() ;
        }
        catch ( Throwable $error )
        {
            $trace = $error->getTraceAsString() . json_encode( $error->getTrace() , JSON_PARTIAL_OUTPUT_ON_ERROR ) ;

            $this->assertStringNotContainsString( substr( self::SECRET , 0 , 10 )           , $trace ) ;
            $this->assertStringNotContainsString( base64_encode( 'root:' . self::SECRET ) , $trace ) ;
            return ;
        }

        $this->fail( 'The call was expected to fail.' ) ;
    }

    /**
     * @return Generator<string,array{0:class-string}>
     */
    public static function classes() :Generator
    {
        foreach ( self::HOLDERS as $class )
        {
            yield $class => [ $class ] ;
        }
    }

    /**
     * The methods of the traits a class uses are read with its own, the ones of another library are not.
     *
     * @param class-string $class
     */
    #[DataProvider( 'classes' )]
    public function testEveryParameterThatHoldsASecretIsMarked( string $class ) :void
    {
        $found   = 0 ;
        $missing = [] ;

        $methods = array_filter( new ReflectionClass( $class )->getMethods() , static fn( ReflectionMethod $method ) :bool => str_contains( (string) $method->getFileName() , '/oihana/arango/' ) ) ;

        foreach ( $methods as $method )
        foreach ( $method->getParameters() as $parameter )
        {
            $type = $parameter->getType() ;
            $type = $type instanceof ReflectionNamedType ? $type->getName() : '' ;

            $named  = in_array( $parameter->getName() , [ 'config' , 'init' , 'password' , 'token' ] , true ) ;
            $object = $method->isConstructor() && in_array( $type , [ ArangoClient::class , ClientOptions::class , HttpTransport::class ] , true ) ;

            if ( $named || $object )
            {
                $found++ ;
                if ( $parameter->getAttributes( SensitiveParameter::class ) === [] )
                {
                    $missing[] = $method->getName() . '( $' . $parameter->getName() . ' )' ;
                }
            }
        }

        $this->assertSame( [] , $missing ) ;
        $this->assertGreaterThan( 0 , $found ) ;
    }
}
