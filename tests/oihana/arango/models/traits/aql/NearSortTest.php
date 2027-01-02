<?php

namespace tests\oihana\arango\models\traits\aql;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionException;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\enums\Field;
use oihana\arango\models\Documents;
use oihana\arango\models\enums\filters\FilterParam;

/**
 * Tests for the `?near=` distance sorting in SortTrait.
 */
class NearSortTest extends TestCase
{
    private Container $container;
    private Documents $model;
    private array $binds;

    /**
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    protected function setUp(): void
    {
        $container = new Container() ;

        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $this->container = $container ;

        $this->model = $this->modelWithSortable( [ 'name' , 'geo' ] ) ;

        $this->binds = [] ;
    }

    /**
     * Build a Documents model with a given `?sort=`/`?near=` whitelist.
     *
     * @throws DependencyException
     * @throws NotFoundException
     */
    private function modelWithSortable( array $sortable ): Documents
    {
        return new Documents( $this->container ,
        [
            AQL::COLLECTION => 'testCollection' ,
            AQL::LAZY       => false ,
            AQL::SORTABLE   => $sortable ,
        ]);
    }

    private function near(): array
    {
        return [ FilterParam::KEY => 'geo' , 'latitude' => 48.8566 , 'longitude' => 2.3522 ] ;
    }

    public function testNearAloneDefaultsToDistanceAsc(): void
    {
        $init = [ Arango::NEAR => $this->near() ] ;

        $result = $this->model->prepareSort( $init , binds: $this->binds ) ;

        $this->assertStringContainsString( 'DISTANCE(doc.geo.latitude,doc.geo.longitude,' , $result ) ;
        $this->assertStringContainsString( 'ASC' , $result ) ;
        $this->assertStringNotContainsString( 'DESC' , $result ) ;
        $this->assertContains( 48.8566 , $this->binds ) ;
        $this->assertContains( 2.3522 , $this->binds ) ;
    }

    /**
     * A caller who gives a position asks for the nearest first : the default sort of the model answers
     * only when nothing is asked for. The point was ignored, without a word.
     */
    public function testNearAloneOutranksTheDefaultSort(): void
    {
        $this->model->sortDefault = '-name' ;

        foreach ( [ null , '' , [] ] as $sort )
        {
            $this->binds = [] ;
            $result = $this->model->prepareSort( [ Arango::NEAR => $this->near() , Arango::SORT => $sort ] , binds: $this->binds ) ;

            $this->assertMatchesRegularExpression( '/^DISTANCE\([^()]+\) ASC$/' , $result , json_encode( $sort ) ) ;
            $this->assertCount( 2 , $this->binds ) ;
        }
    }

    /**
     * A sort that resolves to nothing is worth no sort : the point then has its turn.
     */
    public function testNearAnswersForASortThatResolvedToNothing(): void
    {
        $this->model->sortDefault = '-name' ;

        $result = $this->model->prepareSort( [ Arango::NEAR => $this->near() , Arango::SORT => 'price' ] , binds: $this->binds ) ;

        $this->assertStringStartsWith( 'DISTANCE(' , $result ) ;
    }

    /**
     * A point that cannot be used leaves the default sort in place, and binds nothing.
     */
    public function testAPointThatCannotBeUsedLeavesTheDefaultSort(): void
    {
        $this->model->sortDefault = '-name' ;

        $points =
        [
            'undeclared key' => [ ...$this->near() , FilterParam::KEY => 'location' ] ,
            'empty'          => [] ,
        ] ;

        foreach ( $points as $case => $near )
        {
            foreach ( [ null , '' , 'distance' ] as $sort )
            {
                $this->assertSame( 'doc.name DESC' , $this->model->prepareSort( [ Arango::NEAR => $near , Arango::SORT => $sort ] , binds: $this->binds ) , $case ) ;
                $this->assertSame( [] , $this->binds , $case ) ;
            }
        }
    }

    /**
     * The default sort of a call is read before the one of the model, and passes the same whitelist.
     */
    public function testTheDefaultSortOfTheCallComesBeforeTheOneOfTheModel(): void
    {
        $this->model->sortDefault = 'name' ;

        $sort = fn( array $init ) :?string => $this->model->prepareSort( $init , binds: $this->binds ) ;

        $this->assertSame( 'doc.name DESC' , $sort( [ AQL::SORT_DEFAULT => '-name' ] ) ) ;
        $this->assertSame( 'doc.name DESC' , $sort( [ AQL::SORT_DEFAULT => '-name' , Arango::SORT => 'price' ] ) ) ;
        $this->assertSame( 'doc.name ASC'  , $sort( [ AQL::SORT_DEFAULT => 'price' ] ) ) ;
        $this->assertSame( 'doc.name ASC'  , $sort( [ AQL::SORT_DEFAULT => null ] ) ) ;
    }

    public function testNearWithExplicitDistance(): void
    {
        $init = [ Arango::SORT => 'distance' , Arango::NEAR => $this->near() ] ;

        $result = $this->model->prepareSort( $init , binds: $this->binds ) ;

        $this->assertStringContainsString( 'DISTANCE(doc.geo.latitude,doc.geo.longitude,' , $result ) ;
        $this->assertStringContainsString( 'ASC' , $result ) ;
    }

    public function testNearWithDescDistance(): void
    {
        $init = [ Arango::SORT => '-distance' , Arango::NEAR => $this->near() ] ;

        $result = $this->model->prepareSort( $init , binds: $this->binds ) ;

        $this->assertStringContainsString( 'DESC' , $result ) ;
    }

    public function testNearDistanceThenName(): void
    {
        $init = [ Arango::SORT => 'distance,name' , Arango::NEAR => $this->near() ] ;

        $result = $this->model->prepareSort( $init , binds: $this->binds ) ;

        $this->assertStringContainsString( 'doc.name ASC' , $result ) ;
        $this->assertLessThan
        (
            strpos( $result , 'doc.name' ) ,
            strpos( $result , 'DISTANCE' ) ,
            'distance must be ordered before name'
        );
    }

    public function testExplicitSortWithoutDistanceIgnoresNear(): void
    {
        $init = [ Arango::SORT => 'name' , Arango::NEAR => $this->near() ] ;

        $result = $this->model->prepareSort( $init , binds: $this->binds ) ;

        $this->assertSame( 'doc.name ASC' , $result ) ;
        $this->assertStringNotContainsString( 'DISTANCE' , $result ) ;
        $this->assertNotContains( 48.8566 , $this->binds ) ;
    }

    public function testDistanceWithoutNearIsDropped(): void
    {
        $init = [ Arango::SORT => 'distance' ] ;

        $result = $this->model->prepareSort( $init , binds: $this->binds ) ;

        $this->assertSame( '' , $result ) ;
        $this->assertStringNotContainsString( 'DISTANCE' , $result ) ;
    }

    public function testNearWithoutBindsIsInert(): void
    {
        // No $binds passed → near sorting cannot bind, so it is disabled.
        $init = [ Arango::NEAR => $this->near() ] ;

        $result = $this->model->prepareSort( $init ) ;

        $this->assertStringNotContainsString( 'DISTANCE' , $result ) ;
    }

    public function testNearWithShortAliases(): void
    {
        $init = [ Arango::NEAR => [ FilterParam::KEY => 'geo' , 'lat' => 48.8566 , 'lng' => 2.3522 ] ] ;

        $result = $this->model->prepareSort( $init , binds: $this->binds ) ;

        $this->assertStringContainsString( 'DISTANCE(doc.geo.latitude,doc.geo.longitude,' , $result ) ;
        $this->assertContains( 48.8566 , $this->binds ) ;
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function unreadablePoints(): array
    {
        $point  = [ 'latitude' => 48.8566 , 'longitude' => 2.3522 ] ;
        $shape  = 'The near point is given as {"key":…,"latitude":…,"longitude":…}, %s given.' ;
        $key    = 'The near point needs a "key"' ;
        $number = 'The near point needs a "latitude" and a "longitude", two numbers.' ;

        return
        [
            'a JSON text'              => [ '{"key":"geo","latitude":48.8566,"longitude":2.3522}' , sprintf( $shape , 'string'   ) ] ,
            'an empty text'            => [ ''                                                     , sprintf( $shape , 'string'   ) ] ,
            'an object'                => [ (object) [ 'key' => 'geo' , ...$point ]                , sprintf( $shape , 'stdClass' ) ] ,
            'a boolean'                => [ false                                                  , sprintf( $shape , 'bool'     ) ] ,
            'no key'                   => [ $point                                                 , $key    ] ,
            'an empty key'             => [ [ 'key' => '' , ...$point ]                            , $key    ] ,
            'a key that is not a text' => [ [ 'key' => 3 , ...$point ]                             , $key    ] ,
            'a list'                   => [ [ 48.8566 , 2.3522 ]                                   , $key    ] ,
            'no coordinate'            => [ [ 'key' => 'geo' ]                                     , $number ] ,
            'no longitude'             => [ [ 'key' => 'geo' , 'latitude' => 48.8566 ]             , $number ] ,
            'a null latitude'          => [ [ 'key' => 'geo' , ...$point , 'latitude' => null ]    , $number ] ,
            'a coordinate as a text'   => [ [ 'key' => 'geo' , ...$point , 'latitude' => '48.85' ] , $number ] ,
            'an undeclared key too'    => [ [ 'key' => 'location' , 'latitude' => 48.8566 ]        , $number ] ,
        ] ;
    }

    /**
     * Dropped, the list would come back in its usual order as if it were the nearest first — whatever the sort, and with or without binds.
     */
    #[DataProvider( 'unreadablePoints' )]
    public function testAPointThatIsNotWholeIsRefused( mixed $near , string $message ): void
    {
        foreach ( [ null , '' , 'distance' , 'name' ] as $sort )
        {
            foreach ( [ true , false ] as $bound )
            {
                $init = [ Arango::NEAR => $near , Arango::SORT => $sort ] ;

                try
                {
                    $bound ? $this->model->prepareSort( $init , binds: $this->binds ) : $this->model->prepareSort( $init ) ;
                    $this->fail( 'The point should be refused.' ) ;
                }
                catch ( RequestValidationException $error )
                {
                    $this->assertSame( 400 , $error->getCode() ) ;
                    $this->assertStringStartsWith( $message , $error->getMessage() ) ;
                    $this->assertSame( [] , $this->binds ) ;
                }
            }
        }
    }

    public function testAWholeNumberIsACoordinate(): void
    {
        $init = [ Arango::NEAR => [ FilterParam::KEY => 'geo' , 'latitude' => 48 , 'longitude' => 0 ] ] ;

        $this->assertStringContainsString( 'DISTANCE(' , $this->model->prepareSort( $init , binds: $this->binds ) ) ;
        $this->assertSame( [ 48 , 0 ] , array_values( $this->binds ) ) ;
    }

    public function testSortIgnoresEmptySegments(): void
    {
        // A trailing comma yields an empty criterion that must be skipped.
        $init = [ Arango::SORT => 'name,' ] ;

        $result = $this->model->prepareSort( $init ) ;

        $this->assertSame( 'doc.name ASC' , $result ) ;
    }

    public function testNearWithCustomDocRef(): void
    {
        $init = [ Arango::NEAR => $this->near() ] ;

        $result = $this->model->prepareSort( $init , docRef: 'vertex', binds: $this->binds ) ;

        $this->assertStringContainsString( 'vertex.geo.latitude' , $result ) ;
        $this->assertStringNotContainsString( 'doc.geo.latitude' , $result ) ;
    }

    public function testNearWithUnsafeKeyIsDropped(): void
    {
        // Fail-closed: an unsafe key is not whitelisted, so it is dropped — no
        // exception, no injection, no distance sort.
        $init = [ Arango::NEAR => [ FilterParam::KEY => 'geo || 1==1' , 'latitude' => 48.85 , 'longitude' => 2.35 ] ] ;

        $result = $this->model->prepareSort( $init , binds: $this->binds ) ;

        $this->assertSame( '' , $result ) ;
        $this->assertStringNotContainsString( 'DISTANCE' , $result ) ;
    }

    public function testNearKeyNotWhitelistedYieldsNoDistance(): void
    {
        // The model whitelists 'geo' only; a different geo key is refused.
        $init = [ Arango::NEAR => [ FilterParam::KEY => 'location' , 'latitude' => 48.85 , 'longitude' => 2.35 ] ] ;

        $result = $this->model->prepareSort( $init , binds: $this->binds ) ;

        $this->assertSame( '' , $result ) ;
        $this->assertNotContains( 48.85 , $this->binds ) ;
    }

    public function testNearKeyDeniedByPermissionYieldsNoDistance(): void
    {
        // The geo dimension is permission-gated; a denying authorizer drops the distance sort.
        $model = $this->modelWithSortable
        (
            [ 'geo' => [ Field::PATH => 'geo' , Field::REQUIRES => 'geo:read' ] ]
        ) ;

        $init = [ Arango::NEAR => $this->near() , Arango::AUTHORIZER => fn() => false ] ;

        $result = $model->prepareSort( $init , binds: $this->binds ) ;

        $this->assertSame( '' , $result ) ;
        $this->assertNotContains( 48.8566 , $this->binds ) ;
    }

    public function testNearKeyAllowedByPermissionSorts(): void
    {
        $model = $this->modelWithSortable
        (
            [ 'geo' => [ Field::PATH => 'geo' , Field::REQUIRES => 'geo:read' ] ]
        ) ;

        $init = [ Arango::NEAR => $this->near() , Arango::AUTHORIZER => fn( string $s ) => $s === 'geo:read' ] ;

        $result = $model->prepareSort( $init , binds: $this->binds ) ;

        $this->assertStringContainsString( 'DISTANCE(doc.geo.latitude,doc.geo.longitude,' , $result ) ;
    }

    public function testNearAliasedDeepPathInheritsProjectionRequires(): void
    {
        // The geo key is aliased to a deep path (`geo` → `location.point`) masked by
        // the projection's Field::REQUIRES; the near sort inherits that gate at the
        // resolved path (T3), even without an explicit Field::REQUIRES on the entry.
        $model = new Documents( $this->container ,
        [
            AQL::COLLECTION => 'testCollection' ,
            AQL::LAZY       => false ,
            AQL::SORTABLE   => [ 'geo' => 'location.point' ] ,
            AQL::FIELDS     => [ 'location' => [ Field::FIELDS => [ 'point' => [ Field::REQUIRES => 'geo:read' ] ] ] ] ,
        ]);

        // Denied → no DISTANCE emitted (no location oracle).
        $denied = [ Arango::NEAR => $this->near() , Arango::AUTHORIZER => fn() => false ] ;
        $this->assertSame( '' , $model->prepareSort( $denied , binds: $this->binds ) ) ;

        // Granted → DISTANCE on the resolved deep path.
        $this->binds = [] ;
        $granted = [ Arango::NEAR => $this->near() , Arango::AUTHORIZER => fn( string $s ) => $s === 'geo:read' ] ;
        $this->assertStringContainsString
        (
            'DISTANCE(doc.location.point.latitude,doc.location.point.longitude,' ,
            $model->prepareSort( $granted , binds: $this->binds )
        ) ;
    }

    /**
     * 🚨 **Two addresses equally far from a point is the ordinary case, not the odd one.**
     * A distance order groups them and leaves the group free, so a paginated walk over a
     * radius drifts exactly as any other. The model's tiebreaker closes it, and this also
     * proves the declaration travels the container : `AQL::SORT_TIEBREAK` reaches the model
     * through its definition, like the whitelist it depends on.
     *
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function testTheTiebreakerClosesADistanceOrder(): void
    {
        $model = new Documents( $this->container ,
        [
            AQL::COLLECTION    => 'testCollection' ,
            AQL::LAZY          => false ,
            AQL::SORTABLE      => [ 'geo' , '_key' ] ,
            AQL::SORT_TIEBREAK => '_key' ,
        ]);

        $result = (string) $model->prepareSort( [ Arango::NEAR => $this->near() ] , binds: $this->binds ) ;

        $this->assertStringContainsString( 'DISTANCE(doc.geo.latitude,doc.geo.longitude,' , $result ) ;
        $this->assertStringEndsWith( ', doc._key ASC' , $result ) ;
    }
}
