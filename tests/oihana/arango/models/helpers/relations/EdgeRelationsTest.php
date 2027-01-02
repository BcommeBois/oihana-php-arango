<?php

namespace tests\oihana\arango\models\helpers\relations;

use oihana\arango\controllers\enums\AQLType;
use oihana\arango\enums\Arango;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\relations\edgeRelations;

/**
 * Coverage for {@see edgeRelations()} : the edges are kept, the relations of another type are left to whoever gave them.
 */
final class EdgeRelationsTest extends TestCase
{
    public function testTheEdgesAreKeptByName() :void
    {
        $roles = [ Arango::TYPE => AQLType::EDGE , Arango::VALUE => 'editor' ] ;
        $team  = [ Arango::VALUE => 'north' ] ;
        $boss  = [ Arango::TYPE => null , Arango::VALUE => 'zoe' ] ;

        $this->assertSame
        (
            [ 'roles' => $roles , 'team' => $team , 'boss' => $boss ] ,
            edgeRelations
            ([
                'photo'    => [ Arango::TYPE => 'picture' , Arango::VALUE => '42' ] ,
                'roles'    => $roles ,
                'portrait' => 'picture' ,
                'team'     => $team ,
                'nothing'  => null ,
                'boss'     => $boss ,
            ])
        ) ;
    }

    public function testNothingGivenIsNoEdge() :void
    {
        foreach ( [ null , [] , 'roles' , false ] as $relations )
        {
            $this->assertSame( [] , edgeRelations( $relations ) ) ;
        }
    }
}
