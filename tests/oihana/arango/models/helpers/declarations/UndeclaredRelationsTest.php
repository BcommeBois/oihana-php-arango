<?php

namespace tests\oihana\arango\models\helpers\declarations;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\filters\FilterType;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\declarations\undeclaredRelations;

/**
 * Unit coverage for {@see undeclaredRelations()}.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\undeclaredRelations' )]
final class UndeclaredRelationsTest extends TestCase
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

    public function testAFieldThatFindsItsRelationIsNotReported() :void
    {
        $model = $this->model
        ([
            AQL::EDGES  => [ 'author' => [ AQL::MODEL => 'wrote' ] , 'writer' => 'author' ] ,
            AQL::JOINS  => [ 'editor' => [ AQL::MODEL => 'people' ] ] ,
            AQL::FIELDS =>
            [
                'author' => Filter::EDGE ,
                'writer' => [ Field::FILTER => Filter::EDGES ] ,
                'editor' => Filter::JOIN ,
                'name'   => Filter::DEFAULT ,

                // The variable of another field, named on purpose : nothing to declare here.
                'report' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'author' => [ Field::FILTER => Filter::EDGE , Field::UNIQUE => 'author_ref' ] ] ] ,
            ] ,
            AQL::FILTERS => [ 'author' => [ AQL::TYPE => Filter::EDGE ] , 'boss' => [ AQL::TYPE => Filter::JOIN , AQL::RELATION => 'editor' ] , 'name' => FilterType::STRING ] ,
        ]) ;

        $this->assertSame( [] , undeclaredRelations( $model ) ) ;
        $this->assertSame( [] , undeclaredRelations( $this->model( [] ) ) ) ;
    }

    public function testAFieldWithoutItsRelationIsNamed() :void
    {
        $people = $this->model( [ AQL::COLLECTION => 'people' , AQL::JOINS => [ 'job' => [ AQL::MODEL => 'jobs' ] ] ] ) ;

        $model = $this->model
        (
            [
                AQL::EDGES  => [ 'writer' => 'autor' ] , // a shortcut that leads nowhere
                AQL::JOINS  => [ 'editor' => [ AQL::MODEL => 'people' , AQL::FIELDS => [ 'job' => Filter::JOIN , 'team' => Filter::JOINS ] ] ] ,
                AQL::FIELDS =>
                [
                    'author' => Filter::EDGE ,
                    'writer' => Filter::EDGES_COUNT ,
                    'report' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'editor' => Filter::JOIN ] ] ,
                ] ,
                AQL::FILTERS => [ 'reader' => [ AQL::TYPE => Filter::EDGES ] ] ,
            ] ,
            [ 'people' => $people ]
        ) ;

        $this->assertSame
        (
            [
                'fields.author'               => AQL::EDGES ,
                'fields.writer'               => AQL::EDGES ,
                'fields.report.fields.editor' => AQL::JOINS ,
                'joins.editor.fields.team'    => AQL::JOINS ,
                'filters.reader'              => AQL::EDGES ,
            ] ,
            undeclaredRelations( $model )
        ) ;
    }
}
