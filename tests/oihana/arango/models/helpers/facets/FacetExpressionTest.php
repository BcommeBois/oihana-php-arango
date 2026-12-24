<?php

namespace tests\oihana\arango\models\helpers\facets ;

use oihana\arango\exceptions\RequestValidationException ;
use oihana\arango\models\enums\Facet ;
use oihana\exceptions\ValidationException ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\arango\models\helpers\facets\facetExpression ;

/**
 * Coverage for {@see facetExpression()} — the function of a computed facet, and the declarations that cannot be read.
 */
final class FacetExpressionTest extends TestCase
{
    public function testAFacetThatReadsAnAttributeHasNone() :void
    {
        $this->assertNull( facetExpression( 'state' , [] ) ) ;
        $this->assertNull( facetExpression( 'state' , [ Facet::TYPE => Facet::EDGE ] ) ) ;
    }

    /**
     * The function is given back, not called : what it binds must be read.
     */
    public function testTheFunctionIsNotCalled() :void
    {
        $state = fn() => $this->fail( 'The function must not be called.' ) ;

        $this->assertSame( $state , facetExpression( 'state' , [ Facet::EXPRESSION => $state ] ) ) ;
        $this->assertSame( $state , facetExpression( 'state' , [ Facet::TYPE => Facet::FIELD , Facet::EXPRESSION => $state ] ) ) ;
    }

    public function testTheNameOfAFunctionIsAccepted() :void
    {
        $this->assertSame( 'trim' , facetExpression( 'state' , [ Facet::EXPRESSION => 'trim' ] ) ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function misdeclared() :array
    {
        $state = static fn() :string => '1' ;

        return
        [
            'nothing'              => [ [ Facet::EXPRESSION => null ] , 'The facet "state" is misdeclared : Facet::EXPRESSION expects a function, got null.' ] ,
            'a number'             => [ [ Facet::EXPRESSION => 12   ] , 'The facet "state" is misdeclared : Facet::EXPRESSION expects a function, got int.'  ] ,
            'an expression'        => [ [ Facet::EXPRESSION => 'doc.a == 1' ] , 'The facet "state" is misdeclared : Facet::EXPRESSION expects a function, got "doc.a == 1".' ] ,
            'another type'         => [ [ Facet::EXPRESSION => $state , Facet::TYPE => Facet::IN ] , 'The facet "state" is misdeclared : only a Facet::FIELD takes a Facet::EXPRESSION.' ] ,
            'a property beside it' => [ [ Facet::EXPRESSION => $state , Facet::PROPERTY => 'a'   ] , 'The facet "state" is misdeclared : it takes a Facet::PROPERTY or a Facet::EXPRESSION, not both.' ] ,
        ] ;
    }

    /**
     * The fault of the model, never of the request : no URL can fix it.
     *
     * @param array<string, mixed> $facet
     */
    #[DataProvider( 'misdeclared' )]
    public function testADeclarationThatCannotBeReadIsRefused( array $facet , string $message ) :void
    {
        try
        {
            facetExpression( 'state' , $facet ) ;
            $this->fail( 'A misdeclared facet must not be read.' ) ;
        }
        catch ( ValidationException $exception )
        {
            $this->assertNotInstanceOf( RequestValidationException::class , $exception ) ;
            $this->assertSame( $message , $exception->getMessage() ) ;
        }
    }
}
