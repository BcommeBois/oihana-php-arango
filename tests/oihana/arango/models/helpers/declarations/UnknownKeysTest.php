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
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\Search;
use oihana\arango\models\enums\filters\FilterType;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\declarations\unknownKeys;

/**
 * Unit coverage for {@see unknownKeys()}.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\unknownKeys' )]
final class UnknownKeysTest extends TestCase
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

    public function testTheKeysOfTheLibraryAreKnown() :void
    {
        $model = $this->model
        ([
            AQL::BINDS  => [] ,
            'config'    => [] ,
            AQL::FIELDS =>
            [
                'name'  => [ Field::FILTER => Filter::DEFAULT , Field::REQUIRES => 'books:name' , Field::SKINS => [ 'full' ] ] ,
                'title' => [ 'full' , 'main' ] ,
            ] ,
            AQL::FACETS     => [ 'name' => [ Facet::TYPE => Facet::FIELD , AQL::REQUIRES => 'books:name' ] ] ,
            AQL::FILTERS    => [ 'name' => FilterType::STRING , 'address' => [ AQL::TYPE => Filter::DOCUMENT , AQL::FILTERS => [ 'city' => FilterType::STRING ] ] ] ,
            AQL::SEARCHABLE => [ 'name' , [ Search::KEY => 'title' , Search::REQUIRES => 'books:title' ] ] ,
            AQL::SORTABLE   => [ 'name' => 'name' , 'title' => [ Field::PATH => 'title' , Field::ORDER => [ 'a' , 'b' ] ] ] ,
            AQL::VIEW       =>
            [
                Search::NAME   => 'booksView' ,
                Search::FIELDS => [ 'name' => 3 , 'title' => [ Search::BOOST => 2 , Search::EXACT => [ Search::ANALYZER => 'words' , Search::BOOST => 9 ] ] ] ,
            ] ,
            AQL::JOINS => [ 'owner' => [ Arango::DISCRIMINATOR => 'type' , Arango::MAP => [ 'person' => [ AQL::MODEL => 'people' , AQL::KEY => 'id' ] ] ] ] ,
        ]) ;

        $this->assertSame( [] , unknownKeys( $model ) ) ;
        $this->assertSame( [] , unknownKeys( $this->model( [] ) ) ) ;
    }

    /**
     * A misspelt permission is the one that matters : the field is then open to everyone.
     */
    public function testAMisspeltKeyIsNamedWithItsPlace() :void
    {
        $model = $this->model
        ([
            'sortabel'  => [ 'name' => 'name' ] ,
            AQL::FIELDS =>
            [
                'cost'    => [ Field::FILTER => Filter::DEFAULT , 'requirs' => 'books:cost' ] ,
                'address' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'city' => [ 'nam' => 'town' , 'filtre' => 'x' ] ] ] ,
            ] ,
            AQL::FACETS     => [ 'name'  => [ Facet::TYPE => Facet::FIELD , 'propety' => 'name' ] ] ,
            AQL::FILTERS    => [ 'place' => [ AQL::TYPE => Filter::DOCUMENT , 'requirs' => 'x' , AQL::FILTERS => [ 'zip' => [ AQL::TYPE => Filter::DOCUMENT , 'filtres' => [] ] ] ] ] ,
            AQL::SEARCHABLE => [ [ Search::KEY => 'cost' , 'requirs' => 'books:cost' ] ] ,
            AQL::SORTABLE   => [ 'cost' => [ Field::PATH => 'cost' , 'ordre' => [ 1 , 2 ] ] ] ,
            AQL::VIEW       => [ Search::NAME => 'v' , 'fuzy' => 1 , Search::FIELDS => [ 'name' => [ 'bost' => 3 , Search::NGRAM => [ Search::ANALYZER => 'a' , 'treshold' => 1 ] ] ] ] ,
            AQL::JOINS      => [ 'owner' => [ AQL::MODEL => 'people' , 'conditons' => [] ] ] ,
        ]) ;

        $this->assertSame
        (
            [
                ''                           => [ 'sortabel' ] ,
                'fields.cost'                => [ 'requirs' ] ,
                'fields.address.fields.city' => [ 'nam' , 'filtre' ] ,
                'joins.owner'                => [ 'conditons' ] ,
                'facets.name'                => [ 'propety' ] ,
                'filters.place'              => [ 'requirs' ] ,
                'filters.place.filters.zip'  => [ 'filtres' ] ,
                'searchable.cost'            => [ 'requirs' ] ,
                'sortable.cost'              => [ 'ordre' ] ,
                'view'                       => [ 'fuzy' ] ,
                'view.fields.name'           => [ 'bost' ] ,
                'view.fields.name.ngram'     => [ 'treshold' ] ,
            ] ,
            unknownKeys( $model )
        ) ;
    }

    /**
     * A class of the application may read options of its own : only what is declared inside is checked.
     */
    public function testTheOptionsOfAnotherClassAreItsOwn() :void
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $model = new class( $container , [ AQL::COLLECTION => 'books' , AQL::LAZY => false , 'shelf' => 3 , AQL::FIELDS => [ 'name' => [ 'requirs' => 'x' ] ] ] ) extends Documents {} ;

        $this->assertSame( [ 'fields.name' => [ 'requirs' ] ] , unknownKeys( $model ) ) ;
    }
}
