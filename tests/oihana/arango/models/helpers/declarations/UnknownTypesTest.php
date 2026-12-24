<?php

namespace tests\oihana\arango\models\helpers\declarations;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterType;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\declarations\unknownTypes;

/**
 * Unit coverage for {@see unknownTypes()}.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\unknownTypes' )]
final class UnknownTypesTest extends TestCase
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

    public function testTheTypesOfTheLibraryAreKnown() :void
    {
        $facets  = [ 'default' => [ Facet::PROPERTY => 'name' ] ] ;
        $filters = [ 'closure' => static fn() :string => 'true' , 'function' => 'strtolower' ] ;

        foreach ( Facet::TYPES as $type )
        {
            $facets[ $type ] = [ Facet::TYPE => $type ] ;
        }

        foreach ( FilterType::enums() as $type )
        {
            $filters[ $type ] = $type ;
        }

        foreach ( [ Filter::ARRAY_EXPANSION , Filter::DOCUMENT , Filter::EDGE , Filter::EDGES , Filter::JOIN , Filter::JOINS ] as $type )
        {
            $filters[ 'of_' . $type ] = [ AQL::TYPE => $type , AQL::FILTERS => [ 'name' => FilterType::STRING ] ] ;
        }

        $this->assertSame( [] , unknownTypes( $this->model( [ AQL::FACETS => $facets , AQL::FILTERS => $filters ] ) ) ) ;
        $this->assertSame( [] , unknownTypes( $this->model( [] ) ) ) ;
    }

    public function testAnUnknownTypeIsNamedWithItsPlace() :void
    {
        $model = $this->model
        ([
            AQL::FACETS  => [ 'name' => [ Facet::TYPE => 'champ' ] , 'kind' => [ Facet::TYPE => Facet::PROPERTY ] ] ,
            AQL::FILTERS =>
            [
                'size'    => 'nombre' ,
                'address' => [ AQL::TYPE => Filter::DOCUMENT , AQL::FILTERS => [ 'zip' => 'nombre' ] ] ,
                'shelf'   => [ AQL::TYPE => 'objet' ] ,
                'row'     => [ AQL::FILTERS => [] ] ,
            ] ,
        ]) ;

        $this->assertSame
        (
            [
                'filters.size'                => 'nombre' ,
                'filters.address.filters.zip' => 'nombre' ,
                'filters.shelf'               => 'objet'  ,
                'filters.row'                 => ''       ,
                'facets.name'                 => 'champ'  ,
                'facets.kind'                 => Facet::PROPERTY ,
            ] ,
            unknownTypes( $model )
        ) ;
    }
}
