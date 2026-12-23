<?php

namespace tests\oihana\arango\models\helpers\declarations;

use ReflectionException;

use oihana\arango\db\enums\Hydration;
use oihana\reflect\attributes\HydrateKey;
use oihana\reflect\attributes\Transient;
use oihana\reflect\Reflection;

use org\schema\Thing;

use PHPUnit\Framework\Attributes\CoversFunction;
use PHPUnit\Framework\TestCase;

use function oihana\arango\models\helpers\declarations\hydratedKeys;

/**
 * A {@see Thing} with a renamed key, a hidden and a static property.
 */
class HydratedKeysThing extends Thing
{
    #[HydrateKey( 'nick' , 'alias' )]
    public ?string $nickname = null ;

    #[Transient]
    public ?string $cache = null ;

    public static ?string $shared = null ;

    protected ?string $secret = null ;
}

/**
 * The same, outside the Schema.org family.
 */
class HydratedKeysPlain
{
    #[HydrateKey( 'nick' , 'alias' )]
    public ?string $nickname = null ;

    #[Transient]
    public ?string $cache = null ;
}

/**
 * Unit coverage for {@see hydratedKeys()} : what it lists is what each way of building a document really keeps.
 */
#[CoversFunction( 'oihana\arango\models\helpers\declarations\hydratedKeys' )]
final class HydratedKeysTest extends TestCase
{
    private const array DOCUMENT = [ 'name' => 'Ann' , 'nickname' => 'a' , 'nick' => 'b' , 'alias' => 'c' , 'cache' => 'd' , 'secret' => 'e' , 'other' => 'f' ] ;

    /**
     * @param string             $class     The class.
     * @param string             $hydration The hydration mode.
     * @param array<int, string> $expected  The keys kept.
     *
     * @throws ReflectionException
     */
    private function assertKept( string $class , string $hydration , array $expected ) :void
    {
        $this->assertEqualsCanonicalizing( $expected , array_values( array_intersect( array_keys( self::DOCUMENT ) , hydratedKeys( $class , $hydration ) ) ) ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testAThingKeepsTheKeysOfItsPublicProperties() :void
    {
        $this->assertKept( HydratedKeysThing::class , Hydration::CONSTRUCTOR , [ 'name' , 'nickname' , 'cache' ] ) ;

        $built = new HydratedKeysThing( self::DOCUMENT ) ;

        $this->assertSame( 'a' , $built->nickname ) ;
        $this->assertSame( 'd' , $built->cache ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testTheReflectionReadsItsAttributes() :void
    {
        $this->assertKept( HydratedKeysThing::class , Hydration::REFLECTION  , [ 'name' , 'nick' , 'alias' ] ) ;
        $this->assertKept( HydratedKeysPlain::class , Hydration::CONSTRUCTOR , [ 'nick' , 'alias' ] ) ;

        $built = new Reflection()->hydrate( self::DOCUMENT , HydratedKeysPlain::class ) ;

        $this->assertSame( 'b' , $built->nickname ) ;
        $this->assertNull( $built->cache ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testTheTypeAndTheContextAreNeverDropped() :void
    {
        $this->assertContains( '@type'    , hydratedKeys( Thing::class ) ) ;
        $this->assertContains( '@context' , hydratedKeys( Thing::class ) ) ;
    }

    /**
     * @throws ReflectionException
     */
    public function testAStaticPropertyIsNotAKey() :void
    {
        $this->assertNotContains( 'shared' , hydratedKeys( HydratedKeysThing::class ) ) ;
    }

    public function testAnUnknownClassIsRefused() :void
    {
        $this->expectException( ReflectionException::class ) ;
        hydratedKeys( 'acme\Gone' ) ;
    }
}
