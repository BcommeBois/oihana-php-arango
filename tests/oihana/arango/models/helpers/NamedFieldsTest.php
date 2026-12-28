<?php

namespace tests\oihana\arango\models\helpers;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\namedFields;

/**
 * Coverage for {@see namedFields()} — the declaration of a field asked by its name, whatever the skin that serves it.
 */
final class NamedFieldsTest extends TestCase
{
    public function testTheFirstProjectionThatHoldsTheNameWins() :void
    {
        $common = [ 'title' => Filter::DEFAULT , 'note' => null ] ;
        $full   = [ 'title' => [ Field::NAME => 'other' ] , 'wage' => [ Field::NAME => 'salary' ] ] ;

        $this->assertSame( [ 'title' => Filter::DEFAULT ]             , namedFields( [ 'title' ]            , [ $common , $full ] ) ) ;
        $this->assertSame( [ 'title' => [ Field::NAME => 'other' ] ]  , namedFields( [ 'title' ]            , [ $full , $common ] ) ) ;
        $this->assertSame( [ 'wage'  => [ Field::NAME => 'salary' ] ] , namedFields( [ 'wage' , 'unknown' ] , [ $common , $full ] ) ) ;
        $this->assertSame( [ 'note'  => null ]                        , namedFields( [ 'note' ]             , [ $full , $common ] ) ) ; // declared without any option
    }

    public function testNothingAskedOrDeclaredGivesNone() :void
    {
        $this->assertSame( [] , namedFields( []          , [ [ 'title' => [] ] ] ) ) ;
        $this->assertSame( [] , namedFields( [ 'title' ] , []                   ) ) ;
        $this->assertSame( [] , namedFields( [ 'title' ] , [ [] ]               ) ) ;
    }

    /**
     * The common sub-fields are left to the usual resolution ; without any, the first skin that declares some gives them.
     */
    public function testTheSubFieldsOfASkinServeWithoutCommonOnes() :void
    {
        $read = static fn( array $box ) :array => namedFields( [ 'box' ] , [ [ 'box' => $box ] ] )[ 'box' ] ;

        $a = [ 'a' => [] ] ;
        $b = [ 'b' => [] ] ;

        $this->assertSame( [ AQL::FIELDS => $b ] , $read( [ AQL::SKIN_FIELDS => [ 'main' => [] , 'full' => $b , 'extra' => $a ] ] ) ) ;
        $this->assertSame( [ AQL::FIELDS => $b ] , $read( [ AQL::SKIN_FIELDS => [ '*'    => [] , 'full' => $b ] ] ) ) ;

        $unchanged =
        [
            [ AQL::SKIN_FIELDS => [ '*'    => $a , 'full' => $b ] ] ,
            [ AQL::SKIN_FIELDS => [ 'full' => $b ] , AQL::FIELDS => $a ] ,
            [ AQL::SKIN_FIELDS => [ 'full' => [] ] ] , // no skin serves it
        ] ;

        foreach ( $unchanged as $box )
        {
            $this->assertSame( $box , $read( $box ) ) ;
        }
    }
}
