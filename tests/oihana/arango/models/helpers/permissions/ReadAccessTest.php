<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\enums\ReadAccess;

use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\readAccess;

/**
 * Coverage for {@see readAccess()} — what the projections give of a stored path.
 */
final class ReadAccessTest extends TestCase
{
    private const array DENIED = [ Arango::AUTHORIZER => 'is_array' ] ;

    private const array LOCK = [ Field::REQUIRES => 'staff:private' ] ;

    private function access( string $path , array $fields , bool $whole = true ) :string
    {
        return readAccess( explode( '.' , $path ) , [ $fields ] , self::DENIED , $whole ) ;
    }

    public function testAFieldIsFoundByTheAttributeItReads() :void
    {
        $fields = [ 'wage' => [ Field::NAME => 'salary' , ...self::LOCK ] , 'name' => [] ] ;

        $this->assertSame( ReadAccess::REFUSED , $this->access( 'salary' , $fields ) ) ;
        $this->assertSame( ReadAccess::REFUSED , $this->access( 'wage'   , $fields ) ) ;
        $this->assertSame( ReadAccess::SERVED  , $this->access( 'name'   , $fields ) ) ;
        $this->assertSame( ReadAccess::NONE    , $this->access( 'code'   , $fields ) ) ;
    }

    public function testALockWinsOverAnOpenName() :void
    {
        $fields = [ 'salary' => [] , 'wage' => [ Field::NAME => 'salary' , ...self::LOCK ] ] ;

        $this->assertSame( ReadAccess::REFUSED , $this->access( 'salary' , $fields ) ) ;
        $this->assertSame( ReadAccess::REFUSED , readAccess( [ 'salary' ] , [ [ 'salary' => [] ] , [ 'salary' => self::LOCK ] ] , self::DENIED ) ) ;
    }

    public function testADottedNameReadsInsideAnObject() :void
    {
        $fields = [ 'city' => [ Field::NAME => 'address.city' , ...self::LOCK ] ] ;

        $this->assertSame( ReadAccess::REFUSED , $this->access( 'address.city' , $fields ) ) ;
        $this->assertSame( ReadAccess::NONE    , $this->access( 'address.zip'  , $fields ) ) ;
        $this->assertSame( ReadAccess::REFUSED , $this->access( 'address'      , $fields ) ) ;
        $this->assertSame( ReadAccess::NONE    , $this->access( 'address'      , $fields , false ) ) ;
    }

    public function testTheParentsAndTheContentCount() :void
    {
        $object = [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'zip' => [] , 'town' => [ Field::NAME => 'city' , ...self::LOCK ] ] ] ;

        $this->assertSame( ReadAccess::REFUSED , $this->access( 'address.city' , [ 'address' => $object ] ) ) ;
        $this->assertSame( ReadAccess::SERVED  , $this->access( 'address.zip'  , [ 'address' => $object ] ) ) ;
        $this->assertSame( ReadAccess::REFUSED , $this->access( 'address'      , [ 'address' => $object ] ) ) ;
        $this->assertSame( ReadAccess::SERVED  , $this->access( 'address'      , [ 'address' => $object ] , false ) ) ;
        $this->assertSame( ReadAccess::REFUSED , $this->access( 'address.zip'  , [ 'address' => [ ...$object , ...self::LOCK ] ] ) ) ;
        $this->assertSame( ReadAccess::REFUSED , $this->access( 'address.city' , [ 'address' => [ AQL::SKIN_FIELDS => [ 'full' => [ 'city' => self::LOCK ] ] ] ] ) ) ;
    }

    public function testARelationStoresAReferenceAndNotWhatItHolds() :void
    {
        $join = [ Field::FILTER => Filter::JOIN , Field::FIELDS => [ 'salary' => self::LOCK ] ] ;

        $this->assertSame( ReadAccess::SERVED  , $this->access( 'boss' , [ 'boss' => $join ] ) ) ;
        $this->assertSame( ReadAccess::REFUSED , $this->access( 'boss' , [ 'boss' => [ ...$join , ...self::LOCK ] ] ) ) ;
    }

    public function testTheKeyAndTheRevisionAreReadUnderTheirPublicName() :void
    {
        $this->assertSame( ReadAccess::REFUSED , $this->access( '_key' , [ 'id'  => [ Field::FILTER => Filter::ID       , ...self::LOCK ] ] ) ) ;
        $this->assertSame( ReadAccess::REFUSED , $this->access( '_rev' , [ 'rev' => [ Field::FILTER => Filter::REVISION , ...self::LOCK ] ] ) ) ;
    }

    public function testAFieldDeclaredWithoutOptionsIsServed() :void
    {
        $this->assertSame( ReadAccess::SERVED , $this->access( 'name' , [ 'name' ] ) ) ;
        $this->assertSame( ReadAccess::SERVED , $this->access( 'name' , [ 'name' => true ] ) ) ;
    }

    public function testAWrapperReadsTheDocumentThatHoldsIt() :void
    {
        $wrap = [ Field::FILTER => Filter::WRAP , Field::FIELDS => [ 'name' => [] , 'salary' => self::LOCK , 'code' => [] , 'city' => [ Field::NAME => 'address.city' ] ] ] ;

        $this->assertSame( ReadAccess::REFUSED , $this->access( 'salary' , [ 'private' => $wrap ] ) ) ;
        $this->assertSame( ReadAccess::SERVED  , $this->access( 'code'   , [ 'private' => $wrap ] ) ) ;

        // The lock of the wrapper covers what is served nowhere else.
        $fields = [ 'name' => [] , 'private' => [ ...$wrap , ...self::LOCK ] ] ;

        $this->assertSame( ReadAccess::HELD   , $this->access( 'code'         , $fields ) ) ;
        $this->assertSame( ReadAccess::HELD   , $this->access( 'address.city' , $fields ) ) ;
        $this->assertSame( ReadAccess::HELD   , $this->access( 'address'      , $fields ) ) ;
        $this->assertSame( ReadAccess::SERVED , $this->access( 'name'         , $fields ) ) ;
        $this->assertSame( ReadAccess::NONE   , $this->access( 'other'        , $fields ) ) ;
    }

    public function testNothingIsRefusedWithTheRight() :void
    {
        $granted = [ Arango::AUTHORIZER => static fn( string $subject ) :bool => $subject === 'staff:private' ] ;

        $this->assertSame( ReadAccess::SERVED , readAccess( [ 'salary' ] , [ [ 'wage' => [ Field::NAME => 'salary' , ...self::LOCK ] ] ] , $granted , true ) ) ;
    }
}
