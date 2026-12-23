<?php

namespace tests\oihana\arango\models\traits\aql ;

use DI\Container ;

use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Field ;
use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\Facet ;
use oihana\enums\Boolean ;
use oihana\exceptions\BindException ;
use oihana\exceptions\ValidationException ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

/**
 * A facet that cannot be read is refused : it used to be dropped, and the whole list came back in `200`.
 *
 * An empty facet still chooses nothing, and a locked one still answers nothing.
 */
final class FacetRefusalTest extends TestCase
{
    private const string AUTHORS = 'authors.model' ;

    private function stub() :FacetTraitStub
    {
        $container = new Container() ;
        $container->set( self::AUTHORS , new Documents( $container ,
        [
            AQL::COLLECTION => 'authors' ,
            AQL::LAZY       => false ,
            AQL::FIELDS     => [ 'name' => true , 'rank' => [ Field::REQUIRES => 'authors:rank' ] ] ,
        ]) ) ;

        $stub = new FacetTraitStub() ;

        $stub->container = $container ;
        $stub->fields    = [ 'parts' => [ Field::FIELDS => [ 'name' => true , 'cost' => [ Field::REQUIRES => 'parts:cost' ] ] ] ] ;
        $stub->facets    =
        [
            'price'    => [ Facet::TYPE => Facet::FIELD ] ,
            'tags'     => [ Facet::TYPE => Facet::IN ] ,
            'place'    => [ Facet::TYPE => Facet::EDGE           , AQL::EDGE => 'places_edges' ] ,
            'reviews'  => [ Facet::TYPE => Facet::EDGE_AGGREGATE , AQL::EDGE => 'reviews_edges' , AQL::FIELDS => 'score' ] ,
            'author'   => [ Facet::TYPE => Facet::JOIN_COMPLEX   , AQL::COLLECTION => 'authors' , AQL::MODEL => self::AUTHORS , AQL::FIELDS => [ 'name' , 'rank' ] ] ,
            'numbers'  => [ Facet::TYPE => Facet::EDGE_COMPLEX   , AQL::EDGE => 'numbers_edges' , AQL::FIELDS => 'value,kind' ] ,
            'parts'    => [ Facet::TYPE => Facet::ARRAY_COMPLEX  , AQL::FIELDS => [ 'name' , 'cost' ] ] ,
            'closed'   => [ Facet::TYPE => Facet::ARRAY_COMPLEX  ] ,
            'range'    => [ Facet::TYPE => Facet::FIELD , Facet::OP => 'between' ] ,
            'badOp'    => [ Facet::TYPE => Facet::FIELD , Facet::OP => 'bogus' ] ,
            'badAgg'   => [ Facet::TYPE => Facet::EDGE_AGGREGATE , AQL::EDGE => 'numbers_edges' , Facet::AGG => 'bogus' ] ,
            'badList'  => [ Facet::TYPE => Facet::IN , Facet::OP => 'bogus' ] ,
            'bad name' => [ Facet::TYPE => Facet::FIELD ] ,
        ] ;

        return $stub ;
    }

    private function prepare( mixed $facets , array &$binds = [] , array $init = [] ) :?string
    {
        return $this->stub()->callPrepareFacets( [ Arango::FACETS => $facets , ...$init ] , $binds ) ;
    }

    // ---------------------------------------------------------------- refused

    /**
     * @return array<string, array{array<array-key, mixed>, string}>
     */
    public static function refused() :array
    {
        $noValue = 'cannot be read : a value is expected — {"op":…,"val":…}.' ;

        return
        [
            'an unknown facet'                     => [ [ 'tagg' => 'x' ] , 'The facet "tagg" is not declared.' ] ,
            'an unknown facet with an empty value' => [ [ 'tagg' => '' ]  , 'The facet "tagg" is not declared.' ] ,
            'a list of facets'                     => [ [ 'price' ]       , 'Facets are given by name' ] ,

            'an unknown operator, field'     => [ [ 'price'   => [ 'op' => 'bogus' , 'val' => 1 ] ] , 'The facet "price" does not support the operator "bogus"' ] ,
            'an unknown operator, list'      => [ [ 'tags'    => [ 'op' => 'eq'    , 'val' => 1 ] ] , 'The facet "tags" does not support the operator "eq"' ] ,
            'an unknown operator, edge'      => [ [ 'place'   => [ 'op' => 'bogus' , 'val' => 1 ] ] , 'The facet "place" does not support the operator "bogus"' ] ,
            'an unknown operator, aggregate' => [ [ 'reviews' => [ 'op' => 'bogus' , 'val' => 1 ] ] , 'The facet "reviews" does not support the operator "bogus"' ] ,
            'an operator that is a list'     => [ [ 'price'   => [ 'op' => [ 'eq' ] , 'val' => 1 ] ] , 'The facet "price" does not support the operator "array"' ] ,

            'no value, field'     => [ [ 'price'   => [ 'op' => 'eq' ] ]     , 'The facet "price" ' . $noValue ] ,
            'no value, list'      => [ [ 'tags'    => [ 'op' => 'all.in' ] ] , 'The facet "tags" ' . $noValue ] ,
            'no value, edge'      => [ [ 'place'   => [ 'value' => 1 ] ]     , 'The facet "place" ' . $noValue ] ,
            'no value, aggregate' => [ [ 'reviews' => [ 'agg' => 'avg' ] ]   , 'The facet "reviews" ' . $noValue ] ,

            'a value for a range' => [ [ 'range' => 5 ] , 'The facet "range" cannot be read : a range is expected' ] ,

            'an unknown aggregator'        => [ [ 'reviews' => [ 'agg' => 'bogus' , 'val' => 1 ] ] , "Unsupported facet aggregator 'bogus'." ] ,
            'an aggregator that is a list' => [ [ 'reviews' => [ 'agg' => [ 'avg' ] , 'val' => 1 ] ] , "Unsupported facet aggregator 'array'." ] ,
            'a list as a threshold'        => [ [ 'reviews' => [ 1 , 2 ] ]                         , 'The facet "reviews" cannot be read : a single value is expected' ] ,

            'an unknown alt function' => [ [ 'price'   => [ 'val' => 1 , 'alt' => 'bogus' ] ] , 'The alt function "bogus" is not supported.' ] ,

            'a text for an object, join'    => [ [ 'author'  => 'ada' ]   , 'The facet "author" cannot be read : an object of sub-fields is expected' ] ,
            'a list for an object, edge'    => [ [ 'numbers' => [ 'x' ] ] , 'The facet "numbers" cannot be read : an object of sub-fields is expected' ] ,
            'a number for an object, array' => [ [ 'parts'   => 5 ]       , 'The facet "parts" cannot be read : an object of sub-fields is expected' ] ,

            'an undeclared sub-field, join'      => [ [ 'author'  => [ 'salary' => 5 ] ]                , 'The facet "author" does not accept the sub-field "salary".' ] ,
            'an undeclared sub-field, edge'      => [ [ 'numbers' => [ 'owner' => 5 ] ]                 , 'The facet "numbers" does not accept the sub-field "owner".' ] ,
            'an undeclared sub-field, array'     => [ [ 'parts'   => [ 'supplier' => 5 ] ]              , 'The facet "parts" does not accept the sub-field "supplier".' ] ,
            'an undeclared sub-field, no value'  => [ [ 'parts'   => [ 'supplier' => [] ] ]             , 'The facet "parts" does not accept the sub-field "supplier".' ] ,
            'a facet that declares no sub-field' => [ [ 'closed'  => [ 'name' => 'x' ] ]                , 'The facet "closed" does not accept the sub-field "name".' ] ,
            'an object for a sub-field'          => [ [ 'parts'   => [ 'name' => [ 'op' => 'like' ] ] ] , 'The facet "parts" cannot be read : the sub-field "name" takes a value or a list of values.' ] ,
        ] ;
    }

    /**
     * @param array<array-key, mixed> $facets
     */
    #[DataProvider( 'refused' )]
    public function testIsRefused( array $facets , string $message ) :void
    {
        $this->expectException( RequestValidationException::class ) ;
        $this->expectExceptionMessage( $message ) ;

        $this->prepare( $facets ) ;
    }

    public function testAModelWithoutFacetsRefusesThem() :void
    {
        $stub = $this->stub() ;
        $stub->facets = null ;

        $this->expectException( RequestValidationException::class ) ;

        $stub->callPrepareFacets( [ Arango::FACETS => [ 'price' => 1 ] ] ) ;
    }

    // ---------------------------------------------------------------- a fault of the declaration

    /**
     * @return array<string, array{string, mixed}>
     */
    public static function badDeclarations() :array
    {
        return
        [
            'an unknown declared operator'         => [ 'badOp'    , 'x'                         ] ,
            'the same, a blank one in the request' => [ 'badList'  , [ 'op' => '' , 'val' => 1 ] ] ,
            'an unknown declared aggregator'       => [ 'badAgg'   , 1                           ] ,
            'a name that cannot be bound'          => [ 'bad name' , 'x'                         ] ,
        ] ;
    }

    #[DataProvider( 'badDeclarations' )]
    public function testAFaultOfTheDeclarationIsRaisedAndIsNotABadRequest( string $facet , mixed $value ) :void
    {
        try
        {
            $this->prepare( [ $facet => $value ] ) ;
            $this->fail( 'A fault of the declaration must be raised.' ) ;
        }
        catch ( ValidationException | BindException $error )
        {
            $this->assertNotInstanceOf( RequestValidationException::class , $error ) ;
        }
    }

    // ---------------------------------------------------------------- nothing chosen

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function empties() :array
    {
        return
        [
            'no facet'                       => [ [] ] ,
            'field, an empty list'           => [ [ 'price'   => [] ] ] ,
            'field, between without a bound' => [ [ 'price'   => [ 'op' => 'between' , 'min' => null ] ] ] ,
            'list, an empty text'            => [ [ 'tags'    => '' ] ] ,
            'list, an empty list'            => [ [ 'tags'    => [] ] ] ,
            'list, null'                     => [ [ 'tags'    => null ] ] ,
            'edge, an empty list'            => [ [ 'place'   => [] ] ] ,
            'aggregate, an empty text'       => [ [ 'reviews' => '' ] ] ,
            'aggregate, an empty list'       => [ [ 'reviews' => [] ] ] ,
            'complex, an empty object'       => [ [ 'author'  => [] ] ] ,
            'complex, an empty text'         => [ [ 'numbers' => '' ] ] ,
            'complex, null'                  => [ [ 'parts'   => null ] ] ,
            'complex, an empty sub-field'    => [ [ 'parts'   => [ 'name' => [] ] ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $facets
     */
    #[DataProvider( 'empties' )]
    public function testAnEmptyFacetChoosesNothing( array $facets ) :void
    {
        $binds = [] ;

        $this->assertEmpty( $this->prepare( $facets , $binds ) ) ;
        $this->assertSame( [] , $binds ) ;
    }

    // ---------------------------------------------------------------- a locked sub-field

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function lockedSubFields() :array
    {
        return
        [
            'the model of the linked document'    => [ 'author' , 'rank' , 'authors:rank' ] ,
            'the fields of the model, for a list' => [ 'parts'  , 'cost' , 'parts:cost'   ] ,
        ] ;
    }

    #[DataProvider( 'lockedSubFields' )]
    public function testALockedSubFieldAnswersNothing( string $facet , string $field , string $subject ) :void
    {
        $binds  = [] ;
        $locked = $this->prepare( [ $facet => [ 'name' => 'x' , $field => 5 ] ] , $binds , [ Arango::AUTHORIZER => static fn() :bool => false ] ) ;

        $this->assertStringContainsString( ' && ' . Boolean::FALSE , (string) $locked ) ;
        $this->assertStringNotContainsString( $field . ' ==' , (string) $locked ) ;
        $this->assertSame( [ $facet . '_name' => 'x' ] , $binds , 'The hidden value reaches neither the query nor its binds.' ) ;

        $granted = $this->prepare( [ $facet => [ $field => 5 ] ] , $binds , [ Arango::AUTHORIZER => static fn( string $asked ) :bool => $asked === $subject ] ) ;

        $this->assertStringContainsString( "doc_$facet.$field == " , (string) $granted ) ;
    }

    // ---------------------------------------------------------------- wanted and excluded values

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function mixedValues() :array
    {
        return
        [
            'field'                      => [ [ 'price'   => 'a,b,-c' ]                           , '((doc.price =~ @price_0 || doc.price =~ @price_1) && doc.price !~ @price_2)' ] ,
            'field, excluded first'      => [ [ 'price'   => '-c,a,b' ]                           , '((doc.price =~ @price_1 || doc.price =~ @price_2) && doc.price !~ @price_0)' ] ,
            'complex'                    => [ [ 'numbers' => [ 'kind' => [ 'a' , 'b' , '-c' ] ] ] , '((doc_numbers.kind == @numbers_kind0 || doc_numbers.kind == @numbers_kind1) && doc_numbers.kind != @numbers_kind2)' ] ,
            'array'                      => [ [ 'parts'   => [ 'name' => [ '-c' , 'a' ] ] ]       , '(doc_parts.name == @parts_name1 && doc_parts.name != @parts_name0)' ] ,
            'array, the list is a group' => [ [ 'parts'   => [ 'name' => [ 'a' , 'b' ]            , 'cost' => 5 ] ] , '(doc_parts.name == @parts_name0 || doc_parts.name == @parts_name1) && doc_parts.cost == @parts_cost' ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $facets
     */
    #[DataProvider( 'mixedValues' )]
    public function testOneOfTheWantedValuesAndNoneOfTheExcludedOnes( array $facets , string $expected ) :void
    {
        $this->assertStringContainsString( $expected , (string) $this->prepare( $facets ) ) ;
    }

    // ---------------------------------------------------------------- small neighbours

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function blankOperators() :array
    {
        return
        [
            'field'     => [ [ 'price'   => [ 'op' => '' , 'val' => 1 ] ] , 'doc.price =~ @price_0' ] ,
            'list'      => [ [ 'tags'    => [ 'op' => '' , 'val' => 1 ] ] , ' ANY IN doc.tags'      ] ,
            'aggregate' => [ [ 'reviews' => [ 'op' => '' , 'val' => 1 ] ] , ' >= @reviews_0'        ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $facets
     */
    #[DataProvider( 'blankOperators' )]
    public function testABlankOperatorKeepsTheDeclaredOne( array $facets , string $expected ) :void
    {
        $this->assertStringContainsString( $expected , (string) $this->prepare( $facets ) ) ;
    }

    public function testAListFacetReadsALoneNumber() :void
    {
        $binds = [] ;

        $this->assertSame( 'TO_ARRAY([@tags_0]) ANY IN doc.tags' , $this->prepare( [ 'tags' => 9 ] , $binds ) ) ;
        $this->assertSame( [ 'tags_0' => 9 ] , $binds ) ;
    }

    public function testAnArrayFacetLeavesOutADocumentWithoutTheList() :void
    {
        $this->assertStringContainsString( 'FOR doc_parts IN (IS_ARRAY(doc.parts) ? doc.parts : [])' , (string) $this->prepare( [ 'parts' => [ 'name' => 'x' ] ] ) ) ;
    }

    public function testBetweenReadsTheAltOfTheRequest() :void
    {
        $binds  = [] ;
        $result = (string) $this->prepare( [ 'price' => [ 'op' => 'between' , 'min' => 1 , 'alt' => 'rnd' ] ] , $binds ) ;

        $this->assertSame( 'ROUND(doc.price) >= @price_min' , $result ) ;
    }

    /**
     * `a.b` and `a_b` ask for the same bind name : the second one draws another.
     */
    public function testTwoSubFieldsNeverShareABind() :void
    {
        $stub = $this->stub() ;
        $stub->facets[ 'parts' ][ AQL::FIELDS ] = 'a.b,a_b' ;

        $binds  = [] ;
        $result = (string) $stub->callPrepareFacets( [ Arango::FACETS => [ 'parts' => [ 'a.b' => 'x' , 'a_b' => 'y' ] ] ] , $binds ) ;

        $this->assertSame( [ 'x' , 'y' ] , array_values( $binds ) ) ;
        $this->assertStringContainsString( 'doc_parts.a.b == @parts_a_b && doc_parts.a_b == @' , $result ) ;
    }
}
