<?php

namespace tests\oihana\arango\models\helpers\declarations;

use DI\Container;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use stdClass;

use oihana\arango\db\enums\AQL;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use function oihana\arango\models\helpers\declarations\unresolvedCascades;

/**
 * Unit coverage for {@see unresolvedCascades()}.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\unresolvedCascades' )]
final class UnresolvedCascadesTest extends TestCase
{
    private function container() :Container
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        foreach ( [ 'users' , 'roles' ] as $name )
        {
            $container->set( $name , new Documents( $container , [ AQL::COLLECTION => $name , AQL::LAZY => false ] ) ) ;
        }

        // Built here, this model would stop the test : the container is only asked whether it knows the name.
        $container->set( 'user_has_roles' , fn() => $this->fail( 'No model is built.' ) ) ;

        return $container ;
    }

    /**
     * @return array<string,array{0:array,1:array<string,string>}>
     */
    public static function ends() :array
    {
        return
        [
            'both found'      => [ [ AQL::FROM => 'users' , AQL::TO => 'roles' ]          , [] ] ,
            'not declared'    => [ []                                                     , [] ] ,
            'null'            => [ [ AQL::FROM => null , AQL::TO => null ]                , [] ] ,
            'misspelt'        => [ [ AQL::FROM => 'usres' , AQL::TO => 'rolse' ]          , [ 'from' => 'usres' , 'to' => 'rolse' ] ] ,
            'an empty name'   => [ [ AQL::FROM => '' , AQL::TO => 'roles' ]               , [ 'from' => '' ] ] ,
            'another service' => [ [ AQL::FROM => 'users' , AQL::TO => LoggerInterface::class ] , [ 'to' => LoggerInterface::class ] ] ,
            'another object'  => [ [ AQL::FROM => new stdClass() , AQL::TO => 'roles' ]   , [ 'from' => 'stdClass' ] ] ,
        ] ;
    }

    #[DataProvider( 'ends' )]
    public function testTheEndsOfTheEdges( array $init , array $expected ) :void
    {
        $edges = new Edges( $this->container() , [ AQL::COLLECTION => 'user_has_roles' , AQL::LAZY => false , ...$init ] ) ;

        $this->assertSame( $expected , unresolvedCascades( $edges ) ) ;
    }

    public function testAnEndGivenLaterIsFound() :void
    {
        $container = $this->container() ;
        $edges     = new Edges( $container , [ AQL::COLLECTION => 'user_has_roles' , AQL::LAZY => false , AQL::FROM => 'usres' , AQL::TO => 'rolse' ] ) ;

        $edges->initializeFrom( 'users' , $container )->initializeTo( 'roles' , $container ) ;

        $this->assertSame( [] , unresolvedCascades( $edges ) ) ;
    }

    /**
     * @return array<string,array{0:array,1:array<string,string>}>
     */
    public static function edges() :array
    {
        return
        [
            'nothing'               => [ []                                                            , [] ] ,
            'found'                 => [ [ AQL::RESOLVE => [ 'user_has_roles' ] ]                      , [] ] ,
            'an object'             => [ [ AQL::RESOLVE => [ new stdClass() ] ]                        , [] ] ,
            'misspelt'              => [ [ AQL::RESOLVE => [ 'user_has_roles' , 'user_has_rolse' ] ]   , [ 'edges.__resolve__.1' => 'user_has_rolse' ] ] ,
            'no name'               => [ [ AQL::RESOLVE => [ '' , null ] ]                             , [ 'edges.__resolve__.0' => '' , 'edges.__resolve__.1' => '' ] ] ,
            'not a list'            => [ [ AQL::RESOLVE => 'user_has_rolse' ]                          , [] ] ,
            'not a list, names'     => [ [ AQL::RESOLVE => [ 'a' => 'user_has_rolse' ] ]               , [] ] ,
            'a list of edges'       => [ [ 'user_has_roles' , 'user_has_rolse' ]                       , [ 'edges.1' => 'user_has_rolse' ] ] ,
            'a relation, by itself' => [ [ 'roles' => [ AQL::MODEL => 'user_has_rolse' ] ]             , [] ] ,
            'another name'          => [ [ 'roles' => [ AQL::MODEL => 'x' ] , 'all' => 'roles' ]       , [] ] ,
        ] ;
    }

    #[DataProvider( 'edges' )]
    public function testTheModelsToBuildBeforeADeletion( array $edges , array $expected ) :void
    {
        $users = new Documents( $this->container() , [ AQL::COLLECTION => 'users' , AQL::LAZY => false , AQL::EDGES => $edges ] ) ;

        $this->assertSame( $expected , unresolvedCascades( $users ) ) ;
    }
}
