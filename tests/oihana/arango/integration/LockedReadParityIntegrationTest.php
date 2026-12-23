<?php

namespace tests\oihana\arango\integration;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Bound;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterType;
use oihana\arango\models\enums\Group as GroupBy;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof that a locked field answers no parameter, wherever its lock is declared.
 *
 * The same stored values are locked four ways : under their own name, under another one, in one skin only, and
 * inside a wrapper. Each parameter asks for them, without the right and with it : without it, no answer tells the
 * two documents apart ; with it, each one does, so a refusal never comes from a question badly asked.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class LockedReadParityIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_locked_parity_it' ;

    private const string COLLECTION = 'staff' ;

    private const string SUBJECT = 'staff:private' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $staff = $db->collection( self::COLLECTION ) ;
        $staff->create() ;

        $staff->insert
        ([
            '_key'    => 'ann' ,
            'name'    => 'Ann' ,
            'salary'  => 5000 ,
            'code'    => 'zulu' ,
            'tags'    => [ 'secret' ] ,
            'address' => [ 'city' => 'Paris' , 'zip' => '1' ] ,
            'lines'   => [ [ 'label' => 'a' , 'cost' => 50 ] ] ,
            'rows'    => [ [ 'label' => 'a' , 'cost' => 50 ] ] ,
        ]) ;

        $staff->insert
        ([
            '_key'    => 'bob' ,
            'name'    => 'Bob' ,
            'salary'  => 1000 ,
            'code'    => 'alfa' ,
            'tags'    => [ 'public' ] ,
            'address' => [ 'city' => 'Lyon' , 'zip' => '2' ] ,
            'lines'   => [ [ 'label' => 'a' , 'cost' => 10 ] , [ 'label' => 'b' , 'cost' => 10 ] ] ,
            'rows'    => [ [ 'label' => 'a' , 'cost' => 10 ] , [ 'label' => 'b' , 'cost' => 10 ] ] ,
        ]) ;
    }

    /**
     * The places a lock may be declared, for the same stored values.
     *
     * @return array<string,array<string,mixed>>
     */
    private static function locks() :array
    {
        $lock  = [ Field::REQUIRES => self::SUBJECT ] ;
        $open  = [ '_key' => [] , 'name' => [] ] ;
        $under = static fn( string $city , string $cost , array $extra = [] ) :array =>
        [
            'address' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'zip'   => [] , $city => [ ...$extra[ 'city' ] ?? [] , ...$lock ] ] ] ,
            'lines'   => [ Field::FILTER => Filter::MAP      , Field::FIELDS => [ 'label' => [] , $cost => [ ...$extra[ 'cost' ] ?? [] , ...$lock ] ] ] ,
            'rows'    => [ Field::FILTER => Filter::MAP      , Field::FIELDS => [ 'label' => [] , $cost => [ ...$extra[ 'cost' ] ?? [] , ...$lock ] ] ] ,
        ] ;

        $same = [ ...$open , 'salary' => $lock , 'code' => $lock , 'tags' => $lock , ...$under( 'city' , 'cost' ) ] ;

        return
        [
            'the same name' => [ AQL::FIELDS => $same ] ,

            'another name' =>
            [
                AQL::FIELDS =>
                [
                    ...$open ,
                    'wage'   => [ Field::NAME => 'salary' , ...$lock ] ,
                    'ref'    => [ Field::NAME => 'code'   , ...$lock ] ,
                    'labels' => [ Field::NAME => 'tags'   , ...$lock ] ,
                    ...$under( 'town' , 'price' , [ 'city' => [ Field::NAME => 'city' ] , 'cost' => [ Field::NAME => 'cost' ] ] ) ,
                ]
            ] ,

            'one skin' =>
            [
                AQL::FIELDS      => [] ,
                AQL::SKIN_FIELDS => [ '*' => $open , 'full' => $same ] ,
            ] ,

            'a wrapper' =>
            [
                AQL::FIELDS => [ ...$open , 'private' => [ Field::FILTER => Filter::WRAP , Field::FIELDS => $same ] ]
            ] ,
        ] ;
    }

    /**
     * The questions, and what each one answers with the right to read.
     *
     * @return array<string,array{0:string,1:array<string,mixed>,2:mixed,3:mixed}> The read, its init, the answer without the right, the answer with it.
     */
    private static function questions() :array
    {
        $none   = [] ;
        $both   = [ 'ann' , 'bob' ] ;
        $filter = static fn( array $segment , array $refused , array $granted ) :array => [ 'keys' , [ Arango::FILTER => $segment ] , $refused , $granted ] ;
        $facet  = static fn( string $key , mixed $value ) :array => [ 'keys' , [ Arango::FACETS => [ $key => $value ] ] , [] , [ 'ann' ] ] ;
        $max    = static fn( string $path ) :array => [ Arango::GROUP => [ GroupBy::COUNT => true , GroupBy::AGG => [ 'top' => 'max:' . $path ] ] ] ;

        return
        [
            'filter'                      => $filter( [ 'key' => 'salary'       , 'op'  => 'ge' , 'val' => 4000 ]                                           , $none , [ 'ann' ] ) ,
            'filter, nested'              => $filter( [ 'key' => 'address.city' , 'val' => 'Paris' ]                                                        , $none , [ 'ann' ] ) ,
            'filter, element'             => $filter( [ 'key' => 'lines[*].cost' , 'val' => 50 ]                                                            , $none , [ 'ann' ] ) ,
            'filter, match'               => $filter( [ 'key' => 'lines[*]' , 'match' => [ 'cost' => 50 ] ]                                                 , $none , [ 'ann' ] ) ,
            'filter, pluck'               => $filter( [ 'key' => 'rows'     , 'alt' => [ [ 'pluck' , 'cost' ] , 'max' ] , 'val' => 50 ]                     , $none , [ 'ann' ] ) ,
            'filter, text of a list'      => $filter( [ 'key' => 'rows'     , 'alt' => [ 'jsonStringify' , [ 'contains' , '"cost":50' ] ] , 'val' => true ]  , $none , [ 'ann' ] ) ,
            'filter, whole element'       => $filter( [ 'key' => 'rows'     , 'op'  => 'any.eq' , 'val' => [ 'label' => 'a' , 'cost' => 50 ] ]              , $none , [ 'ann' ] ) ,
            'filter, whole object'        => $filter( [ 'key' => 'address'  , 'val' => [ 'city' => 'Paris' , 'zip' => '1' ] ]                               , $none , [ 'ann' ] ) ,

            // What stays allowed on a list or an object that holds a locked field.
            'filter, open field'          => $filter( [ 'key' => 'address.zip'    , 'val' => '1' ]                                                          , [ 'ann' ] , [ 'ann' ] ) ,
            'filter, open element'        => $filter( [ 'key' => 'lines[*].label' , 'val' => 'b' ]                                                          , [ 'bob' ] , [ 'bob' ] ) ,
            'filter, pluck open'          => $filter( [ 'key' => 'rows'     , 'alt' => [ [ 'pluck' , 'label' ] , 'max' ] , 'val' => 'b' ]                   , [ 'bob' ] , [ 'bob' ] ) ,
            'filter, length'              => $filter( [ 'key' => 'rows'     , 'alt' => 'length' , 'val' => 2 ]                                              , [ 'bob' ] , [ 'bob' ] ) ,
            'filter, number of elements'  => $filter( [ 'key' => 'lines[*]' , 'quant' => 2 ]                                                                , [ 'bob' ] , [ 'bob' ] ) ,
            'filter, presence'            => $filter( [ 'key' => 'address'  , 'op' => 'ne' , 'val' => null ]                                                , $both , $both ) ,

            'facet'                       => $facet( 'salary' , 5000 ) ,
            'facet, another name'         => $facet( 'pay'    , 5000 ) ,
            'facet, nested'               => $facet( 'town'   , 'Paris' ) ,
            'facet, list'                 => $facet( 'tags'   , 'secret' ) ,
            'facet, element'              => $facet( 'lines'  , [ 'cost' => 50 ] ) ,

            'search'                      => [ 'keys'        , [ Arango::SEARCH => 'zulu' ]                             , $none , [ 'ann' ] ] ,
            'sort'                        => [ 'order'       , [ Arango::SORT => 'code' ]                               , null  , [ 'bob' , 'ann' ] ] ,
            'bounds'                      => [ 'bounds'      , [ Arango::BOUNDS => 'salary' ]                           , null  , [ 'min' => 1000 , 'max' => 5000 , 'count' => 2 ] ] ,
            'bounds, element'             => [ 'bounds'      , [ Arango::BOUNDS => 'cost' ]                             , null  , [ 'min' => 10   , 'max' => 50   , 'count' => 3 ] ] ,
            'facet counts'                => [ 'facetCounts' , [ Arango::FACET_COUNTS => 'pay' ]                        , null  , [ 1000 , 5000 ] ] ,
            'facet counts, nested'        => [ 'facetCounts' , [ Arango::FACET_COUNTS => 'town' ]                       , null  , [ 'Lyon' , 'Paris' ] ] ,
            'group'                       => [ 'group'       , [ Arango::GROUP => [ GroupBy::BY => 'salary' ] ]         , null  , [ 1000 , 5000 ] ] ,
            'group, nested'               => [ 'group'       , [ Arango::GROUP => [ GroupBy::BY => 'city' ] ]           , null  , [ 'Lyon' , 'Paris' ] ] ,
            'group, whole object'         => [ 'group'       , [ Arango::GROUP => [ GroupBy::BY => 'address' ] ]        , null  , [ [ 'city' => 'Lyon' , 'zip' => '2' ] , [ 'city' => 'Paris' , 'zip' => '1' ] ] ] ,
            'aggregate'                   => [ 'aggregate'   , $max( 'salary' )                                         , null  , 5000 ] ,
            'aggregate, whole object'     => [ 'aggregate'   , $max( 'address' )                                        , null  , [ 'city' => 'Paris' , 'zip' => '1' ] ] ,
        ] ;
    }

    /**
     * Every question, asked of every place a lock is declared.
     *
     * @return iterable<string,array{0:string,1:string}>
     */
    public static function cases() :iterable
    {
        foreach ( array_keys( self::locks() ) as $place )
        {
            foreach ( array_keys( self::questions() ) as $question )
            {
                yield $question . ' — locked under ' . $place => [ $place , $question ] ;
            }
        }
    }

    #[DataProvider( 'cases' )]
    public function testALockedFieldAnswersNoParameter( string $place , string $question ) :void
    {
        [ $read , $init , $refused ] = self::questions()[ $question ] ;

        $answer = $this->ask( $place , $read , [ ...$init , Arango::AUTHORIZER => static fn() :bool => false ] ) ;

        if ( $read === 'order' )
        {
            // A refused sort is left out : the two directions answer the same page.
            $this->assertSame( $this->ask( $place , $read , [ Arango::SORT => '-code' , Arango::AUTHORIZER => static fn() :bool => false ] ) , $answer ) ;

            return ;
        }

        $this->assertSame( $refused , $answer ) ;
    }

    #[DataProvider( 'cases' )]
    public function testTheRightToReadGivesTheAnswer( string $place , string $question ) :void
    {
        [ $read , $init , , $granted ] = self::questions()[ $question ] ;

        $this->assertSame( $granted , $this->ask( $place , $read , [ ...$init , Arango::AUTHORIZER => static fn( string $subject ) :bool => $subject === self::SUBJECT ] ) ) ;
    }

    /**
     * Asks one question of the staff, and keeps what tells the two documents apart.
     *
     * @param string              $place Where the lock is declared.
     * @param string              $read  The read.
     * @param array<string,mixed> $init  The init of the read.
     *
     * @return mixed The keys, the values or the bounds ; `null` when the read gives none.
     */
    private function ask( string $place , string $read , array $init ) :mixed
    {
        $staff = $this->staff( self::locks()[ $place ] ) ;
        $plain = static fn( mixed $value ) :mixed => json_decode( json_encode( $value ) , true ) ;

        if ( $read === 'bounds' || $read === 'facetCounts' )
        {
            $answer = $plain( $read === 'bounds' ? $staff->bounds( $init ) : $staff->facetCounts( $init ) ) ;
            $answer = is_array( $answer ) ? array_first( $answer ) : null ;

            return $read === 'bounds' || $answer === null ? $answer : $this->sorted( array_column( $answer , 'value' ) ) ;
        }

        $rows = $plain( $staff->list( $init ) ) ;

        if ( $read === 'aggregate' )
        {
            return $rows[ 0 ][ 'top' ] ?? null ;
        }

        if ( $read === 'group' )
        {
            // A refused dimension leaves the list as it is : a row that carries it tells the value.
            $by     = $init[ Arango::GROUP ][ GroupBy::BY ] ;
            $values = array_column( array_filter( $rows , static fn( array $row ) :bool => !isset( $row[ '_key' ] ) ) , $by ) ;

            return $values === [] ? null : $this->sorted( $values ) ;
        }

        $keys = array_column( $rows , '_key' ) ;

        return $read === 'order' ? $keys : $this->sorted( $keys ) ;
    }

    /**
     * Sorts a list of values.
     */
    private function sorted( array $values ) :array
    {
        sort( $values ) ;

        return $values ;
    }

    /**
     * The staff, asked through every parameter.
     *
     * @param array<string,mixed> $locks The fields, and the place of their locks.
     */
    private function staff( array $locks ) :Documents
    {
        $config    = initConfig( basePath : dirname( __DIR__ , 4 ) . '/configs' , file : 'config.toml' )[ 'arango' ] ?? [] ;
        $config    = [ ...$config , ArangoConfig::DATABASE => self::$database ] ;
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $document = [ 'city' => FilterType::STRING , 'zip' => FilterType::STRING ] ;
        $elements = [ 'cost' => FilterType::NUMBER , 'label' => FilterType::STRING ] ;

        return new Documents( $container ,
        [
            Arango::DATABASE  => new ArangoDB( $config , new NullLogger() ) ,
            AQL::COLLECTION   => self::COLLECTION ,
            AQL::LAZY         => false ,
            AQL::AGGREGATABLE => [ 'salary' , 'address' ] ,
            AQL::BOUNDS       => [ 'salary' , 'cost' => [ Bound::PROPERTY => 'lines[*].cost' ] ] ,
            AQL::FILTERS      =>
            [
                'salary'  => FilterType::NUMBER ,
                'rows'    => FilterType::ARRAY ,
                'address' => [ AQL::TYPE => Filter::DOCUMENT        , AQL::FILTERS => $document ] ,
                'lines'   => [ AQL::TYPE => Filter::ARRAY_EXPANSION , AQL::FILTERS => $elements ] ,
            ] ,
            AQL::FACETS       =>
            [
                'salary' => [ Facet::TYPE => Facet::FIELD , Facet::OP => 'eq' ] ,
                'pay'    => [ Facet::TYPE => Facet::FIELD , Facet::OP => 'eq' , Facet::PROPERTY => 'salary' ] ,
                'town'   => [ Facet::TYPE => Facet::FIELD , Facet::OP => 'eq' , Facet::PROPERTY => 'address.city' ] ,
                'tags'   => [ Facet::TYPE => Facet::IN ] ,
                'lines'  => [ Facet::TYPE => Facet::ARRAY_COMPLEX , AQL::FIELDS => [ 'cost' ] ] ,
            ] ,
            AQL::GROUPABLE    => [ 'salary' => 'salary' , 'city' => 'address.city' , 'address' => 'address' ] ,
            AQL::SEARCHABLE   => [ 'code' ] ,
            AQL::SORTABLE     => [ 'code' => 'code' ] ,
            ...$locks ,
        ]) ;
    }
}
