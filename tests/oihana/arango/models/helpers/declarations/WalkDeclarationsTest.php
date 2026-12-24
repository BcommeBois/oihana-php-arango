<?php

namespace tests\oihana\arango\models\helpers\declarations;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\declarations\walkDeclarations;

/**
 * Unit coverage for {@see walkDeclarations()}.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\walkDeclarations' )]
final class WalkDeclarationsTest extends TestCase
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

    /**
     * What the walk meets, in its order.
     *
     * @param Documents $model
     *
     * @return array{0:array<string, mixed>, 1:array<string, bool>} The scope of each field, and whether each relation is an edge.
     */
    private function walk( Documents $model ) :array
    {
        $fields    = [] ;
        $relations = [] ;

        walkDeclarations
        (
            $model ,
            function( string $path , mixed $options , ?array $scope ) use ( &$fields ) :void { $fields[ $path ] = $scope ; } ,
            function( string $path , array $definition , bool $isEdge ) use ( &$relations ) :void { $relations[ $path ] = $isEdge ; }
        ) ;

        return [ $fields , $relations ] ;
    }

    public function testAModelWithoutDeclarationIsWalkedInSilence() :void
    {
        $this->assertSame( [ [] , [] ] , $this->walk( $this->model( [] ) ) ) ;
    }

    public function testTheFieldsAreReadWithTheRelationsTheyMayName() :void
    {
        $own   = [ AQL::EDGES => [] , AQL::JOINS => [ 'publisher' => [ AQL::MODEL => 'people' ] ] ] ;
        $inner = [ AQL::EDGES => [ 'city' => [ AQL::MODEL => 'cities' ] ] , AQL::JOINS => [] ] ;

        [ $fields , $relations ] = $this->walk( $this->model
        ([
            AQL::JOINS       => $own[ AQL::JOINS ] ,
            AQL::SKIN_FIELDS => [ 'card' => [ 'cover' => null ] ] ,
            AQL::FIELDS      =>
            [
                'name'    => Filter::DEFAULT ,
                'address' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'city'  => Filter::EDGE ] , Field::EDGES => $inner[ AQL::EDGES ] ] ,
                'pages'   => [ Field::FILTER => Filter::MAP      , Field::FIELDS => [ 'text'  => null         ] ] ,
                'raw'     => [ Field::FILTER => Filter::WRAP     , Field::FIELDS => [ 'inner' => null         ] , Field::RAW => true ] ,
            ] ,
        ])) ;

        $this->assertSame
        (
            [
                'fields.name'                => $own   ,
                'fields.address'             => $own   ,
                'fields.address.fields.city' => $inner ,
                'fields.pages'               => $own   ,
                'fields.pages.fields.text'   => null   , // no relation is read there : nothing to say
                'fields.raw'                 => $own   ,
                'fields.raw.fields.inner'    => null   ,
                'skinFields.card.cover'      => $own   ,
            ] ,
            $fields
        ) ;
        $this->assertSame( [ 'fields.address.edges.city' => true , 'joins.publisher' => false ] , $relations ) ;
    }

    public function testARelationReadsItsOwnRelationsOrTheOnesOfItsModel() :void
    {
        $people = $this->model( [ AQL::COLLECTION => 'people' , AQL::JOINS => [ 'job' => [ AQL::MODEL => 'jobs' ] ] ] ) ;
        $own    = [ 'team' => [ AQL::MODEL => 'teams' ] ] ;

        [ $fields , $relations ] = $this->walk( $this->model
        (
            [
                AQL::JOINS =>
                [
                    'author' => [ AQL::MODEL => 'people' , AQL::FIELDS => [ 'name' => null ] ] ,
                    'editor' => [ AQL::MODEL => 'people' , AQL::FIELDS => [ 'name' => null ] , AQL::JOINS => $own ] ,
                    'ghost'  => [ AQL::MODEL => 'nobody' , AQL::FIELDS => [ 'name' => null ] ] ,
                    'alias'  => 'author' ,
                    'owner'  =>
                    [
                        Arango::DISCRIMINATOR => 'type' ,
                        Arango::MAP           => [ 'person' => [ AQL::MODEL => 'people' , AQL::FIELDS => [ 'name' => null ] ] ] ,
                        Arango::FALLBACK      => [ AQL::MODEL => 'people' ] ,
                    ] ,
                ] ,
            ] ,
            [ 'people' => $people ]
        )) ;

        $target = [ AQL::EDGES => [] , AQL::JOINS => $people->joins ] ;

        $this->assertSame
        (
            [
                'joins.author.fields.name'       => $target ,
                'joins.editor.fields.name'       => [ AQL::EDGES => [] , AQL::JOINS => $own ] ,
                'joins.ghost.fields.name'        => null    , // its model is not found : its relations are not known
                'joins.owner.person.fields.name' => $target ,
            ] ,
            $fields
        ) ;
        $this->assertSame
        (
            [ 'joins.author' , 'joins.editor' , 'joins.editor.joins.team' , 'joins.ghost' , 'joins.owner' , 'joins.owner.person' , 'joins.owner.fallback' ] ,
            array_keys( $relations )
        ) ;
    }
}
