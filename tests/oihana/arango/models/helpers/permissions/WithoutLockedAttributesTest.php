<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;

use org\schema\Thing;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\withoutLockedAttributes;

/**
 * Coverage for {@see withoutLockedAttributes()} — a stored document loses what the caller may not read, and nothing else.
 */
final class WithoutLockedAttributesTest extends TestCase
{
    private const array DENIED = [ Arango::AUTHORIZER => 'is_array' ] ;

    public function testLeavesOutTheLockedAttributes() :void
    {
        $document    = (object) [ '_key' => '1' , 'name' => 'Ada' , 'salary' => 10 , 'address' => [ 'zip' => '1' , 'city' => 'A' ] , 'other' => 1 ] ;
        $projections =
        [
            [ 'name' => [] , 'wage' => [ Field::NAME => 'salary' , Field::REQUIRES => 'hr:read' ] ] ,
            [ 'address' => [ Field::FIELDS => [ 'zip' => [] , 'city' => [ Field::REQUIRES => 'geo:read' ] ] ] ] , // another skin
        ] ;

        $this->assertSame( [ '_key' => '1' , 'name' => 'Ada' , 'other' => 1 ] , (array) withoutLockedAttributes( $document , $projections , self::DENIED ) ) ;
        $this->assertSame( 10 , $document->salary , 'the given document must not change' ) ;
    }

    public function testKeepsTheClassOfTheDocument() :void
    {
        $thing = new Thing( [ 'name' => 'Ada' , 'url' => '/ada' ] ) ;

        $served = withoutLockedAttributes( $thing , [ [ 'url' => [ Field::REQUIRES => 'url:read' ] ] ] , self::DENIED ) ;

        $this->assertInstanceOf( Thing::class , $served ) ;
        $this->assertArrayNotHasKey( 'url' , $served->jsonSerialize() ) ;
        $this->assertSame( 'Ada' , $served->jsonSerialize()[ 'name' ] ?? null ) ;
    }

    public function testAnswersTheDocumentItselfWhenNothingIsLocked() :void
    {
        $document = (object) [ 'name' => 'Ada' , 'salary' => 10 ] ;
        $locked   = [ [ 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ] ;

        $this->assertSame( $document , withoutLockedAttributes( $document , $locked ) ) ; // no authorizer
        $this->assertSame( $document , withoutLockedAttributes( $document , $locked , [ Arango::AUTHORIZER => static fn() :bool => true ] ) ) ;
        $this->assertSame( $document , withoutLockedAttributes( $document , [] , self::DENIED ) ) ;
    }
}
