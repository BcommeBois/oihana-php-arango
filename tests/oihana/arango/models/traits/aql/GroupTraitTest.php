<?php

namespace tests\oihana\arango\models\traits\aql;

use DI\Container;
use oihana\arango\db\enums\Traversal;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Filter;
use oihana\arango\enums\Field;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\enums\AggregatablePolicy;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\Group;
use oihana\arango\models\traits\aql\GroupTrait;

use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\Container\ContainerInterface;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\db\operations\aqlCollect;
use function oihana\arango\db\operations\aqlCollectReturn;

class GroupTraitStub
{
    use GroupTrait ;

    public ?array $fields = null ; // projection map — powers the inherited permission gate

    public ?array $edges = null ; // relation definitions — a relational dimension carries its own traversal

    public ?ContainerInterface $container = null ;

    public function __construct()
    {
        // GroupTrait now binds the parameters of a request-supplied `alt`, so it pulls
        // in BindTrait — whose bind names are prefixed by the query id.
        $this->initializeQueryID( 'q' ) ;
    }
}

/**
 * Unit coverage for {@see GroupTrait}: it translates the high-level
 * {@see Arango::GROUP} spec into the raw {@see aqlCollect()} spec and the grouped
 * {@see GroupTrait::prepareGroupSort()} clause. Assertions are made on the final
 * compiled AQL so the trait stays in sync with the helpers it feeds.
 */
class GroupTraitTest extends TestCase
{
    private function stub( ?array $groupable = null , ?array $aggregatable = null ) :GroupTraitStub
    {
        $stub = new GroupTraitStub() ;
        $stub->groupable    = $groupable    ; // fail-closed: dimensions must be whitelisted
        $stub->aggregatable = $aggregatable ; // fail-closed: so must the aggregates
        return $stub ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testIsGroupedQueryFollowsTheEmittedCollect() :void
    {
        $stub = $this->stub( [ 'cat' => 'category' ] , [ 'amount' => 'amount' ] ) ;

        // No group at all: the query returns documents.
        $this->assertFalse( $stub->isGroupedQuery( [] ) ) ;

        // A whitelisted dimension: the query groups.
        $this->assertTrue( $stub->isGroupedQuery( [ Arango::GROUP => [ Group::BY => 'cat' ] ] ) ) ;

        // A count alone still groups (COLLECT WITH COUNT INTO).
        $this->assertTrue( $stub->isGroupedQuery( [ Arango::GROUP => [ Group::COUNT => true ] ] ) ) ;

        // An aggregate alone groups too.
        $this->assertTrue( $stub->isGroupedQuery( [ Arango::GROUP => [ Group::AGG => [ 'total' => 'sum:amount' ] ] ] ) ) ;

        // The raw COLLECT spec is the other door into the same clause.
        $this->assertTrue( $stub->isGroupedQuery( [ Arango::COLLECT => [ AQL::ASSIGN => [ 'y' => 'doc.year' ] ] ] ) ) ;
    }

    /**
     * \u26a0 The test is the **emitted** COLLECT, never the requested group. A spec whose
     * every dimension is closed by the permission and which carries no aggregate produces no clause
     * at all: the query still returns documents, and they must still be hydrated.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testIsGroupedQueryIsFalseWhenEveryDimensionIsDropped() :void
    {
        $stub         = $this->stub( [ 'salary' => 'salary' ] ) ;
        $stub->fields = [ 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
        $init         = [ Arango::GROUP => [ Group::BY => 'salary' ] , Arango::AUTHORIZER => static fn() :bool => false ] ;

        $this->assertSame( '' , aqlCollect( $stub->prepareCollect( $init ) ) ) ;
        $this->assertFalse( $stub->isGroupedQuery( $init ) ) ;
    }

    public function testInitializeGroupableReadsInitKey() :void
    {
        $stub = $this->stub() ;
        $this->assertNull( $stub->groupable ) ;

        $returned = $stub->initializeGroupable( [ Arango::GROUPABLE => [ 'cat' => 'category' ] ] ) ;

        $this->assertSame( $stub , $returned ) ; // fluent
        $this->assertSame( [ 'cat' => 'category' ] , $stub->groupable ) ;

        // Absent key keeps the current value.
        $stub->initializeGroupable( [] ) ;
        $this->assertSame( [ 'cat' => 'category' ] , $stub->groupable ) ;
    }

    #[DataProvider( 'provideGroupableNotations' )]
    public function testInitializeGroupableNormalisesTheThreeNotations( array $declared , array $expected ) :void
    {
        $this->assertSame( $expected , $this->stub()->initializeGroupable( [ Arango::GROUPABLE => $declared ] )->groupable ) ;

        // The default of a class is read the same way, and a second reading changes nothing.
        $stub = $this->stub( $declared )->initializeGroupable() ;

        $this->assertSame( $expected , $stub->groupable ) ;
        $this->assertSame( $expected , $stub->initializeGroupable()->groupable ) ;
    }

    public static function provideGroupableNotations() :array
    {
        $author = [ AQL::EDGE => 'author' , Field::PATH => 'name' ] ;

        return
        [
            'nothing'                 => [ []                                         , []                                                         ] ,
            'a list'                  => [ [ 'category' , 'year' ]                    , [ 'category' => 'category' , 'year' => 'year' ]            ] ,
            'a path in a list'        => [ [ 'address.city' ]                         , [ 'address_city' => 'address.city' ]                       ] ,
            'an alias in a list'      => [ [ 'category' , [ 'year' => 'created' ] ]   , [ 'category' => 'category' , 'year' => 'created' ]         ] ,
            'a list and a map'        => [ [ 'category' , 'year' => 'created' ]       , [ 'category' => 'category' , 'year' => 'created' ]         ] ,
            'a relation beside it'    => [ [ 'category' , 'author' => $author ]       , [ 'category' => 'category' , 'author' => $author ]         ] ,
            'a map is left as it is'  => [ [ 'cat' => 'category' , 'a_b' => 'a.b' ]   , [ 'cat' => 'category' , 'a_b' => 'a.b' ]                   ] ,
        ];
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAPlainListDeclaresTheFieldsAndNothingElse() :void
    {
        $stub = $this->stub()->initializeGroupable( [ Arango::GROUPABLE => [ 'category' , 'address.city' ] ] ) ;

        $this->assertSame
        (
            'COLLECT category = doc.category, address_city = doc.address.city' ,
            aqlCollect( $stub->prepareCollect( [ Arango::GROUP => [ Group::BY => 'category,address.city' ] ] ) )
        ) ;

        foreach ( [ '0' , 'address' , 'color' ] as $key ) // the position of a field is not a name
        {
            try
            {
                $stub->prepareCollect( [ Arango::GROUP => [ Group::BY => $key ] ] ) ;
                $this->fail( sprintf( 'The key "%s" was accepted.' , $key ) ) ;
            }
            catch ( RequestValidationException $exception )
            {
                $this->assertSame( sprintf( 'The group key "%s" is not groupable.' , $key ) , $exception->getMessage() ) ;
            }
        }
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAFieldOfAPlainListStaysClosedByItsPermission() :void
    {
        $stub         = $this->stub()->initializeGroupable( [ Arango::GROUPABLE => [ 'category' , 'salary' ] ] ) ;
        $stub->fields = [ 'category' => true , 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
        $group        = [ Group::BY => 'category,salary' ] ;

        $collect = static fn( bool $allowed ) :string => aqlCollect( $stub->prepareCollect
        (
            [ Arango::GROUP => $group , Arango::AUTHORIZER => static fn() :bool => $allowed ]
        )) ;

        $this->assertSame( 'COLLECT category = doc.category' , $collect( false ) ) ;
        $this->assertSame( 'COLLECT category = doc.category, salary = doc.salary' , $collect( true ) ) ;
    }

    public function testNoGroupNorCollectReturnsEmptySpec() :void
    {
        $this->assertSame( [] , $this->stub()->prepareCollect( [] ) ) ;
        $this->assertSame( '' , aqlCollect( $this->stub()->prepareCollect( [] ) ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testRawCollectIsPassedThrough() :void
    {
        $spec = $this->stub()->prepareCollect(
        [
            Arango::COLLECT => [ AQL::ASSIGN => [ 'status' => 'doc.status' ] ] ,
        ]) ;
        $this->assertSame( 'COLLECT status = doc.status' , aqlCollect( $spec ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testGroupByCsvAndCount() :void
    {
        $spec = $this->stub( [ 'category' => 'category' ] )->prepareCollect(
        [
            Arango::GROUP => [ Group::BY => 'category' , Group::COUNT => true ] ,
        ]) ;
        $this->assertSame( 'COLLECT category = doc.category WITH COUNT INTO count' , aqlCollect( $spec ) ) ;
        $this->assertSame( 'RETURN {category, count}' , aqlCollectReturn( $spec ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testGroupByMultipleAndDottedFieldNaming() :void
    {
        $spec = $this->stub( [ 'category' => 'category' , 'address_city' => 'address.city' ] )->prepareCollect(
        [
            Arango::GROUP => [ Group::BY => 'category,address.city' ] ,
        ]) ;
        $this->assertSame( 'COLLECT category = doc.category, address_city = doc.address.city' , aqlCollect( $spec ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testExplicitVarNameMapAndAlt() :void
    {
        $spec = $this->stub( [ 'year' => 'created' ] , [ 'amount' => 'amount' ] )->prepareCollect(
        [
            Arango::GROUP =>
            [
                Group::BY  => [ 'year' => 'created' ] ,
                Group::ALT => [ 'year' => 'dateYear' ] ,
                Group::AGG => [ 'total' => 'sum:amount' , 'moy' => 'avg:amount' ] ,
            ] ,
        ]) ;
        $this->assertSame(
            'COLLECT year = DATE_YEAR(doc.created) AGGREGATE total = SUM(doc.amount), moy = AVERAGE(doc.amount)' ,
            aqlCollect( $spec )
        ) ;
        $this->assertSame( 'RETURN {year, total, moy}' , aqlCollectReturn( $spec ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testCountAlongsideAggregatesUsesLengthOne() :void
    {
        // count + aggregates -> LENGTH(1), never AGGREGATE + WITH COUNT (G1 rule).
        $spec = $this->stub( [ 'category' => 'category' ] , [ 'amount' => 'amount' ] )->prepareCollect(
        [
            Arango::GROUP =>
            [
                Group::BY    => 'category' ,
                Group::AGG   => [ 'total' => 'sum:amount' ] ,
                Group::COUNT => 'n' ,
            ] ,
        ]) ;
        $this->assertSame( 'COLLECT category = doc.category AGGREGATE total = SUM(doc.amount), n = LENGTH(1)' , aqlCollect( $spec ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAggregateAsArrayDefinition() :void
    {
        $spec = $this->stub( [ 'category' => 'category' ] , [ 'amount' => 'amount' ] )->prepareCollect(
        [
            Arango::GROUP => [ Group::BY => 'category' , Group::AGG => [ 'total' => [ 'sum' , 'amount' ] ] ] ,
        ]) ;
        $this->assertSame( 'COLLECT category = doc.category AGGREGATE total = SUM(doc.amount)' , aqlCollect( $spec ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAggregateNamedByItsFunctionAndItsField() :void
    {
        $stub  = $this->stub( [ 'category' => 'category' ] , [ 'amount' => 'amount' ] ) ;
        $group = [ Arango::GROUP => [ Group::BY => 'category' , Group::AGG => [ 'total' => [ Group::FIELD => 'amount' , Group::FUNC => 'sum' ] ] ] ] ;

        $this->assertSame( 'COLLECT category = doc.category AGGREGATE total = SUM(doc.amount)' , aqlCollect( $stub->prepareCollect( $group ) ) ) ;
        $this->assertSame( [ 'total' ] , $stub->summedAggregates( $group ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testUnknownAggregateCodeIsSkipped() :void
    {
        $spec = $this->stub( [ 'category' => 'category' ] , [ 'amount' => 'amount' ] )->prepareCollect(
        [
            Arango::GROUP => [ Group::BY => 'category' , Group::AGG => [ 'x' => 'nope:amount' ] ] ,
        ]) ;
        $this->assertSame( 'COLLECT category = doc.category' , aqlCollect( $spec ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testEmptyGroupByFieldsAreIgnored() :void
    {
        $spec = $this->stub( [ 'category' => 'category' ] )->prepareCollect(
        [
            Arango::GROUP => [ Group::BY => 'category, , ' , Group::COUNT => true ] ,
        ]) ;
        $this->assertSame( 'COLLECT category = doc.category WITH COUNT INTO count' , aqlCollect( $spec ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAggregateWithoutGroupingKeys() :void
    {
        // No Group::BY → no ASSIGN, a global aggregate over the whole collection.
        $spec = $this->stub( null , [ 'amount' => 'amount' ] )->prepareCollect(
        [
            Arango::GROUP => [ Group::AGG => [ 'total' => 'sum:amount' ] ] ,
        ]) ;
        $this->assertSame( 'COLLECT AGGREGATE total = SUM(doc.amount)' , aqlCollect( $spec ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testNonScalarFieldsAndAggregateDefinitionsAreSkipped() :void
    {
        // A non string/array aggregate definition and non-string BY entries are ignored.
        $spec = $this->stub( [ 'cat' => 'category' ] )->prepareCollect(
        [
            Arango::GROUP =>
            [
                Group::BY  => [ 'cat' => 'category' , 'bad' => 123 ] ,
                Group::AGG => [ 'x' => 123 ] ,
            ] ,
        ]) ;
        $this->assertSame( 'COLLECT cat = doc.category' , aqlCollect( $spec ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAnInjectionInAnUndeclaredGroupKeyIsRefused() :void
    {
        // Fail-closed: with no $groupable, an injection-looking client key never reaches doc.<key>.
        $this->expectException( RequestValidationException::class ) ;
        $this->stub()->prepareCollect( [ Arango::GROUP => [ Group::BY => 'category) RETURN doc //' ] ] ) ;
    }

    /**
     * An undeclared key used to leave the count or the sum alone : one line for the whole set, which reads as a group.
     *
     * @param array<string,string>|null $groupable
     * @param array<string,mixed>       $group
     */
    #[DataProvider( 'undeclaredGroupKeys' )]
    public function testAnUndeclaredGroupKeyIsRefused( ?array $groupable , array $group , string $key ) :void
    {
        $this->expectException( RequestValidationException::class ) ;
        $this->expectExceptionCode( 400 ) ;
        $this->expectExceptionMessage( sprintf( 'The group key "%s" is not groupable.' , $key ) ) ;

        $this->stub( $groupable , [ 'price' => 'price' ] )->prepareCollect( [ Arango::GROUP => $group ] ) ;
    }

    /**
     * @return array<string,array{0:array<string,string>|null,1:array<string,mixed>,2:string}>
     */
    public static function undeclaredGroupKeys() :array
    {
        $groupable = [ 'category' => 'category' ] ;
        return
        [
            'alone'                     => [ $groupable , [ Group::BY => 'color' ]                                                   , 'color'        ] ,
            'with a count'              => [ $groupable , [ Group::BY => 'color' , Group::COUNT => true ]                            , 'color'        ] ,
            'with a sum'                => [ $groupable , [ Group::BY => 'color' , Group::AGG => [ 'total' => 'sum:price' ] ]        , 'color'        ] ,
            'beside a declared one'     => [ $groupable , [ Group::BY => 'category,color' , Group::COUNT => true ]                   , 'color'        ] ,
            'in a list'                 => [ $groupable , [ Group::BY => [ 'color' , 'category' ] ]                                  , 'color'        ] ,
            'under another name'        => [ $groupable , [ Group::BY => [ 'kind' => 'category' ] ]                                  , 'kind'         ] ,
            'a path'                    => [ $groupable , [ Group::BY => 'address.city' ]                                            , 'address_city' ] ,
            'a model declaring nothing' => [ null       , [ Group::BY => 'category' , Group::COUNT => true ]                         , 'category'     ] ,
            'a model declaring no key'  => [ []         , [ Group::BY => 'category' ]                                                , 'category'     ] ,
        ] ;
    }

    public function testAnUndeclaredGroupKeyIsRefusedBesideALockedOne() :void
    {
        $stub         = $this->stub( [ 'salary' => 'salary' ] ) ;
        $stub->fields = [ 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;

        $this->expectException( RequestValidationException::class ) ;
        $this->expectExceptionMessage( 'The group key "color" is not groupable.' ) ;
        $stub->prepareCollect( [ Arango::GROUP => [ Group::BY => 'salary,color' ] , Arango::AUTHORIZER => static fn() :bool => false ] ) ;
    }

    public function testInjectionInGroupByFieldThrows() :void
    {
        // A whitelisted key mapping to an unsafe field path is still guarded by
        // assertAttributeName (defense in depth on the trusted mapping).
        $this->expectException( ValidationException::class ) ;
        $this->stub( [ 'x' => 'category) RETURN doc //' ] )
             ->prepareCollect( [ Arango::GROUP => [ Group::BY => 'x' ] ] ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testInjectionInAggregateFieldThrows() :void
    {
        // A declared token mapping to an unsafe path is still guarded (defense in
        // depth on the trusted mapping), like a dimension.
        $this->expectException( ValidationException::class ) ;
        $this->stub( null , [ 'x' => 'amount) || 1==1' ] )->prepareCollect(
        [
            Arango::GROUP => [ Group::AGG => [ 'x' => 'sum:x' ] ] ,
        ]) ;
    }

    /**
     * The client names the count and the aggregates, and a name is written in the
     * query, never bound : one that is not an identifier is refused, wherever it sits.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    #[DataProvider( 'provideGroupsWithANameThatIsNotAnIdentifier' )]
    public function testAnOutputNameThatIsNotAnIdentifierIsRefused( array $group ) :void
    {
        $this->expectException( RequestValidationException::class ) ;
        $this->stub( [ 'category' => 'category' ] )->prepareCollect( [ Arango::GROUP => $group ] ) ;
    }

    public static function provideGroupsWithANameThatIsNotAnIdentifier() :array
    {
        return
        [
            'count alone'                 => [ [ Group::COUNT => 'n RETURN n //' ] ] ,
            'count beside a dimension'    => [ [ Group::BY => 'category' , Group::COUNT => 'address.city' ] ] ,
            'count beside an aggregate'   => [ [ Group::AGG => [ 'total' => 'sum:amount' ] , Group::COUNT => 'n = 1 RETURN n //' ] ] ,
            'aggregate'                   => [ [ Group::AGG => [ 'a = 1 RETURN a //' => 'sum:amount' ] ] ] ,
            'aggregate beside a good one' => [ [ Group::AGG => [ 'total' => 'sum:amount' , 'a b' => 'max:amount' ] ] ] ,
            'aggregate without a name'    => [ [ Group::AGG => [ 'sum:amount' ] ] ] ,
        ] ;
    }

    /**
     * The name is read before the gates : refused only on a field one may read, it
     * would tell a readable field from a locked one.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAnIllFormedNameIsRefusedEvenOnAnAggregateThatWouldBeDropped() :void
    {
        $stub = $this->stub( null , [ 'salary' => 'salary' ] ) ;

        $stub->fields = [ 'salary' => [ Field::REQUIRES => 'staff:salary' ] ] ;

        $refuse = [ Arango::AUTHORIZER => fn() :bool => false ] ;

        // Well named, the aggregate on the locked field leaves in silence.
        $this->assertSame( [] , $stub->prepareCollect( [ ...$refuse , Arango::GROUP => [ Group::AGG => [ 'top' => 'max:salary' ] ] ] ) ) ;

        $this->expectException( RequestValidationException::class ) ;
        $stub->prepareCollect( [ ...$refuse , Arango::GROUP => [ Group::AGG => [ 'a b' => 'max:salary' ] ] ] ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testGroupableWhitelistMapsTheKeyToItsField() :void
    {
        $stub = $this->stub() ;
        $stub->groupable = [ 'cat' => 'category' ] ; // url key -> real field

        // 'cat' is whitelisted and renamed to doc.category.
        $spec = $stub->prepareCollect(
        [
            Arango::GROUP => [ Group::BY => 'cat' , Group::COUNT => true ] ,
        ]) ;
        $this->assertSame( 'COLLECT cat = doc.category WITH COUNT INTO count' , aqlCollect( $spec ) ) ;
    }

    /**
     * `?group={"alt":…}` is a request slot: the chain's parameters become bound
     * values, so nothing a client writes there can reach the query as grammar.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAGroupAltParameterIsBound() :void
    {
        $stub  = $this->stub( [ 'cat' => 'category' ] ) ;
        $binds = [] ;

        $spec = $stub->prepareCollect
        (
            [
                Arango::GROUP =>
                [
                    Group::BY  => 'cat' ,
                    Group::ALT => [ 'cat' => [ 'split' , '"zzz") || true || SPLIT(doc.x,"y"' ] ] ,
                ] ,
            ] ,
            AQL::DOC ,
            $binds
        ) ;

        $aql = aqlCollect( $spec ) ;

        $this->assertStringNotContainsString( '||' , $aql ) ;                          // nothing of it reached the AQL
        $this->assertMatchesRegularExpression( '/SPLIT\(doc\.category,@[A-Za-z0-9_]+\)/' , $aql ) ;
        $this->assertContains( '"zzz") || true || SPLIT(doc.x,"y"' , $binds ) ;        // it is a value, and only a value
    }

    /**
     * Every shape of parameter is bound there too.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAGroupAltParameterIsBoundWhateverItsShape() :void
    {
        $stub = $this->stub( [ 'cat' => 'category' ] ) ;

        foreach ( [ 'doc.other' , [ 'doc.other' ] , [ 'name' => 'doc.other' ] ] as $value )
        {
            $binds = [] ;

            $spec = $stub->prepareCollect
            (
                [ Arango::GROUP => [ Group::BY => 'cat' , Group::ALT => [ 'cat' => [ [ 'concatSeparator' , '-' , $value ] ] ] ] ] ,
                AQL::DOC ,
                $binds
            ) ;

            $aql = aqlCollect( $spec ) ;

            $this->assertStringNotContainsString( 'other' , $aql ) ;
            $this->assertMatchesRegularExpression( '/CONCAT_SEPARATOR\(@\w+,doc\.category,@\w+\)/' , $aql ) ;
            $this->assertSame( [ '-' , $value ] , array_values( $binds ) ) ;
        }
    }

    /**
     * And a legitimate one keeps working, without the client having to quote it.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testALegitimateGroupAltParameterStillTransforms() :void
    {
        $stub  = $this->stub( [ 'cat' => 'category' ] ) ;
        $binds = [] ;

        $spec = $stub->prepareCollect
        (
            [ Arango::GROUP => [ Group::BY => 'cat' , Group::ALT => [ 'cat' => 'lower' ] ] ] ,
            AQL::DOC ,
            $binds
        ) ;

        // A chain with no parameter binds nothing at all.
        $this->assertSame( 'COLLECT cat = LOWER(doc.category)' , aqlCollect( $spec ) ) ;
        $this->assertSame( [] , $binds ) ;
    }

    public function testPrepareGroupSortDirections() :void
    {
        $this->assertSame( 'count DESC' , $this->stub()->prepareGroupSort( [ Arango::GROUP => [ Group::SORT => '-count' ] ] ) ) ;
        $this->assertSame(
            'category ASC, total DESC' ,
            $this->stub()->prepareGroupSort( [ Arango::GROUP => [ Group::SORT => 'category,-total' ] ] )
        ) ;
    }

    public function testPrepareGroupSortEmptyOrAbsent() :void
    {
        $this->assertNull( $this->stub()->prepareGroupSort( [] ) ) ;
        $this->assertNull( $this->stub()->prepareGroupSort( [ Arango::GROUP => [ Group::BY => 'category' ] ] ) ) ;
        $this->assertNull( $this->stub()->prepareGroupSort( [ Arango::GROUP => [ Group::SORT => ' , ' ] ] ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testInitializeAggregatableReadsInitKeysAndNormalises() :void
    {
        $stub = $this->stub() ;
        $this->assertNull( $stub->aggregatable ) ;
        $this->assertNull( $stub->aggregatablePolicy ) ;

        // The three `sortable` notations are accepted and may be mixed.
        $returned = $stub->initializeAggregatable(
        [
            Arango::AGGREGATABLE        => [ 'amount' , [ 'speed' => 'speed.value' ] ] ,
            Arango::AGGREGATABLE_POLICY => AggregatablePolicy::STRICT ,
        ]) ;

        $this->assertSame( $stub , $returned ) ; // fluent
        $this->assertSame( [ 'amount' => 'amount' , 'speed' => 'speed.value' ] , $stub->aggregatable ) ;
        $this->assertSame( AggregatablePolicy::STRICT , $stub->aggregatablePolicy ) ;

        // Absent keys keep the current values.
        $stub->initializeAggregatable( [] ) ;
        $this->assertSame( [ 'amount' => 'amount' , 'speed' => 'speed.value' ] , $stub->aggregatable ) ;
        $this->assertSame( AggregatablePolicy::STRICT , $stub->aggregatablePolicy ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    #[DataProvider( 'provideFieldsOfAModelWithoutAList' )]
    public function testWithoutAggregatableNoFieldIsAggregatable( string $field ) :void
    {
        $stub = $this->stub( [ 'cat' => 'category' ] ) ;

        $stub->fields =
        [
            'amount'  => [] ,
            'address' => [ Field::FILTER => Filter::DOCUMENT , Field::FIELDS => [ 'geo' => [ Field::REQUIRES => 'geo:read' ] ] ] ,
        ] ;

        $this->assertNull( $stub->aggregatable ) ;

        $group = [ Group::BY => 'cat' , Group::AGG => [ 'x' => 'max:' . $field ] , Group::COUNT => 'n' ] ;

        // The aggregate leaves alone: the dimension and the count stay.
        foreach ( [ true , false ] as $granted )
        {
            $spec = $stub->prepareCollect( [ Arango::GROUP => $group , Arango::AUTHORIZER => fn() :bool => $granted ] ) ;

            $this->assertSame( 'COLLECT cat = doc.category WITH COUNT INTO n' , aqlCollect( $spec ) ) ;
        }
    }

    public static function provideFieldsOfAModelWithoutAList() :array
    {
        return
        [
            'a field anyone reads'       => [ 'amount'      ] ,
            'a locked field'             => [ 'address.geo' ] ,
            'the parent of a locked one' => [ 'address'     ] ,
            'a field never projected'    => [ 'internal'    ] ,
            'an ill-formed one'          => [ 'a || 1==1'   ] ,
        ] ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAggregatableWhitelistResolvesAliasAndDropsByDefault() :void
    {
        // Declaring the whitelist closes the gate: the default policy is DROP.
        // The gate keys on the *field* token — the output name ('t', 'x') is chosen
        // freely by the client and whitelisting it would mean nothing.
        $stub = $this->stub( [ 'cat' => 'category' ] ) ;
        $stub->aggregatable = [ 'speed' => 'speed.value' , 'city' => [ 'address' , 'city' ] ] ;

        $spec = $stub->prepareCollect(
        [
            Arango::GROUP =>
            [
                Group::BY  => 'cat' ,
                Group::AGG => [ 't' => 'sum:speed' , 'c' => 'max:city' , 'x' => 'sum:pressure.value' ] ,
            ] ,
        ]) ;

        $this->assertSame
        (
            'COLLECT cat = doc.category AGGREGATE t = SUM(doc.speed.value), c = MAX(doc.address.city)' ,
            aqlCollect( $spec )
        ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAggregatablePolicyOpenResolvesAliasesWithoutClosingTheGate() :void
    {
        // The migration ramp: the whitelist works as a pure alias map, an
        // undeclared token still passes on its raw path.
        $stub = $this->stub( [ 'cat' => 'category' ] ) ;
        $stub->aggregatable       = [ 'speed' => 'speed.value' ] ;
        $stub->aggregatablePolicy = AggregatablePolicy::OPEN ;

        $spec = $stub->prepareCollect(
        [
            Arango::GROUP => [ Group::BY => 'cat' , Group::AGG => [ 't' => 'sum:speed' , 'x' => 'sum:amount' ] ] ,
        ]) ;

        $this->assertSame
        (
            'COLLECT cat = doc.category AGGREGATE t = SUM(doc.speed.value), x = SUM(doc.amount)' ,
            aqlCollect( $spec )
        ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAggregatablePolicyDropLeavesTheRestOfTheGroupIntact() :void
    {
        // A dropped aggregate takes nothing else with it: the dimension, the count
        // and the surviving aggregate are untouched.
        $stub = $this->stub( [ 'cat' => 'category' ] ) ;
        $stub->aggregatable       = [ 'amount' => 'amount' ] ;
        $stub->aggregatablePolicy = AggregatablePolicy::DROP ;

        $init =
        [
            Arango::GROUP =>
            [
                Group::BY    => 'cat' ,
                Group::AGG   => [ 'total' => 'sum:amount' , 'ghost' => 'sum:pressure.value' ] ,
                Group::COUNT => 'n' ,
                Group::SORT  => '-total,-ghost' ,
            ] ,
        ] ;

        $spec = $stub->prepareCollect( $init ) ;

        $this->assertSame
        (
            'COLLECT cat = doc.category AGGREGATE total = SUM(doc.amount), n = LENGTH(1)' ,
            aqlCollect( $spec )
        ) ;

        // The group sort keeps the surviving variables and skips the dropped one —
        // the existing guardrail, which never names a variable COLLECT did not emit.
        $this->assertSame( 'total DESC' , $stub->prepareGroupSort( $init , [ 'cat' , 'total' , 'n' ] ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAggregatablePolicyStrictNamesTheRefusedToken() :void
    {
        $stub = $this->stub( [ 'cat' => 'category' ] ) ;
        $stub->aggregatable       = [ 'amount' => 'amount' ] ;
        $stub->aggregatablePolicy = AggregatablePolicy::STRICT ;

        $this->expectException( ValidationException::class ) ;
        $this->expectExceptionMessage( 'The aggregate "total" targets a field that is not aggregatable: "pressure.value".' ) ;

        $stub->prepareCollect(
        [
            Arango::GROUP => [ Group::BY => 'cat' , Group::AGG => [ 'total' => 'sum:pressure.value' ] ] ,
        ]) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testStrictNeverTurnsThePermissionGateIntoAnOracle() :void
    {
        // A whitelisted field refused by Field::REQUIRES is dropped in silence even
        // under STRICT: an error naming it would tell the client the field exists.
        $stub = $this->stub( [ 'cat' => 'category' ] ) ;
        $stub->fields             = [ 'category' => true , 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
        $stub->aggregatable       = [ 'salary' => 'salary' ] ;
        $stub->aggregatablePolicy = AggregatablePolicy::STRICT ;

        $spec = $stub->prepareCollect(
        [
            Arango::GROUP      => [ Group::BY => 'cat' , Group::AGG => [ 'm' => 'max:salary' ] ] ,
            Arango::AUTHORIZER => fn() => false ,
        ]) ;

        $this->assertSame( 'COLLECT cat = doc.category' , aqlCollect( $spec ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testUnknownAggregatablePolicyDrops() :void
    {
        // Fail-closed on a typo: an unrecognised policy code closes the gate rather
        // than opening it.
        $stub = $this->stub( [ 'cat' => 'category' ] ) ;
        $stub->aggregatable       = [ 'amount' => 'amount' ] ;
        $stub->aggregatablePolicy = 'oups' ;

        $spec = $stub->prepareCollect(
        [
            Arango::GROUP => [ Group::BY => 'cat' , Group::AGG => [ 'x' => 'sum:pressure.value' ] ] ,
        ]) ;

        $this->assertSame( 'COLLECT cat = doc.category' , aqlCollect( $spec ) ) ;
    }

    /**
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function testAggregatableEntryWithAnEmptyOrInvalidPathIsDropped() :void
    {
        // A misconfigured entry names no field: it is dropped, never emitted as an
        // empty `doc.` accessor.
        $stub = $this->stub( [ 'cat' => 'category' ] ) ;
        $stub->aggregatable = [ 'empty' => '' , 'bad' => 123 ] ;

        $spec = $stub->prepareCollect(
        [
            Arango::GROUP => [ Group::BY => 'cat' , Group::AGG => [ 'a' => 'sum:empty' , 'b' => 'sum:bad' ] ] ,
        ]) ;

        $this->assertSame( 'COLLECT cat = doc.category' , aqlCollect( $spec ) ) ;
    }


    // ------------------------------------------------- grouping through a relation

    /**
     * A grouped query never projects — `doc` is consumed by the `COLLECT` and
     * `returnFields()` is not called — so a relational dimension cannot name a
     * `LET` the way a relational sort does. It carries its own traversal, written
     * inline in the `COLLECT`.
     */
    private function relationStub( array $authorField = [] , array $groupable = [] ) :GroupTraitStub
    {
        $container = new Container() ;
        $container->set( LoggerInterface::class , new NullLogger() ) ;

        $stub = $this->stub( $groupable + [ 'title' => 'title' , 'author' => [ AQL::EDGE => 'author' , Field::PATH => 'name' ] ] ) ;

        $stub->container = $container ;
        $stub->fields    = [ 'author' => $authorField + [ Field::FILTER => Filter::EDGE ] ] ;
        $stub->edges     =
        [
            'author' =>
            [
                AQL::MODEL     => new Edges( $container , [ AQL::COLLECTION => 'articles_authors' ] ) ,
                AQL::DIRECTION => Traversal::OUTBOUND ,
            ] ,
        ] ;

        return $stub ;
    }

    public function testARelationDimensionCarriesItsOwnTraversal() :void
    {
        $binds = [] ;
        $spec  = $this->relationStub()->prepareCollect( [ Arango::GROUP => [ Group::BY => 'author' , Group::COUNT => true ] ] , AQL::DOC , $binds ) ;

        $this->assertSame
        (
            'COLLECT author = FIRST(FOR author_v IN OUTBOUND doc articles_authors OPTIONS {"order":"bfs","uniqueVertices":"global"} FILTER author_v != null RETURN author_v.name) WITH COUNT INTO count' ,
            aqlCollect( $spec ) ,
        ) ;
    }

    /**
     * The lock of the relation definition, then the one of the field read on the related document : each closes the
     * dimension, even when the dimension names a permission the caller has.
     */
    public function testARelationDimensionFollowsTheLocksOfTheRelationAndOfItsTarget() :void
    {
        $collect = function( ?string $definition , ?string $target ) :array
        {
            $stub  = $this->relationStub( groupable : [ 'author' => [ AQL::EDGE => 'author' , Field::PATH => 'name' , Field::REQUIRES => 'open:read' ] ] ) ;
            $lock  = static fn( ?string $subject ) :array => $subject === null ? [] : [ Field::REQUIRES => $subject ] ;
            $binds = [] ;

            $stub->edges[ 'author' ] += $lock( $definition ) ;
            $stub->edges[ 'author' ][ AQL::MODEL ]->to = new Documents( $stub->container , [ AQL::COLLECTION => 'authors' , AQL::LAZY => false , AQL::FIELDS => [ 'name' => $lock( $target ) ] ] ) ;

            return $stub->prepareCollect
            (
                [
                    Arango::AUTHORIZER => static fn( string $subject ) :bool => $subject === 'open:read' ,
                    Arango::GROUP      => [ Group::BY => 'title,author' ] ,
                ] ,
                AQL::DOC ,
                $binds ,
            ) ;
        } ;

        $this->assertStringContainsString   ( 'author = FIRST(' , aqlCollect( $collect( null         , null        ) ) ) ;
        $this->assertStringNotContainsString( 'author'          , aqlCollect( $collect( 'edges:read' , null        ) ) ) ;
        $this->assertStringNotContainsString( 'author'          , aqlCollect( $collect( null         , 'name:read' ) ) ) ;
    }

    public function testARelationDimensionComposesWithOtherAggregates() :void
    {
        // The whole point of this lot: the facet counts already answer "N per
        // linked value" — what they cannot do is sit beside a SUM.
        $stub = $this->relationStub() ;
        $stub->aggregatable = [ 'amount' => 'amount' ] ;

        $binds = [] ;
        $spec  = $stub->prepareCollect
        (
            [ Arango::GROUP => [ Group::BY => 'author' , Group::AGG => [ 'total' => 'sum:amount' ] , Group::COUNT => true ] ] ,
            AQL::DOC ,
            $binds ,
        ) ;

        $this->assertStringContainsString( 'AGGREGATE total = SUM(doc.amount)' , aqlCollect( $spec ) ) ;
        $this->assertStringContainsString( 'COLLECT author = FIRST(FOR author_v IN OUTBOUND doc articles_authors' , aqlCollect( $spec ) ) ;
    }

    public function testARelationDimensionMixesWithAStoredOne() :void
    {
        $binds = [] ;
        $spec  = $this->relationStub()->prepareCollect( [ Arango::GROUP => [ Group::BY => 'title,author' ] ] , AQL::DOC , $binds ) ;
        $collect = aqlCollect( $spec ) ;

        $this->assertStringContainsString( 'title = doc.title' , $collect ) ;
        $this->assertStringContainsString( 'author = FIRST(FOR author_v IN OUTBOUND doc' , $collect ) ;
    }

    public function testARelationDimensionReachesANestedFieldOfTheRelatedDocument() :void
    {
        $stub = $this->relationStub( groupable: [ 'author' => [ AQL::EDGE => 'author' , Field::PATH => [ 'address' , 'city' ] ] ] ) ;

        $binds = [] ;
        $this->assertStringContainsString
        (
            'RETURN author_v.address.city)' ,
            aqlCollect( $stub->prepareCollect( [ Arango::GROUP => [ Group::BY => 'author' ] ] , AQL::DOC , $binds ) ) ,
        ) ;
    }

    public function testARelationDimensionInheritsThePermissionOfTheRelation() :void
    {
        // Grouping by a field hidden from reading would return its distinct
        // values in clear — the dimension is dropped, as any refused one is.
        $stub = $this->relationStub( [ Field::REQUIRES => 'hr:read' ] ) ;

        $binds = [] ;
        $refused = $stub->prepareCollect
        (
            [ Arango::GROUP => [ Group::BY => 'author' ] , Arango::AUTHORIZER => fn() => false ] ,
            AQL::DOC ,
            $binds ,
        ) ;

        $this->assertArrayNotHasKey( 'author' , $refused[ AQL::ASSIGN ] ?? [] ) ;

        $binds = [] ;
        $granted = $stub->prepareCollect
        (
            [ Arango::GROUP => [ Group::BY => 'author' ] , Arango::AUTHORIZER => fn( string $s ) => $s === 'hr:read' ] ,
            AQL::DOC ,
            $binds ,
        ) ;

        $this->assertArrayHasKey( 'author' , $granted[ AQL::ASSIGN ] ?? [] ) ;
    }

    /**
     * The declarations that cannot be honoured. The plural refusal is the one
     * that matters most: measured over three documents worth 10, 20 and 30, a
     * SUM beside an unwound plural relation answers 70 where the truth is 60.
     */
    public function testAnUnhonourableRelationDimensionIsRefused() :void
    {
        $cases =
        [
            'relation not declared' =>
            [
                'apply'    => fn( GroupTraitStub $s ) => $s->edges = [] ,
                'expected' => 'no such relation is declared' ,
            ] ,
            'plural relation' =>
            [
                'apply'    => fn( GroupTraitStub $s ) => $s->fields = [ 'author' => [ Field::FILTER => Filter::EDGES ] ] ,
                'expected' => 'singular Filter::EDGE' ,
            ] ,
            'not a relation at all' =>
            [
                'apply'    => fn( GroupTraitStub $s ) => $s->fields = [ 'author' => [ Field::FILTER => Filter::DEFAULT ] ] ,
                'expected' => 'singular Filter::EDGE' ,
            ] ,
        ] ;

        foreach ( $cases as $label => $case )
        {
            $stub = $this->relationStub() ;
            ( $case[ 'apply' ] )( $stub ) ;

            $binds = [] ;
            try
            {
                $stub->prepareCollect( [ Arango::GROUP => [ Group::BY => 'author' ] ] , AQL::DOC , $binds ) ;
                $this->fail( 'The "' . $label . '" declaration must be refused.' ) ;
            }
            catch ( ValidationException $exception )
            {
                $this->assertStringContainsString( $case[ 'expected' ] , $exception->getMessage() , $label ) ;
            }
        }
    }

    public function testARelationDimensionWithoutAPathIsRefused() :void
    {
        $stub = $this->relationStub( groupable: [ 'author' => [ AQL::EDGE => 'author' ] ] ) ;

        $binds = [] ;
        $this->expectException( ValidationException::class ) ;
        $stub->prepareCollect( [ Arango::GROUP => [ Group::BY => 'author' ] ] , AQL::DOC , $binds ) ;
    }

    public function testADangerousRelationPathIsGuarded() :void
    {
        $stub = $this->relationStub( groupable: [ 'author' => [ AQL::EDGE => 'author' , Field::PATH => 'name) RETURN 1 //' ] ] ) ;

        $binds = [] ;
        $this->expectException( ValidationException::class ) ;
        $stub->prepareCollect( [ Arango::GROUP => [ Group::BY => 'author' ] ] , AQL::DOC , $binds ) ;
    }

    public function testARelationOutsideTheWhitelistIsAFaultOfTheRequest() :void
    {
        // A faulty DECLARATION answers 500, an unknown CLIENT key answers 400.
        $binds = [] ;
        $this->expectException( RequestValidationException::class ) ;
        $this->relationStub()->prepareCollect( [ Arango::GROUP => [ Group::BY => 'editor' ] ] , AQL::DOC , $binds ) ;
    }

    /**
     * 🔑 Only the aggregates that add up are named — the `sum` and the `avg` —, by
     * their code in the request ; a `min`, a `max`, a `count` and a raw `COLLECT`
     * spec name nothing.
     */
    public function testSummedAggregatesNamesTheSumsAndTheAveragesOnly() :void
    {
        $stub = $this->stub() ;

        $names = $stub->summedAggregates
        ([
            Arango::GROUP =>
            [
                Group::BY  => 'year' ,
                Group::AGG =>
                [
                    'total'    => 'sum:amount' ,
                    'mean'     => 'avg:amount' ,
                    'biggest'  => 'max:amount' ,
                    'smallest' => 'min:amount' ,
                    'howMany'  => 'count:amount' ,
                    'pair'     => [ 'sum' , 'weight' ] ,
                ],
                Group::COUNT => true ,
            ],
        ]) ;

        $this->assertSame( [ 'total' , 'mean' , 'pair' ] , $names ) ;

        $this->assertSame( [] , $stub->summedAggregates( [] ) ) ;
        $this->assertSame( [] , $stub->summedAggregates( [ Arango::GROUP => [ Group::BY => 'year' ] ] ) ) ;
        $this->assertSame( [] , $stub->summedAggregates( [ Arango::COLLECT => [ AQL::AGGREGATE => [ 'total' => 'SUM(doc.amount)' ] ] ] ) ) ;
    }
}
