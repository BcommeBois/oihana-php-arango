<?php

namespace tests\oihana\arango\models\helpers\relations;

use Closure;
use RuntimeException;

use oihana\arango\clients\exceptions\enums\ErrorCode;
use oihana\arango\clients\exceptions\HttpException;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\models\Edges;

use org\schema\helpers\SchemaResolver;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\relations\replaceEdge;

/**
 * Keeps its edges in memory, and fails at the steps it is told to.
 */
class StoredEdges extends Edges
{
    public array $calls  = [] ;
    public array $stored = [] ;

    /** @var array<int,\Throwable|null> The error of each insertion, in order, before it is written. */
    public array $refused = [] ;

    public ?RuntimeException $afterInsertion = null ; // thrown once, when the edge is written
    public ?RuntimeException $beforeRemoval  = null ; // thrown once, when nothing is removed
    public ?RuntimeException $afterRemoval   = null ; // thrown once, when the edges are removed
    public ?RuntimeException $repair         = null ; // thrown by the repair
    public array             $init           = [] ;

    public function __construct( array $stored = [] )
    {
        $this->collection = 'user_has_roles' ;
        $this->queryId    = 'q' ;

        foreach ( $stored as $key => [ $from , $to ] )
        {
            $this->stored[ $key ] = [ '_key' => $key , '_id' => 'user_has_roles/' . $key , '_rev' => '1' , '_from' => $from , '_to' => $to , 'note' => 'kept' ] ;
        }
    }

    public function getDocuments( string $query , array $bindVars = [] , array $options = [] , bool $raw = false , null|SchemaResolver|Closure|string $schema = null , array $context = [] ) :array
    {
        return array_values( array_map( fn( array $edge ) :object => (object) $edge , array_filter
        (
            $this->stored ,
            fn( array $edge ) :bool => isset( $bindVars[ 'from' ] ) ? $edge[ '_from' ] === $bindVars[ 'from' ] : $edge[ '_to' ] === $bindVars[ 'to' ]
        ))) ;
    }

    public function existEdge( ?string $from = null , ?string $to = null , array $init = [] ) :bool
    {
        return array_any( $this->stored , fn( array $edge ) :bool => $edge[ '_from' ] === $from && $edge[ '_to' ] === $to ) ;
    }

    public function insertEdge( string $from , string $to , array $doc = [] , array $init = [] ) :?object
    {
        $this->calls[] = '+' . $from . '->' . $to ;

        if ( $error = array_shift( $this->refused ) )
        {
            throw $error ;
        }

        $key  = $doc[ '_key' ] ?? 'new' ;
        $edge = [ ...$doc , '_key' => $key , '_from' => $from , '_to' => $to ] ;

        $this->init           = $init ;
        $this->stored[ $key ] = $edge ;

        $this->throwOnce( 'afterInsertion' ) ;

        return (object) $edge ;
    }

    public function deleteEdge( ?string $from = null , ?string $to = null , array $init = [] ) :null|array|object
    {
        $this->calls[] = '-' . $from . '->' . $to ;
        $this->throwOnce( 'repair' ) ;
        $this->stored = array_filter( $this->stored , fn( array $edge ) :bool => $edge[ '_from' ] !== $from || $edge[ '_to' ] !== $to ) ;
        return null ;
    }

    public function deleteEdgeFrom( string $from , array $init = [] ) :array|object|null
    {
        return $this->removeFormer( $from , $init ) ;
    }

    public function deleteEdgeTo( string $to , array $init = [] ) :array|object|null
    {
        return $this->removeFormer( $to , $init ) ;
    }

    private function removeFormer( string $vertex , array $init ) :null
    {
        $keys = $init[ AQL::BINDS ][ 'former' ] ;

        $this->calls[] = '-' . $vertex . '[' . implode( ',' , $keys ) . ']' ;
        $this->throwOnce( 'beforeRemoval' ) ;
        $this->stored = array_filter( $this->stored , fn( array $edge ) :bool => !in_array( $edge[ '_key' ] , $keys , true ) ) ;
        $this->throwOnce( 'afterRemoval' ) ;

        return null ;
    }

    private function throwOnce( string $step ) :void
    {
        $error         = $this->$step ;
        $this->$step   = null ;

        if ( $error )
        {
            throw $error ;
        }
    }
}

/**
 * Coverage for {@see replaceEdge()} : whatever fails, the document keeps its former edge, or has the new one.
 */
final class ReplaceEdgeTest extends TestCase
{
    private const array EDITOR = [ 'e1' => [ 'users/alice' , 'roles/editor' ] ] ;

    private function assertStored( array $roles , StoredEdges $edges ) :void
    {
        $this->assertSame( $roles , array_values( array_map( fn( array $edge ) :string => $edge[ '_from' ] . '->' . $edge[ '_to' ] , $edges->stored ) ) ) ;
    }

    private function assertRefused( \Throwable $expected , StoredEdges $edges ) :\Throwable
    {
        try
        {
            replaceEdge( $edges , 'users/alice' , 'roles/admin' ) ;
        }
        catch ( \Throwable $error )
        {
            $this->assertSame( $expected , $error ) ;
            return $error ;
        }

        $this->fail( 'The error should reach the caller.' ) ;
    }

    private function uniqueIndex() :HttpException
    {
        return new HttpException( 'unique constraint violated' , ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED , 409 ) ;
    }

    public function testTheFormerEdgesAreRemovedOnceTheNewOneIsWritten() :void
    {
        $edges = new StoredEdges( [ ...self::EDITOR , 'e2' => [ 'users/alice' , 'roles/reader' ] , 'e3' => [ 'users/bob' , 'roles/reader' ] ] ) ;

        replaceEdge( $edges , 'users/alice' , 'roles/admin' ) ;

        $this->assertSame( [ '+users/alice->roles/admin' , '-users/alice[e1,e2]' ] , $edges->calls ) ;
        $this->assertStored( [ 'users/bob->roles/reader' , 'users/alice->roles/admin' ] , $edges ) ;
    }

    public function testFromTheOtherSideTheEdgesThatArriveAreReplaced() :void
    {
        $edges = new StoredEdges( [ ...self::EDITOR , 'e2' => [ 'users/alice' , 'roles/reader' ] ] ) ;

        replaceEdge( $edges , 'users/bob' , 'roles/editor' , Traversal::INBOUND ) ;

        $this->assertSame( [ '+users/bob->roles/editor' , '-roles/editor[e1]' ] , $edges->calls ) ;
        $this->assertStored( [ 'users/alice->roles/reader' , 'users/bob->roles/editor' ] , $edges ) ;
    }

    public function testAnEdgeThatAlreadyExistsIsKept() :void
    {
        $edges = new StoredEdges( self::EDITOR ) ;
        replaceEdge( $edges , 'users/alice' , 'roles/editor' ) ;
        $this->assertSame( [] , $edges->calls ) ;

        $edges = new StoredEdges( [ ...self::EDITOR , 'e2' => [ 'users/alice' , 'roles/editor' ] ] ) ; // the same one, twice
        replaceEdge( $edges , 'users/alice' , 'roles/editor' ) ;
        $this->assertSame( [ '-users/alice[e2]' ] , $edges->calls ) ;
    }

    public function testARefusedEdgeLeavesTheFormerOne() :void
    {
        $error = new RuntimeException( 'Not this role.' ) ;
        $edges = new StoredEdges( self::EDITOR ) ;
        $edges->refused = [ $error ] ;

        $this->assertRefused( $error , $edges ) ;
        $this->assertSame( [ '+users/alice->roles/admin' ] , $edges->calls ) ;
        $this->assertStored( [ 'users/alice->roles/editor' ] , $edges ) ;
    }

    public function testAListenerThatFailsOnceTheEdgeIsWrittenDoesNotStopTheReplacement() :void
    {
        $edges = new StoredEdges( self::EDITOR ) ;
        $edges->afterInsertion = $error = new RuntimeException( 'The mail server is down.' ) ;

        $this->assertRefused( $error , $edges ) ;
        $this->assertStored( [ 'users/alice->roles/admin' ] , $edges ) ;
    }

    public function testARefusedRemovalRemovesTheNewEdge() :void
    {
        $edges = new StoredEdges( self::EDITOR ) ;
        $edges->beforeRemoval = $error = new RuntimeException( 'This role stays.' ) ;

        $this->assertRefused( $error , $edges ) ;
        $this->assertStored( [ 'users/alice->roles/editor' ] , $edges ) ;
    }

    public function testARefusedRemovalKeepsAnEdgeThatAlreadyExisted() :void
    {
        $edges = new StoredEdges( [ 'e1' => [ 'users/alice' , 'roles/admin' ] , 'e2' => [ 'users/alice' , 'roles/reader' ] ] ) ;
        $edges->beforeRemoval = $error = new RuntimeException( 'This role stays.' ) ;

        $this->assertRefused( $error , $edges ) ;
        $this->assertStored( [ 'users/alice->roles/admin' , 'users/alice->roles/reader' ] , $edges ) ;
    }

    public function testAListenerThatFailsOnceTheFormerEdgeIsRemovedLeavesTheNewOne() :void
    {
        $edges = new StoredEdges( self::EDITOR ) ;
        $edges->afterRemoval = $error = new RuntimeException( 'The mail server is down.' ) ;

        $this->assertRefused( $error , $edges ) ;
        $this->assertStored( [ 'users/alice->roles/admin' ] , $edges ) ;
    }

    public function testTheErrorOfTheRepairDoesNotHideTheFirstOne() :void
    {
        $edges = new StoredEdges( self::EDITOR ) ;
        $edges->beforeRemoval = $error = new RuntimeException( 'This role stays.' ) ;
        $edges->repair        = new RuntimeException( 'The server is gone.' ) ;

        $this->assertRefused( $error , $edges ) ;
    }

    public function testAUniqueIndexMakesTheFormerEdgeGoFirst() :void
    {
        $edges = new StoredEdges( self::EDITOR ) ;
        $edges->refused = [ $this->uniqueIndex() ] ;

        replaceEdge( $edges , 'users/alice' , 'roles/admin' ) ;

        $this->assertSame( [ '+users/alice->roles/admin' , '-users/alice[e1]' , '+users/alice->roles/admin' ] , $edges->calls ) ;
        $this->assertStored( [ 'users/alice->roles/admin' ] , $edges ) ;
    }

    public function testWithAUniqueIndexTheFormerEdgeIsWrittenBackWhole() :void
    {
        $error  = new RuntimeException( 'Not this role.' ) ;
        $edges  = new StoredEdges( self::EDITOR ) ;
        $former = array_diff_key( $edges->stored[ 'e1' ] , [ '_id' => 1 , '_rev' => 1 ] ) ;
        $edges->refused = [ $this->uniqueIndex() , $error ] ;

        $this->assertRefused( $error , $edges ) ;
        $this->assertEquals( [ 'e1' => $former ] , $edges->stored ) ;
        $this->assertSame( [ Arango::TOUCH => false , AQL::UNIQUE => false ] , $edges->init ) ; // it keeps its dates
    }

    public function testWithAUniqueIndexAnEdgeThatWasNotRemovedIsNotWrittenBack() :void
    {
        $edges = new StoredEdges( self::EDITOR ) ;
        $edges->refused       = [ $this->uniqueIndex() ] ;
        $edges->beforeRemoval = $error = new RuntimeException( 'This role stays.' ) ;

        $this->assertRefused( $error , $edges ) ;
        $this->assertSame( [ '+users/alice->roles/admin' , '-users/alice[e1]' ] , $edges->calls ) ;
        $this->assertStored( [ 'users/alice->roles/editor' ] , $edges ) ;
    }

    public function testWithAUniqueIndexAndNoFormerEdgeTheErrorIsGivenAtOnce() :void
    {
        $edges = new StoredEdges() ;
        $edges->refused = [ $error = $this->uniqueIndex() ] ;

        $this->assertRefused( $error , $edges ) ;
        $this->assertSame( [ '+users/alice->roles/admin' ] , $edges->calls ) ;
    }
}
