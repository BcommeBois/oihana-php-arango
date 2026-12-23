<?php

namespace tests\oihana\arango\models\helpers\permissions;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\permissions\authorizeServedFields;

/**
 * Coverage for {@see authorizeServedFields()} — what a relation may serve of a model that locks some of its fields.
 *
 * The whole path, down to the answer, is covered by {@see \tests\oihana\arango\integration\LockedLinkedServingIntegrationTest}.
 */
final class AuthorizeServedFieldsTest extends TestCase
{
    private const array LOCK = [ Field::REQUIRES => 'staff:private' ] ;

    /**
     * @return array<int,array<string,mixed>>
     */
    private static function projections() :array
    {
        return
        [
            [ 'name' => [] , 'address' => [] ] ,
            [
                'key'     => [ Field::FILTER => Filter::ID , ...self::LOCK ] ,
                'kind'    => [ Field::NAME => 'additionalType' , ...self::LOCK ] ,
                'salary'  => self::LOCK ,
                'address' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'zip' => [] , 'city' => self::LOCK ] ] ,
                'friends' => [ Field::FILTER => Filter::MAP      , Field::FIELDS => [ 'id'  => [] , 'code' => self::LOCK ] ] ,
            ] ,
        ] ;
    }

    /**
     * @return iterable<string,array{0:array<string,mixed>}>
     */
    public static function refused() :iterable
    {
        $when = [ 'salary' , 'ge' , 4000 ] ;

        yield 'the field'                        => [ [] , 'salary' ] ;
        yield 'another name'                     => [ [ Field::NAME => 'salary' ] ] ;
        yield 'a path'                           => [ [ Field::NAME => 'address.city' ] ] ;
        yield 'an object as a whole'             => [ [ Field::NAME => 'address' ] ] ;
        yield 'an object without sub-fields'     => [ [ Field::NAME => 'address' , Field::FILTER => Filter::DOCUMENT ] ] ;
        yield 'an object, its locked part only'  => [ [ Field::NAME => 'address' , Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'city' => [] ] ] ] ;
        yield 'a list, its locked part only'     => [ [ Field::NAME => 'friends' , Field::FILTER => Filter::MAP , Field::FIELDS => [ 'code' => [] ] ] ] ;
        yield 'a wrapped field'                  => [ [ Field::FILTER => Filter::WRAP , Field::FIELDS => [ 'salary' => [] ] ] ] ;
        yield 'the wrapped document'             => [ [ Field::FILTER => Filter::WRAP , Field::RAW => true ] ] ;
        yield 'a wrapped object'                 => [ [ Field::NAME => 'address' , Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'all' => [ Field::FILTER => Filter::WRAP , Field::RAW => true ] ] ] ] ;
        yield 'the key'                          => [ [ Field::FILTER => Filter::ID  ] ] ;
        yield 'an address built on the key'      => [ [ Field::FILTER => Filter::URL ] ] ;
        yield 'an address routed by the field'   => [ [ Field::FILTER => Filter::URL , Field::NAME => 'name' , Field::PATHS => [ 'a' => '/a' ] ] ] ;
        yield 'a condition'                      => [ [ Field::NAME => 'name' , Field::WHEN => $when ] ] ;
        yield 'the other branch of a condition'  => [ [ Field::NAME => 'name' , Field::WHEN => 'name' , Field::ELSE => [ Field::PROPERTY => 'salary' ] ] ] ;
        yield 'a condition on the elements'      => [ [ Field::NAME => 'friends' , Field::FILTER => Filter::MAP , Field::FIELDS => [ 'id' => [] ] , Field::WHERE => [ 'code' , 'eq' , 'x' ] ] ] ;
        yield 'what a join falls back on'        => [ [ Field::NAME => 'friends' , Field::FILTER => Filter::JOINS , Field::ELSE => [ Field::PROPERTY => 'code' ] ] ] ;
    }

    #[DataProvider( 'refused' )]
    public function testAFieldThatReadsALockedOneIsLeftOut( array $definition , string $key = 'served' ) :void
    {
        $fields = [ $key => $definition , 'name' => [] ] ;

        $this->assertSame( [ 'name' => [] ] , authorizeServedFields( $fields , self::projections() , [ Arango::AUTHORIZER => static fn() :bool => false ] ) ) ;
        $this->assertSame( $fields          , authorizeServedFields( $fields , self::projections() , [ Arango::AUTHORIZER => static fn() :bool => true  ] ) ) ;
        $this->assertSame( $fields          , authorizeServedFields( $fields , self::projections() ) ) ;
    }

    public function testWhatServesNoLockedValueIsKept() :void
    {
        $fields =
        [
            'unknown' => [] ,
            'zip'     => [ Field::NAME => 'address.zip' ] ,
            'size'    => [ Field::NAME => 'friends' , Field::FILTER => Filter::ARRAY_COUNT ] ,
            'people'  => [ Field::NAME => 'friends' , Field::FILTER => Filter::JOINS , Field::ELSE => [ Field::PROPERTY => 'id' ] ] ,
            'since'   => [ Field::SCOPE => AQL::EDGE , Field::WHEN => [ 'salary' , 'ge' , 4000 ] ] , // compared on the edge
            'salary'  => [ Field::SELF_REQUIRES => 'staff:self' ] ,
        ] ;

        $this->assertSame( $fields , authorizeServedFields( $fields , self::projections() , [ Arango::AUTHORIZER => static fn( string $subject ) :bool => $subject === 'staff:self' ] ) ) ;
    }

    public function testAnObjectOnlyLosesItsLockedSubFields() :void
    {
        $served = static fn( array $sub ) :array => [ 'address' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => $sub ] ] ;

        $this->assertSame
        (
            $served( [ 'zip' => [] ] ) ,
            authorizeServedFields( $served( [ 'zip' => [] , 'city' => [] ] ) , self::projections() , [ Arango::AUTHORIZER => static fn() :bool => false ] ) ,
        ) ;
    }
}
