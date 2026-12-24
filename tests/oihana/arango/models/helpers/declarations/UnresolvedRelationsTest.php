<?php

namespace tests\oihana\arango\models\helpers\declarations;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\declarations\unresolvedRelations;

/**
 * Unit coverage for {@see unresolvedRelations()}.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\unresolvedRelations' )]
final class UnresolvedRelationsTest extends TestCase
{
    /**
     * @param array<string, mixed>  $init   The options of the model.
     * @param array<string, object> $models The other models of the container.
     *
     * @return Documents
     */
    private function model( array $init , array $models = [] ) :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        foreach ( $models as $id => $model )
        {
            $container->set( $id , $model ) ;
        }

        return new Documents( $container , [ AQL::COLLECTION => 'books' , AQL::LAZY => false , ...$init ] ) ;
    }

    public function testARelationWhoseModelIsFoundIsNotReported() :void
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $people = $this->model( [ AQL::COLLECTION => 'people' ] ) ;
        $wrote  = new Edges( $container , [ AQL::COLLECTION => 'wrote' , AQL::LAZY => false ] ) ;

        $model = $this->model
        (
            [
                AQL::EDGES => [ 'author' => [ AQL::MODEL => 'wrote' ] , 'reader' => [ AQL::MODEL => $wrote ] , 'alias' => 'author' ] ,
                AQL::JOINS => [ 'owner'  => [ Arango::DISCRIMINATOR => 'type' , Arango::MAP => [ 'person' => [ AQL::MODEL => 'people' ] ] ] ] ,
            ] ,
            [ 'people' => $people , 'wrote' => $wrote ]
        ) ;

        $this->assertSame( [] , unresolvedRelations( $model ) ) ;
        $this->assertSame( [] , unresolvedRelations( $this->model( [] ) ) ) ;
    }

    public function testARelationToAMissingModelIsNamed() :void
    {
        $people = $this->model( [ AQL::COLLECTION => 'people' ] ) ;

        $model = $this->model
        (
            [
                AQL::EDGES => [ 'author' => [ AQL::MODEL => 'people' ] ] , // a model of documents : an edge asks for its own
                AQL::JOINS =>
                [
                    'editor' => [ AQL::MODEL => 'peple' ] ,
                    'nobody' => [ AQL::KEY => 'id' ] ,
                    'owner'  => [ Arango::DISCRIMINATOR => 'type' , Arango::MAP => [ 'person' => [ AQL::MODEL => 'people' , AQL::JOINS => [ 'job' => [ AQL::MODEL => 'jobs' ] ] ] ] ] ,
                ] ,
            ] ,
            [ 'people' => $people ]
        ) ;

        $this->assertSame
        (
            [ 'edges.author' => 'people' , 'joins.editor' => 'peple' , 'joins.nobody' => '' , 'joins.owner.person.joins.job' => 'jobs' ] ,
            unresolvedRelations( $model )
        ) ;
    }
}
