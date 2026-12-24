<?php

namespace tests\oihana\arango\commands\traits;

use oihana\arango\commands\options\ArangoDumpOption;
use oihana\arango\commands\options\ArangoDumpOptions;
use oihana\arango\commands\traits\ArangoProcessTrait;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Minimal host exposing the protected static helpers of
 * {@see ArangoProcessTrait}.
 */
class ArangoProcessTraitStub
{
    use ArangoProcessTrait ;

    public static function arguments( ArangoDumpOptions $options ) :array
    {
        return static::optionsToArguments( $options , ArangoDumpOption::class ) ;
    }

    public static function run( array $arguments , bool $silent = false , ?string $password = null ) :int
    {
        return static::runProcess( $arguments , $silent , $password ) ;
    }

    public static function stop() :void
    {
        static::stopProcess() ;
    }
}

/**
 * Unit coverage for {@see ArangoProcessTrait}.
 *
 * The security-critical guarantee is that option values are carried as
 * individual `argv` entries (never quoted into a shell string), so a value
 * containing shell metacharacters cannot break or inject into the command.
 */
class ArangoProcessTraitTest extends TestCase
{
    // -------------------------------------------------------------------------
    // optionsToArguments
    // -------------------------------------------------------------------------

    public function testScalarBecomesFlagThenValue() :void
    {
        $options = ArangoDumpOptions::create( [ ArangoDumpOption::SERVER_DATABASE => 'mydb' ] ) ;
        $this->assertSame( [ '--server.database' , 'mydb' ] , ArangoProcessTraitStub::arguments( $options ) ) ;
    }

    public function testArrayRepeatsTheFlag() :void
    {
        $options = ArangoDumpOptions::create( [ ArangoDumpOption::COLLECTION => [ 'users' , 'products' ] ] ) ;
        $this->assertSame
        (
            [ '--collection' , 'users' , '--collection' , 'products' ] ,
            ArangoProcessTraitStub::arguments( $options ) ,
        ) ;
    }

    public function testBooleanTrueBecomesAStandaloneFlag() :void
    {
        // A boolean-true option emits the flag alone, with no following value.
        $options = ArangoDumpOptions::create( [ ArangoDumpOption::DUMP_DATA => true ] ) ;
        $this->assertSame( [ '--dump-data' ] , ArangoProcessTraitStub::arguments( $options ) ) ;
    }

    public function testTheVPackOptionBearsTheNameArangodumpKnows() :void
    {
        $this->assertSame( [ '--dump-vpack' ] , ArangoProcessTraitStub::arguments( ArangoDumpOptions::create( [ ArangoDumpOption::DUMP_VPACK => true ] ) ) ) ;
    }

    public function testMetacharacterValueStaysOneArgument() :void
    {
        // The crux: a value with shell metacharacters must remain a single,
        // verbatim argv entry — no quoting, no splitting, no escaping.
        $payload = 'p@ss $(touch /tmp/x) `id` ; rm -rf /' ;
        $options = ArangoDumpOptions::create( [ ArangoDumpOption::SERVER_USERNAME => $payload ] ) ;

        $arguments = ArangoProcessTraitStub::arguments( $options ) ;

        $this->assertSame( [ '--server.username' , $payload ] , $arguments ) ;
    }

    public function testThePasswordIsNeverAnArgument() :void
    {
        $options = ArangoDumpOptions::create( [ ArangoDumpOption::SERVER_USERNAME => 'reader' , ArangoDumpOption::SERVER_PASSWORD => 'open-sesame' ] ) ;

        $this->assertSame( [ '--server.username' , 'reader' ] , ArangoProcessTraitStub::arguments( $options ) ) ;
    }

    // -------------------------------------------------------------------------
    // runProcess
    // -------------------------------------------------------------------------

    public function testRunProcessReturnsExitCode() :void
    {
        if ( PHP_OS_FAMILY === 'Windows' )
        {
            $this->markTestSkipped( 'POSIX-only exit-code probe.' ) ;
        }

        $this->assertSame( 0 , ArangoProcessTraitStub::run( [ 'true' ]  , true ) ) ;
        $this->assertNotSame( 0 , ArangoProcessTraitStub::run( [ 'false' ] , true ) ) ;
    }

    public function testARunningProcessIsStopped() :void
    {
        if ( !function_exists( 'pcntl_alarm' ) )
        {
            $this->markTestSkipped( 'The pcntl extension is required.' ) ;
        }

        $async   = pcntl_async_signals( true ) ;
        $handler = pcntl_signal_get_handler( SIGALRM ) ;

        pcntl_signal( SIGALRM , static fn() => ArangoProcessTraitStub::stop() ) ;
        pcntl_alarm( 1 ) ;

        $start = microtime( true ) ;

        try
        {
            $this->assertNotSame( 0 , ArangoProcessTraitStub::run( [ 'sleep' , '20' ] , true ) ) ;
            $this->assertLessThan( 10 , microtime( true ) - $start ) ;
        }
        finally
        {
            pcntl_alarm( 0 ) ;
            pcntl_signal( SIGALRM , $handler ) ;
            pcntl_async_signals( $async ) ;
        }
    }

    public function testStoppingWithoutProcessIsNotAnError() :void
    {
        ArangoProcessTraitStub::stop() ;

        $this->assertSame( 0 , ArangoProcessTraitStub::run( [ 'true' ] , true ) ) ;
    }

    /**
     * Passwords a configuration file or an argument would alter.
     *
     * @return array<string, array{0: string}>
     */
    public static function passwords() :array
    {
        return
        [
            'plain'     => [ 'Abc123' ] ,
            'hash'      => [ 'ab#cd' ] ,
            'spaces'    => [ ' ab cd ' ] ,
            'quotes'    => [ '"ab"c' ] ,
            'at signs'  => [ 'a@HOME@b' ] ,
            'dollar'    => [ 'a$b\\c' ] ,
            'separator' => [ 'a=b;c' ] ,
            'accents'   => [ 'é€' ] ,
        ] ;
    }

    #[DataProvider( 'passwords' )]
    public function testThePasswordIsGivenOnTheStandardInput( string $password ) :void
    {
        $file = tempnam( sys_get_temp_dir() , 'arango_proc_stdin_' ) ;

        try
        {
            $status = ArangoProcessTraitStub::run( [ PHP_BINARY , '-r' , 'file_put_contents( $argv[ 1 ] , stream_get_contents( STDIN ) ) ;' , $file ] , true , $password ) ;

            $this->assertSame( 0 , $status ) ;
            $this->assertSame( $password . PHP_EOL , file_get_contents( $file ) ) ;
        }
        finally
        {
            unlink( $file ) ;
        }
    }

    public function testAProcessThatReadsNoPasswordIsNotAnError() :void
    {
        $this->assertSame( 0 , ArangoProcessTraitStub::run( [ PHP_BINARY , '-r' , 'exit( 0 ) ;' ] , true , 'open-sesame' ) ) ;
    }

    public function testRunProcessDoesNotInvokeAShell() :void
    {
        if ( PHP_OS_FAMILY === 'Windows' )
        {
            $this->markTestSkipped( 'POSIX-only shell-injection probe.' ) ;
        }

        $marker = sys_get_temp_dir() . '/arango_proc_shell_probe_' . getmypid() ;
        @unlink( $marker ) ;

        // If a shell interpreted argv[1], $(touch <marker>) would create the
        // file. With proc_open(array) there is no shell, so echo just prints
        // the literal string and the marker is never created.
        ArangoProcessTraitStub::run( [ 'echo' , '$(touch ' . $marker . ')' ] , true ) ;

        $this->assertFileDoesNotExist( $marker ) ;
        @unlink( $marker ) ;
    }
}
