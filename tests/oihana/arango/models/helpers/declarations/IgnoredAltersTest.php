<?php

namespace tests\oihana\arango\models\helpers\declarations;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\db\helpers\aqlFields;
use function oihana\arango\models\helpers\declarations\ignoredAlters;

/**
 * Unit coverage for {@see ignoredAlters()}.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\ignoredAlters' )]
final class IgnoredAltersTest extends TestCase
{
    /**
     * @param array<string, mixed> $init The options of the model.
     */
    private function model( array $init ) :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        return new Documents( $container , [ AQL::COLLECTION => 'users' , AQL::LAZY => false , ...$init ] ) ;
    }

    /**
     * @return array<string, array{string}>
     */
    public static function treatments() :array
    {
        return array_combine( Filter::PROJECTED , array_map( static fn( string $filter ) :array => [ $filter ] , Filter::PROJECTED ) ) ;
    }

    /**
     * What the note says, and what the query does : the projection is the same with and without the transformation.
     */
    #[DataProvider( 'treatments' )]
    public function testATreatmentDoesNotReadTheTransformation( string $filter ) :void
    {
        $plain   = [ Field::FILTER => $filter , Field::FIELDS => [ 'city' => [] ] ] ;
        $altered = [ ...$plain , Field::ALTERS => 'upper' ] ;

        // The variable of a loop carries a number drawn at random.
        $aql = static fn( array $field ) :?string => preg_replace( '/_\d+/' , '_n' , (string) aqlFields( [ 'field' => $field ] ) ) ;

        $this->assertSame( $aql( $plain ) , $aql( $altered ) ) ;
        $this->assertSame( [ 'fields.field' => $filter ] , ignoredAlters( $this->model( [ AQL::FIELDS => [ 'field' => $altered ] ] ) ) ) ;
        $this->assertSame( [] , ignoredAlters( $this->model( [ AQL::FIELDS => [ 'field' => $plain ] ] ) ) ) ;
    }

    public function testAPlainFieldReadsItsTransformation() :void
    {
        $fields =
        [
            'name'  => [ Field::ALTERS => 'upper' ] ,
            'city'  => [ Field::FILTER => Filter::DEFAULT , Field::ALTERS => [ 'trim' , 'lower' ] ] ,
            'roles' => [ Field::FILTER => Filter::EDGES , Field::ALTERS => null ] ,
            'tags'  => Filter::ARRAY ,
            'title' => [ Field::FILTER => 'uper' , Field::ALTERS => 'lower' ] , // the treatment itself has its note.
        ] ;

        $this->assertSame( 'name:UPPER(doc.name)' , aqlFields( [ 'name' => $fields[ 'name' ] ] ) ) ;
        $this->assertSame( [] , ignoredAlters( $this->model( [ AQL::FIELDS => $fields ] ) ) ) ;
        $this->assertSame( [] , ignoredAlters( $this->model( [] ) ) ) ;
    }

    public function testThePlaceOfTheFieldIsNamed() :void
    {
        $born  = [ Field::FILTER => Filter::DATETIME , Field::ALTERS => 'upper' ] ;
        $model = $this->model
        ([
            AQL::FIELDS      => [ 'address' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'since' => $born ] ] ] ,
            AQL::SKIN_FIELDS => [ 'card' => [ 'born' => $born ] ] ,
            AQL::EDGES       => [ 'friends' => [ AQL::FIELDS => [ 'born' => $born ] ] ] ,
            AQL::JOINS       => [ 'boss'    => [ AQL::FIELDS => [ 'born' => $born ] ] ] ,
        ]) ;

        $this->assertSame
        (
            [
                'fields.address.fields.since' => 'dateTime' ,
                'skinFields.card.born'        => 'dateTime' ,
                'edges.friends.fields.born'   => 'dateTime' ,
                'joins.boss.fields.born'      => 'dateTime' ,
            ] ,
            ignoredAlters( $model )
        ) ;
    }
}
