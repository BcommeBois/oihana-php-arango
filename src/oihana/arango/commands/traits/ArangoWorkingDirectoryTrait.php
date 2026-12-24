<?php

namespace oihana\arango\commands\traits;

use Closure;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use UnexpectedValueException;

use oihana\arango\commands\enums\ArangoAction;

use oihana\files\exceptions\DirectoryException;

use Symfony\Component\Uid\Uuid;

use function oihana\files\deleteDirectory;
use function oihana\files\getTemporaryDirectory;
use function oihana\files\makePrivateTemporaryDirectory;

/**
 * The directory a dump or a restore works in : the documents are there in clear
 * while it runs, so only its owner reads it, and each run has its own.
 *
 * A run deletes its own directory and no other : several commands may work at the
 * same time, and a command that only reads has nothing to delete. A run that was
 * killed cannot clean up after itself : the next one deletes what it left, once
 * nothing was written there for {@see WORKING_DIRECTORY_LIFETIME} seconds.
 *
 * The host provides `$id` and `getName()`, which name the place where it works.
 *
 * @package oihana\arango\commands\traits
 * @author  Marc Alcaraz (ekameleon)
 * @since   1.12.0
 */
trait ArangoWorkingDirectoryTrait
{
    /**
     * The seconds without a write after which the directory of a killed run is deleted.
     */
    public const int WORKING_DIRECTORY_LIFETIME = 86400 ;

    /**
     * The directory of the current run, null when it has none.
     * @var string|null
     */
    protected ?string $workingDirectory = null ;

    /**
     * Creates the directory of this run, and deletes those the killed runs left.
     *
     * @param string $action The action that runs, see {@see ArangoAction}.
     *
     * @return string The path of the directory, that only its owner reads.
     *
     * @throws DirectoryException When the directory cannot be created.
     */
    protected function createWorkingDirectory( string $action ) :string
    {
        $this->deleteWorkingDirectory() ;
        $this->deleteStaleWorkingDirectories() ;

        return $this->workingDirectory = makePrivateTemporaryDirectory( [ (string) $this->id , (string) $this->getName() , $action , (string) Uuid::v4() ] ) ;
    }

    /**
     * Deletes the directory of this run, if it has one.
     *
     * @return void
     *
     * @throws DirectoryException When the directory cannot be deleted.
     */
    protected function deleteWorkingDirectory() :void
    {
        $directory = $this->workingDirectory ;

        $this->workingDirectory = null ;

        if ( $directory !== null && is_dir( $directory ) )
        {
            deleteDirectory( $directory ) ;
        }
    }

    /**
     * Runs a function whose files only their owner may read, wherever it writes them.
     *
     * The directories it creates stay open to the other accounts for the crossing : the archiver
     * creates one it shares between the programs of the machine.
     *
     * @param Closure $write The function to run.
     *
     * @return mixed What the function returns.
     */
    protected function writePrivately( Closure $write ) :mixed
    {
        $umask = umask( 0066 ) ;

        try
        {
            return $write() ;
        }
        finally
        {
            umask( $umask ) ;
        }
    }

    /**
     * Deletes the directories the killed runs left. One that resists stops nothing : it may
     * belong to another account.
     *
     * @return void
     */
    private function deleteStaleWorkingDirectories() :void
    {
        $limit = time() - self::WORKING_DIRECTORY_LIFETIME ;

        foreach ( [ ArangoAction::DUMP , ArangoAction::RESTORE ] as $action )
        {
            $parent = getTemporaryDirectory( [ (string) $this->id , (string) $this->getName() , $action ] ) ;

            foreach ( is_dir( $parent ) ? ( @scandir( $parent ) ?: [] ) : [] as $name )
            {
                $directory = $parent . DIRECTORY_SEPARATOR . $name ;

                if ( !Uuid::isValid( $name ) || is_link( $directory ) || !is_dir( $directory ) )
                {
                    continue ;
                }

                try
                {
                    if ( $this->lastWrite( $directory ) < $limit )
                    {
                        deleteDirectory( $directory ) ;
                    }
                }
                catch ( DirectoryException | RuntimeException | UnexpectedValueException )
                {
                    continue ;
                }
            }
        }
    }

    /**
     * The time of the last write in a directory, whatever its depth.
     *
     * @param string $directory The directory to read.
     *
     * @return int
     *
     * @throws RuntimeException|UnexpectedValueException When a part of it cannot be read, or is deleted meanwhile.
     */
    private function lastWrite( string $directory ) :int
    {
        $last  = (int) filemtime( $directory ) ;
        $files = new RecursiveIteratorIterator
        (
            new RecursiveDirectoryIterator( $directory , FilesystemIterator::SKIP_DOTS ) ,
            RecursiveIteratorIterator::SELF_FIRST
        ) ;

        foreach ( $files as $file )
        {
            $last = max( $last , $file->getMTime() ) ;
        }

        return $last ;
    }
}
