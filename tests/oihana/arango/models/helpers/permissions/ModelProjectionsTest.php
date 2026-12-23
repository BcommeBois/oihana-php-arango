<?php

namespace tests\oihana\arango\models\helpers\permissions;

use DI\Container;
use oihana\arango\db\enums\AQL;
use oihana\arango\models\Documents;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\modelProjections;

/**
 * Coverage for {@see modelProjections()} — the fields of a model, and those of each skin.
 */
final class ModelProjectionsTest extends TestCase
{
    public function testGivesTheFieldsAndEachSkin() :void
    {
        $model = new Documents( new Container() ,
        [
            AQL::COLLECTION  => 'books' ,
            AQL::LAZY        => false ,
            AQL::FIELDS      => [ 'name' => [] ] ,
            AQL::SKIN_FIELDS => [ 'full' => [ 'price' => [] ] ] ,
        ]) ;

        $this->assertSame( [ [ 'name' => [] ] , [ 'price' => [] ] ] , modelProjections( $model ) ) ;
    }

    public function testNothingToProjectGivesNone() :void
    {
        $this->assertSame( [] , modelProjections( null ) ) ;
        $this->assertSame( [] , modelProjections( new Container() ) ) ;
    }
}
