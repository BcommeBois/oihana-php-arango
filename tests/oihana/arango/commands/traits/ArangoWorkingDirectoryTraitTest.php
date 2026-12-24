<?php

namespace tests\oihana\arango\commands\traits;

use RuntimeException;

use oihana\arango\commands\enums\ArangoAction;
use oihana\arango\commands\traits\ArangoWorkingDirectoryTrait;

use oihana\files\exceptions\DirectoryException;

use PHPUnit\Framework\Attributes\CoversTrait;
use PHPUnit\Framework\TestCase;

use Symfony\Component\Uid\Uuid;

use function oihana\files\deleteTemporaryDirectory;
use function oihana\files\getTemporaryDirectory;

/**
 * Host exposing the protected members of {@see ArangoWorkingDirectoryTrait}.
 */
class ArangoWorkingDirectoryTraitHost
{
    use ArangoWorkingDirectoryTrait
    {
        createWorkingDirectory as public ;
        deleteWorkingDirectory as public ;
        writePrivately         as public ;
    }

    public function __construct( public string $id )
    {
    }

    public function getName() :string
    {
        return 'command:arangodb' ;
    }
}

/**
 * Unit coverage for {@see ArangoWorkingDirectoryTrait} : a command works in its
 * own private directory, deletes that one only, and clears what the killed runs
 * left behind.
 */
#[CoversTrait( ArangoWorkingDirectoryTrait::class )]
class ArangoWorkingDirectoryTraitTest extends TestCase
{
    private string $id = '' ;

    protected function setUp() :void
    {
        $this->id = 'arango_work_test_' . bin2hex( random_bytes( 6 ) ) ;
    }

    /**
     * @throws DirectoryException
     */
    protected function tearDown() :void
    {
        deleteTemporaryDirectory( $this->id ) ;
    }

    private function host() :ArangoWorkingDirectoryTraitHost
    {
        return new ArangoWorkingDirectoryTraitHost( $this->id ) ;
    }

    /**
     * A directory in the place where the runs of an action work, with a file, last written some hours ago.
     *
     * @throws DirectoryException
     */
    private function leftover( string $name , int $hours , string $action = ArangoAction::DUMP ) :string
    {
        $directory = getTemporaryDirectory( [ $this->id , 'command:arangodb' , $action , $name ] ) ;
        $time      = time() - $hours * 3600 ;

        mkdir( $directory . '/2026-01-01-mydb' , 0o755 , true ) ;
        file_put_contents( $directory . '/2026-01-01-mydb/people.data.json' , '{}' ) ;

        touch( $directory . '/2026-01-01-mydb/people.data.json' , $time ) ;
        touch( $directory . '/2026-01-01-mydb' , $time ) ;
        touch( $directory , $time ) ;

        return $directory ;
    }

    public function testOnlyTheOwnerReadsTheWorkingDirectory() :void
    {
        $directory = $this->host()->createWorkingDirectory( ArangoAction::DUMP ) ;

        clearstatcache() ;

        $this->assertDirectoryExists( $directory ) ;
        $this->assertSame( 0o700 , fileperms( $directory ) & 0o777 ) ;
    }

    public function testTheWorkingDirectoryIsDeletedWithItsContent() :void
    {
        $host      = $this->host() ;
        $directory = $host->createWorkingDirectory( ArangoAction::DUMP ) ;
        file_put_contents( $directory . '/people.data.json' , '{}' ) ;

        $host->deleteWorkingDirectory() ;
        $host->deleteWorkingDirectory() ; // once more : nothing left to delete

        $this->assertDirectoryDoesNotExist( $directory ) ;
    }

    public function testARunLeavesTheDirectoryOfAnotherOne() :void
    {
        $first  = $this->host() ;
        $second = $this->host() ;

        $running = $first ->createWorkingDirectory( ArangoAction::DUMP ) ;
        $other   = $second->createWorkingDirectory( ArangoAction::DUMP ) ;

        $second->deleteWorkingDirectory() ;

        $this->assertNotSame( $running , $other ) ;
        $this->assertDirectoryExists( $running ) ;
        $this->assertDirectoryDoesNotExist( $other ) ;
    }

    public function testACommandThatNeverWorkedDeletesNothing() :void
    {
        $running = $this->host()->createWorkingDirectory( ArangoAction::DUMP ) ;

        $this->host()->deleteWorkingDirectory() ;

        $this->assertDirectoryExists( $running ) ;
    }

    public function testTheLeftoversOfAKilledRunAreDeletedAfterADay() :void
    {
        $dump    = $this->leftover( Uuid::v4() , 25 ) ;
        $restore = $this->leftover( Uuid::v4() , 25 , ArangoAction::RESTORE ) ;
        $recent  = $this->leftover( Uuid::v4() , 23 ) ;

        $this->host()->createWorkingDirectory( ArangoAction::DUMP ) ;

        $this->assertDirectoryDoesNotExist( $dump ) ;
        $this->assertDirectoryDoesNotExist( $restore ) ;
        $this->assertDirectoryExists( $recent ) ;
    }

    /**
     * A long run writes in its files, not in its directory : the most recent write counts.
     */
    public function testALongRunThatStillWritesIsLeftAlone() :void
    {
        $running = $this->leftover( Uuid::v4() , 30 ) ;
        touch( $running . '/2026-01-01-mydb/people.data.json' ) ;

        $this->host()->createWorkingDirectory( ArangoAction::DUMP ) ;

        $this->assertDirectoryExists( $running ) ;
    }

    public function testADirectoryNoRunCreatedIsLeftAlone() :void
    {
        $foreign = $this->leftover( 'mine' , 48 ) ;

        $this->host()->createWorkingDirectory( ArangoAction::DUMP ) ;

        $this->assertDirectoryExists( $foreign ) ;
    }

    public function testALeftoverThatCannotBeReadDoesNotStopTheRun() :void
    {
        $locked = $this->leftover( Uuid::v4() , 48 ) ;
        chmod( $locked , 0o000 ) ;

        try
        {
            $this->assertDirectoryExists( $this->host()->createWorkingDirectory( ArangoAction::DUMP ) ) ;
        }
        finally
        {
            chmod( $locked , 0o700 ) ;
        }
    }

    public function testAFileWrittenPrivatelyIsReadByItsOwnerOnly() :void
    {
        $file  = $this->host()->createWorkingDirectory( ArangoAction::DUMP ) . '/archive.tar.gz' ;
        $umask = umask() ;

        $answer = $this->host()->writePrivately( fn() => file_put_contents( $file , 'x' ) ) ;

        $this->assertSame( 1 , $answer ) ;
        $this->assertSame( 0o600 , fileperms( $file ) & 0o777 ) ;
        $this->assertSame( $umask , umask() ) ;
    }

    public function testAFailureGivesTheUsualPermissionsBack() :void
    {
        $umask = umask() ;

        try
        {
            $this->host()->writePrivately( fn() => throw new RuntimeException( 'boom' ) ) ;
            $this->fail( 'The failure must go through.' ) ;
        }
        catch ( RuntimeException $exception )
        {
            $this->assertSame( 'boom' , $exception->getMessage() ) ;
            $this->assertSame( $umask , umask() ) ;
        }
    }
}
