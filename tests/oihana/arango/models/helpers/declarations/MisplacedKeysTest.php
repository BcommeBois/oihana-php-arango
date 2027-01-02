<?php

namespace tests\oihana\arango\models\helpers\declarations;

use ArrayIterator;
use ReflectionClass;

use DI\Container;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\Purge;
use oihana\arango\models\enums\Search;

use function oihana\arango\models\helpers\declarations\misplacedKeys;
use function oihana\arango\models\helpers\declarations\modelKeys;
use function oihana\arango\models\helpers\declarations\unknownKeys;

/**
 * Unit coverage for {@see misplacedKeys()} and {@see modelKeys()}.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\misplacedKeys' )]
#[CoversFunction( 'oihana\arango\models\helpers\declarations\modelKeys' )]
final class MisplacedKeysTest extends TestCase
{
    private function container() :Container
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return $container ;
    }

    /**
     * @return array<string,array{0:array,1:array<int,string>}>
     */
    public static function options() :array
    {
        return
        [
            'right'                       => [ [ AQL::FILTERS => [] , AQL::SORTABLE => [] , Arango::DEBUG => false , Search::ACCENT => true ] , [] ] ,
            'the option of a call'        => [ [ AQL::FILTER => [] ]                            , [ 'filter' ] ] ,
            'several'                     => [ [ AQL::SORT => 'name' , AQL::LIMIT => 10 ]       , [ 'sort' , 'limit' ] ] ,
            'a permission'                => [ [ AQL::REQUIRES => 'users:list' ]                , [ 'requires' ] ] ,
            'without a value'             => [ [ AQL::WHERE => null ]                           , [ 'where' ] ] ,
            'a key nothing knows'         => [ [ 'filterss' => [] ]                             , [] ] ,
            'a value without a key'       => [ [ 'filters' ]                                    , [] ] ,
            'the ends, on Documents'      => [ [ AQL::FROM => null , AQL::PURGE => Purge::BOTH ] , [ 'from' , 'purge' ] ] ,
        ] ;
    }

    #[DataProvider( 'options' )]
    public function testAKeyAModelDoesNotReadIsNamed( array $init , array $expected ) :void
    {
        $model = new Documents( $this->container() , [ AQL::COLLECTION => 'users' , AQL::LAZY => false , ...$init ] ) ;

        $this->assertSame( $expected , misplacedKeys( $model ) ) ;
    }

    public function testAModelOfEdgesReadsItsEnds() :void
    {
        $model = new Edges( $this->container() , [ AQL::COLLECTION => 'links' , AQL::LAZY => false , AQL::FROM => null , AQL::TO => null , AQL::PURGE => null , AQL::MODEL => 'x' ] ) ;

        $this->assertSame( [ 'model' ] , misplacedKeys( $model ) ) ;
    }

    public function testTheOptionsOfAnotherClassAreItsOwn() :void
    {
        $model = new class( $this->container() , [ AQL::COLLECTION => 'users' , AQL::LAZY => false , AQL::FILTER => [] ] ) extends Documents {} ;

        $this->assertSame( [] , misplacedKeys( $model ) ) ;
    }

    /**
     * A key a model reads is never reported, by either of the two.
     */
    public function testNoKeyAModelReadsIsReported() :void
    {
        $container = $this->container() ;

        foreach ( [ Documents::class , Edges::class ] as $class )
        {
            $keys  = modelKeys( new $class( $container , [ AQL::LAZY => false ] ) ) ;
            $model = new $class( $container , [ ...array_fill_keys( $keys , null ) , AQL::LAZY => false ] ) ;

            $this->assertSame( $keys , array_unique( $keys ) ) ;
            $this->assertSame( [] , misplacedKeys( $model ) ) ;
            $this->assertSame( [] , unknownKeys( $model ) ) ;
        }
    }

    /**
     * The list is the one of the constructors : a key read by a new `initialize…()` is added to `modelKeys()`.
     */
    #[DataProvider( 'classes' )]
    public function testTheListIsTheOneOfTheConstructors( string $class ) :void
    {
        $model = new ReflectionClass( $class ) ;
        $steps = new ArrayIterator( [ '__construct' ] ) ;
        $read  = [] ;
        $seen  = [] ;

        foreach ( $steps as $step )
        {
            if ( isset( $seen[ $step ] ) || !$model->hasMethod( $step ) )
            {
                continue ;
            }

            $seen[ $step ] = true ;
            $method        = $model->getMethod( $step ) ;

            for ( $owner = $model ; $owner !== false && $owner->hasMethod( $step ) ; $owner = $owner->getParentClass() ) // the parent constructor too
            {
                $method = $owner->getMethod( $step ) ;
                $lines  = array_slice( file( $method->getFileName() ) , $method->getStartLine() - 1 , $method->getEndLine() - $method->getStartLine() + 1 ) ;
                $source = implode( '' , $lines ) ;

                preg_match_all( '/\binitialize\w+(?=\s*\()/' , $source , $calls ) ;

                foreach ( $calls[ 0 ] as $call )
                {
                    $steps->append( $call ) ;
                }

                preg_match_all( '/\$init\s*\[\s*(\w+)::(\w+)\s*\]/' , $source , $keys , PREG_SET_ORDER ) ;

                foreach ( $keys as [ , $alias , $constant ] )
                {
                    $read[] = $this->constantOf( $method->getFileName() , $alias , $constant , $model ) ;
                }
            }
        }

        $read     = array_values( array_unique( $read ) ) ;
        $expected = modelKeys( new $class( $this->container() , [ AQL::LAZY => false ] ) ) ;

        sort( $read ) ;
        sort( $expected ) ;

        $this->assertSame( $expected , $read ) ;
    }

    /**
     * @return array<string,array{0:class-string<Documents>}>
     */
    public static function classes() :array
    {
        return [ 'Documents' => [ Documents::class ] , 'Edges' => [ Edges::class ] ] ;
    }

    private function constantOf( string $file , string $alias , string $constant , ReflectionClass $model ) :string
    {
        if ( in_array( $alias , [ 'self' , 'static' ] , true ) )
        {
            return $model->getConstant( $constant ) ;
        }

        preg_match( '/^use\s+([\w\\\\]+\\\\' . $alias . ')\s*;/m' , file_get_contents( $file ) , $import ) ;

        return constant( $import[ 1 ] . '::' . $constant ) ;
    }
}
