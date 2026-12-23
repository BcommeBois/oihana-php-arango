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
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\filters\FilterLookup;
use oihana\arango\models\enums\filters\FilterType;

/**
 * Which filters on a simple list (`tags`) are written as the lookup an index serves,
 * `@v IN doc.tags`, and which keep the array comparison operators.
 *
 * The live proof that the index is then used, and that both spellings answer the same
 * documents, is `SimpleListIndexIntegrationTest`.
 */
class FilterSimpleListLookupTest extends TestCase
{
    private Documents $model ;

    private array $binds ;

    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    protected function setUp() :void
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $this->model = new Documents( $container ,
        [
            AQL::COLLECTION => 'articles' ,
            AQL::LAZY       => false ,
            AQL::FILTERS    =>
            [
                'tags'   => FilterType::ARRAY ,
                'scores' => FilterType::ARRAY ,
                'sheet'  => [ AQL::TYPE => Filter::DOCUMENT , AQL::FILTERS => [ 'tags' => FilterType::ARRAY ] ] ,
            ] ,
        ]) ;

        $this->binds = [] ;
    }

    /**
     * The questions an index answers, with the values each binds. `V` stands for a bound value.
     *
     * @return array<string,array{0:array<string,mixed>,1:string,2:array<int,mixed>}>
     */
    public static function lookups() :array
    {
        return
        [
            'any.eq'                  => [ [ 'key' => 'tags'       , 'op' => 'any.eq' , 'val' => 'a'                 ] , 'V IN doc.tags'                       , [ 'a' ]       ] ,
            'any.eq, a number'        => [ [ 'key' => 'scores'     , 'op' => 'any.eq' , 'val' => 12                  ] , 'V IN doc.scores'                     , [ 12 ]        ] ,
            'any.in'                  => [ [ 'key' => 'tags'       , 'op' => 'any.in' , 'val' => [ 'a' , 'b' ]       ] , '(V IN doc.tags || V IN doc.tags)'    , [ 'a' , 'b' ] ] ,
            'any.in, a value twice'   => [ [ 'key' => 'tags'       , 'op' => 'any.in' , 'val' => [ 'a' , 'a' ]       ] , 'V IN doc.tags'                       , [ 'a' ]       ] ,
            'any.in, an empty list'   => [ [ 'key' => 'tags'       , 'op' => 'any.in' , 'val' => []                  ] , 'false'                               , []            ] ,
            'quant any'               => [ [ 'key' => 'tags'       , 'val' => 'a'     , 'quant' => 'any'             ] , 'V IN doc.tags'                       , [ 'a' ]       ] ,
            'quant any, several'      => [ [ 'key' => 'tags'       , 'op' => 'in'     , 'val' => [ 'a' , 'b' ] , 'quant' => 'any' ] , '(V IN doc.tags || V IN doc.tags)' , [ 'a' , 'b' ] ] ,
            'a list inside an object' => [ [ 'key' => 'sheet.tags' , 'op' => 'any.eq' , 'val' => 'a'                 ] , 'V IN doc.sheet.tags'                 , [ 'a' ]       ] ,
        ] ;
    }

    /**
     * @param array<string,mixed> $filter
     * @param array<int,mixed>    $bound
     */
    #[DataProvider( 'lookups' )]
    public function testTheQuestionIsALookupOfTheList( array $filter , string $expected , array $bound ) :void
    {
        $result = $this->model->prepareFilter( $filter , $this->binds ) ;

        $this->assertSame( $expected , preg_replace( '/@\w+/' , 'V' , $result ) ) ;
        $this->assertSame( $bound , array_values( $this->binds ) ) ;
    }

    /**
     * The questions an `IN` does not ask, each keeping its operator.
     *
     * @return array<string,array{0:array<string,mixed>,1:string}>
     */
    public static function operators() :array
    {
        $long = range( 0 , FilterLookup::MAX_VALUES ) ;

        return
        [
            'all.eq'                  => [ [ 'key' => 'tags'   , 'op' => 'all.eq'  , 'val' => 'a'                      ] , 'doc.tags ALL == V'                    ] ,
            'none.in'                 => [ [ 'key' => 'tags'   , 'op' => 'none.in' , 'val' => [ 'a' ]                  ] , 'doc.tags NONE IN V'                   ] ,
            'any.gt'                  => [ [ 'key' => 'scores' , 'op' => 'any.gt'  , 'val' => 4                        ] , 'doc.scores ANY > V'                   ] ,
            'any.ne'                  => [ [ 'key' => 'tags'   , 'op' => 'any.ne'  , 'val' => 'a'                      ] , 'doc.tags ANY != V'                    ] ,
            'any.nin'                 => [ [ 'key' => 'tags'   , 'op' => 'any.nin' , 'val' => [ 'a' ]                  ] , 'doc.tags ANY NOT IN V'                ] ,
            'any.eq, a null'          => [ [ 'key' => 'tags'   , 'op' => 'any.eq'  , 'val' => null                     ] , 'doc.tags ANY == V'                    ] ,
            'any.in, a null'          => [ [ 'key' => 'tags'   , 'op' => 'any.in'  , 'val' => [ 'a' , null ]           ] , 'doc.tags ANY IN V'                    ] ,
            'any.in, beyond its bound' => [ [ 'key' => 'scores' , 'op' => 'any.in' , 'val' => $long                    ] , 'doc.scores ANY IN V'                  ] ,
            'the whole list'          => [ [ 'key' => 'tags'   , 'op' => 'eq'      , 'val' => [ 'a' ]                  ] , 'doc.tags == V'                        ] ,
            'quant all'               => [ [ 'key' => 'tags'   , 'val' => 'a'      , 'quant' => 'all'                  ] , 'doc.tags[? ALL FILTER CURRENT == V]'  ] ,
            'quant any, a comparison' => [ [ 'key' => 'scores' , 'op' => 'ge'      , 'val' => 4 , 'quant' => 'any'     ] , 'doc.scores[? ANY FILTER CURRENT >= V]' ] ,
        ] ;
    }

    /**
     * @param array<string,mixed> $filter
     */
    #[DataProvider( 'operators' )]
    public function testAnyOtherQuestionKeepsItsOperator( array $filter , string $expected ) :void
    {
        $this->assertSame( $expected , preg_replace( '/@\w+/' , 'V' , $this->model->prepareFilter( $filter , $this->binds ) ) ) ;
    }

    /**
     * An `alt` transforms the value or the list, which the index does not hold transformed.
     */
    public function testAnAltKeepsItsOperator() :void
    {
        $result = $this->model->prepareFilter( [ 'key' => 'tags' , 'op' => 'any.eq' , 'val' => 'A' , 'alt' => [ 'val' => 'lower' ] ] , $this->binds ) ;

        $this->assertStringContainsString( ' ANY == ' , $result ) ;
    }
}
