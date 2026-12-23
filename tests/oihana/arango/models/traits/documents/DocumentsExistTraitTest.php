<?php

namespace tests\oihana\arango\models\traits\documents;

use oihana\arango\db\enums\ArrayComparator;
use oihana\arango\enums\Arango;

use PHPUnit\Framework\TestCase;
use tests\oihana\arango\models\traits\documents\mocks\MockDocuments;

/**
 * Tier-2 coverage for {@see \oihana\arango\models\traits\documents\DocumentsExistTrait::exist()}.
 *
 * Focuses on the orchestration the build tests can't see: the empty short-circuit,
 * and the ALL vs ANY interpretation of the COUNT returned by getFirstResult().
 */
final class DocumentsExistTraitTest extends TestCase
{
    private function model( mixed $count ) :MockDocuments
    {
        $model = new MockDocuments( 'users' ) ;
        $model->firstResult = $count ;
        return $model ;
    }

    public function testEmptyValuesReturnFalseWithoutQuery() :void
    {
        $model = $this->model( 99 ) ;
        $this->assertFalse( $model->exist( [] ) ) ;
        $this->assertSame( '' , $model->lastQuery , 'no query should be executed for empty values' ) ;
    }

    public function testSingleValueAllStrategyTrueWhenFound() :void
    {
        $this->assertTrue( $this->model( 1 )->exist( [ Arango::VALUE => 'a' ] ) ) ;
    }

    public function testSingleValueFalseWhenNotFound() :void
    {
        $this->assertFalse( $this->model( 0 )->exist( [ Arango::VALUE => 'a' ] ) ) ;
    }

    public function testAllStrategyRequiresEveryValueToMatch() :void
    {
        // ALL (default): result must equal the number of distinct values.
        $this->assertFalse( $this->model( 1 )->exist( [ Arango::VALUE => [ 'a' , 'b' ] ] ) ) ;
        $this->assertTrue ( $this->model( 2 )->exist( [ Arango::VALUE => [ 'a' , 'b' ] ] ) ) ;
    }

    public function testAnyStrategyMatchesWhenAtLeastOneFound() :void
    {
        $init = [ Arango::VALUE => [ 'a' , 'b' ] , Arango::MATCH => ArrayComparator::ANY ] ;

        $this->assertTrue ( $this->model( 1 )->exist( $init ) ) ;
        $this->assertFalse( $this->model( 0 )->exist( $init ) ) ;
    }

    public function testDuplicateValuesAreDeduplicatedForTheAllCount() :void
    {
        // 'a','a','b' => 2 distinct values, so a count of 2 satisfies ALL.
        $this->assertTrue( $this->model( 2 )->exist( [ Arango::VALUE => [ 'a' , 'a' , 'b' ] ] ) ) ;
    }

    /**
     * A scoped probe hands `conditions` **and** the `binds` those conditions
     * reference. `buildExistQuery()` inlines the predicate into the `FILTER`, so a
     * bind left behind makes the server refuse the whole query
     * (`no value specified for declared bind parameter`, errorNum 1551) — the probe
     * raises instead of answering. Measured live before the fix; pinned here so the
     * regression falls without a server.
     */
    public function testAScopedConditionCarriesItsBindIntoTheQuery() :void
    {
        $model = $this->model( 1 ) ;

        $model->exist
        ([
            Arango::VALUE      => 'a' ,
            Arango::CONDITIONS => [ 'doc.__scope == @__scope' ] ,
            Arango::BINDS      => [ '__scope' => 'visible' ] ,
        ]) ;

        $this->assertStringContainsString( 'doc.__scope == @__scope' , $model->lastQuery ) ;
        $this->assertSame( 'visible' , $model->lastBinds[ '__scope' ] ?? null ) ;
    }

    /**
     * The values keep binding on top of the seeded ones rather than replacing them.
     */
    public function testTheValueBindsSurviveTheSeededOnes() :void
    {
        $model = $this->model( 1 ) ;

        $model->exist( [ Arango::VALUE => 'a' , Arango::BINDS => [ '__scope' => 'visible' ] ] ) ;

        $this->assertArrayHasKey( '__scope'     , $model->lastBinds ) ;
        $this->assertArrayHasKey( '@collection' , $model->lastBinds ) ;
        $this->assertContains   ( 'a'           , $model->lastBinds ) ;
    }

    public function testDebugWithoutMockStillQueriesAndReturnsResult() :void
    {
        // debug=true but mock=false: the debug branch runs (debugQuery) yet the
        // real getFirstResult path is still taken.
        $model = $this->model( 1 ) ;
        $this->assertTrue( $model->exist( [ Arango::VALUE => 'a' , Arango::DEBUG => true ] ) ) ;
        $this->assertNotSame( '' , $model->lastQuery ) ;
    }

    public function testDebugMockShortCircuitsToFalse() :void
    {
        $model = $this->model( 99 ) ; // would be true if evaluated
        $this->assertFalse( $model->exist( [ Arango::VALUE => 'a' , Arango::DEBUG => true , Arango::MOCK => true ] ) ) ;
    }

    /**
     * The key is the one of a document. Taken for the name of an attribute, it left the probe
     * without a value, and the answer was « no » for every document.
     */
    public function testExistByKeyLooksForTheDocumentOfThatKey() :void
    {
        $model = $this->model( 1 ) ;

        $this->assertTrue( $model->existByKey( '42' ) ) ;
        $this->assertStringContainsString( 'doc._key IN' , $model->lastQuery ) ;
        $this->assertContains( '42' , $model->lastBinds ) ;

        $this->assertFalse( $this->model( 0 )->existByKey( '42' ) ) ;
    }

    /**
     * The key of the call wins : the init only narrows the probe.
     */
    public function testExistByKeyKeepsTheRestOfTheInit() :void
    {
        $model = $this->model( 1 ) ;

        $model->existByKey( '42' ,
        [
            Arango::KEY        => 'email' ,
            Arango::VALUE      => '7' ,
            Arango::CONDITIONS => [ 'doc.active == 1' ] ,
        ]) ;

        $this->assertStringContainsString( 'doc._key IN'     , $model->lastQuery ) ;
        $this->assertStringContainsString( 'doc.active == 1' , $model->lastQuery ) ;
        $this->assertContains   ( '42' , $model->lastBinds ) ;
        $this->assertNotContains( '7'  , $model->lastBinds ) ;
    }

    public function testExistInForwardsValuesAndMatchStrategy() :void
    {
        $model = $this->model( 2 ) ;
        $this->assertTrue( $model->existIn( [ 'a' , 'b' ] , ArrayComparator::ALL ) ) ;

        $missing = $this->model( 0 ) ;
        $this->assertFalse( $missing->existIn( [ 'a' , 'b' ] , ArrayComparator::ALL ) ) ;
    }
}
