<?php

namespace tests\oihana\arango\integration;

use oihana\arango\clients\collection\enums\CollectionType;
use oihana\arango\clients\Database;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

use function oihana\arango\db\helpers\aqlDocument;
use function oihana\arango\db\helpers\aqlString;
use function oihana\arango\db\helpers\aqlValue;
use function oihana\arango\db\operations\aqlTraversal;

/**
 * A PHP value written in a query comes back from the server as it was given.
 *
 * Skipped when no ArangoDB is reachable (see {@see IntegrationTestCase}).
 *
 * @group integration
 */
#[Group( 'integration' )]
final class LiteralIntegrationTest extends IntegrationTestCase
{
    protected static string $database = 'oihana_literal_it' ;

    /**
     * @throws ArangoException
     */
    protected static function seed( Database $db ) :void
    {
        $people = $db->collection( 'people' ) ;
        $people->create() ;
        $people->insert( [ '_key' => "o'neil" ] ) ;
        $people->insert( [ '_key' => 'ada'    ] ) ;

        $knows = $db->collection( 'knows' ) ;
        $knows->create( [ 'type' => CollectionType::EDGE ] ) ;
        $knows->insert( [ '_from' => "people/o'neil" , '_to' => 'people/ada' ] ) ;
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function texts() :array
    {
        return
        [
            'a backslash'                        => [ 'C:\\new\\table'  ] ,
            'a backslash, last'                  => [ 'C:\\'            ] ,
            'an apostrophe'                      => [ "l'été"           ] ,
            'a backslash, then an apostrophe'    => [ "a\\'b"           ] ,
            'double quotes'                      => [ 'say "hi"'        ] ,
            'several lines'                      => [ "a\r\nb\tc"       ] ,
            'an escape that is not one'          => [ '\\u0041'         ] ,
            'more than two bytes'                => [ '木 🌳'             ] ,
            'two quoted words'                   => [ "'one' and 'two'" ] ,
            'an apostrophe that closes nothing'  => [ "x' , 1 , 'y"     ] ,
            'the same, after a backslash'        => [ "x\\' , 1 , \\'y" ] ,
        ] ;
    }

    /**
     * @throws ArangoException
     */
    #[DataProvider( 'texts' )]
    public function testATextComesBackAsItWas( string $text ) :void
    {
        $this->assertSame( [ $text ]                , $this->read( aqlValue( $text )                   ) ) ;
        $this->assertSame( [ $text ]                , $this->read( aqlString( $text )                  ) ) ;
        $this->assertSame( [ [ 'x' => [ $text ] ] ] , $this->read( aqlDocument( [ 'x' => [ $text ] ] ) ) ) ;
    }

    /**
     * @return array<string,array{0:int|float}>
     */
    public static function numbers() :array
    {
        return
        [
            'many digits'  => [ 1234567890.1234567 ] ,
            'a tenth'      => [ 0.1                ] ,
            'a third'      => [ 1 / 3              ] ,
            'very large'   => [ 1.7e308            ] ,
            'very small'   => [ 2.5e-300           ] ,
            'negative'     => [ -12.75             ] ,
            'an integer'   => [ PHP_INT_MAX        ] ,
        ] ;
    }

    /**
     * @throws ArangoException
     */
    #[DataProvider( 'numbers' )]
    public function testANumberComesBackAsItWas( int|float $number ) :void
    {
        $this->assertSame( [ $number ] , $this->read( aqlValue( $number ) ) ) ;
    }

    /**
     * An apostrophe is allowed in a `_key`.
     *
     * @throws ArangoException
     */
    public function testATraversalStartsFromAKeyThatHoldsAnApostrophe() :void
    {
        $aql = aqlTraversal( [ AQL::START_VERTEX => "people/o'neil" , AQL::EDGE_COLLECTION => 'knows' ] ) . ' RETURN vertex._key' ;

        $this->assertSame( [ 'ada' ] , iterator_to_array( self::$db->query( $aql ) , false ) ) ;
    }

    /**
     * @return array<int,mixed>
     *
     * @throws ArangoException
     */
    private function read( string $expression ) :array
    {
        return iterator_to_array( self::$db->query( 'RETURN ' . $expression ) , false ) ;
    }
}
