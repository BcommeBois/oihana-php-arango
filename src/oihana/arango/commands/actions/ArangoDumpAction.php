<?php

namespace oihana\arango\commands\actions;

use DateInvalidOperationException;
use InvalidArgumentException;
use SensitiveParameter;
use oihana\commands\enums\ExitCode;
use Random\RandomException;
use ReflectionException;
use RuntimeException;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\commands\enums\ArangoCommandParam;
use oihana\arango\commands\options\ArangoDumpOption;
use oihana\arango\commands\traits\ArangoClientTrait;
use oihana\arango\commands\traits\ArangoCollectionsTrait;
use oihana\arango\commands\traits\ArangoDumpTrait;
use oihana\arango\commands\traits\ArangoMaskingTrait;
use oihana\arango\commands\traits\ArangoOptionsTrait;
use oihana\arango\commands\traits\ArangoProfileTrait;
use oihana\arango\commands\traits\ArangoRotationTrait;
use oihana\arango\commands\traits\ArangoWorkingDirectoryTrait;
use oihana\arango\commands\traits\DirectoryTrait;
use oihana\arango\commands\options\ArangoCommandOption;
use oihana\arango\commands\options\RetentionOption;
use oihana\arango\db\enums\ArangoConfig;

use oihana\commands\enums\CommandArg;
use oihana\commands\exceptions\MissingPassphraseException;
use oihana\commands\traits\EncryptTrait;

use oihana\enums\Char;

use oihana\files\enums\CompressionType;
use oihana\files\enums\FileExtension;
use oihana\files\exceptions\DirectoryException;
use oihana\files\exceptions\FileException;
use oihana\files\exceptions\UnsupportedCompressionException;
use oihana\files\openssl\OpenSSLFileEncryption;

use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function oihana\files\archive\tar\tarDirectory;
use function oihana\files\assertFile;
use function oihana\files\deleteDirectory;
use function oihana\files\getDirectory;
use function oihana\files\makeDirectory;
use function oihana\files\makeTimestampedDirectory;

// Basic command :
// $ composer arango:dump
// $ php bin/console.php command:arangodb dump

// List all dump files
// $ composer arango:list
// $ php bin/console.php command:arangodb dump --list

// Anonymize at dump time (dump-only). The convenient form via a profile /
// [arango.dump.masking] is applied by the portable PHP engine (any edition):
// $ php bin/console.php command:arangodb dump --profile test-local
// Or a native arangodump maskings file (Enterprise edition only):
// $ php bin/console.php command:arangodb dump --maskings /etc/oihana/maskings.json

/**
 * The command to manage an ArangoDB database.
 */
trait ArangoDumpAction
{
    use ArangoClientTrait ,
        ArangoCollectionsTrait ,
        ArangoDumpTrait ,
        ArangoListDumpsAction ,
        ArangoMaskingTrait ,
        ArangoOptionsTrait ,
        ArangoProfileTrait ,
        ArangoRotationTrait ,
        ArangoWorkingDirectoryTrait ,
        DirectoryTrait ,
        EncryptTrait ;

    /**
     * The system collections added by a `--complete` backup (the custom
     * analyzers and the named graph definitions).
     */
    private const array COMPLETE_SYSTEM_COLLECTIONS = [ '_analyzers' , '_graphs' ] ;

    /**
     * The compression of the dump file.
     * @var string|null
     */
    public ?string $compression = CompressionType::GZIP ;

    /**
     * Dump the ArangoDB database.
     *
     * @param InputInterface $input
     * @param OutputInterface $output
     *
     * @return int
     *
     * @throws DateInvalidOperationException
     * @throws DirectoryException
     * @throws FileException
     * @throws MissingPassphraseException
     * @throws RandomException
     * @throws ReflectionException
     * @throws UnsupportedCompressionException
     */
    public function dump( InputInterface $input, OutputInterface $output ) :int
    {
        if( $input->getOption( ArangoCommandOption::LIST ) )
        {
            // A profile can carry its own output directory, so list the same
            // place a profile dump would have written to.
            $listProfile = $this->resolveProfile( $input->getOption( ArangoCommandOption::PROFILE ) ) ;
            $listDir     = $listProfile !== null ? $this->profileDirectory( $listProfile ) : null ;
            return $this->listDumps( $input , $output , $listDir ) ;
        }

        $io = $this->getIO( $input , $output ) ;

        // --prune : rotation only (no new dump).
        if( $input->getOption( ArangoCommandOption::PRUNE ) )
        {
            $io->section( 'Prune the arangodb dumps' ) ;

            $retention = is_array( $this->dumpConfig[ ArangoCommandParam::RETENTION ] ?? null ) ? $this->dumpConfig[ ArangoCommandParam::RETENTION ] : [] ;

            if( !$this->retentionEnabled( $retention ) )
            {
                $io->warning( 'No retention policy configured ([arango.dump.retention]) — nothing to prune.' ) ;
                return ExitCode::SUCCESS ;
            }

            // A profile can carry its own output directory, so prune the same
            // place a profile dump would have written to.
            $pruneProfile = $this->resolveProfile( $input->getOption( ArangoCommandOption::PROFILE ) ) ;
            $profileDir   = $pruneProfile !== null ? $this->profileDirectory( $pruneProfile ) : null ;
            $directory    = getDirectory( $input->getOption( ArangoCommandOption::DIRECTORY ) ?? $profileDir ?? $this->directory ) ;
            $this->pruneDumps( $directory , $this->resolveRetentionPolicy( $retention ) , null , (bool) $input->getOption( ArangoCommandOption::DRY_RUN ) , $io ) ;

            $io->newLine() ;
            return ExitCode::SUCCESS ;
        }

        $this->assertSingleDatabase( $this->dumpConfig , $input ) ;

        // 00 - Initialize the process

        $action = $input->getArgument( CommandArg::ACTION ) ?? Char::EMPTY ;

        // --- Selection: --complete, a profile, or the --collection / --ignore-collection flags ---

        $complete = (bool) $input->getOption( ArangoCommandOption::COMPLETE )
                 || (bool) ( $this->dumpConfig[ ArangoCommandOption::COMPLETE ] ?? false ) ;

        $profileName = $input->getOption( ArangoCommandOption::PROFILE ) ;
        $profile     = $this->resolveProfile( $profileName ) ;

        $collection = $this->normalizeCollections( (array) $input->getOption( ArangoCommandOption::COLLECTION        ) ) ;
        $ignore     = $this->normalizeCollections( (array) $input->getOption( ArangoCommandOption::IGNORE_COLLECTION ) ) ;
        $label      = $this->sanitizeLabel( $input->getOption( ArangoCommandOption::LABEL ) ) ;

        if( $complete && ( $collection !== [] || $ignore !== [] || $profile !== null ) )
        {
            throw new InvalidArgumentException( '--complete backs up the whole database (plus _analyzers and _graphs) and cannot be combined with --collection / --ignore-collection / --profile.' ) ;
        }

        if( $profile !== null && ( $collection !== [] || $ignore !== [] ) )
        {
            throw new InvalidArgumentException( '--profile cannot be combined with --collection / --ignore-collection (choose one selection mode).' ) ;
        }

        $this->assertCollectionTargeting( $collection , $ignore ) ;

        // Connection — the CLI wins over the profile **source** connection
        // (dump only), which wins over the [arango] configuration.
        $connection = $profile !== null ? $this->profileConnection( $profile ) : [] ;

        // A profile can also carry its own output directory (dump only). The
        // --directory CLI flag still wins; the global [app].dumps is the floor.
        $profileDirectory = $profile !== null ? $this->profileDirectory( $profile ) : null ;

        $database   = $input->getOption( ArangoConfig::DATABASE ) ?? $connection[ ArangoConfig::DATABASE ] ?? $this->getDatabase() ;
        $endpoint   = $input->getOption( ArangoConfig::ENDPOINT ) ?? $connection[ ArangoConfig::ENDPOINT ] ?? $this->getEndpoint() ;
        $password   = $input->getOption( ArangoConfig::PASSWORD ) ?? $connection[ ArangoConfig::PASSWORD ] ?? $this->getPassword() ;
        $username   = $input->getOption( ArangoConfig::USER     ) ?? $connection[ ArangoConfig::USER     ] ?? $this->getUsername() ;

        $partial = $collection !== [] || $ignore !== [] || $profile !== null ;

        $io->section( sprintf( "Dump the '%s' database" , $database ) ) ;

        // Resolve the effective list of collections to pass to arangodump.
        //
        // - --profile : the positive selection minus exclude; an exclude-only
        //   profile means "everything minus exclude" (needs the HTTP API).
        // - --collection : validated best-effort against the live database
        //   (skipped with a warning when the HTTP API is unreachable).
        // - --ignore-collection : arangodump has no exclusion option, so the
        //   complement is computed client-side and passed as --collection.

        $targetCollections = $collection ;

        if( $complete )
        {
            $io->text( 'Complete backup (+ system: ' . implode( ', ' , self::COMPLETE_SYSTEM_COLLECTIONS ) . ')' ) ;

            $targetCollections = $this->dumpCompleteCollections( $endpoint , $username , $password , $database ) ;

            $io->text( sprintf( '→ %d collection(s) will be dumped.' , count( $targetCollections ) ) ) ;
        }
        elseif( $profile !== null )
        {
            $io->text( sprintf( 'Profile : %s' , $profileName ) ) ;

            $available         = $this->profilePositive( $profile ) === []
                               ? $this->dumpAvailableCollections( $endpoint , $username , $password , $database )
                               : [] ;
            $targetCollections = $this->profileSelection( $profile , $available ) ;

            if( $targetCollections === [] )
            {
                throw new RuntimeException( 'Nothing to dump: the profile selects no collection.' ) ;
            }

            $io->text( sprintf( '→ %d collection(s) will be dumped.' , count( $targetCollections ) ) ) ;
        }
        elseif( $ignore !== [] )
        {
            $io->text( 'Ignored collections : ' . implode( ', ' , $ignore ) ) ;

            $available = $this->dumpAvailableCollections( $endpoint , $username , $password , $database ) ;

            $missing = $this->missingCollections( $ignore , $available ) ;
            if( $missing !== [] )
            {
                throw new RuntimeException
                (
                    sprintf
                    (
                        'Unknown collection(s): %s. Available collections: %s.' ,
                        implode( ', ' , $missing ) ,
                        implode( ', ' , $available )
                    )
                ) ;
            }

            $targetCollections = $this->excludeCollections( $available , $ignore ) ;
            if( $targetCollections === [] )
            {
                throw new RuntimeException( 'Nothing to dump: every collection is excluded by --ignore-collection.' ) ;
            }

            $io->text( sprintf( '→ %d collection(s) will be dumped.' , count( $targetCollections ) ) ) ;
        }
        elseif( $collection !== [] )
        {
            $io->text( 'Collections : ' . implode( ', ' , $collection ) ) ;

            $db = $this->buildDatabase( $endpoint , $username , $password , $database ) ;
            if( $db === null )
            {
                $io->warning( 'Collection validation skipped — no ArangoDB HTTP client available.' ) ;
            }
            else
            {
                try
                {
                    $available = array_map( fn( $c ) => $c->getName() , $db->collections( true ) ) ;
                    $missing   = $this->missingCollections( $collection , $available ) ;

                    if( $missing !== [] )
                    {
                        throw new RuntimeException
                        (
                            sprintf
                            (
                                'Unknown collection(s): %s. Available collections: %s.' ,
                                implode( ', ' , $missing ) ,
                                implode( ', ' , $available )
                            )
                        ) ;
                    }
                }
                catch( ArangoException $exception )
                {
                    $io->warning( 'Collection validation skipped — ArangoDB HTTP API unreachable: ' . $exception->getMessage() ) ;
                }
            }
        }

        // --- Masking (dump-only) ---
        // The convenient table (profile overrides the [arango.dump.masking]
        // default) is applied by the portable PHP engine after the dump — it
        // works on any edition. A native maskings file (--maskings, or the
        // [arango.dump] maskings config default) drives arangodump's own masking
        // (Enterprise only) and, when present, takes over: the PHP engine is off.

        $maskingTable = $this->dumpConfig[ ArangoCommandParam::MASKING ] ?? null ;
        if( is_array( $profile ) && isset( $profile[ ArangoCommandParam::MASKING ] ) )
        {
            $maskingTable = $profile[ ArangoCommandParam::MASKING ] ;
        }

        $nativeMaskingsCli = $input->getOption( ArangoCommandOption::MASKINGS ) ;
        $nativeMaskingsCli = ( is_string( $nativeMaskingsCli ) && $nativeMaskingsCli !== '' ) ? $nativeMaskingsCli : null ;

        $configMaskings = $this->dumpConfig[ ArangoDumpOption::MASKINGS ] ?? null ;
        $nativePresent  = $nativeMaskingsCli !== null || ( is_string( $configMaskings ) && $configMaskings !== '' ) ;

        $usePhpMasking = !$nativePresent && is_array( $maskingTable ) && $maskingTable !== [] ;

        // Compile early so an invalid masker/mode fails before the dump runs.
        $compiledMasking = $usePhpMasking ? $this->compileMaskings( $maskingTable ) : [] ;

        // A rule on a collection that does not exist would leave the data in clear.
        // The default rules (`*`) name none : alone, they need no list.
        if( $this->unknownMaskings( $usePhpMasking ? $maskingTable : [] , [] ) !== [] )
        {
            $available = $this->dumpAvailableCollections( $endpoint , $username , $password , $database , true , 'The masking' ) ;
            $unknown   = $this->unknownMaskings( $maskingTable , $available ) ;

            if( $unknown !== [] )
            {
                throw new RuntimeException
                (
                    sprintf
                    (
                        'Unknown collection in the masking rule(s): %s. Available collections: %s.' ,
                        implode( ', ' , $unknown ) ,
                        implode( ', ' , array_filter( $available , fn( string $name ) => !static::isSystemCollection( $name ) ) )
                    )
                ) ;
            }
        }

        // --dry-run : report the resolved plan, run nothing.
        if( $input->getOption( ArangoCommandOption::DRY_RUN ) )
        {
            $io->text( sprintf( 'Source  : %s @ %s' , $database , $endpoint ) ) ;
            $io->text( 'Output  : ' . ( $input->getOption( ArangoCommandOption::DIRECTORY ) ?? $profileDirectory ?? $this->directory ) ) ;
            $io->text( 'Collections : ' . ( $targetCollections === [] ? 'all' : implode( ', ' , $targetCollections ) ) ) ;

            if( $nativePresent )
            {
                $io->text( 'Masking : native arangodump file (Enterprise)' ) ;
            }
            elseif( $usePhpMasking )
            {
                $io->text( sprintf( 'Masking : %d convenient entry(ies) — PHP engine' , count( $maskingTable ) ) ) ;
            }

            $io->success( 'Dry run — nothing was dumped.' ) ;
            return ExitCode::SUCCESS ;
        }

        if( $nativeMaskingsCli !== null )
        {
            assertFile( $nativeMaskingsCli ) ;
        }

        $outputDirectory = makeDirectory( $input->getOption( ArangoCommandOption::DIRECTORY ) ?? $profileDirectory ?? $this->directory ) ;
        $tmpDirectory    = $this->createWorkingDirectory( $action ) ;

        // 01. Creates the timestamped directory YYYY-MM-DDThh:mm:ss-{database}[-partial][-{label}]

        $timestampedDirectory = makeTimestampedDirectory
        (
            date     : $input->getOption( ArangoCommandOption::DATE ) ,
            basePath : $tmpDirectory ,
            suffix   : static::getArchiveNameSuffix( $database , $partial , $label ) ,
            timezone : $this->timezone   ?? self::DEFAULT_TIMEZONE ,
            format   : $this->dateFormat ?? self::DEFAULT_DATE_FORMAT ,
        ) ;

        // $io->text( '🗂 timestamped directory :: ' . $timestampedDirectory );

        // 02. Dump the ArangoDB database

        $explicit =
        [
            ArangoDumpOption::SERVER_DATABASE  => $database ,
            ArangoDumpOption::SERVER_ENDPOINT  => $endpoint ,
            ArangoDumpOption::SERVER_PASSWORD  => $password ,
            ArangoDumpOption::SERVER_USERNAME  => $username ,
            ArangoDumpOption::OUTPUT_DIRECTORY => $timestampedDirectory
        ] ;

        if( $targetCollections !== [] )
        {
            $explicit[ ArangoDumpOption::COLLECTION ] = $targetCollections ;
        }

        // A complete backup lists the system collections explicitly, so
        // arangodump must be allowed to dump them.
        if( $complete )
        {
            $explicit[ ArangoDumpOption::INCLUDE_SYSTEM_COLLECTIONS ] = true ;
        }

        // Native arangodump masking (Enterprise): a CLI file overrides the config.
        if( $nativeMaskingsCli !== null )
        {
            $explicit[ ArangoDumpOption::MASKINGS ] = $nativeMaskingsCli ;
        }

        // PHP masking post-processes the dumped data files, so keep them plain JSON.
        if( $usePhpMasking )
        {
            $explicit[ ArangoDumpOption::COMPRESS_OUTPUT ] = false ;

            // Only when it was asked for : arangodump knows this option since the version 3.12.
            if( $this->dumpConfig[ ArangoDumpOption::DUMP_VPACK ] ?? false )
            {
                $explicit[ ArangoDumpOption::DUMP_VPACK ] = false ;
            }
        }

        // Layer the [arango.dump] config defaults under the resolved
        // connection/output, then let the curated CLI flags override.
        $options = $this->resolveDumpOptions( $explicit , $input ) ;

        $this->arangoDump( options : $options , silent : $output->isQuiet() ) ;

        // Anonymize the dumped data with the portable PHP engine (any edition).
        if( $usePhpMasking )
        {
            $unmatched = $this->unmatchedMaskings( $timestampedDirectory , $compiledMasking ) ;
            $count     = $this->maskDumpDirectory( $timestampedDirectory , $compiledMasking ) ;

            $io->text( sprintf( 'Masking : %d data file(s) anonymized (PHP engine).' , $count ) ) ;

            if( $unmatched !== [] )
            {
                $io->warning( sprintf( 'Masking : no value found for %s — check these paths before sharing the archive.' , implode( ', ' , $unmatched ) ) ) ;
            }
        }

        $io->newLine() ;

        // 03. Creates the archive file (tar.gz)

        $fromFile = $this->writePrivately( fn() => tarDirectory( $timestampedDirectory , $this->compression ) ) ;

        // $io->text( '📄 tar file  :: ' . $fromFile );

        // 04. Encrypted the archive file (tar.gz.enc) (optional)

        if( $this->shouldEncrypt( $input ) )
        {
            $passphrase = $this->getPassphrase( $input , $output ) ;

            $encryptor = new OpenSSLFileEncryption( $passphrase );

            $this->writePrivately( fn() => $encryptor->encrypt( $fromFile ) ) ;

            $fromFile = $fromFile . FileExtension::ENCRYPTED  ;

            deleteDirectory( $timestampedDirectory ) ;
        }

        // 05 - Move the archive file in the output directory — on another volume, the move is a copy

        $toFile = $outputDirectory. DIRECTORY_SEPARATOR . basename( $fromFile ) ;
        if( !$this->writePrivately( fn() => rename( $fromFile , $toFile ) ) )
        {
            // @codeCoverageIgnoreStart
            throw new RuntimeException( "Failed to move the archive file in the final directory." ) ;
            // @codeCoverageIgnoreEnd
        }

        // The full path, ready to copy — even under --quiet, since a scheduled
        // dump is the one whose log most needs to say where its archive went.
        $io->writeln( sprintf( 'Archive : %s' , realpath( $toFile ) ?: $toFile ) , OutputInterface::VERBOSITY_QUIET ) ;

        // 05b - Rotation: prune automatically after a successful dump (opt-in),
        // never touching the archive just created.
        $retention = is_array( $this->dumpConfig[ ArangoCommandParam::RETENTION ] ?? null ) ? $this->dumpConfig[ ArangoCommandParam::RETENTION ] : [] ;
        if( ( $retention[ RetentionOption::AUTO ] ?? false ) && $this->retentionEnabled( $retention ) )
        {
            $this->pruneDumps( $outputDirectory , $this->resolveRetentionPolicy( $retention ) , $toFile , false , $io ) ;
        }

        // 06 - Finish the process

        $io->newLine() ;
        $io->success( 'Database dump completed successfully.' ) ;

        return ExitCode::SUCCESS ;
    }

    /**
     * Returns the collection names of the live database, or throws when the HTTP
     * API is unavailable — used where the list is required : the exclusion paths
     * (`--ignore-collection` and exclude-only profiles), `--complete` and the
     * masking rules.
     *
     * @param string $endpoint
     * @param string $username
     * @param string $password
     * @param string $database
     * @param bool   $system   Whether to include the system collections.
     * @param string $subject  What requires the list, to open the message of the exception.
     *
     * @return array<int,string>
     *
     * @throws RuntimeException When the list cannot be read.
     */
    private function dumpAvailableCollections
    (
                              string $endpoint ,
                              string $username ,
        #[SensitiveParameter] string $password ,
                              string $database ,
                              bool   $system  = false ,
                              string $subject = 'This selection' ,
    )
    :array
    {
        $db = $this->buildDatabase( $endpoint , $username , $password , $database ) ;
        if( $db === null )
        {
            throw new RuntimeException( $subject . ' requires the ArangoDB HTTP API, but no client is available (check endpoint/database).' ) ;
        }

        try
        {
            return array_map( fn( $c ) => $c->getName() , $db->collections( $system ) ) ;
        }
        catch( ArangoException $exception )
        {
            throw new RuntimeException( $subject . ' requires the ArangoDB HTTP API, which is unreachable: ' . $exception->getMessage() , 0 , $exception ) ;
        }
    }

    /**
     * Returns the collection list of a `--complete` backup: every user
     * collection plus the {@see COMPLETE_SYSTEM_COLLECTIONS} that exist on the
     * server. Throws when the HTTP API is unavailable.
     *
     * @param string $endpoint
     * @param string $username
     * @param string $password
     * @param string $database
     * @return array<int,string>
     */
    private function dumpCompleteCollections( string $endpoint , string $username , #[SensitiveParameter] string $password , string $database ) :array
    {
        return array_values( array_filter
        (
            $this->dumpAvailableCollections( $endpoint , $username , $password , $database , true , '--complete' ) ,
            fn( string $name ) => !str_starts_with( $name , '_' ) || in_array( $name , self::COMPLETE_SYSTEM_COLLECTIONS , true ) ,
        ) ) ;
    }
}
