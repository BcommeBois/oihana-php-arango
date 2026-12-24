<?php

namespace tests\oihana\arango\enums;

use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use Throwable;

use function oihana\arango\db\helpers\aqlFields;

/**
 * Holds `Filter::PROJECTED` to what {@see aqlFields()} really does.
 */
#[CoversClass( Filter::class )]
final class FilterTest extends TestCase
{
    /**
     * @return array<string, array{string}>
     */
    public static function filters() :array
    {
        $filters = array_filter( Filter::getAll() , is_string( ... ) ) ;

        return array_combine( $filters , array_map( static fn( string $filter ) :array => [ $filter ] , $filters ) ) ;
    }

    #[DataProvider( 'filters' )]
    public function testAProjectedFilterIsOneThatChangesTheProjection( string $filter ) :void
    {
        $this->assertSame( in_array( $filter , Filter::PROJECTED , true ) , $this->project( $filter ) !== $this->project( 'unknown' ) ) ;
    }

    private function project( string $filter ) :?string
    {
        try
        {
            $field = [ Field::FILTER => $filter , Field::UNIQUE => 'variable' , Field::FIELDS => [ 'city' => null ] ] ;

            return aqlFields( [ 'name' => $field ] , init : [ Arango::LANG => 'fr' ] ) ;
        }
        catch ( Throwable $exception ) // a filter that asks for more than its name is applied too.
        {
            return $exception::class ;
        }
    }
}
