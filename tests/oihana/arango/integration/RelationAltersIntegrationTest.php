<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use oihana\arango\clients\collection\enums\CollectionType;
use oihana\arango\clients\Database;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;

use oihana\models\enums\Alter;

use PHPUnit\Framework\Attributes\Group;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use function oihana\arango\models\helpers\buildTreeAlter;
use function oihana\init\initConfig;

/**
 * Live proof of where a PHP transformation of a relation is given : in `AQL::ALTERS`, at the root of the model. In
 * `Field::ALTERS`, on the relation, it is not read, and `diagnose()` tells it.
 */
#[Group( 'integration' )]
final class RelationAltersIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_relation_alters_it' ;

    protected static function seed( Database $db ) :void
    {
        $concepts = $db->collection( 'concepts' ) ;
        $concepts->create() ;

        foreach ( [ 'animals' , 'mammals' , 'dogs' , 'birds' ] as $key )
        {
            $concepts->insert( [ '_key' => $key ] ) ;
        }

        $links = $db->collection( 'concept_links' ) ;
        $links->create( [ 'type' => CollectionType::EDGE ] ) ;
        $links->insert( [ '_from' => 'concepts/animals' , '_to' => 'concepts/mammals' ] ) ;
        $links->insert( [ '_from' => 'concepts/mammals' , '_to' => 'concepts/dogs'    ] ) ;
        $links->insert( [ '_from' => 'concepts/animals' , '_to' => 'concepts/birds'   ] ) ;
    }

    /**
     * @param array<string, mixed> $field  The options of the relation, beside its treatment.
     * @param array<string, mixed> $alters The `AQL::ALTERS` of the model.
     */
    private function concepts( array $field , array $alters ) :Documents
    {
        $config = initConfig( basePath: dirname( __DIR__ , 4 ) . DIRECTORY_SEPARATOR . 'configs' ) ;
        $arango = is_array( $config[ 'arango' ] ?? null ) ? $config[ 'arango' ] : [] ;

        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $base = [ AQL::DATABASE => new ArangoDB( [ ...$arango , ArangoConfig::DATABASE => static::$database ] , new NullLogger() ) , AQL::LAZY => false ] ;

        $container->set( 'concept_nodes' , static fn() => new Documents( $container , [ ...$base , AQL::COLLECTION => 'concepts' , AQL::FIELDS => [ '_key' => [] ] ] ) ) ;
        $container->set( 'concept_links' , static fn() => new Edges( $container , [ ...$base , AQL::COLLECTION => 'concept_links' , AQL::FROM => 'concept_nodes' , AQL::TO => 'concept_nodes' ] ) ) ;

        return new Documents( $container ,
        [
            ...$base ,
            AQL::COLLECTION => 'concepts' ,
            AQL::FIELDS     => [ '_key' => [] , 'descendants' => [ Field::FILTER => Filter::EDGES , ...$field ] ] ,
            AQL::ALTERS     => $alters ,
            AQL::EDGES      =>
            [
                'descendants' =>
                [
                    AQL::MODEL     => 'concept_links' ,
                    AQL::DIRECTION => Traversal::OUTBOUND ,
                    AQL::MAX_DEPTH => 5 ,
                    AQL::WITH_PATH => true ,
                ] ,
            ] ,
        ]) ;
    }

    /**
     * The keys of the descendants, nested as they are served.
     *
     * @return array<string, mixed>
     */
    private function tree( mixed $nodes ) :array
    {
        $tree = [] ;

        foreach ( json_decode( (string) json_encode( $nodes ) , true ) as $node )
        {
            $tree[ $node[ '_key' ] ] = $this->tree( $node[ AQL::CHILDREN ] ?? [] ) ;
        }

        ksort( $tree ) ;

        return $tree ;
    }

    public function testTheRootOfTheModelTransformsTheRelation() :void
    {
        $model = $this->concepts( [] , [ 'descendants' => [ Alter::MAP , buildTreeAlter() ] ] ) ;

        $this->assertSame( [ 'birds' => [] , 'mammals' => [ 'dogs' => [] ] ] , $this->tree( $model->get( [ Arango::VALUE => 'animals' ] )->descendants ) ) ;
        $this->assertSame( [] , $model->diagnose()[ 0 ]->notes ) ;
    }

    public function testTheRelationDoesNotReadItsOwnAndANoteTellsIt() :void
    {
        $calls = 0 ;
        $model = $this->concepts
        (
            [ Field::ALTERS => [ [ Alter::MAP , static function( $document , $container , $key , $value ) use ( &$calls ) { $calls++ ; return $value ; } ] ] ] ,
            []
        ) ;

        $this->assertSame( [ 'birds' => [] , 'dogs' => [] , 'mammals' => [] ] , $this->tree( $model->get( [ Arango::VALUE => 'animals' ] )->descendants ) ) ;
        $this->assertSame( 0 , $calls ) ;
        $this->assertSame( [ 'fields.descendants has the key "alters", which the treatment "edges" does not read' ] , $model->diagnose()[ 0 ]->notes ) ;
    }
}
