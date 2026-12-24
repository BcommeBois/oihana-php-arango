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

use function oihana\arango\models\helpers\declarations\unknownTreatments;

/**
 * Unit coverage for {@see unknownTreatments()}.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\unknownTreatments' )]
final class UnknownTreatmentsTest extends TestCase
{
    /**
     * @param array<string, mixed> $init The options of the model.
     *
     * @return Documents
     */
    private function model( array $init ) :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container , [ AQL::COLLECTION => 'books' , AQL::LAZY => false , ...$init ] ) ;
    }

    public function testTheTreatmentsOfAFieldAreKnown() :void
    {
        $fields = [ 'none' => null , 'empty' => [] , 'default' => Filter::DEFAULT ] ;

        foreach ( Filter::PROJECTED as $filter )
        {
            $fields[ $filter ]           = $filter ;
            $fields[ 'full_' . $filter ] = [ Field::FILTER => $filter ] ;
        }

        $this->assertSame( [] , unknownTreatments( $this->model( [ AQL::FIELDS => $fields ] ) ) ) ;
        $this->assertSame( [] , unknownTreatments( $this->model( [] ) ) ) ;
    }

    public function testAnUnknownTreatmentIsNamedWithItsPlace() :void
    {
        $model = $this->model
        ([
            AQL::FIELDS =>
            [
                'name'    => 'uper' ,
                'title'   => [ Field::FILTER => 'cast_int' ] ,
                'address' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'city' => 'lower' , 'zip' => null ] ] ,
                'pages'   => [ Field::FILTER => Filter::MAP , AQL::SKIN_FIELDS => [ 'full' => [ 'text' => 'trim' ] ] ] ,
            ] ,
            AQL::SKIN_FIELDS => [ 'card' => [ 'cover' => 'image' ] ] ,
        ]) ;

        $this->assertSame
        (
            [
                'fields.name'                       => 'uper'     ,
                'fields.title'                      => 'cast_int' ,
                'fields.address.fields.city'        => 'lower'    ,
                'fields.pages.skinFields.full.text' => 'trim'     ,
                'skinFields.card.cover'             => 'image'    ,
            ] ,
            unknownTreatments( $model )
        ) ;
    }

    public function testTheRelationsAreRead() :void
    {
        $model = $this->model
        ([
            AQL::EDGES =>
            [
                'author' =>
                [
                    AQL::FIELDS      => [ 'name' => 'upper' ] ,
                    AQL::SKIN_FIELDS => [ '*' => [ 'born' => 'date' ] ] ,
                    AQL::EDGES       => [ 'city' => [ AQL::FIELDS => [ 'name' => 'lower' ] ] ] ,
                ] ,
                'alias' => 'author' ,
            ] ,
            AQL::JOINS =>
            [
                'owner' =>
                [
                    Arango::DISCRIMINATOR => 'type' ,
                    Arango::MAP           => [ 'person' => [ AQL::FIELDS => [ 'name' => 'concat' ] ] ] ,
                    Arango::FALLBACK      => [ AQL::FIELDS => [ 'name' => 'scale' ] ] ,
                ] ,
            ] ,
        ]) ;

        $this->assertSame
        (
            [
                'edges.author.fields.name'            => 'upper'  ,
                'edges.author.skinFields.*.born'      => 'date'   ,
                'edges.author.edges.city.fields.name' => 'lower'  ,
                'joins.owner.person.fields.name'      => 'concat' ,
                'joins.owner.fallback.fields.name'    => 'scale'  ,
            ] ,
            unknownTreatments( $model )
        ) ;
    }
}
