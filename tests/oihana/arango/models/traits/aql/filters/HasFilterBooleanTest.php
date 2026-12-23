<?php

namespace tests\oihana\arango\models\traits\aql\filters;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionException;

use oihana\arango\db\enums\AQL;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\filters\FilterType;

/**
 * Tests for HasFilterBoolean trait.
 */
class HasFilterBooleanTest extends TestCase
{
    private Documents $model;
    private array $binds;

    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    protected function setUp(): void
    {
        $container = new Container() ;

        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $this->model = new Documents( $container ,
        [
            AQL::COLLECTION => 'testCollection' ,
            AQL::LAZY       => false ,
            AQL::FILTERS    =>
            [
                'active'    => FilterType::BOOL ,
                'verified'  => FilterType::BOOL ,
                'published' => FilterType::BOOL ,
                'archived'  => FilterType::BOOL ,
            ]
        ]);

        $this->binds = [] ;
    }

    // ========================================
    // BASIC BOOLEAN FILTERS
    // ========================================

    public function testBooleanFilterTrue(): void
    {
        $init = [ 'key' => 'active' , 'val' => true ] ;

        $result = $this->model->prepareFilter( $init , $this->binds ) ;

        $this->assertStringContainsString( 'doc.active' , $result ) ;
        $this->assertStringContainsString( '==' , $result ) ;
        $this->assertContains( true , $this->binds , '' , false , false ) ;
    }

    public function testBooleanFilterFalse(): void
    {
        $init = [ 'key' => 'active' , 'val' => false ] ;

        $result = $this->model->prepareFilter( $init , $this->binds ) ;

        $this->assertStringContainsString( 'doc.active' , $result ) ;
        $this->assertContains( false , $this->binds , '' ) ;
    }

    // ========================================
    // OPERATORS
    // ========================================

    public function testBooleanFilterNotEquals(): void
    {
        $init = [ 'key' => 'active' , 'val' => true , 'op' => 'ne' ] ;

        $result = $this->model->prepareFilter( $init , $this->binds ) ;

        $this->assertStringContainsString( '!=' , $result ) ;
    }

    public function testBooleanFilterEqualsExplicit(): void
    {
        $init = [ 'key' => 'active' , 'val' => true , 'op' => 'eq' ] ;

        $result = $this->model->prepareFilter( $init , $this->binds ) ;

        $this->assertStringContainsString( '==' , $result ) ;
    }

    // ========================================
    // CUSTOM DOC REF
    // ========================================

    public function testBooleanFilterWithCustomDocRef(): void
    {
        $init = [ 'key' => 'active' , 'val' => true ] ;

        $result = $this->model->prepareFilter( $init , $this->binds , 'v1' ) ;

        $this->assertStringContainsString( 'v1.active' , $result ) ;
        $this->assertStringNotContainsString( 'doc.active' , $result ) ;
    }

    // ========================================
    // MULTIPLE BOOLEAN FILTERS
    // ========================================

    public function testMultipleBooleanFiltersAnd(): void
    {
        $init =
        [
            'and' ,
            [ 'key' => 'active'   , 'val' => true  ] ,
            [ 'key' => 'verified' , 'val' => true  ] ,
            [ 'key' => 'archived' , 'val' => false ] ,
        ];

        $result = $this->model->prepareFilter( $init , $this->binds ) ;

        $this->assertStringContainsString( 'doc.active' , $result ) ;
        $this->assertStringContainsString( 'doc.verified' , $result ) ;
        $this->assertStringContainsString( 'doc.archived' , $result ) ;
        $this->assertStringContainsString( '&&' , $result ) ;
        $this->assertCount( 3 , $this->binds ) ;
    }

    public function testMultipleBooleanFiltersOr(): void
    {
        $init =
        [
            'or' ,
            [ 'key' => 'active'    , 'val' => true ] ,
            [ 'key' => 'published' , 'val' => true ] ,
        ];

        $result = $this->model->prepareFilter( $init , $this->binds ) ;

        $this->assertStringContainsString( '||' , $result ) ;
    }

    // ========================================
    // NOT OPERATOR
    // ========================================

    public function testBooleanFilterNot(): void
    {
        $init =
        [
            'not' ,
            [ 'key' => 'archived' , 'val' => true ] ,
        ];

        $result = $this->model->prepareFilter( $init , $this->binds ) ;

        $this->assertStringContainsString( '!' , $result ) ;
    }

    // ========================================
    // EDGE CASES
    // ========================================

    /**
     * `null` finds the documents without a value — it used to be read as `false`.
     */
    public function testNullFindsTheDocumentsWithoutAValue(): void
    {
        $result = $this->model->prepareFilter( [ 'key' => 'active' , 'val' => null ] , $this->binds ) ;

        $this->assertStringContainsString( 'doc.active == @' , (string) $result ) ;
        $this->assertSame( [ null ] , array_values( $this->binds ) ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedValues() :array
    {
        return
        [
            'the text true'  => [ [ 'val' => 'true' ]   , 'string given'   ] ,
            'the text false' => [ [ 'val' => 'false' ]  , 'string given'   ] ,
            'one'            => [ [ 'val' => 1 ]        , 'int given'      ] ,
            'zero'           => [ [ 'val' => 0 ]        , 'int given'      ] ,
            'a list'         => [ [ 'val' => [ true ] ] , 'array given'    ] ,
            'no value'       => [ []                    , 'no value given' ] ,
        ] ;
    }

    /**
     * Anything but a boolean of JSON used to be read as `false` : `"true"` answered the inactive documents.
     *
     * @param array<string, mixed> $value
     */
    #[DataProvider( 'refusedValues' )]
    public function testAValueThatIsNotABooleanIsRefused( array $value , string $given ): void
    {
        $this->expectException( RequestValidationException::class ) ;
        $this->expectExceptionMessage( 'The filter "active" takes true, false or null : ' . $given . '.' ) ;

        $this->model->prepareFilter( [ 'key' => 'active' , ...$value ] , $this->binds ) ;
    }

    // ========================================
    // COMBINED WITH OTHER TYPES
    // ========================================

    public function testBooleanFilterCombinedWithStringFilter(): void
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $model = new Documents( $container ,
        [
            AQL::COLLECTION => 'testCollection' ,
            AQL::LAZY       => false ,
            AQL::FILTERS    =>
            [
                'active' => FilterType::BOOL ,
                'name'   => FilterType::STRING ,
            ]
        ]);

        $init =
        [
            'and' ,
            [ 'key' => 'active' , 'val' => true  ] ,
            [ 'key' => 'name'   , 'val' => 'John' ] ,
        ];

        $binds = [] ;
        $result = $model->prepareFilter( $init , $binds ) ;

        $this->assertStringContainsString( 'doc.active' , $result ) ;
        $this->assertStringContainsString( 'doc.name' , $result ) ;
        $this->assertStringContainsString( '&&' , $result ) ;
    }
}
