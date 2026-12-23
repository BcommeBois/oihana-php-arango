<?php

namespace tests\oihana\arango\models\helpers\facets ;

use oihana\arango\exceptions\RequestValidationException ;
use oihana\exceptions\ValidationException ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\arango\models\helpers\facets\assertFacetOperator ;

/**
 * Coverage for {@see assertFacetOperator()} — an unknown operator is refused, and the refusal reaches whoever wrote it.
 */
final class AssertFacetOperatorTest extends TestCase
{
    public function testASupportedOperatorPasses() :void
    {
        $this->expectNotToPerformAssertions() ;

        assertFacetOperator( 'price' , 'ge' , [ 'eq' , 'ge' ] , true ) ;
    }

    public function testAnUnknownOperatorOfTheRequestIsABadRequest() :void
    {
        $this->expectException( RequestValidationException::class ) ;
        $this->expectExceptionMessage( 'The facet "price" does not support the operator "bogus". Supported here: eq, ge.' ) ;

        assertFacetOperator( 'price' , 'bogus' , [ 'eq' , 'ge' ] , true ) ;
    }

    public function testAnUnknownOperatorOfTheDeclarationIsNotABadRequest() :void
    {
        try
        {
            assertFacetOperator( 'price' , 'bogus' , [ 'eq' ] , false ) ;
            $this->fail( 'An unknown operator must be refused.' ) ;
        }
        catch ( ValidationException $error )
        {
            $this->assertNotInstanceOf( RequestValidationException::class , $error ) ;
        }
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function notTexts() :array
    {
        return
        [
            'a list'   => [ [ 'eq' ] , 'array' ] ,
            'a number' => [ 1        , 'int'   ] ,
        ] ;
    }

    #[DataProvider( 'notTexts' )]
    public function testAnOperatorThatIsNotATextIsRefused( mixed $operator , string $type ) :void
    {
        $this->expectException( RequestValidationException::class ) ;
        $this->expectExceptionMessage( 'does not support the operator "' . $type . '"' ) ;

        assertFacetOperator( 'price' , $operator , [ 'eq' ] , true ) ;
    }
}
