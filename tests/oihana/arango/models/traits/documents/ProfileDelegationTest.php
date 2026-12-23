<?php

namespace tests\oihana\arango\models\traits\documents;

use PHPUnit\Framework\TestCase;

use oihana\arango\db\ArangoDB;
use oihana\arango\db\results\ExecutionStats;
use oihana\arango\db\results\ProfileResult;
use oihana\arango\models\traits\documents\DocumentsListTrait;

/**
 * Bare host exposing {@see DocumentsListTrait} (→ ArangoTrait) with an injectable
 * mock {@see ArangoDB} façade.
 */
class DocumentsProfileStub
{
    use DocumentsListTrait ;

    public function __construct()
    {
        $this->initializeQueryID( 'q' ) ;
        $this->collection = 'users' ;
    }

    public function setArango( ArangoDB $arango ) : void
    {
        $this->arangodb = $arango ;
    }
}

/**
 * Coverage for {@see \oihana\arango\models\traits\ArangoTrait::getStats()} and
 * {@see \oihana\arango\models\traits\ArangoTrait::getProfile()} : they speak of the last
 * query of the model, and of the one of the façade before the model's first query.
 */
class ProfileDelegationTest extends TestCase
{
    /**
     * A façade that measured these queries, one after the other.
     *
     * @param array<string,mixed> ...$extras
     */
    private function facade( array ...$extras ) :ArangoDB
    {
        $arango = $this->createStub( ArangoDB::class ) ;
        $last   = array_shift( $extras ) ;

        $arango->method( 'prepare'  )->willReturnSelf() ;
        $arango->method( 'getExtra' )->willReturnCallback( function() use ( &$last ) :array { return $last ; } ) ;
        $arango->method( 'execute'  )->willReturnCallback( function() use ( $arango , &$last , &$extras ) :ArangoDB
        {
            $last = array_shift( $extras ) ;
            return $arango ;
        } ) ;

        return $arango ;
    }

    private function model( ArangoDB $arango ) :DocumentsProfileStub
    {
        $stub = new DocumentsProfileStub() ;
        $stub->setArango( $arango ) ;
        return $stub ;
    }

    public function testTheFacadeAnswersBeforeTheFirstQueryOfTheModel() : void
    {
        $model = $this->model( $this->facade( [ 'stats' => [ 'scannedFull' => 7 , 'filtered' => 3 ] ] ) ) ;

        $this->assertInstanceOf( ExecutionStats::class , $model->getStats()   ) ;
        $this->assertInstanceOf( ProfileResult::class  , $model->getProfile() ) ;
        $this->assertSame( 7 , $model->getStats()->scannedFull() ) ;
        $this->assertSame( 3 , $model->getProfile()->stats()->filtered() ) ;
    }

    public function testAModelTellsItsOwnQueryAfterTheOneOfAnotherModel() : void
    {
        $facade = $this->facade( [] , [ 'stats' => [ 'scannedFull' => 5 ] , 'profile' => [ 'executing' => 0.5 ] ] , [ 'stats' => [ 'scannedFull' => 1 ] ] ) ;
        $first  = $this->model( $facade ) ;
        $second = $this->model( $facade ) ;

        $first->prepareAndExecute( 'FIRST' ) ;
        $second->prepareAndExecute( 'SECOND' ) ;

        $this->assertSame( 5   , $first->getStats()->scannedFull()   ) ;
        $this->assertSame( 0.5 , $first->getProfile()->totalTime()   ) ;
        $this->assertSame( 1   , $second->getStats()->scannedFull()  ) ;
        $this->assertSame( 0.0 , $second->getProfile()->totalTime()  ) ;
    }

    public function testTheNextQueryOfTheModelReplacesItsMeasures() : void
    {
        $model = $this->model( $this->facade( [] , [ 'stats' => [ 'scannedFull' => 5 ] ] , [] ) ) ;

        $model->prepareAndExecute( 'FIRST' ) ;
        $model->prepareAndExecute( 'SECOND' ) ;

        $this->assertSame( [] , $model->getExtra() ) ;
        $this->assertSame( 0  , $model->getStats()->scannedFull() ) ;
    }
}
