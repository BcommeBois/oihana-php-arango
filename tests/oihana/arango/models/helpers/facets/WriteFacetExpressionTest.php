<?php

namespace tests\oihana\arango\models\helpers\facets ;

use oihana\arango\exceptions\RequestValidationException ;
use oihana\exceptions\ValidationException ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\arango\db\binds\aqlBind ;
use function oihana\arango\models\helpers\facets\writeFacetExpression ;

/**
 * Coverage for {@see writeFacetExpression()} — the value of a computed facet, as a condition or a group reads it.
 */
final class WriteFacetExpressionTest extends TestCase
{
    public function testTheFunctionBindsAndReadsTheDocument() :void
    {
        $binds = [ 'kept' => 1 ] ;
        $state = fn( array &$binds , string $docRef ) :string => $docRef . '.shelf IN ' . aqlBind( [ 'a' ] , $binds , 'shelves' ) . ' ? "on" : "off"' ;

        $this->assertSame( '(item.shelf IN @shelves ? "on" : "off")' , writeFacetExpression( 'state' , $state , $binds , 'item' ) ) ;
        $this->assertSame( [ 'kept' => 1 , 'shelves' => [ 'a' ] ] , $binds ) ;
    }

    public function testAnExpressionThatStartsAndEndsWithAParenthesisIsStillWrapped() :void
    {
        $binds = [] ;

        $this->assertSame( '((doc.a) || (doc.b))' , writeFacetExpression( 'state' , fn() => '(doc.a) || (doc.b)' , $binds , 'doc' ) ) ;
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function nothing() :array
    {
        return [ 'null' => [ null ] , 'empty' => [ '' ] , 'blank' => [ '  ' ] , 'a list' => [ [ 'doc.a' ] ] ] ;
    }

    #[DataProvider( 'nothing' )]
    public function testAFunctionThatGivesNoTextIsRefused( mixed $value ) :void
    {
        $binds = [] ;

        try
        {
            writeFacetExpression( 'state' , fn() => $value , $binds , 'doc' ) ;
            $this->fail( 'A facet without an expression must not be written.' ) ;
        }
        catch ( ValidationException $exception )
        {
            $this->assertNotInstanceOf( RequestValidationException::class , $exception ) ;
            $this->assertSame( 'The facet "state" is misdeclared : its Facet::EXPRESSION gives no AQL expression.' , $exception->getMessage() ) ;
        }
    }
}
