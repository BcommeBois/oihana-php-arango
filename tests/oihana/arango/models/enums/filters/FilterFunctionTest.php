<?php

namespace tests\oihana\arango\models\enums\filters;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use TypeError;

use oihana\arango\enums\Arango;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\enums\filters\FilterFunction;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\exceptions\ValidationException;

/**
 * Tests for FilterFunction class.
 */
class FilterFunctionTest extends TestCase
{
    // ========================================
    // CONSTANTS - MISC
    // ========================================

    public function testMiscConstantsAreDefined(): void
    {
        $this->assertSame( 'count'  , FilterFunction::COUNT  ) ;
        $this->assertSame( 'length' , FilterFunction::LENGTH ) ;
    }

    // ========================================
    // CONSTANTS - ARRAY
    // ========================================

    public function testArrayConstantsAreDefined(): void
    {
        $this->assertSame( 'append'        , FilterFunction::APPEND         ) ;
        $this->assertSame( 'countDistinct' , FilterFunction::COUNT_DISTINCT ) ;
        $this->assertSame( 'first'         , FilterFunction::FIRST          ) ;
        $this->assertSame( 'last'          , FilterFunction::LAST           ) ;
        $this->assertSame( 'nth'           , FilterFunction::NTH            ) ;
        $this->assertSame( 'pluck'         , FilterFunction::PLUCK          ) ;
        $this->assertSame( 'pop'           , FilterFunction::POP            ) ;
        $this->assertSame( 'position'      , FilterFunction::POSITION       ) ;
        $this->assertSame( 'push'          , FilterFunction::PUSH           ) ;
        $this->assertSame( 'remove'        , FilterFunction::REMOVE         ) ;
        $this->assertSame( 'removes'       , FilterFunction::REMOVES        ) ;
        $this->assertSame( 'reverse'       , FilterFunction::REVERSE        ) ;
        $this->assertSame( 'shift'         , FilterFunction::SHIFT          ) ;
        $this->assertSame( 'slice'         , FilterFunction::SLICE          ) ;
        $this->assertSame( 'sorted'        , FilterFunction::SORTED         ) ;
        $this->assertSame( 'sortedUnique'  , FilterFunction::SORTED_UNIQUE  ) ;
        $this->assertSame( 'unique'        , FilterFunction::UNIQUE         ) ;
        $this->assertSame( 'unshift'       , FilterFunction::UNSHIFT        ) ;
    }

    // ========================================
    // CONSTANTS - AGGREGATES
    // ========================================

    public function testAggregateConstantsAreDefined(): void
    {
        $this->assertSame( 'avg'        , FilterFunction::AVG        ) ;
        $this->assertSame( 'max'        , FilterFunction::MAX        ) ;
        $this->assertSame( 'median'     , FilterFunction::MEDIAN     ) ;
        $this->assertSame( 'min'        , FilterFunction::MIN        ) ;
        $this->assertSame( 'percentile' , FilterFunction::PERCENTILE ) ;
        $this->assertSame( 'product'    , FilterFunction::PRODUCT    ) ;
        $this->assertSame( 'sum'        , FilterFunction::SUM        ) ;
    }

    // ========================================
    // CONSTANTS - NUMERICS
    // ========================================

    public function testNumericConstantsAreDefined(): void
    {
        $this->assertSame( 'abs'   , FilterFunction::ABS     ) ;
        $this->assertSame( 'acos'  , FilterFunction::ACOS    ) ;
        $this->assertSame( 'asin'  , FilterFunction::ASIN    ) ;
        $this->assertSame( 'atan'  , FilterFunction::ATAN    ) ;
        $this->assertSame( 'atan2' , FilterFunction::ATAN2   ) ;
        $this->assertSame( 'ceil'  , FilterFunction::CEIL    ) ;
        $this->assertSame( 'cos'   , FilterFunction::COS     ) ;
        $this->assertSame( 'deg'   , FilterFunction::DEGREES ) ;
        $this->assertSame( 'exp'   , FilterFunction::EXP     ) ;
        $this->assertSame( 'exp2'  , FilterFunction::EXP2    ) ;
        $this->assertSame( 'floor' , FilterFunction::FLOOR   ) ;
        $this->assertSame( 'log'   , FilterFunction::LOG     ) ;
        $this->assertSame( 'log2'  , FilterFunction::LOG2    ) ;
        $this->assertSame( 'log10' , FilterFunction::LOG10   ) ;
        $this->assertSame( 'pow'   , FilterFunction::POW     ) ;
        $this->assertSame( 'rad'   , FilterFunction::RADIANS ) ;
        $this->assertSame( 'rnd'   , FilterFunction::ROUND   ) ;
        $this->assertSame( 'sin'   , FilterFunction::SIN     ) ;
        $this->assertSame( 'sqrt'  , FilterFunction::SQRT    ) ;
        $this->assertSame( 'tan'   , FilterFunction::TAN     ) ;
    }

    // ========================================
    // CONSTANTS - STRING
    // ========================================

    public function testStringConstantsAreDefined(): void
    {
        $this->assertSame( 'concat'    , FilterFunction::CONCAT    ) ;
        $this->assertSame( 'ltrim'     , FilterFunction::LTRIM     ) ;
        $this->assertSame( 'lower'     , FilterFunction::LOWER     ) ;
        $this->assertSame( 'rtrim'     , FilterFunction::RTRIM     ) ;
        $this->assertSame( 'substring' , FilterFunction::SUBSTRING ) ;
        $this->assertSame( 'trim'      , FilterFunction::TRIM      ) ;
        $this->assertSame( 'upper'     , FilterFunction::UPPER     ) ;
    }

    // ========================================
    // CONSTANTS - DATE
    // ========================================

    public function testDateConstantsAreDefined(): void
    {
        $this->assertSame( 'dateYear'        , FilterFunction::DATE_YEAR          ) ;
        $this->assertSame( 'dateMonth'       , FilterFunction::DATE_MONTH         ) ;
        $this->assertSame( 'dateDay'         , FilterFunction::DATE_DAY           ) ;
        $this->assertSame( 'dateHour'        , FilterFunction::DATE_HOUR          ) ;
        $this->assertSame( 'dateMinute'      , FilterFunction::DATE_MINUTE        ) ;
        $this->assertSame( 'dateSecond'      , FilterFunction::DATE_SECOND        ) ;
        $this->assertSame( 'dateMillisecond' , FilterFunction::DATE_MILLISECOND   ) ;
        $this->assertSame( 'dateISO8601'     , FilterFunction::DATE_ISO_8601      ) ;
        $this->assertSame( 'dateLeapYear'    , FilterFunction::DATE_LEAP_YEAR     ) ;
        $this->assertSame( 'dateQuarter'     , FilterFunction::DATE_QUARTER       ) ;
        $this->assertSame( 'dateDayOfWeek'   , FilterFunction::DATE_DAY_OF_WEEK   ) ;
        $this->assertSame( 'dateDayOfYear'   , FilterFunction::DATE_DAY_OF_YEAR   ) ;
        $this->assertSame( 'dateDaysInMonth' , FilterFunction::DATE_DAYS_IN_MONTH ) ;
        $this->assertSame( 'dateIsoWeek'     , FilterFunction::DATE_ISO_WEEK      ) ;
        $this->assertSame( 'dateIsoWeekYear' , FilterFunction::DATE_ISO_WEEK_YEAR ) ;
        $this->assertSame( 'dateTimeStamp'   , FilterFunction::DATE_TIMESTAMP     ) ;
        $this->assertSame( 'dateAdd'         , FilterFunction::DATE_ADD           ) ;
        $this->assertSame( 'dateCompare'     , FilterFunction::DATE_COMPARE       ) ;
        $this->assertSame( 'dateSubtract'    , FilterFunction::DATE_SUBTRACT      ) ;
        $this->assertSame( 'dateTrunc'       , FilterFunction::DATE_TRUNC         ) ;
        $this->assertSame( 'dateDiff'        , FilterFunction::DATE_DIFF          ) ;
        $this->assertSame( 'dateFormat'      , FilterFunction::DATE_FORMAT        ) ;
        $this->assertSame( 'dateLocalToUTC'  , FilterFunction::DATE_LOCAL_TO_UTC  ) ;
        $this->assertSame( 'dateUTCToLocal'  , FilterFunction::DATE_UTC_TO_LOCAL  ) ;
        $this->assertSame( 'yesterday'       , FilterFunction::YESTERDAY          ) ;
        $this->assertSame( 'tomorrow'        , FilterFunction::TOMORROW           ) ;
    }

    // ========================================
    // APPLY - MISC FUNCTIONS
    // ========================================

    public function testApplyCount(): void
    {
        $this->assertSame( 'COUNT(doc.tags)' , FilterFunction::apply( FilterFunction::COUNT , 'doc.tags' ) ) ;
    }

    public function testApplyLength(): void
    {
        $this->assertSame( 'LENGTH(doc.name)' , FilterFunction::apply( FilterFunction::LENGTH , 'doc.name' ) ) ;
    }

    // ========================================
    // APPLY - ARRAY FUNCTIONS
    // ========================================

    public function testApplyPluckProjectsSubField(): void
    {
        $this->assertSame
        (
            'doc.items[* RETURN CURRENT.price]' ,
            FilterFunction::apply( FilterFunction::PLUCK , 'doc.items' , [ 'price' ] )
        ) ;
    }

    public function testApplyPluckAcceptsNestedObjectPath(): void
    {
        // a dotted path projects a nested object field, e.g. CURRENT.offer.price
        $this->assertSame
        (
            'doc.items[* RETURN CURRENT.offer.price]' ,
            FilterFunction::apply( FilterFunction::PLUCK , 'doc.items' , [ 'offer.price' ] )
        ) ;
    }

    public function testApplyPluckRejectsUnsafeSubField(): void
    {
        $this->expectException( ValidationException::class ) ;
        FilterFunction::apply( FilterFunction::PLUCK , 'doc.items' , [ 'x) || LENGTH(secrets' ] ) ;
    }

    public function testApplyPluckRejectsNestedArrayExpansionPath(): void
    {
        // nested array expansion (offers[*].price) is not supported yet — the
        // `[*]` is rejected by the attribute-name guard (see backlog).
        $this->expectException( ValidationException::class ) ;
        FilterFunction::apply( FilterFunction::PLUCK , 'doc.items' , [ 'offers[*].price' ] ) ;
    }

    // ========================================
    // CONDITIONAL (coalesce / notNull)
    // ========================================

    public function testConditionalConstantsAreDefined(): void
    {
        $this->assertSame( 'coalesce' , FilterFunction::COALESCE ) ;
        $this->assertSame( 'notNull'  , FilterFunction::NOT_NULL ) ;
    }

    public function testApplyCoalesceInlinesADefaultLiteral(): void
    {
        $this->assertSame( 'NOT_NULL(doc.discount,0)'      , FilterFunction::apply( FilterFunction::COALESCE , 'doc.discount' , [ 0 ] ) ) ;
        $this->assertSame( 'NOT_NULL(doc.status,"N/A")'    , FilterFunction::apply( FilterFunction::COALESCE , 'doc.status'   , [ 'N/A' ] ) ) ;
        $this->assertSame( 'NOT_NULL(doc.flag,false)'      , FilterFunction::apply( FilterFunction::NOT_NULL , 'doc.flag'     , [ false ] ) ) ;
        $this->assertSame( 'NOT_NULL(doc.x)'               , FilterFunction::apply( FilterFunction::COALESCE , 'doc.x'        , [] ) ) ;
    }

    public function testApplyCoalesceEscapesUntrustedDefaultAsAStringLiteral(): void
    {
        // a hostile default is fully quoted/escaped — it becomes an inert string
        // literal, never raw AQL (json_encode, not the passthrough aqlValue()).
        $result = FilterFunction::apply( FilterFunction::COALESCE , 'doc.x' , [ 'a") || LENGTH(secrets) || ("' ] ) ;
        $this->assertSame( 'NOT_NULL(doc.x,"a\\") || LENGTH(secrets) || (\\"")' , $result ) ;
    }

    public function testApplyFirst(): void
    {
        $this->assertSame( 'FIRST(doc.items)' , FilterFunction::apply( FilterFunction::FIRST , 'doc.items' ) ) ;
    }

    public function testApplyLast(): void
    {
        $this->assertSame( 'LAST(doc.items)' , FilterFunction::apply( FilterFunction::LAST , 'doc.items' ) ) ;
    }

    public function testApplyNth(): void
    {
        $this->assertSame( 'NTH(doc.items,2)' , FilterFunction::apply( FilterFunction::NTH , 'doc.items' , [2] ) ) ;
    }

    public function testApplyReverse(): void
    {
        $this->assertSame( 'REVERSE(doc.items)' , FilterFunction::apply( FilterFunction::REVERSE , 'doc.items' ) ) ;
    }

    public function testApplyUnique(): void
    {
        $this->assertSame( 'UNIQUE(doc.items)' , FilterFunction::apply( FilterFunction::UNIQUE , 'doc.items' ) ) ;
    }

    public function testApplySorted(): void
    {
        $this->assertSame( 'SORTED(doc.items)' , FilterFunction::apply( FilterFunction::SORTED , 'doc.items' ) ) ;
    }

    public function testApplySortedUnique(): void
    {
        $this->assertSame( 'SORTED_UNIQUE(doc.items)' , FilterFunction::apply( FilterFunction::SORTED_UNIQUE , 'doc.items' ) ) ;
    }

    public function testApplySlice(): void
    {
        $this->assertSame( 'SLICE(doc.items,1,3)' , FilterFunction::apply( FilterFunction::SLICE , 'doc.items' , [1,3] ) ) ;
    }

    // ========================================
    // APPLY - AGGREGATE FUNCTIONS
    // ========================================

    public function testApplyAvg(): void
    {
        $this->assertSame( 'AVERAGE(doc.values)' , FilterFunction::apply( FilterFunction::AVG , 'doc.values' ) ) ;
    }

    public function testApplyMax(): void
    {
        $this->assertSame( 'MAX(doc.values)' , FilterFunction::apply( FilterFunction::MAX , 'doc.values' ) ) ;
    }

    public function testApplyMin(): void
    {
        $this->assertSame( 'MIN(doc.values)' , FilterFunction::apply( FilterFunction::MIN , 'doc.values' ) ) ;
    }

    public function testApplyMedian(): void
    {
        $this->assertSame( 'MEDIAN(doc.values)' , FilterFunction::apply( FilterFunction::MEDIAN , 'doc.values' ) ) ;
    }

    public function testApplySum(): void
    {
        $this->assertSame( 'SUM(doc.values)' , FilterFunction::apply( FilterFunction::SUM , 'doc.values' ) ) ;
    }

    public function testApplyProduct(): void
    {
        $this->assertSame( 'PRODUCT(doc.values)' , FilterFunction::apply( FilterFunction::PRODUCT , 'doc.values' ) ) ;
    }

    // ========================================
    // APPLY - NUMERIC FUNCTIONS
    // ========================================

    #[DataProvider('provideSimpleNumericFunctions')]
    public function testApplySimpleNumericFunctions( string $funcName , string $expectedFunc ): void
    {
        $result = FilterFunction::apply( $funcName , 'doc.value' ) ;
        $this->assertSame( "{$expectedFunc}(doc.value)" , $result ) ;
    }

    public static function provideSimpleNumericFunctions(): array
    {
        return
        [
            'abs'     => [ FilterFunction::ABS     , 'ABS'     ] ,
            'acos'    => [ FilterFunction::ACOS    , 'ACOS'    ] ,
            'asin'    => [ FilterFunction::ASIN    , 'ASIN'    ] ,
            'atan'    => [ FilterFunction::ATAN    , 'ATAN'    ] ,
            'ceil'    => [ FilterFunction::CEIL    , 'CEIL'    ] ,
            'cos'     => [ FilterFunction::COS     , 'COS'     ] ,
            'degrees' => [ FilterFunction::DEGREES , 'DEGREES' ] ,
            'exp'     => [ FilterFunction::EXP     , 'EXP'     ] ,
            'exp2'    => [ FilterFunction::EXP2    , 'EXP2'    ] ,
            'floor'   => [ FilterFunction::FLOOR   , 'FLOOR'   ] ,
            'log'     => [ FilterFunction::LOG     , 'LOG'     ] ,
            'log2'    => [ FilterFunction::LOG2    , 'LOG2'    ] ,
            'log10'   => [ FilterFunction::LOG10   , 'LOG10'   ] ,
            'radians' => [ FilterFunction::RADIANS , 'RADIANS' ] ,
            'sin'     => [ FilterFunction::SIN     , 'SIN'     ] ,
            'sqrt'    => [ FilterFunction::SQRT    , 'SQRT'    ] ,
            'tan'     => [ FilterFunction::TAN     , 'TAN'     ] ,
        ];
    }

    public function testApplyPow(): void
    {
        $this->assertSame( 'POW(doc.value,2)' , FilterFunction::apply( FilterFunction::POW , 'doc.value' ) ) ;
        $this->assertSame( 'POW(doc.value,3)' , FilterFunction::apply( FilterFunction::POW , 'doc.value' , [3] ) ) ;
    }

    public function testApplyAtan2(): void
    {
        $this->assertSame( 'ATAN2(doc.value,1)' , FilterFunction::apply( FilterFunction::ATAN2 , 'doc.value' ) ) ;
        $this->assertSame( 'ATAN2(doc.value,5)' , FilterFunction::apply( FilterFunction::ATAN2 , 'doc.value' , [5] ) ) ;
    }

    public function testApplyRound(): void
    {
        $this->assertSame( 'ROUND(doc.value)' , FilterFunction::apply( FilterFunction::ROUND , 'doc.value' ) ) ;
    }

    // ========================================
    // APPLY - STRING FUNCTIONS
    // ========================================

    public function testApplyLower(): void
    {
        $this->assertSame( 'LOWER(doc.name)' , FilterFunction::apply( FilterFunction::LOWER , 'doc.name' ) ) ;
    }

    public function testApplyUpper(): void
    {
        $this->assertSame( 'UPPER(doc.name)' , FilterFunction::apply( FilterFunction::UPPER , 'doc.name' ) ) ;
    }

    public function testApplyTrim(): void
    {
        $this->assertSame( 'TRIM(doc.name)' , FilterFunction::apply( FilterFunction::TRIM , 'doc.name' ) ) ;
    }

    public function testApplyLtrim(): void
    {
        $this->assertSame( 'LTRIM(doc.name)' , FilterFunction::apply( FilterFunction::LTRIM , 'doc.name' ) ) ;
    }

    public function testApplyRtrim(): void
    {
        $this->assertSame( 'RTRIM(doc.name)' , FilterFunction::apply( FilterFunction::RTRIM , 'doc.name' ) ) ;
    }

    public function testApplySubstring(): void
    {
        $this->assertSame( 'SUBSTRING(doc.name,0,3)' , FilterFunction::apply( FilterFunction::SUBSTRING , 'doc.name' , [0,3] ) ) ;
        $this->assertSame( 'SUBSTRING(doc.name,5)' , FilterFunction::apply( FilterFunction::SUBSTRING , 'doc.name' , [5] ) ) ;
    }

    public function testApplyLeft(): void
    {
        $this->assertSame( 'LEFT(doc.name,5)' , FilterFunction::apply( FilterFunction::LEFT , 'doc.name' , [5] ) ) ;
    }

    public function testApplyRight(): void
    {
        $this->assertSame( 'RIGHT(doc.name,3)' , FilterFunction::apply( FilterFunction::RIGHT , 'doc.name' , [3] ) ) ;
    }

    // ========================================
    // APPLY - DATE FUNCTIONS
    // ========================================

    public function testApplyDateYear(): void
    {
        $this->assertSame( 'DATE_YEAR(doc.created)' , FilterFunction::apply( FilterFunction::DATE_YEAR , 'doc.created' ) ) ;
    }

    public function testApplyDateMonth(): void
    {
        $this->assertSame( 'DATE_MONTH(doc.created)' , FilterFunction::apply( FilterFunction::DATE_MONTH , 'doc.created' ) ) ;
    }

    public function testApplyDateDay(): void
    {
        $this->assertSame( 'DATE_DAY(doc.created)' , FilterFunction::apply( FilterFunction::DATE_DAY , 'doc.created' ) ) ;
    }

    public function testApplyDateDayOfWeek(): void
    {
        $this->assertSame( 'DATE_DAYOFWEEK(doc.created)' , FilterFunction::apply( FilterFunction::DATE_DAY_OF_WEEK , 'doc.created' ) ) ;
    }

    public function testApplyDateDayOfYear(): void
    {
        $this->assertSame( 'DATE_DAYOFYEAR(doc.created)' , FilterFunction::apply( FilterFunction::DATE_DAY_OF_YEAR , 'doc.created' ) ) ;
    }

    // ========================================
    // APPLY - UNKNOWN FUNCTION
    // ========================================

    /**
     * ⚠ Reversed behaviour — the essay this one replaces asserted the opposite, and
     * that is the whole point: the arm used to return the key untouched. A name is a
     * closed identifier, so a mistyped one does not ask for nothing, it asks for
     * something the engine cannot deliver: `DATE_ISOWEEK(doc.startDate) == @week`
     * silently became `doc.startDate == @week`, and no date is ever equal to `34`.
     * The caller got an empty page, in `200`, and read the collection as empty.
     */
    public function testApplyRefusesANameTheCatalogueDoesNotCarry(): void
    {
        $this->expectException( ValidationException::class ) ;
        $this->expectExceptionMessage( 'The "iw" function is not supported.' ) ;
        FilterFunction::apply( 'iw' , 'doc.startDate' ) ;
    }

    /**
     * The empty name is refused by the same arm: it names no function either.
     */
    public function testApplyRefusesTheEmptyName(): void
    {
        $this->expectException( ValidationException::class ) ;
        $this->expectExceptionMessage( 'The "" function is not supported.' ) ;
        FilterFunction::apply( '' , 'doc.name' ) ;
    }

    // ========================================
    // APPLY - ARRAY FUNCTIONS (extra arms)
    // ========================================

    public function testApplyAppend(): void
    {
        $this->assertSame( 'APPEND(doc.items,["a","b"],true)' , FilterFunction::apply( FilterFunction::APPEND , 'doc.items' , [ [ 'a' , 'b' ] , true ] ) ) ;
    }

    public function testApplyCountDistinct(): void
    {
        $this->assertSame( 'COUNT_DISTINCT(doc.items)' , FilterFunction::apply( FilterFunction::COUNT_DISTINCT , 'doc.items' ) ) ;
    }

    public function testApplyPop(): void
    {
        $this->assertSame( 'POP(doc.items)' , FilterFunction::apply( FilterFunction::POP , 'doc.items' ) ) ;
    }

    public function testApplyPosition(): void
    {
        $this->assertSame( 'POSITION(doc.items,x,true)' , FilterFunction::apply( FilterFunction::POSITION , 'doc.items' , [ 'x' , true ] ) ) ;
    }

    public function testApplyPush(): void
    {
        $this->assertSame( 'PUSH(doc.items,x,true)' , FilterFunction::apply( FilterFunction::PUSH , 'doc.items' , [ 'x' , true ] ) ) ;
    }

    public function testApplyShift(): void
    {
        $this->assertSame( 'SHIFT(doc.items)' , FilterFunction::apply( FilterFunction::SHIFT , 'doc.items' ) ) ;
    }

    public function testApplyUnshift(): void
    {
        $this->assertSame( 'UNSHIFT(doc.items,x,true)' , FilterFunction::apply( FilterFunction::UNSHIFT , 'doc.items' , [ 'x' , true ] ) ) ;
    }

    /**
     * `remove` (singular) emits the singular AQL `REMOVE_VALUE`, which removes a
     * single value (with an optional occurrence limit as the second parameter).
     * Use `removes` (plural) to remove a list of values via `REMOVE_VALUES`.
     */
    public function testApplyRemove(): void
    {
        $this->assertSame( 'REMOVE_VALUE(doc.items,x)' , FilterFunction::apply( FilterFunction::REMOVE , 'doc.items' , [ 'x' ] ) ) ;
        $this->assertSame( 'REMOVE_VALUE(doc.items,x,1)' , FilterFunction::apply( FilterFunction::REMOVE , 'doc.items' , [ 'x' , 1 ] ) ) ;
        // a non-numeric limit coming from the outside no longer raises a TypeError, it is ignored
        $this->assertSame( 'REMOVE_VALUE(doc.items,x)' , FilterFunction::apply( FilterFunction::REMOVE , 'doc.items' , [ 'x' , 'all' ] ) ) ;
    }

    public function testApplyRemoves(): void
    {
        $this->assertSame( 'REMOVE_VALUES(doc.items,["a","b"])' , FilterFunction::apply( FilterFunction::REMOVES , 'doc.items' , [ [ 'a' , 'b' ] ] ) ) ;
    }

    // ========================================
    // APPLY - AGGREGATE (percentile)
    // ========================================

    public function testApplyPercentile(): void
    {
        $this->assertSame( 'PERCENTILE(doc.v,90)' , FilterFunction::apply( FilterFunction::PERCENTILE , 'doc.v' , [ 90 ] ) ) ;
    }

    public function testApplyPercentileWritesTheMethodAsAText(): void
    {
        $this->assertSame( 'PERCENTILE(doc.v,50,"interpolation")' , FilterFunction::apply( FilterFunction::PERCENTILE , 'doc.v' , [ 50 , 'interpolation' ]     ) ) ;
        $this->assertSame( 'PERCENTILE(doc.v,50,"interpolation")' , FilterFunction::apply( FilterFunction::PERCENTILE , 'doc.v' , [ 50 , '"interpolation"' ]   ) ) ;
        $this->assertSame( 'PERCENTILE(doc.v,50)'                 , FilterFunction::apply( FilterFunction::PERCENTILE , 'doc.v' , [ 50 , 'rank' ]              ) ) ;
        $this->assertSame( 'PERCENTILE(doc.v,50,"interpolation")' , FilterFunction::apply( FilterFunction::PERCENTILE , 'doc.v' , [ 50 , 'interpolation' ] , $this->request() ) ) ;
    }

    /**
     * @return array<string, array{array<int, mixed>, string}>
     */
    public static function refusedPercentiles() :array
    {
        return
        [
            'an unknown method'       => [ [ 50 , 'median' ]   , 'The "percentile" function takes one of these methods : interpolation, rank.' ] ,
            'a method that is a list' => [ [ 50 , [ 'rank' ] ] , 'The "percentile" function takes one of these methods : interpolation, rank.' ] ,
            'a position in letters'   => [ [ 'half' ]          , 'The "percentile" function takes a position between 0 and 100.'               ] ,
        ] ;
    }

    /**
     * @param array<int, mixed> $params
     */
    #[DataProvider( 'refusedPercentiles' )]
    public function testApplyRefusesAPercentileItCannotRead( array $params , string $message ): void
    {
        $this->expectException( RequestValidationException::class ) ;
        $this->expectExceptionMessage( $message ) ;

        FilterFunction::apply( FilterFunction::PERCENTILE , 'doc.v' , $params , $this->request() ) ;
    }

    /**
     * The same mistake in a declaration is not a fault of the request : no `400`.
     */
    public function testApplyRefusesAnUnknownPercentileMethodInADeclaration(): void
    {
        try
        {
            FilterFunction::apply( FilterFunction::PERCENTILE , 'doc.v' , [ 50 , 'median' ] ) ;
            $this->fail( 'an unknown method must be refused' ) ;
        }
        catch ( ValidationException $exception )
        {
            $this->assertNotInstanceOf( RequestValidationException::class , $exception ) ;
        }
    }

    // ========================================
    // APPLY - A REQUEST (the parameters are bound)
    // ========================================

    /**
     * The options of a chain that comes from a request : the binder answers `@p`.
     *
     * @return array<string, callable>
     */
    private function request() :array
    {
        return [ Arango::BINDER => static fn( mixed $value ) :string => '@p' ] ;
    }

    public function testApplySearchesTheWholeTextWithoutBounds(): void
    {
        $this->assertSame( 'FIND_FIRST(doc.name,@p)'     , FilterFunction::apply( FilterFunction::FIND_FIRST , 'doc.name' , [ 'a' ]            , $this->request() ) ) ;
        $this->assertSame( 'FIND_LAST(doc.name,@p)'      , FilterFunction::apply( FilterFunction::FIND_LAST  , 'doc.name' , [ 'a' ]            , $this->request() ) ) ;
        $this->assertSame( 'FIND_FIRST(doc.name,@p,2)'   , FilterFunction::apply( FilterFunction::FIND_FIRST , 'doc.name' , [ 'a' , 2 ]        , $this->request() ) ) ;
        $this->assertSame( 'FIND_LAST(doc.name,@p,2,5)'  , FilterFunction::apply( FilterFunction::FIND_LAST  , 'doc.name' , [ 'a' , 2 , 5 ]    , $this->request() ) ) ;
        $this->assertSame( 'FIND_FIRST(doc.name,@p,0,5)' , FilterFunction::apply( FilterFunction::FIND_FIRST , 'doc.name' , [ 'a' , null , 5 ] , $this->request() ) ) ;
        $this->assertSame( 'FIND_FIRST(doc.name,@p,0)'   , FilterFunction::apply( FilterFunction::FIND_FIRST , 'doc.name' , [ 'a' , 0 ]        , $this->request() ) ) ;
    }

    /**
     * The functions whose parameters are written in the query, because no bind parameter can stand there : each one checks
     * what it receives.
     */
    private const array CHECKED = [ FilterFunction::PERCENTILE , FilterFunction::PLUCK ] ;

    /**
     * Every function of the catalogue, so that one added later is held to the same rule.
     *
     * @return array<string, array{0:string}>
     */
    public static function catalogue() :array
    {
        $functions = array_diff( FilterFunction::enums() , self::CHECKED ) ;

        return array_combine( $functions , array_map( static fn( string $function ) :array => [ $function ] , $functions ) ) ;
    }

    /**
     * The rule holds whatever the function, the place of the parameter and its shape.
     */
    #[DataProvider( 'catalogue' )]
    public function testApplyBindsTheParametersOfARequest( string $function ): void
    {
        $texts = [ 'ZZZ' , 'doc.ZZZ' , '@ZZZ' , 'things/ZZZ' , "'ZZZ'" , '"ZZZ"' , 'LOWER(ZZZ)' , '[ZZZ]' , '{ZZZ:1}' ] ;

        $shapes =
        [
            'text'         => static fn( string $text ) :string => $text ,
            'list'         => static fn( string $text ) :array  => [ $text ] ,
            'list of list' => static fn( string $text ) :array  => [ [ $text ] ] ,
            'object'       => static fn( string $text ) :array  => [ 'name' => $text ] ,
            'object, name' => static fn( string $text ) :array  => [ $text => 1 ] ,
            'instance'     => static fn( string $text ) :object => (object) [ 'name' => $text ] ,
        ] ;

        $options = [ Arango::BINDER => static fn( mixed $value ) :string => '@p' , FilterParam::VAL => true ] ;

        foreach ( [ 0 , 1 , 2 , 3 , 4 ] as $position )
        {
            foreach ( $shapes as $name => $shape )
            {
                foreach ( $texts as $text )
                {
                    $params = [ ...array_fill( 0 , $position , 1 ) , $shape( $text ) ] ;

                    try
                    {
                        $result = FilterFunction::apply( $function , 'doc.name' , $params , $options ) ;
                    }
                    catch ( ValidationException | TypeError )
                    {
                        $result = '' ; // refused : nothing is written
                    }

                    $this->assertStringNotContainsString( 'ZZZ' , $result , sprintf( '%s, %s at %d' , $function , $name , $position ) ) ;
                }
            }
        }
    }

    public function testApplyBindsTheListsAndTheObjects(): void
    {
        $this->assertSame( 'APPEND(doc.tags,@p,true)'         , FilterFunction::apply( FilterFunction::APPEND           , 'doc.tags' , [ [ 'a' , 'b' ] , true ] , $this->request() ) ) ;
        $this->assertSame( 'CONCAT(doc.name,@p,1)'            , FilterFunction::apply( FilterFunction::CONCAT           , 'doc.name' , [ [ 'a' ] , 1 ]          , $this->request() ) ) ;
        $this->assertSame( 'CONCAT_SEPARATOR(@p,doc.name,@p)' , FilterFunction::apply( FilterFunction::CONCAT_SEPARATOR , 'doc.name' , [ ', ' , [ 'a' ] ]       , $this->request() ) ) ;
        $this->assertSame( 'PUSH(doc.tags,@p)'                , FilterFunction::apply( FilterFunction::PUSH             , 'doc.tags' , [ [ 'name' => 'a' ] ]    , $this->request() ) ) ;
    }

    public function testApplyKeepsTheTypeOfADefaultValue(): void
    {
        $this->assertSame( 'NOT_NULL(doc.name,@p,0,true,null)' , FilterFunction::apply( FilterFunction::COALESCE , 'doc.name' , [ 'a' , 0 , true , null ] , $this->request() ) ) ;
        $this->assertSame( 'NOT_NULL(doc.name,@p)'             , FilterFunction::apply( FilterFunction::NOT_NULL , 'doc.name' , [ [ 'a' ] ]              , $this->request() ) ) ;
        $this->assertSame( 'NOT_NULL(doc.name,"a",0)'          , FilterFunction::apply( FilterFunction::COALESCE , 'doc.name' , [ 'a' , 0 ] ) ) ;
    }

    public function testApplyCosSimilarityTakesAList(): void
    {
        $this->assertSame( 'COSINE_SIMILARITY(doc.vector,@p)' , FilterFunction::apply( FilterFunction::COS_SIMILARITY , 'doc.vector' , [ [ 1 , 0.5 ] ] , $this->request() ) ) ;
    }

    public function testApplyConvertsADateWithAKnownTimezone(): void
    {
        $this->assertSame( 'DATE_LOCALTOUTC(doc.created,@p)' , FilterFunction::apply( FilterFunction::DATE_LOCAL_TO_UTC , 'doc.created' , [ 'Europe/Paris' ] , $this->request() ) ) ;
        $this->assertSame( 'DATE_UTCTOLOCAL(doc.created,@p)' , FilterFunction::apply( FilterFunction::DATE_UTC_TO_LOCAL , 'doc.created' , [ 'Europe/Paris' ] , $this->request() ) ) ;
    }

    public function testApplyRefusesAnUnknownTimezoneInARequest(): void
    {
        foreach ( [ FilterFunction::DATE_LOCAL_TO_UTC , FilterFunction::DATE_UTC_TO_LOCAL ] as $function )
        {
            try
            {
                FilterFunction::apply( $function , 'doc.created' , [ 'Europe/Pari' ] , $this->request() ) ;
                $this->fail( sprintf( '"%s" must refuse an unknown timezone' , $function ) ) ;
            }
            catch ( RequestValidationException $exception )
            {
                $this->assertSame( 'The timezone "Europe/Pari" is unknown.' , $exception->getMessage() ) ;
            }
        }
    }

    /**
     * `DATE_TIMEZONE()` answers the timezone of the server and reads no field : as an `alt` it compared that name with the
     * value of the filter, whatever the document.
     */
    public function testTheTimezoneOfTheServerIsNotATransformation(): void
    {
        $this->assertNotContains( 'dateTimezone' , FilterFunction::enums() ) ;
    }

    // ========================================
    // APPLY - NUMERIC (cosSimilarity)
    // ========================================

    public function testApplyCosSimilarity(): void
    {
        $this->assertSame( 'COSINE_SIMILARITY(doc.vec,doc.vec2)' , FilterFunction::apply( FilterFunction::COS_SIMILARITY , 'doc.vec' , [ 'doc.vec2' ] ) ) ;
    }

    // ========================================
    // APPLY - STRING FUNCTIONS (extra arms)
    // ========================================

    public function testApplyConcat(): void
    {
        $this->assertSame( 'CONCAT(doc.a,doc.b,doc.c)' , FilterFunction::apply( FilterFunction::CONCAT , 'doc.a' , [ 'doc.b' , 'doc.c' ] ) ) ;
    }

    public function testApplyCharLength(): void
    {
        $this->assertSame( 'CHAR_LENGTH(doc.name)' , FilterFunction::apply( FilterFunction::CHAR_LENGTH , 'doc.name' ) ) ;
    }

    public function testApplyConcatSeparator(): void
    {
        $this->assertSame( "CONCAT_SEPARATOR(',',doc.name,' ','Doe')" , FilterFunction::apply( FilterFunction::CONCAT_SEPARATOR , 'doc.name' , [ ',' , ' ' , 'Doe' ] ) ) ;
    }

    public function testApplyContains(): void
    {
        // pass a boolean VAL in $init so the boolean-comparison guard stays quiet
        $this->assertSame
        (
            "CONTAINS(doc.name,'abc',true)" ,
            FilterFunction::apply( FilterFunction::CONTAINS , 'doc.name' , [ 'abc' , true ] , [ FilterParam::VAL => true ] )
        ) ;
    }

    public function testApplyEncodeUriComponent(): void
    {
        $this->assertSame( 'ENCODE_URI_COMPONENT(doc.url)' , FilterFunction::apply( FilterFunction::ENCODE_URI , 'doc.url' ) ) ;
    }

    public function testApplyFindFirst(): void
    {
        $this->assertSame( 'FIND_FIRST(doc.name,x,0,5)' , FilterFunction::apply( FilterFunction::FIND_FIRST , 'doc.name' , [ 'x' , 0 , 5 ] ) ) ;
    }

    // ========================================
    // APPLY - BOOLEAN-FUNCTION COMPARISON GUARD
    // ========================================

    /**
     * A boolean-returning function compared against a non-boolean value emits an
     * E_USER_WARNING (the expression itself is still produced).
     */
    public function testApplyBooleanFunctionWithNonBooleanValueTriggersWarning(): void
    {
        $warning = null ;
        set_error_handler( function( int $no , string $str ) use ( &$warning ) : bool
        {
            $warning = $str ;
            return true ;
        } , E_USER_WARNING ) ;

        try
        {
            $result = FilterFunction::apply
            (
                FilterFunction::STARTS_WITH ,
                'doc.name' ,
                [ 'abc' ] ,
                [ FilterParam::VAL => 'not-a-bool' ]
            ) ;
        }
        finally
        {
            restore_error_handler() ;
        }

        $this->assertNotNull( $warning ) ;
        $this->assertStringContainsString( "Function 'startsWith' returns boolean" , $warning ) ;
        $this->assertStringContainsString( 'STARTS_WITH(doc.name,abc)' , $result ) ;
    }

    // ========================================
    // APPLY - THE ARMS NO TEST HAD EVER TAKEN
    // ========================================

    /**
     * Every entry below had never been exercised: the arm was written, no test had
     * ever asked for it. Covering them is what surfaced the three ipv4 constants
     * sharing one value, and the `toChar` arm that raised a `TypeError` on every
     * call — both fixed in their own commits.
     *
     * ⚠ The expected AQL name is a **literal**, never the `FilterFunction::`
     * constant `apply()` itself reads. Writing the constant on both sides compares
     * a value to itself: the row passes whatever the constant holds, which is
     * exactly how the ipv4 defect survived a green, fully covered suite.
     */
    #[DataProvider('provideSimpleUnaryFunctions')]
    public function testApplySimpleUnaryFunctions( string $funcName , string $expectedFunc ): void
    {
        $this->assertSame( "{$expectedFunc}(doc.value)" , FilterFunction::apply( $funcName , 'doc.value' ) ) ;
    }

    public static function provideSimpleUnaryFunctions(): array
    {
        return
        [
            // Hashes and string encodings
            'fnv64'           => [ FilterFunction::FNV64            , 'FNV64'            ] ,
            'md5'             => [ FilterFunction::MD5              , 'MD5'              ] ,
            'sha1'            => [ FilterFunction::SHA1             , 'SHA1'             ] ,
            'sha256'          => [ FilterFunction::SHA256           , 'SHA256'           ] ,
            'sha512'          => [ FilterFunction::SHA512           , 'SHA512'           ] ,
            'soundex'         => [ FilterFunction::SOUNDEX          , 'SOUNDEX'          ] ,
            'toBase64'        => [ FilterFunction::TO_BASE64        , 'TO_BASE64'        ] ,
            'toChar'          => [ FilterFunction::TO_CHAR          , 'TO_CHAR'          ] ,
            'toHex'           => [ FilterFunction::TO_HEX           , 'TO_HEX'           ] ,

            // JSON
            'jsonParse'       => [ FilterFunction::JSON_PARSE       , 'JSON_PARSE'       ] ,
            'jsonStringify'   => [ FilterFunction::JSON_STRINGIFY   , 'JSON_STRINGIFY'   ] ,

            // IPv4 — the two conversions are inverses of each other, so a shared
            // value between their constants stayed invisible until this row existed.
            'ipv4ToNumber'    => [ FilterFunction::IPV4_TO_NUMBER   , 'IPV4_TO_NUMBER'   ] ,
            'ipv4FromNumber'  => [ FilterFunction::IPV4_FROM_NUMBER , 'IPV4_FROM_NUMBER' ] ,

            // Date parts. Note the AQL names that drop the underscore.
            'dateMinute'      => [ FilterFunction::DATE_MINUTE        , 'DATE_MINUTE'        ] ,
            'dateSecond'      => [ FilterFunction::DATE_SECOND        , 'DATE_SECOND'        ] ,
            'dateMillisecond' => [ FilterFunction::DATE_MILLISECOND   , 'DATE_MILLISECOND'   ] ,
            'dateISO8601'     => [ FilterFunction::DATE_ISO_8601      , 'DATE_ISO8601'       ] ,
            'dateDaysInMonth' => [ FilterFunction::DATE_DAYS_IN_MONTH , 'DATE_DAYS_IN_MONTH' ] ,
            'dateIsoWeekYear' => [ FilterFunction::DATE_ISO_WEEK_YEAR , 'DATE_ISOWEEKYEAR'   ] ,
            'dateTimeStamp'   => [ FilterFunction::DATE_TIMESTAMP     , 'DATE_TIMESTAMP'     ] ,
        ];
    }

    /**
     * Two unary arms return a boolean, so they pass through the comparison guard.
     * A boolean `FilterParam::VAL` keeps it quiet — the guard itself is covered by
     * {@see testApplyBooleanFunctionWithNonBooleanValueTriggersWarning()}.
     */
    public function testApplyBooleanUnaryFunctions(): void
    {
        $init = [ FilterParam::VAL => true ] ;

        $this->assertSame( 'IS_IPV4(doc.value)'      , FilterFunction::apply( FilterFunction::IS_IPV4        , 'doc.value' , [] , $init ) ) ;
        $this->assertSame( 'DATE_LEAPYEAR(doc.value)', FilterFunction::apply( FilterFunction::DATE_LEAP_YEAR , 'doc.value' , [] , $init ) ) ;
    }

    /**
     * Two arms ignore the key entirely — they fabricate a value rather than
     * transform a field. `randomToken` reads its length from the params.
     */
    public function testApplyFunctionsThatIgnoreTheKey(): void
    {
        $this->assertSame( 'UUID()'           , FilterFunction::apply( FilterFunction::UUID          , 'doc.value'   ) ) ;
        $this->assertSame( 'RANDOM_TOKEN(32)' , FilterFunction::apply( FilterFunction::RANDOM_TOKEN  , 'doc.value' , [ 32 ] ) ) ;
        $this->assertSame( 'RANDOM_TOKEN(16)' , FilterFunction::apply( FilterFunction::RANDOM_TOKEN  , 'doc.value' ) ) ; // default length
    }

    /**
     * A parameter is emitted **as written**: quoted by the caller when it is text,
     * left raw when it names another field. Quoting inside the helper would make
     * the second form impossible, so the choice belongs to whoever calls.
     */
    public function testApplyKeepsAParameterAsWritten(): void
    {
        // Text — the caller quotes.
        $this->assertSame( 'LIKE(doc.name,"%doe%",true)' , FilterFunction::apply( FilterFunction::LIKE , 'doc.name' , [ '"%doe%"' , true ] , [ FilterParam::VAL => true ] ) ) ;

        // Another field — left raw, and that is the point.
        $this->assertSame( 'LIKE(doc.name,doc.pattern)'  , FilterFunction::apply( FilterFunction::LIKE , 'doc.name' , [ 'doc.pattern' ]    , [ FilterParam::VAL => true ] ) ) ;
    }

    public function testApplyStringFunctionsWithParams(): void
    {
        $this->assertSame( 'FIND_LAST(doc.name,"o",0,5)'          , FilterFunction::apply( FilterFunction::FIND_LAST , 'doc.name' , [ '"o"' , 0 , 5 ] ) ) ;
        $this->assertSame( 'SPLIT(doc.name,",",3)'                , FilterFunction::apply( FilterFunction::SPLIT     , 'doc.name' , [ '","' , 3 ]     ) ) ;
        $this->assertSame( 'TOKENS(doc.name,"text_en")'           , FilterFunction::apply( FilterFunction::TOKENS    , 'doc.name' , [ '"text_en"' ]   ) ) ;
        $this->assertSame( 'LEVENSHTEIN_DISTANCE(doc.name,"Doe")' , FilterFunction::apply( FilterFunction::LEVENSHTEIN , 'doc.name' , [ '"Doe"' ]     ) ) ;
    }

    /**
     * AQL reads a limit of `0` as "keep nothing": `SPLIT("a,b,c", ",", 0)` returns an
     * empty array. A `split` without a limit must therefore omit the argument rather
     * than default it to zero, or the most natural call of the arm silently returns
     * nothing at all.
     */
    public function testApplySplitWithoutLimitOmitsTheArgument(): void
    {
        $this->assertSame( 'SPLIT(doc.name,",")'   , FilterFunction::apply( FilterFunction::SPLIT , 'doc.name' , [ '","' ] ) ) ;

        // An explicit limit is still emitted, zero included.
        $this->assertSame( 'SPLIT(doc.name,",",0)' , FilterFunction::apply( FilterFunction::SPLIT , 'doc.name' , [ '","' , 0 ] ) ) ;
    }

    /**
     * Three arms take a second operand AQL cannot invent: there is no position of
     * nothing, no similarity with nothing and no distance to nothing. Called bare,
     * each refuses through the exception `apply()` already declares, naming the arm
     * and the operand it wanted — the expected messages are written out in full,
     * since reading them back from the code under test would prove nothing.
     */
    public function testApplyRefusesAnArmWhoseRequiredOperandIsMissing(): void
    {
        $this->expectException( ValidationException::class ) ;
        $this->expectExceptionMessage( 'The "position" function requires a search value.' ) ;
        FilterFunction::apply( FilterFunction::POSITION , 'doc.tags' ) ;
    }

    public function testApplyRefusesCosSimilarityWithoutItsSecondOperand(): void
    {
        $this->expectException( ValidationException::class ) ;
        $this->expectExceptionMessage( 'The "cosSimilarity" function requires a second operand.' ) ;
        FilterFunction::apply( FilterFunction::COS_SIMILARITY , 'doc.vector' ) ;
    }

    /**
     * ⚠ This arm used to return the key untouched, which is worse than it looks:
     * the transformation vanishes and the comparison silently changes meaning —
     * `LEVENSHTEIN_DISTANCE(doc.name,"Doe") <= 2` becomes `doc.name <= 2`. A
     * well-formed answer, in `200`, matching nothing.
     */
    public function testApplyRefusesLevenshteinWithoutItsComparisonValue(): void
    {
        $this->expectException( ValidationException::class ) ;
        $this->expectExceptionMessage( 'The "levenshtein" function requires a comparison value.' ) ;
        FilterFunction::apply( FilterFunction::LEVENSHTEIN , 'doc.name' ) ;
    }

    /**
     * The same three arms, supplied, are untouched by the refusal above.
     */
    public function testApplyKeepsTheSuppliedFormsOfTheOperandArms(): void
    {
        $this->assertSame( 'POSITION(doc.tags,"x")'                , FilterFunction::apply( FilterFunction::POSITION       , 'doc.tags'   , [ '"x"' ]         ) ) ;
        $this->assertSame( 'POSITION(doc.tags,"x",true)'           , FilterFunction::apply( FilterFunction::POSITION       , 'doc.tags'   , [ '"x"' , true ]  ) ) ;
        $this->assertSame( 'COSINE_SIMILARITY(doc.vector,doc.w)'   , FilterFunction::apply( FilterFunction::COS_SIMILARITY , 'doc.vector' , [ 'doc.w' ]       ) ) ;
        $this->assertSame( 'LEVENSHTEIN_DISTANCE(doc.name,"Doe")'  , FilterFunction::apply( FilterFunction::LEVENSHTEIN    , 'doc.name'   , [ '"Doe"' ]       ) ) ;
    }

    public function testApplyDateArithmetic(): void
    {
        $this->assertSame( 'DATE_ADD(doc.created,3,"month")'      , FilterFunction::apply( FilterFunction::DATE_ADD      , 'doc.created' , [ 3 , 'month' ] ) ) ;
        $this->assertSame( 'DATE_SUBTRACT(doc.created,7,"day")'   , FilterFunction::apply( FilterFunction::DATE_SUBTRACT , 'doc.created' , [ 7 , 'day'   ] ) ) ;
        $this->assertSame( 'DATE_TRUNC(doc.created,"month")'      , FilterFunction::apply( FilterFunction::DATE_TRUNC    , 'doc.created' , [ 'month'     ] ) ) ;

        // Both take a second date, so another field is the natural operand.
        $this->assertSame( 'DATE_COMPARE(doc.created,doc.other,"days")'    , FilterFunction::apply( FilterFunction::DATE_COMPARE , 'doc.created' , [ 'doc.other' , 'days' ] ) ) ;
        $this->assertSame( 'DATE_DIFF(doc.created,doc.other,"day",true)'   , FilterFunction::apply( FilterFunction::DATE_DIFF    , 'doc.created' , [ 'doc.other' , 'day' , true ] ) ) ;
    }

    /**
     * Omitted parameters fall back to the arm's own defaults, so a bare
     * `alt:"dateAdd"` still produces valid AQL rather than a broken call.
     */
    public function testApplyDateArithmeticDefaults(): void
    {
        $this->assertSame( 'DATE_ADD(doc.created,0,"day")'      , FilterFunction::apply( FilterFunction::DATE_ADD      , 'doc.created' ) ) ;
        $this->assertSame( 'DATE_SUBTRACT(doc.created,0,"day")' , FilterFunction::apply( FilterFunction::DATE_SUBTRACT , 'doc.created' ) ) ;
        $this->assertSame( 'DATE_TRUNC(doc.created,"day")'      , FilterFunction::apply( FilterFunction::DATE_TRUNC    , 'doc.created' ) ) ;
        $this->assertSame( 'DATE_COMPARE(doc.created,DATE_NOW())'          , FilterFunction::apply( FilterFunction::DATE_COMPARE , 'doc.created' ) ) ;
        $this->assertSame( 'DATE_DIFF(doc.created,DATE_NOW(),"day",false)' , FilterFunction::apply( FilterFunction::DATE_DIFF    , 'doc.created' ) ) ;
    }

    /**
     * `yesterday` / `tomorrow` are shorthands over the same arithmetic. With no
     * param they shift the key; with one, they shift that date instead — which is
     * why they read the base from `$params[0] ?? $key`.
     */
    public function testApplyRelativeDateShorthands(): void
    {
        $this->assertSame( 'DATE_SUBTRACT(doc.created,1,"day")' , FilterFunction::apply( FilterFunction::YESTERDAY , 'doc.created' ) ) ;
        $this->assertSame( 'DATE_ADD(doc.created,1,"day")'      , FilterFunction::apply( FilterFunction::TOMORROW  , 'doc.created' ) ) ;

        $this->assertSame( 'DATE_SUBTRACT(doc.other,1,"day")'   , FilterFunction::apply( FilterFunction::YESTERDAY , 'doc.created' , [ 'doc.other' ] ) ) ;
        $this->assertSame( 'DATE_ADD(doc.other,1,"day")'        , FilterFunction::apply( FilterFunction::TOMORROW  , 'doc.created' , [ 'doc.other' ] ) ) ;
    }

    /**
     * `dateFormat` does not follow the caller-quotes convention: its third
     * parameter is a `useQuotes` switch, so the format is handed raw and the arm
     * wraps it — or does not, when the format names a field.
     */
    public function testApplyDateFormat(): void
    {
        $this->assertSame( 'DATE_FORMAT(doc.created,"%yyyy-%mm")' , FilterFunction::apply( FilterFunction::DATE_FORMAT , 'doc.created' , [ '%yyyy-%mm' ] ) ) ;
        $this->assertSame( 'DATE_FORMAT(doc.created,doc.fmt)'     , FilterFunction::apply( FilterFunction::DATE_FORMAT , 'doc.created' , [ 'doc.fmt' , false ] ) ) ;
    }

    /**
     * A bare `alt:"dateFormat"` used to hand an explicit `null` to a non-nullable
     * `string` parameter, which killed the call before it could reach the helper's
     * own ISO 8601 default. The expected pattern is written out in full here: reading
     * it from `DateFormat` would compare the arm to itself.
     */
    public function testApplyDateFormatWithoutParameterUsesTheHelperDefault(): void
    {
        $this->assertSame( 'DATE_FORMAT(doc.created,"%z")' , FilterFunction::apply( FilterFunction::DATE_FORMAT , 'doc.created' ) ) ;

        // The `useQuotes` switch still reaches the helper when the format is omitted.
        $this->assertSame( 'DATE_FORMAT(doc.created,%z)'   , FilterFunction::apply( FilterFunction::DATE_FORMAT , 'doc.created' , [ null , false ] ) ) ;
    }

    public function testApplyTimezoneConversions(): void
    {
        $this->assertSame( 'DATE_LOCALTOUTC(doc.created,"Europe/Paris")' , FilterFunction::apply( FilterFunction::DATE_LOCAL_TO_UTC , 'doc.created' , [ '"Europe/Paris"' ] ) ) ;
        $this->assertSame( 'DATE_UTCTOLOCAL(doc.created,"Europe/Paris")' , FilterFunction::apply( FilterFunction::DATE_UTC_TO_LOCAL , 'doc.created' , [ '"Europe/Paris"' ] ) ) ;
    }

    /**
     * Timezones travel through this catalogue already wrapped in AQL double quotes,
     * so the fallbacks must be quoted too. An unquoted `UTC` is not a string to
     * ArangoDB, it is a collection name — the query is rejected with a 404 at
     * execution time, which no assertion on the emitted AQL alone would reveal.
     */
    public function testApplyTimezoneConversionsWithoutParameterQuoteTheirDefault(): void
    {
        $this->assertSame( 'DATE_LOCALTOUTC(doc.created,"UTC")'          , FilterFunction::apply( FilterFunction::DATE_LOCAL_TO_UTC , 'doc.created' ) ) ;
        $this->assertSame( 'DATE_UTCTOLOCAL(doc.created,"Europe/Paris")' , FilterFunction::apply( FilterFunction::DATE_UTC_TO_LOCAL , 'doc.created' ) ) ;
    }

    // ========================================
    // INCLUDES
    // ========================================

    public function testIncludesReturnsTrueForValidConstants(): void
    {
        $this->assertTrue( FilterFunction::includes( FilterFunction::COUNT     ) ) ;
        $this->assertTrue( FilterFunction::includes( FilterFunction::LENGTH    ) ) ;
        $this->assertTrue( FilterFunction::includes( FilterFunction::LOWER     ) ) ;
        $this->assertTrue( FilterFunction::includes( FilterFunction::UPPER     ) ) ;
        $this->assertTrue( FilterFunction::includes( FilterFunction::TRIM      ) ) ;
        $this->assertTrue( FilterFunction::includes( FilterFunction::ABS       ) ) ;
        $this->assertTrue( FilterFunction::includes( FilterFunction::AVG       ) ) ;
        $this->assertTrue( FilterFunction::includes( FilterFunction::DATE_YEAR ) ) ;
    }

    public function testIncludesReturnsFalseForInvalidValues(): void
    {
        $this->assertFalse( FilterFunction::includes( 'invalid' ) ) ;
        $this->assertFalse( FilterFunction::includes( 'COUNT'   ) ) ; // uppercase
        $this->assertFalse( FilterFunction::includes( 'LOWER'   ) ) ; // uppercase
        $this->assertFalse( FilterFunction::includes( ''        ) ) ;
        $this->assertFalse( FilterFunction::includes( null      ) ) ;
    }

    // ========================================
    // ENUMS
    // ========================================

    public function testEnumsReturnsAllConstants(): void
    {
        $enums = FilterFunction::enums() ;

        $this->assertIsArray( $enums ) ;
        $this->assertContains( FilterFunction::COUNT     , $enums ) ;
        $this->assertContains( FilterFunction::LENGTH    , $enums ) ;
        $this->assertContains( FilterFunction::LOWER     , $enums ) ;
        $this->assertContains( FilterFunction::UPPER     , $enums ) ;
        $this->assertContains( FilterFunction::ABS       , $enums ) ;
        $this->assertContains( FilterFunction::AVG       , $enums ) ;
        $this->assertContains( FilterFunction::DATE_YEAR , $enums ) ;
    }
}
