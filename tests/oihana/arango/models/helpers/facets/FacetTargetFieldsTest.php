<?php

namespace tests\oihana\arango\models\helpers\facets ;

use DI\Container ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Field ;
use oihana\arango\models\Documents ;

use PHPUnit\Framework\TestCase ;

use function oihana\arango\models\helpers\facets\facetTargetFields ;

/**
 * Coverage for {@see facetTargetFields()} — the fields of the model a linked facet reads, which carry its permissions.
 */
final class FacetTargetFieldsTest extends TestCase
{
    private const string MODEL = 'authors.model' ;

    private function container() :Container
    {
        $container = new Container() ;
        $container->set( self::MODEL , new Documents( $container ,
        [
            AQL::COLLECTION => 'authors' ,
            AQL::LAZY       => false ,
            AQL::FIELDS     => [ 'rank' => [ Field::REQUIRES => 'authors:rank' ] ] ,
        ]) ) ;
        return $container ;
    }

    public function testReadsTheFieldsOfTheDeclaredModel() :void
    {
        $fields = facetTargetFields( [ AQL::MODEL => self::MODEL ] , $this->container() ) ;

        $this->assertSame( 'authors:rank' , $fields[ 'rank' ][ Field::REQUIRES ] ?? null ) ;
    }

    public function testNoModelMeansNoFields() :void
    {
        $this->assertNull( facetTargetFields( [] , $this->container() ) ) ;
        $this->assertNull( facetTargetFields( [ AQL::MODEL => 'missing.model' ] , $this->container() ) ) ;
        $this->assertNull( facetTargetFields( [ AQL::MODEL => self::MODEL ] , null ) ) ;
    }
}
