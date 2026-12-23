<?php

namespace tests\oihana\arango\models\helpers ;

use oihana\arango\exceptions\RequestValidationException ;

use PHPUnit\Framework\Attributes\DataProvider ;
use PHPUnit\Framework\TestCase ;

use function oihana\arango\models\helpers\assertTimezone ;

/**
 * A timezone the request misspells is refused by name.
 */
final class AssertTimezoneTest extends TestCase
{
    public function testAKnownTimezonePasses() :void
    {
        $this->expectNotToPerformAssertions() ;

        assertTimezone( 'Europe/Paris' ) ;
        assertTimezone( 'UTC' ) ;
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function refused() :array
    {
        return
        [
            'a misspelled name' => [ 'Europe/Pari'  , 'The timezone "Europe/Pari" is unknown.'                    ] ,
            'a wrong case'      => [ 'europe/paris' , 'The timezone "europe/paris" is unknown.'                   ] ,
            'an empty text'     => [ ''             , 'The timezone "" is unknown.'                               ] ,
            'a number'          => [ 2              , 'A timezone is a name, such as "Europe/Paris" : int given.' ] ,
        ] ;
    }

    #[DataProvider( 'refused' )]
    public function testAnUnknownTimezoneIsRefused( mixed $timezone , string $message ) :void
    {
        $this->expectException( RequestValidationException::class ) ;
        $this->expectExceptionMessage( $message ) ;

        assertTimezone( $timezone ) ;
    }
}
