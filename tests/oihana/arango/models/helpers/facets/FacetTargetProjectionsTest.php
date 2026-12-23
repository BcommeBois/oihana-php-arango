<?php

namespace tests\oihana\arango\models\helpers\facets ;

use DI\Container ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Field ;
use oihana\arango\models\Documents ;

use PHPUnit\Framework\TestCase ;

use function oihana\arango\models\helpers\facets\facetTargetProjections ;

/**
 * Coverage for {@see facetTargetProjections()} — the projections of the model a linked facet reads, which carry its permissions.
 */
final class FacetTargetProjectionsTest extends TestCase
{
    private const string MODEL = 'authors.model' ;

    private function container() :Container
    {
        $container = new Container() ;
        $container->set( self::MODEL , new Documents( $container ,
        [
            AQL::COLLECTION  => 'authors' ,
            AQL::LAZY        => false ,
            AQL::FIELDS      => [ 'rank' => [ Field::REQUIRES => 'authors:rank' ] ] ,
            AQL::SKIN_FIELDS => [ 'full' => [ 'fee' => [ Field::REQUIRES => 'authors:fee' ] ] ] ,
        ]) ) ;
        return $container ;
    }

    public function testReadsEveryProjectionOfTheDeclaredModel() :void
    {
        $projections = facetTargetProjections( [ AQL::MODEL => self::MODEL ] , $this->container() ) ;

        $this->assertSame( 'authors:rank' , $projections[ 0 ][ 'rank' ][ Field::REQUIRES ] ?? null ) ;
        $this->assertSame( 'authors:fee'  , $projections[ 1 ][ 'fee'  ][ Field::REQUIRES ] ?? null ) ;
    }

    public function testNoModelMeansNoProjection() :void
    {
        $this->assertSame( [] , facetTargetProjections( [] , $this->container() ) ) ;
        $this->assertSame( [] , facetTargetProjections( [ AQL::MODEL => 'missing.model' ] , $this->container() ) ) ;
        $this->assertSame( [] , facetTargetProjections( [ AQL::MODEL => self::MODEL ] , null ) ) ;
    }
}
