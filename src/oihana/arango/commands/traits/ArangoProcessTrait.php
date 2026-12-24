<?php

namespace oihana\arango\commands\traits;

use ReflectionException;
use RuntimeException;
use SensitiveParameter;

use oihana\arango\commands\options\ArangoDumpOption;

use oihana\commands\enums\ExitCode;

use oihana\enums\Char;
use oihana\options\Option;
use oihana\options\Options;

use function oihana\commands\helpers\terminateProcessTree;

/**
 * Builds and runs the `arangodump` / `arangorestore` external processes
 * **without going through a shell**.
 *
 * The previous implementation passed a single string (assembled by the
 * options serializer, which only `json_encode`s values) to `system()`.
 * Inside a shell, that string is re-parsed: a value containing `$(…)`,
 * backticks, spaces or quotes would break the command — or inject
 * arbitrary shell. Building an explicit argument vector and handing it to
 * {@see proc_open()} (array form, available since PHP 7.4) bypasses the
 * shell entirely, so option values are passed verbatim as `argv` entries
 * and can never be re-interpreted.
 *
 * The password is the exception : the arguments of a process are read by every
 * account of the machine. It is given on the standard input, where the tools
 * read it when no option holds it.
 *
 * @package oihana\arango\commands\traits
 * @author  Marc Alcaraz (ekameleon)
 * @since   1.0.0
 */
trait ArangoProcessTrait
{
    /**
     * The identifier of the running process, `null` when none runs.
     * @var int|null
     */
    private static ?int $processId = null ;

    /**
     * The time between two looks at the running process, in microseconds.
     */
    private const int WATCH_DELAY = 50_000 ;

    /**
     * Converts an {@see Options} object into a flat argument vector, using
     * the same flag mapping as the string serializer (prefix +
     * {@see Option::getCommandOption()}), but keeping each value as its own
     * `argv` entry instead of quoting it into a shell string.
     *
     * - array value  → the flag is repeated for each item (`--collection a --collection b`);
     * - boolean true → the bare flag (`--create-collection`);
     * - boolean false → flag followed by the literal `false`;
     * - scalar value → flag followed by the value, as a single argv entry.
     *
     * Null and empty values are dropped (handled by {@see Options::toArray()}), and so is the
     * password : see {@see runProcess()}.
     *
     * @param Options $options The options to serialize.
     * @param class-string<Option> $optionClass The {@see Option} subclass providing the flag mapping.
     * @return array<int, string>
     * @throws ReflectionException
     */
    protected static function optionsToArguments( Options $options , string $optionClass ) :array
    {
        $arguments = [] ;

        foreach ( $options->toArray( true ) as $name => $value )
        {
            if ( $name === ArangoDumpOption::SERVER_PASSWORD )
            {
                continue ;
            }

            $prefix = $optionClass::getCommandPrefix( $name ) ?? Char::DOUBLE_HYPHEN ;
            $flag   = $prefix . $optionClass::getCommandOption( $name ) ;

            if ( is_array( $value ) )
            {
                foreach ( $value as $item )
                {
                    $arguments[] = $flag ;
                    $arguments[] = (string) $item ;
                }
            }
            elseif ( $value === true )
            {
                $arguments[] = $flag ;
            }
            else
            {
                $arguments[] = $flag ;
                $arguments[] = $value === false ? 'false' : (string) $value ;
            }
        }

        return $arguments ;
    }

    /**
     * Runs an external process from an argument vector, without a shell.
     *
     * stdin/stdout/stderr are inherited from the parent process so the
     * native `arangodump` / `arangorestore` progress output stays visible,
     * unless `$silent` redirects stdout/stderr to the null device.
     *
     * A password is written on the standard input, as if it was typed. Without one,
     * the process reads the standard input of its parent, and may ask for it.
     *
     * @param array<int, string> $arguments The argv (argv[0] = binary name).
     * @param bool               $silent    Whether to discard the process output.
     * @param string|null        $password  The password to give to the process.
     * @return int The process exit code.
     * @throws RuntimeException When the process cannot be started.
     */
    protected static function runProcess( array $arguments , bool $silent = false , #[SensitiveParameter] ?string $password = null ) :int
    {
        $devNull = strtoupper( substr( PHP_OS_FAMILY , 0 , 3 ) ) === 'WIN' ? 'NUL' : '/dev/null' ;
        $given   = $password !== null && $password !== Char::EMPTY ;

        $descriptors =
        [
            0 => $given  ? [ 'pipe' , 'r' ] : STDIN ,
            1 => $silent ? [ 'file' , $devNull , 'w' ] : STDOUT ,
            2 => $silent ? [ 'file' , $devNull , 'w' ] : STDERR ,
        ] ;

        $process = proc_open( $arguments , $descriptors , $pipes ) ;

        if ( !is_resource( $process ) )
        {
            // @codeCoverageIgnoreStart
            throw new RuntimeException( sprintf( 'Failed to start the process: %s' , $arguments[ 0 ] ?? Char::EMPTY ) ) ;
            // @codeCoverageIgnoreEnd
        }

        if ( $given )
        {
            // A process that ends before it reads the password closes the pipe : its exit code says why.
            @fwrite( $pipes[ 0 ] , $password . PHP_EOL ) ;
            fclose( $pipes[ 0 ] ) ;
        }

        // Watched rather than waited for : a signal is handled between two looks, not after the end of the process.
        $status = proc_get_status( $process ) ;

        self::$processId = $status[ 'pid' ] ;

        while ( $status[ 'running' ] )
        {
            usleep( self::WATCH_DELAY ) ;
            $status = proc_get_status( $process ) ;
        }

        self::$processId = null ;

        proc_close( $process ) ;

        return $status[ 'signaled' ] ? ExitCode::TERMINATED_BY_SIGNAL + $status[ 'termsig' ] : $status[ 'exitcode' ] ;
    }

    /**
     * Stops the running process and the ones it started, if any.
     *
     * @return void
     *
     * @since 1.12.0
     */
    protected static function stopProcess() :void
    {
        if ( self::$processId !== null )
        {
            terminateProcessTree( self::$processId ) ;
        }
    }
}
