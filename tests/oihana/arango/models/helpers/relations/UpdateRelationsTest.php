<?php

namespace tests\oihana\arango\models\helpers\relations;

use oihana\arango\controllers\enums\AQLType;
use oihana\arango\enums\Arango;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\relations\updateRelations;

/**
 * Coverage for the guard branches of {@see updateRelations()} — the no-op paths
 * when there is nothing to do (missing document, missing/empty relations) and the
 * skip of non-edge relation types. The EDGE dispatch to updateEdgeRelation needs a
 * resolved Edges model from the container and is out of scope here.
 */
final class UpdateRelationsTest extends TestCase
{
    public function testReturnsEarlyWhenDocumentIsNull() :void
    {
        updateRelations( document: null , relations: [ 'perm' => [ Arango::TYPE => AQLType::EDGE ] ] ) ;
        $this->expectNotToPerformAssertions() ;
    }

    public function testReturnsEarlyWhenRelationsAreNull() :void
    {
        updateRelations( document: (object) [ '_key' => '1' ] , relations: null ) ;
        $this->expectNotToPerformAssertions() ;
    }

    public function testReturnsEarlyWhenRelationsAreEmpty() :void
    {
        updateRelations( document: (object) [ '_key' => '1' ] , relations: [] ) ;
        $this->expectNotToPerformAssertions() ;
    }

    public function testSkipsNonEdgeRelationTypes() :void
    {
        updateRelations
        (
            document  : (object) [ '_key' => '1' ] ,
            relations : [ 'whatever' => [ Arango::TYPE => 'not_an_edge' ] ] ,
        ) ;
        $this->expectNotToPerformAssertions() ;
    }

    /**
     * A controller may carry relations of its own along with the edges : they are left to it, and the edges beside them are written.
     */
    public function testARelationOfAnotherTypeIsLeftToTheCodeThatGaveIt() :void
    {
        $spy = new EdgesSpy() ;

        updateRelations
        (
            document  : (object) [ '_key' => 'u1' ] ,
            relations :
            [
                'photo'    => [ Arango::TYPE => 'picture' , Arango::EDGES => $spy , Arango::VALUE => 'p1' ] ,
                'portrait' => 'picture' ,
                'nothing'  => null ,
                'roles'    => [ Arango::TYPE => AQLType::EDGE , Arango::EDGES => $spy , Arango::VALUE => 'roles/9' ] ,
            ] ,
        ) ;

        $this->assertSame( [ 'existFrom:u1' , 'insert:u1->roles/9' ] , $spy->calls ) ;
    }

    public function testARelationWithoutATypeIsAnEdge() :void
    {
        foreach ( [ [] , [ Arango::TYPE => null ] ] as $type )
        {
            $spy = new EdgesSpy() ;

            updateRelations
            (
                document  : (object) [ '_key' => 'u1' ] ,
                relations : [ 'roles' => [ ...$type , Arango::EDGES => $spy , Arango::VALUE => 'roles/9' ] ] ,
            ) ;

            $this->assertSame( [ 'existFrom:u1' , 'insert:u1->roles/9' ] , $spy->calls ) ;
        }
    }

    public function testDispatchesEdgeRelationsToUpdateEdgeRelation() :void
    {
        $spy = new EdgesSpy() ;

        updateRelations
        (
            document  : (object) [ '_key' => 'u1' ] ,
            relations :
            [
                'roles' =>
                [
                    Arango::TYPE  => AQLType::EDGE ,
                    Arango::EDGES => $spy ,
                    Arango::VALUE => 'roles/9' ,
                ] ,
            ] ,
        ) ;

        $this->assertSame( [ 'existFrom:u1' , 'insert:u1->roles/9' ] , $spy->calls ) ;
    }
}
