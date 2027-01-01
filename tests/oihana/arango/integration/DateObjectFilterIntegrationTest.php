<?php

namespace tests\oihana\arango\integration;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;

use DI\Container;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

use Throwable;

use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArangoConfig;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterType;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\init\initConfig;

/**
 * Live proof that a `DateTime` object in a filter or a facet finds what the same date, written as text, finds.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class DateObjectFilterIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_date_object_filter_it' ;

    private const string ORDERS = 'orders' ;

    /**
     * Three orders : in May, on the first of June at midnight UTC, and in July.
     *
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $orders = $db->collection( self::ORDERS ) ;
        $orders->create() ;

        foreach ( [ 'may' => '2026-05-20T10:00:00.000Z' , 'june' => '2026-06-01T00:00:00.000Z' , 'july' => '2026-07-10T10:00:00.000Z' ] as $key => $date )
        {
            $orders->insert
            ([
                '_key'     => $key ,
                'created'  => $date ,
                'day'      => substr( $date , 0 , 10 ) ,
                'text'     => $date ,
                'delivery' => [ 'on' => $date ] ,
                'dates'    => [ $date ] ,
                'steps'    => [ [ 'on' => $date , 'label' => 'sent' ] ] ,
            ]) ;
        }
    }

    /**
     * @return array<string, array{array, array<int,string>}>
     */
    public static function filters() :array
    {
        $june   = new DateTimeImmutable( '2026-06-01' , new DateTimeZone( 'UTC' ) ) ;
        $paris  = new DateTime( '2026-06-01T02:00:00' , new DateTimeZone( 'Europe/Paris' ) ) ; // the same moment
        $august = new DateTimeImmutable( '2026-08-01' , new DateTimeZone( 'UTC' ) ) ;

        return
        [
            'eq'                        => [ [ 'key' => 'created' , 'val' => $june ]                                                   , [ 'june' ]                 ] ,
            'ne'                        => [ [ 'key' => 'created' , 'op' => 'ne' , 'val' => $june ]                                    , [ 'may' , 'july' ]         ] ,
            'gt'                        => [ [ 'key' => 'created' , 'op' => 'gt' , 'val' => $june ]                                    , [ 'july' ]                 ] ,
            'ge'                        => [ [ 'key' => 'created' , 'op' => 'ge' , 'val' => $june ]                                    , [ 'june' , 'july' ]        ] ,
            'lt'                        => [ [ 'key' => 'created' , 'op' => 'lt' , 'val' => $june ]                                    , [ 'may' ]                  ] ,
            'le'                        => [ [ 'key' => 'created' , 'op' => 'le' , 'val' => $june ]                                    , [ 'may' , 'june' ]         ] ,
            'in'                        => [ [ 'key' => 'created' , 'op' => 'in' , 'val' => [ $june , $august ] ]                      , [ 'june' ]                 ] ,
            'nin'                       => [ [ 'key' => 'created' , 'op' => 'nin' , 'val' => [ $june , $august ] ]                     , [ 'may' , 'july' ]         ] ,
            'between'                   => [ [ 'key' => 'created' , 'op' => 'between' , 'min' => $june , 'max' => $august ]            , [ 'june' , 'july' ]        ] ,
            'another timezone'          => [ [ 'key' => 'created' , 'val' => $paris ]                                                  , [ 'june' ]                 ] ,
            'tz does not move it'       => [ [ 'key' => 'created' , 'val' => $paris , 'tz' => 'Europe/Paris' ]                         , [ 'june' ]                 ] ,
            'tz does not move a list'   => [ [ 'key' => 'created' , 'op' => 'in' , 'val' => [ $paris ] , 'tz' => 'Europe/Paris' ]      , [ 'june' ]                 ] ,
            'inside a group'            => [ [ 'or' , [ 'key' => 'created' , 'op' => 'lt' , 'val' => $june ] , [ 'key' => 'created' , 'op' => 'gt' , 'val' => $june ] ] , [ 'may' , 'july' ] ] ,
            'an attribute of an object' => [ [ 'key' => 'delivery.on' , 'op' => 'ge' , 'val' => $june ]                                , [ 'june' , 'july' ]        ] ,
            'a text attribute'          => [ [ 'key' => 'text' , 'op' => 'ge' , 'val' => $june ]                                       , [ 'june' , 'july' ]        ] ,
            'a list of dates'           => [ [ 'key' => 'dates' , 'op' => 'any.ge' , 'val' => $june ]                                  , [ 'june' , 'july' ]        ] ,
            'a value of a list'         => [ [ 'key' => 'dates' , 'op' => 'any.eq' , 'val' => $june ]                                  , [ 'june' ]                 ] ,
            'a list of objects'         => [ [ 'key' => 'steps[*].on' , 'op' => 'ge' , 'val' => $june ]                                , [ 'june' , 'july' ]        ] ,
            'a match on one field'      => [ [ 'key' => 'steps[*]' , 'match' => [ 'on' => $june ] ]                                    , [ 'june' ]                 ] ,
            'a match on two fields'     => [ [ 'key' => 'steps[*]' , 'match' => [ 'on' => $june , 'label' => 'sent' ] ]                , [ 'june' ]                 ] ,
            'an alt parameter'          => [ [ 'key' => 'created' , 'op' => 'eq' , 'val' => 0 , 'alt' => [ 'dateDiff' , $june , 'day' ] ] , [ 'june' ]              ] ,
            // A full date comes after the day alone : the day is given as text.
            'a day alone, as text'      => [ [ 'key' => 'day' , 'op' => 'ge' , 'val' => $june->format( 'Y-m-d' ) ]                     , [ 'june' , 'july' ]        ] ,
        ] ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'filters' )]
    public function testAFilterReadsADateObject( array $filter , array $expected ) :void
    {
        $this->assertSame( $expected , $this->keys( [ Arango::FILTER => $filter ] ) ) ;
        $this->assertSame( count( $expected ) , $this->orders()->count( [ Arango::FILTER => $filter ] ) ) ;
    }

    /**
     * @return array<string, array{array, array<int,string>}>
     */
    public static function facets() :array
    {
        $june = new DateTimeImmutable( '2026-06-01' , new DateTimeZone( 'UTC' ) ) ;
        $july = new DateTimeImmutable( '2026-07-10T10:00:00' , new DateTimeZone( 'UTC' ) ) ;

        return
        [
            'a value'              => [ [ 'created' => $june ]                                                        , [ 'june' ]          ] ,
            'ge'                   => [ [ 'created' => [ 'op' => 'ge' , 'val' => $june ] ]                            , [ 'june' , 'july' ] ] ,
            'several values'       => [ [ 'created' => [ 'op' => 'in' , 'val' => [ $june , $july ] ] ]                , [ 'june' , 'july' ] ] ,
            'between'              => [ [ 'created' => [ 'op' => 'between' , 'min' => $june , 'max' => $july ] ]      , [ 'june' , 'july' ] ] ,
            'a list'               => [ [ 'dates' => $june ]                                                          , [ 'june' ]          ] ,
        ] ;
    }

    /**
     * @throws Throwable
     */
    #[DataProvider( 'facets' )]
    public function testAFacetReadsADateObject( array $facets , array $expected ) :void
    {
        $this->assertSame( $expected , $this->keys( [ Arango::FACETS => $facets ] ) ) ;
    }

    /**
     * @return array<int,string> The keys of the orders found, the oldest first.
     *
     * @throws Throwable
     */
    private function keys( array $init ) :array
    {
        return array_map( static fn( mixed $order ) :string => ( (array) $order )[ '_key' ] , $this->orders()->list( $init ) ) ;
    }

    /**
     * @throws Throwable
     */
    private function orders() :Documents
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $config = initConfig( basePath : dirname( __DIR__ , 4 ) . '/configs' )[ 'arango' ] ;

        return new Documents( $container ,
        [
            Arango::DATABASE  => new ArangoDB( [ ...$config , ArangoConfig::DATABASE => self::$database ] , new NullLogger() ) ,
            AQL::LAZY         => false ,
            AQL::COLLECTION   => self::ORDERS ,
            AQL::SORTABLE     => [ 'created' ] ,
            AQL::SORT_DEFAULT => 'created' ,
            AQL::FILTERS      =>
            [
                'created'  => FilterType::DATE ,
                'day'      => FilterType::DATE ,
                'text'     => FilterType::STRING ,
                'dates'    => FilterType::ARRAY ,
                'delivery' => [ AQL::TYPE => Filter::DOCUMENT , AQL::FILTERS => [ 'on' => FilterType::DATE ] ] ,
                'steps'    => [ AQL::TYPE => Filter::ARRAY_EXPANSION , AQL::FILTERS => [ 'on' => FilterType::DATE , 'label' => FilterType::STRING ] ] ,
            ] ,
            AQL::FACETS =>
            [
                'created' => [ Facet::TYPE => Facet::FIELD ] ,
                'dates'   => [ Facet::TYPE => Facet::IN ] ,
            ] ,
        ]) ;
    }
}
