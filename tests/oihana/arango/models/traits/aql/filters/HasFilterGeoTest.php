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
 * Tests for HasFilterGeo trait.
 */
class HasFilterGeoTest extends TestCase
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
                'geo' => FilterType::GEO ,
            ]
        ]);

        $this->binds = [] ;
    }

    public function testDistanceWithinRadius(): void
    {
        $init =
        [
            'key' => 'geo' ,
            'op'  => 'distance' ,
            'val' => [ 'latitude' => 48.8566 , 'longitude' => 2.3522 ] ,
            'max' => 5000 ,
        ];

        $result = $this->model->prepareFilter( $init , $this->binds ) ;

        $this->assertStringContainsString( 'DISTANCE(doc.geo.latitude,doc.geo.longitude,' , $result ) ;
        $this->assertStringContainsString( '<=' , $result ) ;
        $this->assertStringContainsString( '>=' , $result ) ; // a document without coordinates has a null distance
        $this->assertContains( 0 , $this->binds ) ;
        $this->assertContains( 48.8566 , $this->binds ) ;
        $this->assertContains( 2.3522 , $this->binds ) ;
        $this->assertContains( 5000 , $this->binds ) ;
    }

    public function testDistanceRing(): void
    {
        $init =
        [
            'key' => 'geo' ,
            'op'  => 'distance' ,
            'val' => [ 'latitude' => 48.8566 , 'longitude' => 2.3522 ] ,
            'min' => 1000 ,
            'max' => 5000 ,
        ];

        $result = $this->model->prepareFilter( $init , $this->binds ) ;

        $this->assertStringContainsString( '>=' , $result ) ;
        $this->assertStringContainsString( '<=' , $result ) ;
        $this->assertStringContainsString( '&&' , $result ) ;
        $this->assertContains( 1000 , $this->binds ) ;
        $this->assertContains( 5000 , $this->binds ) ;
    }

    public function testDistanceMinOnly(): void
    {
        $init =
        [
            'key' => 'geo' ,
            'op'  => 'distance' ,
            'val' => [ 'latitude' => 48.8566 , 'longitude' => 2.3522 ] ,
            'min' => 1000 ,
        ];

        $result = $this->model->prepareFilter( $init , $this->binds ) ;

        $this->assertStringContainsString( '>=' , $result ) ;
        $this->assertStringNotContainsString( '<=' , $result ) ;
    }

    public function testDistanceDefaultsToDistanceOperator(): void
    {
        $init =
        [
            'key' => 'geo' ,
            'val' => [ 'latitude' => 48.8566 , 'longitude' => 2.3522 ] ,
            'max' => 5000 ,
        ];

        $result = $this->model->prepareFilter( $init , $this->binds ) ;

        $this->assertStringContainsString( 'DISTANCE(doc.geo.latitude,doc.geo.longitude,' , $result ) ;
    }

    public function testDistanceAcceptsShortAliases(): void
    {
        $init =
        [
            'key' => 'geo' ,
            'op'  => 'distance' ,
            'val' => [ 'lat' => 48.8566 , 'lng' => 2.3522 ] ,
            'max' => 5000 ,
        ];

        $result = $this->model->prepareFilter( $init , $this->binds ) ;

        $this->assertStringContainsString( 'DISTANCE(doc.geo.latitude,doc.geo.longitude,' , $result ) ;
        $this->assertContains( 48.8566 , $this->binds ) ;
        $this->assertContains( 2.3522 , $this->binds ) ;
    }

    public function testDistanceWithCustomDocRef(): void
    {
        $init =
        [
            'key' => 'geo' ,
            'op'  => 'distance' ,
            'val' => [ 'latitude' => 48.8566 , 'longitude' => 2.3522 ] ,
            'max' => 5000 ,
        ];

        $result = $this->model->prepareFilter( $init , $this->binds , 'vertex' ) ;

        $this->assertStringContainsString( 'vertex.geo.latitude' , $result ) ;
        $this->assertStringNotContainsString( 'doc.geo.latitude' , $result ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refusedFilters() :array
    {
        $point = [ 'latitude' => 48.8566 , 'longitude' => 2.3522 ] ;

        $operator = 'The filter "geo" takes the "distance" operator only.' ;
        $value    = 'The filter "geo" takes a point : {"latitude":…,"longitude":…}, two numbers.' ;
        $radius   = 'The filter "geo" needs a radius in meters : "min", "max" or both.' ;
        $number   = 'The filter "geo" takes a radius in meters : "min" and "max" are numbers.' ;

        return
        [
            'another operator'      => [ [ 'op' => 'contains' , 'val' => $point , 'max' => 5000 ] , $operator ] ,
            'no point'              => [ [ 'max' => 5000 ] , $value ] ,
            'a text'                => [ [ 'val' => 'Paris' , 'max' => 5000 ] , $value ] ,
            'a point cut in half'   => [ [ 'val' => [ 'latitude' => 48.8566 ] , 'max' => 5000 ] , $value ] ,
            'coordinates in text'   => [ [ 'val' => [ 'latitude' => '48.8566' , 'longitude' => '2.3522' ] , 'max' => 5000 ] , $value ] ,
            'no radius'             => [ [ 'val' => $point ] , $radius ] ,
            'an unfilled radius'    => [ [ 'val' => $point , 'min' => null , 'max' => null ] , $radius ] ,
            'a radius in text'      => [ [ 'val' => $point , 'max' => '5000' ] , $number ] ,
        ] ;
    }

    /**
     * What cannot be read is refused : each of these used to answer the whole collection, or a syntax error.
     *
     * @param array<string, mixed> $filter
     */
    #[DataProvider( 'refusedFilters' )]
    public function testADistanceThatCannotBeReadIsRefused( array $filter , string $message ): void
    {
        $this->expectException( RequestValidationException::class ) ;
        $this->expectExceptionMessage( $message ) ;

        $this->model->prepareFilter( [ 'key' => 'geo' , ...$filter ] , $this->binds ) ;
    }
}
