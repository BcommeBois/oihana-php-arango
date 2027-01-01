<?php

namespace tests\oihana\arango\models\traits;

use Closure;

use DI\DependencyException;
use DI\NotFoundException;
use InvalidArgumentException;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\models\enums\ArrayMode;
use oihana\arango\models\enums\Side;
use oihana\arango\models\traits\DocumentsArrayTrait;

use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;
use oihana\models\notices\AfterUpdate;
use oihana\signals\Signal;

use org\schema\helpers\SchemaResolver;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionException;
use stdClass;
use Throwable;

/**
 * Bare host exposing {@see DocumentsArrayTrait}. It mounts the trait (which pulls
 * ArangoTrait + BindTrait + HasUpdateSignals) and overrides only the three fetch
 * seams — getDocuments(), getResult(), getFirstResult() — to capture the executed
 * query + binds and return canned results. `bind()` / `bindCollection()` run for
 * real, so the asserted AQL and bind variables are the genuine ones.
 */
class DocumentsArrayTraitStub
{
    use DocumentsArrayTrait ;

    public string  $lastQuery    = '' ;
    public array   $lastBinds    = [] ;
    public array   $documents    = [] ;
    public mixed   $firstResult  = 0 ;
    public array   $resultRows   = [] ;

    public function __construct()
    {
        $this->initializeQueryID( 'q' ) ;
        $this->collection = 'Playlist' ;
        $this->initializeArrays
        ([
            AQL::ARRAYS =>
            [
                'tracks'   => [ ArrayMode::LIST , Arango::COUNTER => 'numberOfTracks' ] ,
                'tags'     => ArrayMode::SET ,
                'genres'   => ArrayMode::SORTED_SET ,
                'chapters' => [ ArrayMode::LIST , Arango::COUNTER => 'numberOfChapters' , Arango::ITEM_KEY => 'id' ] ,
                'lines'    => [ ArrayMode::LIST , Arango::COUNTER => 'numberOfLines'    , Arango::ITEM_KEY => 'id' , Arango::POSITION_KEY => 'position' ] ,
            ] ,
        ]) ;
    }

    /**
     * Exposes the protected method that counts the arrays of a document.
     */
    public function counted( array|object $doc ) : array|object
    {
        return $this->countArrays( $doc ) ;
    }

    /**
     * Exposes the protected item-key resolver, which nothing else calls yet.
     * @param string|null $field
     * @param array $init
     * @return string|null
     * @throws ValidationException
     */
    public function itemKey( ?string $field , array $init = [] ) : ?string
    {
        return $this->arrayItemKey( $field , $init ) ;
    }

    /**
     * Exposes the protected position-key resolver, which no operation honours yet.
     * @param string|null $field
     * @param array $init
     * @return string|null
     * @throws ValidationException
     */
    public function positionKey( ?string $field , array $init = [] ) : ?string
    {
        return $this->arrayPositionKey( $field , $init ) ;
    }

    public function getDocuments( string $query , array $bindVars = [] , array $options = [] , bool $raw = false , null|SchemaResolver|Closure|string $schema = null , array $context = [] ) :array
    {
        $this->lastQuery = $query ;
        $this->lastBinds = $bindVars ;
        return $this->documents ;
    }

    public function getResult( string $query , array $bindVars = [] , array $options = [] , bool $raw = false , null|SchemaResolver|Closure|string $schema = null , array $context = [] ) :?array
    {
        $this->lastQuery = $query ;
        $this->lastBinds = $bindVars ;
        return $this->resultRows ;
    }

    public function getFirstResult( string $query , array $bindVars = [] , array $options = [] , bool $raw = false , null|SchemaResolver|Closure|string $schema = null , array $context = [] ) :mixed
    {
        $this->lastQuery = $query ;
        $this->lastBinds = $bindVars ;
        return $this->firstResult ;
    }

    public function debugQuery( string $method , string $query , ?array $binds ) :void {}
}

/**
 * Characterization coverage for {@see DocumentsArrayTrait}: every method × array
 * mode, the per-field counter, the touch flag, the sortedSet/move guard, and the
 * two return shapes of arrayPurgeRef. The auto-generated `q_\d+` bind names are
 * normalised to a stable sequence so the AQL can be asserted verbatim.
 */
final class DocumentsArrayTraitTest extends TestCase
{
    private function stub() :DocumentsArrayTraitStub
    {
        return new DocumentsArrayTraitStub() ;
    }

    /** Normalise the auto-generated `q_\d+` bind tokens to `q_0`, `q_1`, … in query + binds. */
    private function normalize( string $query , array $binds ) :array
    {
        preg_match_all( '/q_\d+/' , $query , $matches ) ;
        $map = [] ;
        $i   = 0 ;
        foreach ( $matches[ 0 ] as $token )
        {
            if ( !isset( $map[ $token ] ) )
            {
                $map[ $token ] = 'q_' . $i++ ;
            }
        }
        $normBinds = [] ;
        foreach ( $binds as $key => $value )
        {
            $normBinds[ $map[ $key ] ?? $key ] = $value ;
        }
        return [ strtr( $query , $map ) , $normBinds ] ;
    }

    // ---------------------------------------------------------------- arrayInsert

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testInsertListAppendsWithCounterAndModified() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => [ 'A' , 'B' ] ] ) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 LET __arr = APPEND(doc.tracks,@q_1) UPDATE doc WITH { tracks: __arr, numberOfTracks: LENGTH(__arr), modified: DATE_ISO8601(DATE_NOW()) } IN @@collection RETURN NEW' ,
            $query ,
        ) ;
        $this->assertSame( [ 'q_0' => 'p42' , 'q_1' => [ 'A' , 'B' ] , '@collection' => 'Playlist' ] , $binds ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testInsertSetIsUniqueAndHasNoCounter() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tags' , Arango::VALUE => 'jazz' ] ) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 LET __arr = APPEND(doc.tags,@q_1,true) UPDATE doc WITH { tags: __arr, modified: DATE_ISO8601(DATE_NOW()) } IN @@collection RETURN NEW' ,
            $query ,
        ) ;
        // scalar value is normalised to an array for APPEND
        $this->assertSame( [ 'q_0' => 'p42' , 'q_1' => [ 'jazz' ] , '@collection' => 'Playlist' ] , $binds ) ;
    }

    /**
     * @throws Throwable
     */
    public function testThePrefixGivesItsSecondNameToTheDocument() :void
    {
        $stub = $this->stub() ;
        $init = [ Arango::OWNER => 'p42' , Arango::FIELD => 'tags' , Arango::VALUE => 'jazz' , Arango::PREFIX => 'playlist' ] ;

        $stub->arrayInsert( [ ...$init , Arango::CONDITIONS => [ 'playlist.open == true' ] ] ) ;
        [ $query ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertStringStartsWith
        (
            'FOR doc IN @@collection LET playlist = doc FILTER playlist._key == @q_0 && playlist.open == true LET __arr = APPEND(playlist.tags,@q_1,true) UPDATE doc WITH' ,
            $query ,
        ) ;

        $stub->arrayContains( $init ) ;
        $this->assertStringContainsString( 'FOR doc IN @@collection LET playlist = doc FILTER playlist._key == @' , $stub->lastQuery ) ;

        $stub->arrayPurgeRef( $init ) ;
        $this->assertStringContainsString( 'FOR doc IN @@collection LET playlist = doc FILTER POSITION(playlist.tags,@' , $stub->lastQuery ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testInsertSortedSetWrapsInSortedUnique() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert( [ Arango::OWNER => 'p42' , Arango::FIELD => 'genres' , Arango::VALUE => 'rock' ] ) ;

        $this->assertStringContainsString( 'LET __arr = SORTED_UNIQUE(APPEND(doc.genres,@' , $stub->lastQuery ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testInsertLeftSwapsOperands() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => 'C' , Arango::SIDE => Side::LEFT ] ) ;

        $this->assertStringContainsString( 'LET __arr = APPEND(@' , $stub->lastQuery ) ;
        $this->assertStringContainsString( ',doc.tracks)' , $stub->lastQuery ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testInsertTouchFalseOmitsModified() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => 'X' , Arango::TOUCH => false ] ) ;

        $this->assertStringNotContainsString( 'modified' , $stub->lastQuery ) ;
        $this->assertStringContainsString( 'numberOfTracks: LENGTH(__arr)' , $stub->lastQuery ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testInsertUndeclaredFieldDefaultsToListWithoutCounter() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert( [ Arango::OWNER => 'p42' , Arango::FIELD => 'unknown' , Arango::VALUE => 'A' ] ) ;

        // LIST → APPEND without the `true` unique flag, and no counter field
        $this->assertStringContainsString( 'LET __arr = APPEND(doc.unknown,@' , $stub->lastQuery ) ;
        $this->assertStringNotContainsString( ',true)' , $stub->lastQuery ) ;
        $this->assertStringContainsString( 'UPDATE doc WITH { unknown: __arr, modified:' , $stub->lastQuery ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testInsertModeOverrideForcesUnique() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert( [ Arango::OWNER => 'p42' , Arango::FIELD => 'unknown' , Arango::VALUE => 'A' , Arango::MODE => ArrayMode::SET ] ) ;

        $this->assertStringContainsString( 'APPEND(doc.unknown,@' , $stub->lastQuery ) ;
        $this->assertStringContainsString( ',true)' , $stub->lastQuery ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testInsertHonoursCustomKeyAttribute() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert( [ Arango::OWNER => 'abc' , Arango::FIELD => 'tags' , Arango::VALUE => 'x' , Arango::KEY => 'id' ] ) ;

        $this->assertStringContainsString( 'FILTER doc.id == @' , $stub->lastQuery ) ;
    }

    /**
     * An item key identifies an *existing* element: an insert carries the whole element,
     * so a by-key field appends exactly like a by-value one.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testInsertIgnoresTheItemKey() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert( [ Arango::OWNER => 'p42' , Arango::FIELD => 'chapters' , Arango::VALUE => [ 'id' => 'c1' ] ] ) ;
        [ $query ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 LET __arr = APPEND(doc.chapters,@q_1) UPDATE doc WITH { chapters: __arr, numberOfChapters: LENGTH(__arr), modified: DATE_ISO8601(DATE_NOW()) } IN @@collection RETURN NEW' ,
            $query ,
        ) ;
    }

    // ---------------------------------------------------------------- arrayRemove

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRemoveScalarUsesRemoveValue() :void
    {
        $stub = $this->stub() ;
        $stub->arrayRemove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => 'A' ] ) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 LET __arr = REMOVE_VALUE(doc.tracks,@q_1) UPDATE doc WITH { tracks: __arr, numberOfTracks: LENGTH(__arr), modified: DATE_ISO8601(DATE_NOW()) } IN @@collection RETURN NEW' ,
            $query ,
        ) ;
        $this->assertSame( [ 'q_0' => 'p42' , 'q_1' => 'A' , '@collection' => 'Playlist' ] , $binds ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRemoveArrayUsesRemoveValues() :void
    {
        $stub = $this->stub() ;
        $stub->arrayRemove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => [ 'A' , 'B' ] ] ) ;

        $this->assertStringContainsString( 'LET __arr = REMOVE_VALUES(doc.tracks,@' , $stub->lastQuery ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRemoveByItemKeyFiltersOnTheKeyAttribute() :void
    {
        $stub = $this->stub() ;
        $stub->arrayRemove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'chapters' , Arango::VALUE => 'c1' ] ) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 LET __arr = doc.chapters[* FILTER CURRENT.id != @q_1] UPDATE doc WITH { chapters: __arr, numberOfChapters: LENGTH(__arr), modified: DATE_ISO8601(DATE_NOW()) } IN @@collection RETURN NEW' ,
            $query ,
        ) ;
        // the bound value is the *key* of the element, not the element itself
        $this->assertSame( [ 'q_0' => 'p42' , 'q_1' => 'c1' , '@collection' => 'Playlist' ] , $binds ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRemoveByItemKeyAcceptsAListOfKeys() :void
    {
        $stub = $this->stub() ;
        $stub->arrayRemove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'chapters' , Arango::VALUE => [ 'c1' , 'c2' ] ] ) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertStringContainsString( 'LET __arr = doc.chapters[* FILTER CURRENT.id NOT IN @q_1]' , $query ) ;
        $this->assertSame( [ 'q_0' => 'p42' , 'q_1' => [ 'c1' , 'c2' ] , '@collection' => 'Playlist' ] , $binds ) ;
    }

    /**
     * A field declared by value can still be targeted by key for a single call.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRemoveHonoursThePerCallItemKeyOverride() :void
    {
        $stub = $this->stub() ;
        $stub->arrayRemove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => 'A' , Arango::ITEM_KEY => 'uid' ] ) ;

        $this->assertStringContainsString( 'LET __arr = doc.tracks[* FILTER CURRENT.uid != @' , $stub->lastQuery ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRemoveRejectsAnUnsafeItemKey() :void
    {
        $this->expectException( ValidationException::class ) ;
        $this->stub()->arrayRemove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'chapters' , Arango::VALUE => 'c1' , Arango::ITEM_KEY => 'id"' ] ) ;
    }

    // ---------------------------------------------------------------- arrayMove

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testMoveBuildsSliceReinsertExpression() :void
    {
        $stub = $this->stub() ;
        $stub->arrayMove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => 'A' , Arango::POSITION => 2 ] ) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 LET __rm = REMOVE_VALUE(doc.tracks,@q_1,1) LET __arr = APPEND(PUSH(SLICE(__rm,0,2),@q_1),SLICE(__rm,2)) UPDATE doc WITH (POSITION(doc.tracks,@q_1) ? { tracks: __arr, numberOfTracks: LENGTH(__arr), modified: DATE_ISO8601(DATE_NOW()) } : {}) IN @@collection RETURN NEW' ,
            $query ,
        ) ;
        // owner + the (single, reused) value bind
        $this->assertSame( [ 'q_0' => 'p42' , 'q_1' => 'A' , '@collection' => 'Playlist' ] , $binds ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testMoveOnSortedSetThrows() :void
    {
        $this->expectException( UnsupportedOperationException::class ) ;
        $this->stub()->arrayMove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'genres' , Arango::VALUE => 'rock' , Arango::POSITION => 0 ] ) ;
    }

    /**
     * The by-key move resolves the element first, then reorders — and guards the whole
     * rebuild on that lookup so an unknown key never inserts a null.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testMoveByItemKeyResolvesTheElementAndGuardsOnIt() :void
    {
        $stub = $this->stub() ;
        $stub->arrayMove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'chapters' , Arango::VALUE => 'c1' , Arango::POSITION => 2 ] ) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0'
          . ' LET __el = FIRST(doc.chapters[* FILTER CURRENT.id == @q_1])'
          . ' LET __rm = REMOVE_VALUE(doc.chapters,__el,1)'
          . ' LET __arr = APPEND(PUSH(SLICE(__rm,0,2),__el),SLICE(__rm,2))'
          . ' UPDATE doc WITH (__el != null ? { chapters: __arr, numberOfChapters: LENGTH(__arr), modified: DATE_ISO8601(DATE_NOW()) } : {}) IN @@collection RETURN NEW' ,
            $query ,
        ) ;
        $this->assertSame( [ 'q_0' => 'p42' , 'q_1' => 'c1' , '@collection' => 'Playlist' ] , $binds ) ;
    }

    /**
     * The by-value move keeps a single LET pair and no element lookup.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testMoveByValueDeclaresNoElementVariable() :void
    {
        $stub = $this->stub() ;
        $stub->arrayMove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => 'A' , Arango::POSITION => 0 ] ) ;

        $this->assertStringNotContainsString( '__el' , $stub->lastQuery ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testMoveRejectsAnUnsafeItemKey() :void
    {
        $this->expectException( ValidationException::class ) ;
        $this->stub()->arrayMove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => 'A' , Arango::ITEM_KEY => 'id[*]' ] ) ;
    }

    // ---------------------------------------------------------------- arrayReorder

    /**
     * The whole new order in one call, renumbered on the way out.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testReorderRebuildsTheRequestedOrder() :void
    {
        $stub = $this->stub() ;
        $stub->arrayReorder( [ Arango::OWNER => 'p42' , Arango::FIELD => 'lines' , Arango::VALUE => [ 'l3' , 'l1' ] ] ) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 '
          . 'LET __ord = (FOR __k IN @q_1 LET __el = FIRST(doc.lines[* FILTER CURRENT.id == __k]) FILTER __el != null RETURN __el) '
          . 'LET __arr = APPEND(__ord,doc.lines[* FILTER CURRENT.id NOT IN @q_1]) '
          . 'LET __pos = LENGTH(__arr) == 0 ? [] : (FOR __i IN 0 .. LENGTH(__arr) - 1 RETURN MERGE(NTH(__arr,__i),{ position: __i })) '
          . 'UPDATE doc WITH { lines: __pos, numberOfLines: LENGTH(__pos), modified: DATE_ISO8601(DATE_NOW()) } IN @@collection RETURN NEW' ,
            $query ,
        ) ;
        $this->assertSame( [ 'q_0' => 'p42' , 'q_1' => [ 'l3' , 'l1' ] , '@collection' => 'Playlist' ] , $binds ) ;
    }

    /**
     * A partial list reorders what it names and keeps the rest: the elements it does not
     * mention are appended after it, never dropped.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testReorderKeepsTheElementsItDoesNotMention() :void
    {
        $stub = $this->stub() ;
        $stub->arrayReorder( [ Arango::OWNER => 'p42' , Arango::FIELD => 'chapters' , Arango::VALUE => [ 'c2' ] ] ) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 '
          . 'LET __ord = (FOR __k IN @q_1 LET __el = FIRST(doc.chapters[* FILTER CURRENT.id == __k]) FILTER __el != null RETURN __el) '
          . 'LET __arr = APPEND(__ord,doc.chapters[* FILTER CURRENT.id NOT IN @q_1]) '
          . 'UPDATE doc WITH { chapters: __arr, numberOfChapters: LENGTH(__arr), modified: DATE_ISO8601(DATE_NOW()) } IN @@collection RETURN NEW' ,
            $query ,
        ) ;
    }

    /**
     * Resolving the same key twice would push its element twice.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testReorderCollapsesDuplicateKeys() :void
    {
        $stub = $this->stub() ;
        $stub->arrayReorder( [ Arango::OWNER => 'p42' , Arango::FIELD => 'lines' , Arango::VALUE => [ 'l1' , 'l2' , 'l1' ] ] ) ;
        [ , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame( [ 'l1' , 'l2' ] , $binds[ 'q_1' ] ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testReorderAcceptsAScalarKey() :void
    {
        $stub = $this->stub() ;
        $stub->arrayReorder( [ Arango::OWNER => 'p42' , Arango::FIELD => 'lines' , Arango::VALUE => 'l2' ] ) ;
        [ , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame( [ 'l2' ] , $binds[ 'q_1' ] ) ;
    }

    /**
     * An empty list mentions nothing, so everything is a leftover: the array survives
     * untouched rather than being emptied.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testReorderWithAnEmptyListKeepsEverything() :void
    {
        $stub = $this->stub() ;
        $stub->arrayReorder( [ Arango::OWNER => 'p42' , Arango::FIELD => 'lines' , Arango::VALUE => [] ] ) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame( [] , $binds[ 'q_1' ] ) ;
        $this->assertStringContainsString( 'APPEND(__ord,doc.lines[* FILTER CURRENT.id NOT IN @q_1])' , $query ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testReorderHonoursThePerCallItemKey() :void
    {
        $stub = $this->stub() ;
        $stub->arrayReorder
        ([
            Arango::OWNER    => 'p42' ,
            Arango::FIELD    => 'tracks' ,
            Arango::VALUE    => [ 'a' ] ,
            Arango::ITEM_KEY => 'uid' ,
        ]) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertStringContainsString( 'FILTER CURRENT.uid == __k' , $query ) ;
        $this->assertStringContainsString( 'CURRENT.uid NOT IN @q_1'   , $query ) ;
    }

    /**
     * Without an attribute identifying the elements, there is nothing to order them by.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testReorderRequiresAnItemKey() :void
    {
        $this->expectException( UnsupportedOperationException::class ) ;
        $this->stub()->arrayReorder( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => [ 'A' ] ] ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testReorderIsRefusedOnASortedSetField() :void
    {
        $this->expectException( UnsupportedOperationException::class ) ;
        $this->stub()->arrayReorder
        ([
            Arango::OWNER    => 'p42' ,
            Arango::FIELD    => 'genres' ,
            Arango::VALUE    => [ 'rock' ] ,
            Arango::ITEM_KEY => 'id' ,
        ]) ;
    }

    // ---------------------------------------------------------------- arrayUpdate

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testUpdateMergesThePatchIntoTheKeyedElement() :void
    {
        $stub = $this->stub() ;
        $stub->arrayUpdate
        ([
            Arango::OWNER => 'p42' ,
            Arango::FIELD => 'chapters' ,
            Arango::VALUE => 'c1' ,
            Arango::PATCH => [ 'rating' => 5 ] ,
        ]) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0'
          . ' LET __arr = doc.chapters[* RETURN CURRENT.id == @q_1 ? MERGE(CURRENT,@q_2) : CURRENT]'
          . ' UPDATE doc WITH (doc.chapters[? FILTER CURRENT.id == @q_1] ? { chapters: __arr, numberOfChapters: LENGTH(__arr), modified: DATE_ISO8601(DATE_NOW()) } : {}) IN @@collection RETURN NEW' ,
            $query ,
        ) ;
        $this->assertSame( 'p42' , $binds[ 'q_0' ] ) ;
        $this->assertSame( 'c1'  , $binds[ 'q_1' ] ) ;
        // the patch is bound as an object, so MERGE() always receives an object
        $this->assertEquals( (object) [ 'rating' => 5 ] , $binds[ 'q_2' ] ) ;
    }

    /**
     * An absent patch must still reach AQL as `{}` — `[]` would not be a valid MERGE operand.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testUpdateBindsAnEmptyPatchAsAnObject() :void
    {
        $stub = $this->stub() ;
        $stub->arrayUpdate( [ Arango::OWNER => 'p42' , Arango::FIELD => 'chapters' , Arango::VALUE => 'c1' ] ) ;
        [ , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertEquals( new stdClass() , $binds[ 'q_2' ] ) ;
        $this->assertSame( '{}' , json_encode( $binds[ 'q_2' ] ) ) ;
    }

    /**
     * The historical behaviour, and the reason the erasure had to be asked for :
     * `MERGE()` keeps a null instead of reading it as « take this away ».
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testUpdateKeepsTheNullsOfAPatchByDefault() :void
    {
        $stub = $this->stub() ;
        $stub->arrayUpdate
        ([
            Arango::OWNER => 'p42' ,
            Arango::FIELD => 'chapters' ,
            Arango::VALUE => 'c1' ,
            Arango::PATCH => [ 'rating' => 5 , 'reason' => null ] ,
        ]) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertStringContainsString( 'MERGE(CURRENT,@q_2)' , $query ) ;
        $this->assertStringNotContainsString( 'UNSET(' , $query ) ;
        $this->assertEquals( (object) [ 'rating' => 5 , 'reason' => null ] , $binds[ 'q_2' ] ) ;
    }

    /**
     * Asked to, the nulls become an `UNSET()` around the merged element — the only
     * way an element rebuilt in place can lose an attribute it once carried.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testUpdateErasesTheNullsOfAPatchOnDemand() :void
    {
        $stub = $this->stub() ;
        $stub->arrayUpdate
        ([
            Arango::OWNER      => 'p42' ,
            Arango::FIELD      => 'chapters' ,
            Arango::VALUE      => 'c1' ,
            Arango::PATCH      => [ 'rating' => 5 , 'reason' => null , 'unit' => null ] ,
            Arango::ERASE_NULL => true ,
        ]) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertStringContainsString
        (
            'LET __arr = doc.chapters[* RETURN CURRENT.id == @q_1 ? UNSET(MERGE(CURRENT,@q_2),"reason","unit") : CURRENT]' ,
            $query ,
        ) ;
    }

    /**
     * 🔑 Only the **top level** is read, like `UNSET()` itself : a null nested inside
     * a sub-object of the patch is a value the merge writes, not an erasure.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testUpdateLeavesANestedNullAlone() :void
    {
        $stub = $this->stub() ;
        $stub->arrayUpdate
        ([
            Arango::OWNER      => 'p42' ,
            Arango::FIELD      => 'chapters' ,
            Arango::VALUE      => 'c1' ,
            Arango::PATCH      => [ 'price' => [ 'value' => null ] ] ,
            Arango::ERASE_NULL => true ,
        ]) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertStringNotContainsString( 'UNSET(' , $query ) ;
    }

    /**
     * A patch without a single null is not wrapped for nothing.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testUpdateDoesNotWrapAPatchCarryingNoNull() :void
    {
        $stub = $this->stub() ;
        $stub->arrayUpdate
        ([
            Arango::OWNER      => 'p42' ,
            Arango::FIELD      => 'chapters' ,
            Arango::VALUE      => 'c1' ,
            Arango::PATCH      => [ 'rating' => 5 ] ,
            Arango::ERASE_NULL => true ,
        ]) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertStringContainsString( 'MERGE(CURRENT,@q_2)' , $query ) ;
        $this->assertStringNotContainsString( 'UNSET(' , $query ) ;
    }

    /**
     * 🚨 An erased name lands in the AQL as a literal, not as a bind — so it is
     * guarded like every other attribute name this trait emits.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testUpdateRejectsAnUnsafeErasedAttributeName() :void
    {
        $this->expectException( ValidationException::class ) ;
        $this->stub()->arrayUpdate
        ([
            Arango::OWNER      => 'p42' ,
            Arango::FIELD      => 'chapters' ,
            Arango::VALUE      => 'c1' ,
            Arango::PATCH      => [ 'id" REMOVE doc IN Playlist //' => null ] ,
            Arango::ERASE_NULL => true ,
        ]) ;
    }

    /**
     * A field targeted by value cannot be edited in place — designating its element
     * would need a byte-for-byte copy that the patch itself invalidates.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testUpdateWithoutAnItemKeyThrows() :void
    {
        $this->expectException( UnsupportedOperationException::class ) ;
        $this->stub()->arrayUpdate( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => 'A' , Arango::PATCH => [ 'rating' => 5 ] ] ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testUpdateHonoursThePerCallItemKeyOverride() :void
    {
        $stub = $this->stub() ;
        $stub->arrayUpdate( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => 'A' , Arango::ITEM_KEY => 'uid' , Arango::PATCH => [ 'rating' => 5 ] ] ) ;

        $this->assertStringContainsString( 'LET __arr = doc.tracks[* RETURN CURRENT.uid == @' , $stub->lastQuery ) ;
    }

    /**
     * A patch can make two elements equal, so the field invariant is re-applied.
     *
     * @param string $field
     * @param string $expected
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    #[DataProvider( 'updateInvariantProvider' )]
    public function testUpdateReappliesTheFieldInvariant( string $field , string $expected ) :void
    {
        $stub = $this->stub() ;
        $stub->arrayUpdate
        ([
            Arango::OWNER    => 'p42' ,
            Arango::FIELD    => $field ,
            Arango::VALUE    => 'x' ,
            Arango::ITEM_KEY => 'id' ,
            Arango::PATCH    => [ 'rating' => 5 ] ,
        ]) ;

        $this->assertStringContainsString( $expected , $stub->lastQuery ) ;
    }

    public static function updateInvariantProvider() :array
    {
        return
        [
            'list wraps nothing' => [ 'tracks' , 'LET __arr = doc.tracks[* RETURN'          ] ,
            'set is unique'      => [ 'tags'   , 'LET __arr = UNIQUE(doc.tags[* RETURN'     ] ,
            'sortedSet is both'  => [ 'genres' , 'LET __arr = SORTED_UNIQUE(doc.genres[* RETURN' ] ,
        ] ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testUpdateRejectsAnUnsafeItemKey() :void
    {
        $this->expectException( ValidationException::class ) ;
        $this->stub()->arrayUpdate( [ Arango::OWNER => 'p42' , Arango::FIELD => 'chapters' , Arango::VALUE => 'c1' , Arango::ITEM_KEY => 'id != null REMOVE doc IN Playlist //' ] ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testUpdateEmitsUpdateSignalsAndForwardsOptions() :void
    {
        $stub = $this->stub() ;
        $stub->initializeUpdateSignals() ;

        $before = 0 ;
        $after  = 0 ;
        $stub->beforeUpdate->connect( function() use ( &$before ) { $before++ ; } ) ;
        $stub->afterUpdate ->connect( function() use ( &$after  ) { $after++  ; } ) ;

        $stub->arrayUpdate
        ([
            Arango::OWNER   => 'p42' ,
            Arango::FIELD   => 'chapters' ,
            Arango::VALUE   => 'c1' ,
            Arango::PATCH   => [ 'rating' => 5 ] ,
            Arango::TOUCH   => false ,
            Arango::OPTIONS => [ 'keepNull' => false ] ,
            Arango::DEBUG   => true ,
        ]) ;

        $this->assertSame( 1 , $before ) ;
        $this->assertSame( 1 , $after  ) ;
        $this->assertStringNotContainsString( 'modified' , $stub->lastQuery ) ;
        $this->assertStringContainsString( 'OPTIONS {"keepNull":false}' , $stub->lastQuery ) ;
    }

    // ---------------------------------------------------------------- arrayContains

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testContainsBuildsLengthSubquery() :void
    {
        $stub = $this->stub() ;
        $stub->firstResult = 1 ;
        $result = $stub->arrayContains( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tags' , Arango::VALUE => 'jazz' ] ) ;
        [ $query ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertTrue( $result ) ;
        $this->assertSame
        (
            'RETURN LENGTH(FOR doc IN @@collection FILTER doc._key == @q_0 && POSITION(doc.tags,@q_1) RETURN 1) > 0' ,
            $query ,
        ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testContainsReturnsFalseWhenAbsent() :void
    {
        $stub = $this->stub() ;
        $stub->firstResult = 0 ;
        $this->assertFalse( $stub->arrayContains( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tags' , Arango::VALUE => 'nope' ] ) ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testContainsByItemKeyUsesTheQuestionMarkOperator() :void
    {
        $stub = $this->stub() ;
        $stub->firstResult = 1 ;
        $result = $stub->arrayContains( [ Arango::OWNER => 'p42' , Arango::FIELD => 'chapters' , Arango::VALUE => 'c1' ] ) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertTrue( $result ) ;
        $this->assertSame
        (
            'RETURN LENGTH(FOR doc IN @@collection FILTER doc._key == @q_0 && doc.chapters[? FILTER CURRENT.id == @q_1] RETURN 1) > 0' ,
            $query ,
        ) ;
        $this->assertSame( [ 'q_0' => 'p42' , 'q_1' => 'c1' , '@collection' => 'Playlist' ] , $binds ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testContainsRejectsAnUnsafeItemKey() :void
    {
        $this->expectException( ValidationException::class ) ;
        $this->stub()->arrayContains( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tags' , Arango::VALUE => 'x' , Arango::ITEM_KEY => 'my id' ] ) ;
    }

    // ---------------------------------------------------------------- arrayPurgeRef

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testPurgeRefReturnsModifiedDocuments() :void
    {
        $stub = $this->stub() ;
        $stub->resultRows = [ (object) [ '_key' => 'p1' ] , (object) [ '_key' => 'p2' ] ] ;

        $result = $stub->arrayPurgeRef( [ Arango::FIELD => 'tracks' , Arango::VALUE => 'A' ] ) ;
        [ $query , $binds ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame( $stub->resultRows , $result ) ;
        $this->assertSame
        (
            'FOR doc IN @@collection FILTER POSITION(doc.tracks,@q_0) LET __arr = REMOVE_VALUE(doc.tracks,@q_0) UPDATE doc WITH { tracks: __arr, numberOfTracks: LENGTH(__arr), modified: DATE_ISO8601(DATE_NOW()) } IN @@collection RETURN NEW' ,
            $query ,
        ) ;
        $this->assertSame( [ 'q_0' => 'A' , '@collection' => 'Playlist' ] , $binds ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    /**
     * A collection-wide purge stays structural: it matches the reference itself and
     * ignores any declared item key.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testPurgeRefIgnoresTheItemKey() :void
    {
        $stub = $this->stub() ;
        $stub->arrayPurgeRef( [ Arango::FIELD => 'chapters' , Arango::VALUE => 'c1' ] ) ;
        [ $query ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER POSITION(doc.chapters,@q_0) LET __arr = REMOVE_VALUE(doc.chapters,@q_0) UPDATE doc WITH { chapters: __arr, numberOfChapters: LENGTH(__arr), modified: DATE_ISO8601(DATE_NOW()) } IN @@collection RETURN NEW' ,
            $query ,
        ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testPurgeRefCountReturnsAffectedCount() :void
    {
        $stub = $this->stub() ;
        $stub->resultRows = [ 1 , 1 , 1 ] ; // three lightweight `1` rows

        $result = $stub->arrayPurgeRef( [ Arango::FIELD => 'tracks' , Arango::VALUE => 'A' , Arango::COUNT => true ] ) ;

        $this->assertSame( 3 , $result ) ;
        $this->assertStringEndsWith( 'RETURN 1' , $stub->lastQuery ) ;
    }

    // ---------------------------------------------------------------- config + signals

    public function testArrayDefaultsSeedsFieldsAndCounters() :void
    {
        $this->assertSame
        (
            [ 'tracks' => [] , 'numberOfTracks' => 0 , 'tags' => [] , 'genres' => [] , 'chapters' => [] , 'numberOfChapters' => 0 , 'lines' => [] , 'numberOfLines' => 0 ] ,
            $this->stub()->arrayDefaults() ,
        ) ;
    }

    public function testCountArraysSetsTheCounterOfTheArraysGiven() :void
    {
        $stub = $this->stub() ;

        $this->assertSame( [ 'tracks' => [ 'A' , 'B' ] , 'numberOfTracks' => 2 ] , $stub->counted( [ 'tracks' => [ 'A' , 'B' ] ] ) ) ;
        $this->assertSame( [ 'tracks' => [ 'A' ] , 'numberOfTracks' => 1 ] , $stub->counted( [ 'tracks' => [ 'A' ] , 'numberOfTracks' => 99 ] ) , 'A number given by hand is replaced.' ) ;
        $this->assertSame( [ 'tracks' => [] , 'numberOfTracks' => 0 , 'chapters' => [ [ 'id' => 1 ] ] , 'numberOfChapters' => 1 ] , $stub->counted( [ 'tracks' => [] , 'numberOfTracks' => 5 , 'chapters' => [ [ 'id' => 1 ] ] ] ) ) ;
    }

    public function testCountArraysCountsZeroWithoutAnArray() :void
    {
        $stub = $this->stub() ;

        $this->assertSame( [ 'tracks' => null   , 'numberOfTracks' => 0 ] , $stub->counted( [ 'tracks' => null   ] ) ) ;
        $this->assertSame( [ 'tracks' => 'abcd' , 'numberOfTracks' => 0 ] , $stub->counted( [ 'tracks' => 'abcd' ] ) , 'The letters of a text are not elements.' ) ;
    }

    public function testCountArraysLeavesWhatTheDocumentDoesNotGive() :void
    {
        $stub = $this->stub() ;

        $this->assertSame( [ 'name' => 'x' ]         , $stub->counted( [ 'name' => 'x' ] ) ) ;
        $this->assertSame( [ 'numberOfTracks' => 7 ] , $stub->counted( [ 'numberOfTracks' => 7 ] ) ) ;
        $this->assertSame( [ 'tags' => [ 'a' ] ]     , $stub->counted( [ 'tags' => [ 'a' ] ] ) , 'No counter is declared.' ) ;
    }

    public function testCountArraysReadsAnObject() :void
    {
        $this->assertEquals( (object) [ 'tracks' => [ 'A' ] , 'numberOfTracks' => 1 ] , $this->stub()->counted( (object) [ 'tracks' => [ 'A' ] ] ) ) ;
    }

    public function testInitializeArraysNormalisesShorthandAndFullForms() :void
    {
        $stub = $this->stub() ;

        $this->assertSame
        (
            [
                'tracks'   => [ Arango::MODE => ArrayMode::LIST       , Arango::COUNTER => 'numberOfTracks'   , Arango::ITEM_KEY => null , Arango::POSITION_KEY => null       ] ,
                'tags'     => [ Arango::MODE => ArrayMode::SET        , Arango::COUNTER => null               , Arango::ITEM_KEY => null , Arango::POSITION_KEY => null       ] ,
                'genres'   => [ Arango::MODE => ArrayMode::SORTED_SET , Arango::COUNTER => null               , Arango::ITEM_KEY => null , Arango::POSITION_KEY => null       ] ,
                'chapters' => [ Arango::MODE => ArrayMode::LIST       , Arango::COUNTER => 'numberOfChapters' , Arango::ITEM_KEY => 'id' , Arango::POSITION_KEY => null       ] ,
                'lines'    => [ Arango::MODE => ArrayMode::LIST       , Arango::COUNTER => 'numberOfLines'    , Arango::ITEM_KEY => 'id' , Arango::POSITION_KEY => 'position' ] ,
            ] ,
            $stub->arrays ,
        ) ;
    }

    // ---------------------------------------------------------------- arrayItemKey

    /**
     * @return void
     * @throws ValidationException
     */
    public function testItemKeyIsNullWhenTheFieldDeclaresNone() :void
    {
        $stub = $this->stub() ;

        $this->assertNull( $stub->itemKey( 'tracks'    ) ) ; // declared, by value
        $this->assertNull( $stub->itemKey( 'undefined' ) ) ; // not declared at all
        $this->assertNull( $stub->itemKey( null        ) ) ;
    }

    /**
     * @return void
     * @throws ValidationException
     */
    public function testItemKeyIsResolvedFromTheFieldConfiguration() :void
    {
        $this->assertSame( 'id' , $this->stub()->itemKey( 'chapters' ) ) ;
    }

    /**
     * @return void
     * @throws ValidationException
     */
    public function testItemKeyHonoursThePerCallOverride() :void
    {
        $stub = $this->stub() ;

        $this->assertSame( 'uid' , $stub->itemKey( 'chapters' , [ Arango::ITEM_KEY => 'uid' ] ) ) ;
        $this->assertSame( 'uid' , $stub->itemKey( 'tracks'   , [ Arango::ITEM_KEY => 'uid' ] ) ) ;
    }

    /**
     * @return void
     * @throws ValidationException
     */
    public function testItemKeyAcceptsADottedAttributeName() :void
    {
        $this->assertSame( 'meta.id' , $this->stub()->itemKey( 'chapters' , [ Arango::ITEM_KEY => 'meta.id' ] ) ) ;
    }

    /**
     * The item key is interpolated verbatim into the generated AQL, so an unsafe
     * attribute name must be rejected before it ever reaches a query.
     *
     * @param mixed $itemKey
     *
     * @return void
     */
    #[DataProvider( 'unsafeItemKeyProvider' )]
    public function testItemKeyRejectsAnUnsafeAttributeName( mixed $itemKey ) :void
    {
        $this->expectException( ValidationException::class ) ;
        $this->stub()->itemKey( 'chapters' , [ Arango::ITEM_KEY => $itemKey ] ) ;
    }

    public static function unsafeItemKeyProvider() :array
    {
        return
        [
            'injection'    => [ 'id != null REMOVE doc IN Playlist //' ] ,
            'quote'        => [ 'id"' ] ,
            'bracket'      => [ 'id[*]' ] ,
            'space'        => [ 'my id' ] ,
            'empty'        => [ '' ] ,
            'leading digit'=> [ '1id' ] ,
            'trailing dot' => [ 'meta.' ] ,
        ] ;
    }

    // ---------------------------------------------------------------- arrayPositionKey

    /**
     * @return void
     * @throws ValidationException
     */
    public function testPositionKeyIsNullWhenTheFieldDeclaresNone() :void
    {
        $stub = $this->stub() ;

        $this->assertNull( $stub->positionKey( 'chapters'  ) ) ; // keyed, but never renumbered
        $this->assertNull( $stub->positionKey( 'tracks'    ) ) ;
        $this->assertNull( $stub->positionKey( 'undefined' ) ) ; // not declared at all
        $this->assertNull( $stub->positionKey( null        ) ) ;
    }

    /**
     * @return void
     * @throws ValidationException
     */
    public function testPositionKeyIsResolvedFromTheFieldConfiguration() :void
    {
        $this->assertSame( 'position' , $this->stub()->positionKey( 'lines' ) ) ;
    }

    /**
     * @return void
     * @throws ValidationException
     */
    public function testPositionKeyHonoursThePerCallOverride() :void
    {
        $stub = $this->stub() ;

        $this->assertSame( 'rank' , $stub->positionKey( 'lines'  , [ Arango::POSITION_KEY => 'rank' ] ) ) ;
        $this->assertSame( 'rank' , $stub->positionKey( 'tracks' , [ Arango::POSITION_KEY => 'rank' ] ) ) ;
    }

    /**
     * The position key is **written back** into every element, where an item key is only
     * ever read: a dotted path would create one attribute literally named `meta.position`
     * instead of a nested one, so it is refused rather than silently honoured.
     *
     * @return void
     */
    public function testPositionKeyRejectsADottedAttributeName() :void
    {
        $this->expectException( ValidationException::class ) ;
        $this->stub()->positionKey( 'lines' , [ Arango::POSITION_KEY => 'meta.position' ] ) ;
    }

    /**
     * The position key is interpolated verbatim into the generated AQL, so an unsafe
     * attribute name must be rejected before it ever reaches a query.
     *
     * @param mixed $positionKey
     *
     * @return void
     */
    #[DataProvider( 'unsafeItemKeyProvider' )]
    public function testPositionKeyRejectsAnUnsafeAttributeName( mixed $positionKey ) :void
    {
        $this->expectException( ValidationException::class ) ;
        $this->stub()->positionKey( 'lines' , [ Arango::POSITION_KEY => $positionKey ] ) ;
    }

    // ---------------------------------------------------------------- arrayRank

    /**
     * The renumbering runs last, on the array the operation produced, and the counter
     * counts *it* rather than the array it replaces.
     *
     * The `LENGTH(__arr) == 0 ? []` branch is what keeps an empty array empty: AQL reads
     * `0 .. -1` as a descending range and would otherwise rank two phantom elements.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRankedInsertRenumbersFromTheIndices() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert( [ Arango::OWNER => 'p42' , Arango::FIELD => 'lines' , Arango::VALUE => [ 'id' => 'l1' ] ] ) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 LET __arr = APPEND(doc.lines,@q_1) '
          . 'LET __pos = LENGTH(__arr) == 0 ? [] : (FOR __i IN 0 .. LENGTH(__arr) - 1 RETURN MERGE(NTH(__arr,__i),{ position: __i })) '
          . 'UPDATE doc WITH { lines: __pos, numberOfLines: LENGTH(__pos), modified: DATE_ISO8601(DATE_NOW()) } IN @@collection RETURN NEW' ,
            $query ,
        ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRankedRemoveRenumbersTheSurvivors() :void
    {
        $stub = $this->stub() ;
        $stub->arrayRemove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'lines' , Arango::VALUE => 'l2' ] ) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 LET __arr = doc.lines[* FILTER CURRENT.id != @q_1] '
          . 'LET __pos = LENGTH(__arr) == 0 ? [] : (FOR __i IN 0 .. LENGTH(__arr) - 1 RETURN MERGE(NTH(__arr,__i),{ position: __i })) '
          . 'UPDATE doc WITH { lines: __pos, numberOfLines: LENGTH(__pos), modified: DATE_ISO8601(DATE_NOW()) } IN @@collection RETURN NEW' ,
            $query ,
        ) ;
    }

    /**
     * The drag and drop itself: the element is pulled out, re-inserted at the requested
     * index, and the whole array is renumbered from the new order.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRankedMoveRenumbersTheNewOrder() :void
    {
        $stub = $this->stub() ;
        $stub->arrayMove( [ Arango::OWNER => 'p42' , Arango::FIELD => 'lines' , Arango::VALUE => 'l3' , Arango::POSITION => 1 ] ) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 '
          . 'LET __el = FIRST(doc.lines[* FILTER CURRENT.id == @q_1]) '
          . 'LET __rm = REMOVE_VALUE(doc.lines,__el,1) '
          . 'LET __arr = APPEND(PUSH(SLICE(__rm,0,1),__el),SLICE(__rm,1)) '
          . 'LET __pos = LENGTH(__arr) == 0 ? [] : (FOR __i IN 0 .. LENGTH(__arr) - 1 RETURN MERGE(NTH(__arr,__i),{ position: __i })) '
          . 'UPDATE doc WITH (__el != null ? { lines: __pos, numberOfLines: LENGTH(__pos), modified: DATE_ISO8601(DATE_NOW()) } : {}) IN @@collection RETURN NEW' ,
            $query ,
        ) ;
    }

    /**
     * A patch carrying the position attribute itself loses: the merge happens inside
     * `__arr`, the renumbering rewrites it afterwards.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRankedUpdateRenumbersAfterTheMerge() :void
    {
        $stub = $this->stub() ;
        $stub->arrayUpdate
        ([
            Arango::OWNER => 'p42' ,
            Arango::FIELD => 'lines' ,
            Arango::VALUE => 'l1' ,
            Arango::PATCH => [ 'label' => 'A' , 'position' => 99 ] ,
        ]) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 LET __arr = doc.lines[* RETURN CURRENT.id == @q_1 ? MERGE(CURRENT,@q_2) : CURRENT] '
          . 'LET __pos = LENGTH(__arr) == 0 ? [] : (FOR __i IN 0 .. LENGTH(__arr) - 1 RETURN MERGE(NTH(__arr,__i),{ position: __i })) '
          . 'UPDATE doc WITH (doc.lines[? FILTER CURRENT.id == @q_1] ? { lines: __pos, numberOfLines: LENGTH(__pos), modified: DATE_ISO8601(DATE_NOW()) } : {}) IN @@collection RETURN NEW' ,
            $query ,
        ) ;
    }

    /**
     * The collection-wide purge compiles its own query: without the shared helper it
     * would drop a reference and leave a gap in the numbering.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRankedPurgeRefRenumbersToo() :void
    {
        $stub = $this->stub() ;
        $stub->arrayPurgeRef( [ Arango::FIELD => 'lines' , Arango::VALUE => 'gone' ] ) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER POSITION(doc.lines,@q_0) LET __arr = REMOVE_VALUE(doc.lines,@q_0) '
          . 'LET __pos = LENGTH(__arr) == 0 ? [] : (FOR __i IN 0 .. LENGTH(__arr) - 1 RETURN MERGE(NTH(__arr,__i),{ position: __i })) '
          . 'UPDATE doc WITH { lines: __pos, numberOfLines: LENGTH(__pos), modified: DATE_ISO8601(DATE_NOW()) } IN @@collection RETURN NEW' ,
            $query ,
        ) ;
    }

    /**
     * Order matters on a SET: the ranks make every element distinct, so a `UNIQUE()`
     * running after them would no longer collapse anything.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRankedSetKeepsItsInvariantBeforeTheRanks() :void
    {
        $stub = $this->stub() ;
        $stub->arrayUpdate
        ([
            Arango::OWNER        => 'p42' ,
            Arango::FIELD        => 'badges' , // undeclared → LIST by default
            Arango::MODE         => ArrayMode::SET ,
            Arango::ITEM_KEY     => 'id' ,
            Arango::POSITION_KEY => 'position' ,
            Arango::VALUE        => 'b1' ,
            Arango::PATCH        => [ 'label' => 'A' ] ,
        ]) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertSame
        (
            'FOR doc IN @@collection FILTER doc._key == @q_0 LET __arr = UNIQUE(doc.badges[* RETURN CURRENT.id == @q_1 ? MERGE(CURRENT,@q_2) : CURRENT]) '
          . 'LET __pos = LENGTH(__arr) == 0 ? [] : (FOR __i IN 0 .. LENGTH(__arr) - 1 RETURN MERGE(NTH(__arr,__i),{ position: __i })) '
          . 'UPDATE doc WITH (doc.badges[? FILTER CURRENT.id == @q_1] ? { badges: __pos, modified: DATE_ISO8601(DATE_NOW()) } : {}) IN @@collection RETURN NEW' ,
            $query ,
        ) ;
    }

    /**
     * A field declaring no position key keeps the exact AQL it had before.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRankingIsSkippedWithoutAPositionKey() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert( [ Arango::OWNER => 'p42' , Arango::FIELD => 'chapters' , Arango::VALUE => [ 'id' => 'c1' ] ] ) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertStringNotContainsString( '__pos' , $query ) ;
        $this->assertStringContainsString( '{ chapters: __arr, numberOfChapters: LENGTH(__arr)' , $query ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testPerCallPositionKeyRenumbersAFieldThatDeclaresNone() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert
        ([
            Arango::OWNER        => 'p42' ,
            Arango::FIELD        => 'tracks' ,
            Arango::VALUE        => [ 'id' => 't1' ] ,
            Arango::POSITION_KEY => 'rank' ,
        ]) ;
        [ $query , ] = $this->normalize( $stub->lastQuery , $stub->lastBinds ) ;

        $this->assertStringContainsString( 'RETURN MERGE(NTH(__arr,__i),{ rank: __i })' , $query ) ;
        $this->assertStringContainsString( '{ tracks: __pos, numberOfTracks: LENGTH(__pos)' , $query ) ;
    }

    /**
     * Writing the rank into an element feeds the very sort that decides it, so the two
     * cannot coexist.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRankingIsRefusedOnASortedSetField() :void
    {
        $this->expectException( UnsupportedOperationException::class ) ;
        $this->stub()->arrayInsert
        ([
            Arango::OWNER        => 'p42' ,
            Arango::FIELD        => 'genres' ,
            Arango::VALUE        => 'rock' ,
            Arango::POSITION_KEY => 'position' ,
        ]) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRankingIsRefusedOnASortedSetFieldThroughPurgeRef() :void
    {
        $this->expectException( UnsupportedOperationException::class ) ;
        $this->stub()->arrayPurgeRef
        ([
            Arango::FIELD        => 'genres' ,
            Arango::VALUE        => 'rock' ,
            Arango::POSITION_KEY => 'position' ,
        ]) ;
    }

    /**
     * The resolver guards every write path, not just the isolated resolution.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testRankingRejectsADottedPositionKeyAtWriteTime() :void
    {
        $this->expectException( ValidationException::class ) ;
        $this->stub()->arrayInsert
        ([
            Arango::OWNER        => 'p42' ,
            Arango::FIELD        => 'lines' ,
            Arango::VALUE        => [ 'id' => 'l1' ] ,
            Arango::POSITION_KEY => 'meta.position' ,
        ]) ;
    }

    /**
     * @return void
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws ValidationException
     */
    public function testDebugFlagIsHonouredOnEachExecutionPath() :void
    {
        $stub = $this->stub() ;

        // runArrayUpdate (single-doc write), arrayContains and arrayPurgeRef each
        // guard a debugQuery() call behind the debug flag — exercise all three.
        $stub->arrayInsert  ( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => 'A' , Arango::DEBUG => true ] ) ;
        $this->assertStringContainsString( 'UPDATE doc WITH' , $stub->lastQuery ) ;

        $stub->arrayContains( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tags' , Arango::VALUE => 'jazz' , Arango::DEBUG => true ] ) ;
        $this->assertStringStartsWith( 'RETURN LENGTH(' , $stub->lastQuery ) ;

        $stub->arrayPurgeRef( [ Arango::FIELD => 'tracks' , Arango::VALUE => 'A' , Arango::DEBUG => true ] ) ;
        $this->assertStringContainsString( 'FILTER POSITION(doc.tracks' , $stub->lastQuery ) ;
    }

    /**
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testWriteForwardsUpdateOptions() :void
    {
        $stub = $this->stub() ;
        $stub->arrayInsert
        ([
            Arango::OWNER   => 'p42' ,
            Arango::FIELD   => 'tracks' ,
            Arango::VALUE   => 'A' ,
            Arango::OPTIONS => [ 'keepNull' => false ] ,
        ]) ;

        $this->assertStringContainsString( 'OPTIONS {"keepNull":false}' , $stub->lastQuery ) ;
    }

    /**
     * @throws ArangoException
     */
    public function testPurgeForwardsItsOptionsAndTellsTheUnknownOnes() :void
    {
        $logger = $this->createMock( LoggerInterface::class ) ;
        $logger->expects( $this->once() )->method( 'warning' )->with( $this->stringContains( 'the option "keepNul" is unknown to UPDATE' ) ) ;

        $stub = $this->stub() ;
        $stub->initializeLogger( $logger ) ;
        $stub->arrayPurgeRef( [ Arango::FIELD => 'tracks' , Arango::VALUE => 'A' , Arango::OPTIONS => [ 'keepNul' => false , 'waitForSync' => true ] ] ) ;

        $this->assertStringContainsString( 'OPTIONS {"waitForSync":true}' , $stub->lastQuery ) ;
    }

    /**
     * @return void
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testPurgeRefForwardsUpdateOptions() :void
    {
        $stub = $this->stub() ;
        $stub->arrayPurgeRef
        ([
            Arango::FIELD   => 'tracks' ,
            Arango::VALUE   => 'A' ,
            Arango::OPTIONS => [ 'keepNull' => false ] ,
        ]) ;

        $this->assertStringContainsString( 'OPTIONS {"keepNull":false}' , $stub->lastQuery ) ;
    }

    /**
     * @return void
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testWriteEmitsUpdateSignals() :void
    {
        $stub = $this->stub() ;
        $stub->initializeUpdateSignals() ;

        $before = 0 ;
        $after  = 0 ;
        $stub->beforeUpdate->connect( function() use ( &$before ) { $before++ ; } ) ;
        $stub->afterUpdate->connect( function() use ( &$after ) { $after++ ; } ) ;

        $stub->arrayInsert( [ Arango::OWNER => 'p42' , Arango::FIELD => 'tracks' , Arango::VALUE => 'A' ] ) ;

        $this->assertSame( 1 , $before ) ;
        $this->assertSame( 1 , $after ) ;
    }

    // ---------------------------------------------------------------- conditions

    /**
     * The five writes of a single document, each on a field that accepts it.
     *
     * @return array<string,array{0:string,1:array}>
     */
    public static function conditionalWrites() :array
    {
        return
        [
            'insert'  => [ 'arrayInsert'  , [ Arango::VALUE => [ 'id' => 'c3' ] ] ] ,
            'move'    => [ 'arrayMove'    , [ Arango::VALUE => 'c1' , Arango::POSITION => 1 ] ] ,
            'remove'  => [ 'arrayRemove'  , [ Arango::VALUE => 'c1' ] ] ,
            'reorder' => [ 'arrayReorder' , [ Arango::VALUE => [ 'c2' , 'c1' ] ] ] ,
            'update'  => [ 'arrayUpdate'  , [ Arango::VALUE => 'c1' , Arango::PATCH => [ 'title' => 'Intro' ] ] ] ,
        ] ;
    }

    /**
     * The condition joins the `FILTER` of the write itself, next to the key of the document, and brings its value.
     *
     * @param string $method The array write.
     * @param array  $init   Its own arguments.
     *
     * @return void
     */
    #[DataProvider( 'conditionalWrites' )]
    public function testAConditionJoinsTheFilterOfTheWrite( string $method , array $init ) :void
    {
        $stub = $this->stub() ;
        $stub->{ $method }
        ([
            ...$init ,
            Arango::OWNER      => 'p42' ,
            Arango::FIELD      => 'chapters' ,
            Arango::CONDITIONS => [ 'doc.status == @status' ] ,
            Arango::BINDS      => [ 'status' => 'draft' ] ,
        ]) ;

        $this->assertMatchesRegularExpression( '/ FILTER doc\._key == @q_\d+ && doc\.status == @status LET /' , $stub->lastQuery ) ;
        $this->assertSame( 'draft' , $stub->lastBinds[ 'status' ] ?? null ) ;
        $this->assertContains( 'p42' , $stub->lastBinds ) ;
    }

    /**
     * An « or » stays inside its parentheses : it can never widen the write to another document.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testAnAlternativeNeverEscapesTheKeyOfTheDocument() :void
    {
        $stub = $this->stub() ;
        $stub->arrayRemove
        ([
            Arango::OWNER      => 'p42' ,
            Arango::FIELD      => 'tracks' ,
            Arango::VALUE      => 'A' ,
            Arango::CONDITIONS => [ 'doc.open == true || doc.shared == true' , 'doc.lock == null' ] ,
        ]) ;

        $this->assertStringContainsString( ' && (doc.open == true || doc.shared == true) && doc.lock == null LET ' , $stub->lastQuery ) ;
    }

    /**
     * Without a condition, the query and its variables are the ones of always : the server refuses a variable that the
     * query does not use, so values given alone are left out.
     *
     * @param string $method The array write.
     * @param array  $init   Its own arguments.
     *
     * @return void
     */
    #[DataProvider( 'conditionalWrites' )]
    public function testValuesWithoutAConditionAreLeftOut( string $method , array $init ) :void
    {
        $init = [ ...$init , Arango::OWNER => 'p42' , Arango::FIELD => 'chapters' ] ;

        $plain = $this->stub() ;
        $plain->{ $method }( $init ) ;

        $stub = $this->stub() ;
        $stub->{ $method }( [ ...$init , Arango::CONDITIONS => [] , Arango::BINDS => [ 'status' => 'draft' ] ] ) ;

        $this->assertEquals // the patch is bound as an object
        (
            $this->normalize( $plain->lastQuery , $plain->lastBinds ) ,
            $this->normalize( $stub->lastQuery  , $stub->lastBinds  )
        ) ;
    }

    /**
     * A variable of the caller cannot send the write to another collection.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     */
    public function testAVariableOfTheCallerCannotReplaceTheCollection() :void
    {
        $this->expectException( BindException::class ) ;

        $this->stub()->arrayRemove
        ([
            Arango::OWNER      => 'p42' ,
            Arango::FIELD      => 'tracks' ,
            Arango::VALUE      => 'A' ,
            Arango::CONDITIONS => [ 'doc.status == @status' ] ,
            Arango::BINDS      => [ 'status' => 'draft' , '@collection' => 'Users' ] ,
        ]) ;
    }

    /**
     * An attribute to compare without its value would write every document that does not have it : the call is refused, and
     * nothing is announced nor sent to the server.
     *
     * @param string $method The array write.
     * @param array  $init   Its own arguments.
     *
     * @return void
     */
    #[DataProvider( 'conditionalWrites' )]
    public function testAnAttributeWithoutAnOwnerIsRefused( string $method , array $init ) :void
    {
        $stub   = $this->stub() ;
        $before = 0 ;
        $stub->beforeUpdate = new Signal() ;
        $stub->beforeUpdate->connect( function() use ( &$before ) :void { $before++ ; } ) ;

        try
        {
            $stub->{ $method }( [ ...$init , Arango::FIELD => 'chapters' , Arango::KEY => 'name' ] ) ;
            $this->fail( 'The call must be refused.' ) ;
        }
        catch ( InvalidArgumentException $exception )
        {
            $this->assertStringContainsString( $method . '() failed, the attribute "name" is given without a value (Arango::OWNER)' , $exception->getMessage() ) ;
        }

        $this->assertSame( '' , $stub->lastQuery ) ;
        $this->assertSame( 0 , $before ) ;
    }

    /**
     * The reading refuses it too : it would answer for a document that does not have the attribute.
     *
     * @return void
     *
     * @throws Throwable
     */
    public function testContainsRefusesAnAttributeWithoutAnOwner() :void
    {
        $this->expectException( InvalidArgumentException::class ) ;
        $this->expectExceptionMessage( 'arrayContains() failed, the attribute "name" is given without a value (Arango::OWNER)' ) ;

        $this->stub()->arrayContains( [ Arango::FIELD => 'tracks' , Arango::VALUE => 'A' , Arango::KEY => 'name' ] ) ;
    }

    /**
     * None, one or several documents : null, the document, or their list, and the signal announces what is returned.
     *
     * @param string $method The array write.
     * @param array  $init   Its own arguments.
     *
     * @return void
     */
    #[DataProvider( 'conditionalWrites' )]
    public function testEveryDocumentWrittenIsReturnedAndAnnounced( string $method , array $init ) :void
    {
        $p1 = (object) [ '_key' => 'p1' ] ;
        $p2 = (object) [ '_key' => 'p2' ] ;

        foreach ( [ [ [] , null ] , [ [ $p1 ] , $p1 ] , [ [ $p1 , $p2 ] , [ $p1 , $p2 ] ] ] as [ $documents , $expected ] )
        {
            $stub      = $this->stub() ;
            $announced = false ;
            $stub->documents   = $documents ;
            $stub->afterUpdate = new Signal() ;
            $stub->afterUpdate->connect( function( AfterUpdate $notice ) use ( &$announced ) :void { $announced = $notice->data ; } ) ;

            $this->assertSame( $expected , $stub->{ $method }( [ ...$init , Arango::FIELD => 'chapters' , Arango::KEY => 'name' , Arango::OWNER => 'Mix' ] ) ) ;
            $this->assertSame( $expected , $announced ) ;
        }
    }
}
