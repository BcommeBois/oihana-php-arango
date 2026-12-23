<?php

namespace tests\oihana\arango\models\helpers\permissions;

use DI\Container;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Field;
use oihana\arango\models\Documents;

use PHPUnit\Framework\TestCase;

use tests\oihana\arango\models\traits\edges\mocks\MockEdges;

use function oihana\arango\models\helpers\permissions\edgeProjections;

/**
 * Coverage for {@see edgeProjections()} — the documents a traversal reaches, and their locks.
 */
final class EdgeProjectionsTest extends TestCase
{
    public function testEachDirectionReachesItsEnd() :void
    {
        $from = [ 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
        $to   = [ 'budget' => [ Field::REQUIRES => 'teams:read' ] ] ;

        $edges       = new MockEdges() ;
        $edges->from = new Documents( new Container() , [ AQL::FIELDS => $from ] ) ;
        $edges->to   = new Documents( new Container() , [ AQL::FIELDS => $to , AQL::SKIN_FIELDS => [ 'full' => $to ] ] ) ;

        $this->assertSame( [ $from ]             , edgeProjections( $edges , Traversal::INBOUND  ) ) ;
        $this->assertSame( [ $to , $to ]         , edgeProjections( $edges , Traversal::OUTBOUND ) ) ;
        $this->assertSame( [ $from , $to , $to ] , edgeProjections( $edges , Traversal::ANY      ) ) ;
    }

    public function testAnEndWithoutAModelGivesNone() :void
    {
        $this->assertSame( [] , edgeProjections( new MockEdges() , Traversal::ANY ) ) ;
    }
}
