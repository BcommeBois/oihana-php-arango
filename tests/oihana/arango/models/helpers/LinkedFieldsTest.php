<?php

namespace tests\oihana\arango\models\helpers;

use DI\Container;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\models\Documents;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\linkedFields;

/**
 * Coverage for {@see linkedFields()} — the fields a relation serves, and when it serves the whole document.
 */
final class LinkedFieldsTest extends TestCase
{
    private const array DENY = [ Arango::AUTHORIZER => [ self::class , 'refuse' ] ] ;

    public static function refuse() :bool
    {
        return false ;
    }

    private function staff( ?array $fields ) :Documents
    {
        return new Documents( new Container() , [ AQL::FIELDS => $fields ] ) ;
    }

    public function testTheDeclaredFieldsComeFirstThenThoseOfTheModel() :void
    {
        $staff = $this->staff( [ 'name' => [] , 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ) ;
        $keys  = fn( array $definition , ?string $skin = null ) :array => array_keys( linkedFields( $definition , $staff , $skin , 'lead' , self::DENY ) ) ;

        $this->assertSame( [ 'name' ]  , $keys( [] ) ) ;
        $this->assertSame( [ 'label' ] , $keys( [ AQL::FIELDS => [ 'label' => [] , 'salary' => [] ] ] ) ) ;
        $this->assertSame( [ 'first' ] , $keys( [ AQL::FIELDS => [ 'label' => [] ] , AQL::SKIN_FIELDS => [ 'full' => [ 'first' => [] ] ] ] , 'full' ) ) ;
    }

    public function testAListThePermissionsEmptyIsNotTheWholeDocument() :void
    {
        $locked = $this->staff( [ 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ) ;

        $this->assertSame( [] , linkedFields( []                                    , $locked , init : self::DENY ) ) ;
        $this->assertSame( [] , linkedFields( [ AQL::FIELDS => [ 'salary' => [] ] ] , $locked , init : self::DENY ) ) ;
    }

    public function testAnEmptyListIsTheWholeDocumentUnlessItHoldsALockedField() :void
    {
        $locked = $this->staff( [ 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ) ;
        $empty  = [ AQL::FIELDS => [] ] ;

        $this->assertSame( [] , linkedFields( $empty , $locked , init : self::DENY ) ) ;
        $this->assertNull(      linkedFields( $empty , $locked ) ) ;
        $this->assertNull(      linkedFields( $empty , $this->staff( [ 'name' => [] ] ) , init : self::DENY ) ) ;
        $this->assertNull(      linkedFields( []     , $this->staff( null )             , init : self::DENY ) ) ;
    }
}
