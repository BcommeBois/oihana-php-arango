<?php

namespace tests\oihana\arango\models\helpers\declarations;

use RuntimeException;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\declarations\unscopedRelations;

/**
 * Unit coverage for {@see unscopedRelations()} : `people` has conditions, `books` has none.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\unscopedRelations' )]
final class UnscopedRelationsTest extends TestCase
{
    /**
     * The container of the models : `people` with conditions, `books` without, the edges between them, and a model
     * that cannot be built.
     */
    private function container() :Container
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $people = new Documents( $container , [ AQL::COLLECTION => 'people' , AQL::LAZY => false , AQL::CONDITIONS => [ 'doc.active == true' ] ] ) ;
        $books  = new Documents( $container , [ AQL::COLLECTION => 'books'  , AQL::LAZY => false ] ) ;

        $container->set( 'people'     , $people ) ;
        $container->set( 'books'      , $books  ) ;
        $container->set( 'has_author' , new Edges( $container , [ AQL::COLLECTION => 'has_author' , AQL::LAZY => false , AQL::FROM => $books , AQL::TO => $people ] ) ) ;
        $container->set( 'failing'    , fn() => throw new RuntimeException( 'no server' ) ) ;

        return $container ;
    }

    /**
     * @return iterable<string, array{ array<string, mixed> , array<string, mixed> , array<string, string> }>
     */
    public static function relations() :iterable
    {
        $where = [ 'active' , 'eq' , true ] ;

        yield 'nothing declared'                      => [ [] , [] , [] ] ;
        yield 'an edge that forgets them'             => [ [ 'author' => [ AQL::MODEL => 'has_author' ] ] , [] , [ 'edges.author' => 'people' ] ] ;
        yield 'an edge that declares some'            => [ [ 'author' => [ AQL::MODEL => 'has_author' , AQL::WHERE => $where ] ] , [] , [] ] ;
        yield 'the end without conditions'            => [ [ 'books' => [ AQL::MODEL => 'has_author' , AQL::DIRECTION => Traversal::INBOUND ] ] , [] , [] ] ;
        yield 'both ends'                             => [ [ 'any' => [ AQL::MODEL => 'has_author' , AQL::DIRECTION => Traversal::ANY ] ] , [] , [ 'edges.any' => 'people' ] ] ;
        yield 'a join that forgets them'              => [ [] , [ 'editor' => [ AQL::MODEL => 'people' ] ] , [ 'joins.editor' => 'people' ] ] ;
        yield 'a join that declares some'             => [ [] , [ 'editor' => [ AQL::MODEL => 'people' , AQL::CONDITIONS => [ 'doc_join.active == true' ] ] ] , [] ] ;
        yield 'the key of an edge does not scope a join' => [ [] , [ 'editor' => [ AQL::MODEL => 'people' , AQL::WHERE => $where ] ] , [ 'joins.editor' => 'people' ] ] ;
        yield 'a join to a model without conditions'  => [ [] , [ 'sequel' => [ AQL::MODEL => 'books' ] ] , [] ] ;
        yield 'the name of another definition'        => [ [ 'author' => [ AQL::MODEL => 'has_author' , AQL::WHERE => $where ] , 'numAuthors' => 'author' ] , [] , [] ] ;
        yield 'a nested relation'                     => [ [] , [ 'sequel' => [ AQL::MODEL => 'books' , AQL::EDGES => [ 'author' => [ AQL::MODEL => 'has_author' ] ] ] ] , [ 'joins.sequel.edges.author' => 'people' ] ] ;
        yield 'an unknown model'                      => [ [ 'x' => [ AQL::MODEL => 'gone' ] ] , [ 'y' => [ AQL::MODEL => 'gone' ] , 'z' => [] ] , [] ] ;
        yield 'a model that cannot be built'          => [ [] , [ 'x' => [ AQL::MODEL => 'failing' ] , 'editor' => [ AQL::MODEL => 'people' ] ] , [ 'joins.editor' => 'people' ] ] ;
        yield 'the branches of a polymorphic relation' =>
        [
            [] ,
            [
                'about' =>
                [
                    Arango::DISCRIMINATOR => 'kind' ,
                    Arango::MAP           => [ 'book' => [ AQL::MODEL => 'books' ] , 'person' => [ AQL::MODEL => 'people' ] ] ,
                    Arango::FALLBACK      => [ AQL::MODEL => 'people' ] ,
                ] ,
            ] ,
            [ 'joins.about.person' => 'people' , 'joins.about.fallback' => 'people' ] ,
        ] ;
    }

    /**
     * @param array<string, mixed>  $edges    The edges of the model.
     * @param array<string, mixed>  $joins    The joins of the model.
     * @param array<string, string> $expected The relations found.
     */
    #[DataProvider( 'relations' )]
    public function testFindsTheRelationsThatForgetTheConditions( array $edges , array $joins , array $expected ) :void
    {
        $this->assertSame( $expected , unscopedRelations( $edges , $joins , $this->container() ) ) ;
    }

    public function testReadsAModelGivenAsAnObject() :void
    {
        $people = $this->container()->get( 'people' ) ;

        $this->assertSame( [ 'joins.editor' => 'people' ] , unscopedRelations( [] , [ 'editor' => [ AQL::MODEL => $people ] ] ) ) ;
    }
}
