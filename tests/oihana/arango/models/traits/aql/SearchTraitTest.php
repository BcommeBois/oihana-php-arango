<?php

namespace tests\oihana\arango\models\traits\aql;

use ReflectionMethod;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Logic;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\models\enums\Search;
use oihana\arango\models\traits\aql\SearchTrait;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function oihana\arango\db\helpers\accentPattern;

/**
 * Bare host exposing {@see SearchTrait} (and the BindTrait it relies on) for
 * isolated testing. Bind names are passed explicitly, so the query id is unused
 * and the emitted AQL / `$binds` are deterministic.
 */
class SearchTraitStub
{
    use SearchTrait ;

    /**
     * The projection definition, mirroring the host model's `$fields`. Left
     * `null` by default so the existing tests keep the fail-open behaviour; a
     * test sets it to exercise the inherited `Field::REQUIRES` gate.
     */
    public ?array $fields = null ;

    public function __construct()
    {
        $this->initializeQueryID( 'q' ) ;
    }
}

/**
 * Characterization coverage for {@see SearchTrait}: initializeSearchable and
 * prepareSearch (the `?search=Marc,Marco` grammar turned into a parenthesised
 * OR of case-insensitive LIKE() predicates over every searchable field).
 */
class SearchTraitTest extends TestCase
{
    private function stub( ?array $searchable = [ 'name' , 'firstName' ] ) :SearchTraitStub
    {
        $stub = new SearchTraitStub() ;
        $stub->searchable = $searchable ;
        return $stub ;
    }

    // ---------------------------------------------------------------- initializeSearchable

    public function testInitializeSearchableSetsAndReturnsSelf() :void
    {
        $stub = new SearchTraitStub() ;
        $result = $stub->initializeSearchable( [ 'searchable' => [ 'a' ] ] ) ;

        $this->assertSame( $stub , $result ) ;
        $this->assertSame( [ 'a' ] , $stub->searchable ) ;
    }

    public function testInitializeSearchableWithEmptyArrayKeepsExisting() :void
    {
        $stub = new SearchTraitStub() ;
        $stub->initializeSearchable( [ 'searchable' => [ 'a' ] ] ) ;
        $stub->initializeSearchable( [] ) ;

        $this->assertSame( [ 'a' ] , $stub->searchable ) ;
    }

    // ---------------------------------------------------------------- prepareSearch : happy paths

    public function testSingleWordOrsEverySearchableField() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(LIKE(doc.name,@search_0,true) || LIKE(doc.firstName,@search_0,true))' ,
            $this->stub()->prepareSearch( 'Marc' , $binds ) ,
        ) ;
        $this->assertSame( [ 'search_0' => '%Marc%' ] , $binds ) ;
    }

    public function testCommaSeparatedWordsEachBindAndOrAcrossFields() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(LIKE(doc.name,@search_0,true) || LIKE(doc.firstName,@search_0,true)'
            . ' || LIKE(doc.name,@search_1,true) || LIKE(doc.firstName,@search_1,true))' ,
            $this->stub()->prepareSearch( 'Marc,Marco' , $binds ) ,
        ) ;
        $this->assertSame( [ 'search_0' => '%Marc%' , 'search_1' => '%Marco%' ] , $binds ) ;
    }

    public function testSearchPassedAsArrayUsesTheSearchKey() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(LIKE(doc.name,@search_0,true) || LIKE(doc.firstName,@search_0,true))' ,
            $this->stub()->prepareSearch( [ Arango::SEARCH => 'Marc' ] , $binds ) ,
        ) ;
        $this->assertSame( [ 'search_0' => '%Marc%' ] , $binds ) ;
    }

    public function testExplicitSearchableParameterOverridesInstanceFields() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(LIKE(doc.email,@search_0,true))' ,
            $this->stub()->prepareSearch( 'Marc' , $binds , [ 'email' ] ) ,
        ) ;
    }

    public function testCustomDocumentReferenceIsUsedInKeys() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(LIKE(x.name,@search_0,true))' ,
            $this->stub()->prepareSearch( 'Marc' , $binds , [ 'name' ] , 'x' ) ,
        ) ;
    }

    // ---------------------------------------------------------------- initializeSearchOperator

    public function testInitializeSearchOperatorDefaultsToOr() :void
    {
        $this->assertSame( Logic::OR , ( new SearchTraitStub() )->searchOperator ) ;
    }

    public function testInitializeSearchOperatorReadsTheInitKeyAndReturnsSelf() :void
    {
        $stub   = new SearchTraitStub() ;
        $result = $stub->initializeSearchOperator( [ Search::OPERATOR => Logic::AND ] ) ;

        $this->assertSame( $stub , $result ) ;
        $this->assertSame( Logic::AND , $stub->searchOperator ) ;
    }

    public function testInitializeSearchOperatorNormalizesAndKeepsDefaultWhenAbsent() :void
    {
        $stub = new SearchTraitStub() ;

        $stub->initializeSearchOperator( [ Search::OPERATOR => 'nonsense' ] ) ; // normalized to AND
        $this->assertSame( Logic::AND , $stub->searchOperator ) ;

        $stub->initializeSearchOperator( [] ) ; // key absent → keeps the current value
        $this->assertSame( Logic::AND , $stub->searchOperator ) ;

        $stub->initializeSearchOperator( [ Search::OPERATOR => Logic::OR ] ) ;
        $this->assertSame( Logic::OR , $stub->searchOperator ) ;
    }

    // ---------------------------------------------------------------- prepareSearch : Search::OPERATOR (AND)

    public function testOperatorAndRequiresEveryWordInTheField() :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator = Logic::AND ;

        $binds = [] ;
        $this->assertSame
        (
            '((LIKE(doc.name,@search_0_0,true) && LIKE(doc.name,@search_0_1,true))'
            . ' || (LIKE(doc.firstName,@search_0_0,true) && LIKE(doc.firstName,@search_0_1,true)))' ,
            $stub->prepareSearch( 'doe john' , $binds ) ,
        ) ;
        $this->assertSame( [ 'search_0_0' => '%doe%' , 'search_0_1' => '%john%' ] , $binds ) ;
    }

    public function testOperatorAndSingleWordHasNoConjunction() :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator = Logic::AND ;

        $binds = [] ;
        $this->assertSame
        (
            '(LIKE(doc.name,@search_0_0,true) || LIKE(doc.firstName,@search_0_0,true))' ,
            $stub->prepareSearch( 'john' , $binds ) ,
        ) ;
        $this->assertSame( [ 'search_0_0' => '%john%' ] , $binds ) ;
    }

    public function testOperatorAndTrimsAndCollapsesWhitespace() :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator = Logic::AND ;

        $binds = [] ;
        $this->assertSame
        (
            '((LIKE(doc.name,@search_0_0,true) && LIKE(doc.name,@search_0_1,true))'
            . ' || (LIKE(doc.firstName,@search_0_0,true) && LIKE(doc.firstName,@search_0_1,true)))' ,
            $stub->prepareSearch( 'doe  john ' , $binds ) ,
        ) ;
        $this->assertSame( [ 'search_0_0' => '%doe%' , 'search_0_1' => '%john%' ] , $binds ) ;
    }

    public function testOperatorAndKeepsCommaTermsOr() :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator = Logic::AND ;

        $binds = [] ;
        $this->assertSame
        (
            '((LIKE(doc.name,@search_0_0,true) && LIKE(doc.name,@search_0_1,true))'
            . ' || (LIKE(doc.firstName,@search_0_0,true) && LIKE(doc.firstName,@search_0_1,true))'
            . ' || LIKE(doc.name,@search_1_0,true) || LIKE(doc.firstName,@search_1_0,true))' ,
            $stub->prepareSearch( 'doe john,dupont' , $binds ) ,
        ) ;
        $this->assertSame
        (
            [ 'search_0_0' => '%doe%' , 'search_0_1' => '%john%' , 'search_1_0' => '%dupont%' ] ,
            $binds ,
        ) ;
    }

    public function testOperatorAndSkipsAWhitespaceOnlyTermButStillConsumesItsIndex() :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator = Logic::AND ;

        // « john, ,doe » : the middle term holds no word at all, so it
        // contributes no predicate. It must NOT contribute a bind either — and,
        // crucially, it still consumes its term index: the third term is bound as
        // @search_2_0, never @search_1_0. Were the index not incremented before
        // the `continue`, every following term would silently shift down one slot.
        $binds = [] ;
        $this->assertSame
        (
            '(LIKE(doc.name,@search_0_0,true) || LIKE(doc.firstName,@search_0_0,true)'
            . ' || LIKE(doc.name,@search_2_0,true) || LIKE(doc.firstName,@search_2_0,true))' ,
            $stub->prepareSearch( 'john, ,doe' , $binds ) ,
        ) ;
        $this->assertSame( [ 'search_0_0' => '%john%' , 'search_2_0' => '%doe%' ] , $binds ) ;
    }

    // ---------------------------------------------------------------- initializeSearchSeparators

    public function testInitializeSearchSeparatorsDefaultsToHyphen() :void
    {
        $this->assertSame( '-' , ( new SearchTraitStub() )->searchSeparators ) ;
    }

    public function testInitializeSearchSeparatorsReadsStringArrayAndKeepsDefault() :void
    {
        $stub = new SearchTraitStub() ;

        $result = $stub->initializeSearchSeparators( [ Search::SEPARATORS => './' ] ) ;
        $this->assertSame( $stub , $result ) ;
        $this->assertSame( './' , $stub->searchSeparators ) ;

        $stub->initializeSearchSeparators( [ Search::SEPARATORS => [ '-' , '.' ] ] ) ; // list → joined string
        $this->assertSame( '-.' , $stub->searchSeparators ) ;

        $stub->initializeSearchSeparators( [] ) ; // key absent → keeps the current value
        $this->assertSame( '-.' , $stub->searchSeparators ) ;

        $stub->initializeSearchSeparators( [ Search::SEPARATORS => '' ] ) ; // explicit empty → whitespace only
        $this->assertSame( '' , $stub->searchSeparators ) ;
    }

    // ---------------------------------------------------------------- prepareSearch : Search::SEPARATORS (AND)

    public function testOperatorAndSplitsOnHyphenByDefault() :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator = Logic::AND ;

        $binds = [] ;
        $this->assertSame
        (
            '((LIKE(doc.name,@search_0_0,true) && LIKE(doc.name,@search_0_1,true))'
            . ' || (LIKE(doc.firstName,@search_0_0,true) && LIKE(doc.firstName,@search_0_1,true)))' ,
            $stub->prepareSearch( 'Jean-Marc' , $binds ) ,
        ) ;
        $this->assertSame( [ 'search_0_0' => '%Jean%' , 'search_0_1' => '%Marc%' ] , $binds ) ;
    }

    public function testOperatorAndEmptySeparatorsKeepsHyphenatedWordWhole() :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator   = Logic::AND ;
        $stub->searchSeparators = '' ; // whitespace only

        $binds = [] ;
        $this->assertSame
        (
            '(LIKE(doc.name,@search_0_0,true) || LIKE(doc.firstName,@search_0_0,true))' ,
            $stub->prepareSearch( 'Jean-Marc' , $binds ) ,
        ) ;
        $this->assertSame( [ 'search_0_0' => '%Jean-Marc%' ] , $binds ) ;
    }

    // ---------------------------------------------------------------- prepareSearch : null results

    public function testEmptyStringReturnsNull() :void
    {
        $binds = [] ;
        $this->assertNull( $this->stub()->prepareSearch( '' , $binds ) ) ;
    }

    public function testNullSearchReturnsNull() :void
    {
        $binds = [] ;
        $this->assertNull( $this->stub()->prepareSearch( null , $binds ) ) ;
    }

    public function testArrayWithoutSearchKeyReturnsNull() :void
    {
        $binds = [] ;
        $this->assertNull( $this->stub()->prepareSearch( [] , $binds ) ) ;
    }

    public function testEmptySearchableReturnsNull() :void
    {
        $binds = [] ;
        $this->assertNull( $this->stub()->prepareSearch( 'Marc' , $binds , [] ) ) ;
    }

    public function testNullInstanceSearchableReturnsNull() :void
    {
        $binds = [] ;
        $this->assertNull( $this->stub( null )->prepareSearch( 'Marc' , $binds ) ) ;
    }

    // ---------------------------------------------------------------- prepareSearch : permission gating (VF5)

    public function testGatedSearchableFieldKeptWhenAuthorized() :void
    {
        $stub  = $this->stub( [ 'name' , [ Search::KEY => 'firstName' , Search::REQUIRES => 'u:fn' ] ] ) ;
        $binds = [] ;

        $this->assertSame
        (
            '(LIKE(doc.name,@search_0,true) || LIKE(doc.firstName,@search_0,true))' ,
            $stub->prepareSearch( [ Arango::SEARCH => 'Marc' , Arango::AUTHORIZER => fn() => true ] , $binds ) ,
        ) ;
    }

    public function testGatedSearchableFieldDroppedWhenDenied() :void
    {
        $stub  = $this->stub( [ 'name' , [ Search::KEY => 'firstName' , Search::REQUIRES => 'u:fn' ] ] ) ;
        $binds = [] ;

        $this->assertSame
        (
            '(LIKE(doc.name,@search_0,true))' ,
            $stub->prepareSearch( [ Arango::SEARCH => 'Marc' , Arango::AUTHORIZER => fn() => false ] , $binds ) ,
        ) ;
    }

    public function testMapFormGatedEntryIsTolerated() :void
    {
        // The 'field' => [ … ] map form is accepted too (field falls back to the key).
        $stub  = $this->stub( [ 'name' , 'firstName' => [ Search::REQUIRES => 'u:fn' ] ] ) ;
        $binds = [] ;

        $this->assertSame
        (
            '(LIKE(doc.name,@search_0,true))' ,
            $stub->prepareSearch( [ Arango::SEARCH => 'Marc' , Arango::AUTHORIZER => fn() => false ] , $binds ) ,
        ) ;
    }

    public function testEverySearchableFieldDeniedMatchesNothing() :void
    {
        $stub  = $this->stub( [ [ Search::KEY => 'secret' , Search::REQUIRES => 's:x' ] ] ) ;
        $binds = [] ;

        $this->assertSame( 'false' , $stub->prepareSearch( [ Arango::SEARCH => 'Marc' , Arango::AUTHORIZER => fn() => false ] , $binds ) ) ;
        $this->assertSame( [] , $binds , 'No term is bound when the search matches nothing.' ) ;
    }

    public function testGateFailsOpenWithoutAuthorizer() :void
    {
        // No Arango::AUTHORIZER → the gated field stays searchable (layer disabled).
        $stub  = $this->stub( [ 'name' , [ Search::KEY => 'firstName' , Search::REQUIRES => 'u:fn' ] ] ) ;
        $binds = [] ;

        $this->assertSame
        (
            '(LIKE(doc.name,@search_0,true) || LIKE(doc.firstName,@search_0,true))' ,
            $stub->prepareSearch( 'Marc' , $binds ) ,
        ) ;
    }

    // ---------------------------------------------------------------- prepareSearch : inherited projection gate (T2)

    public function testSearchFieldInheritedProjectionRequiresDroppedWhenDenied() :void
    {
        // `salary` is masked from reading by the projection's Field::REQUIRES; the
        // search must inherit that gate even without a per-field Search::REQUIRES.
        $stub = $this->stub( [ 'name' , 'salary' ] ) ;
        $stub->fields = [ 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
        $binds = [] ;

        $this->assertSame
        (
            '(LIKE(doc.name,@search_0,true))' ,
            $stub->prepareSearch( [ Arango::SEARCH => 'Marc' , Arango::AUTHORIZER => fn() => false ] , $binds ) ,
        ) ;
    }

    public function testSearchFieldInheritedProjectionRequiresKeptWhenGranted() :void
    {
        $stub = $this->stub( [ 'name' , 'salary' ] ) ;
        $stub->fields = [ 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
        $binds = [] ;

        $this->assertSame
        (
            '(LIKE(doc.name,@search_0,true) || LIKE(doc.salary,@search_0,true))' ,
            $stub->prepareSearch( [ Arango::SEARCH => 'Marc' , Arango::AUTHORIZER => fn() => true ] , $binds ) ,
        ) ;
    }

    public function testSoleSearchFieldDeniedByProjectionMatchesNothing() :void
    {
        $stub = $this->stub( [ 'salary' ] ) ;
        $stub->fields = [ 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
        $binds = [] ;

        $this->assertSame( 'false' , $stub->prepareSearch( [ Arango::SEARCH => 'Marc' , Arango::AUTHORIZER => fn() => false ] , $binds ) ) ;
        $this->assertSame( [] , $binds , 'No term is bound when the search matches nothing.' ) ;
    }

    public function testSearchFieldWithoutProjectionRequiresIsUnaffected() :void
    {
        // A projected field carrying no Field::REQUIRES stays searchable even when
        // the authorizer denies everything — nothing to inherit.
        $stub = $this->stub( [ 'name' ] ) ;
        $stub->fields = [ 'name' => true ] ;
        $binds = [] ;

        $this->assertSame
        (
            '(LIKE(doc.name,@search_0,true))' ,
            $stub->prepareSearch( [ Arango::SEARCH => 'Marc' , Arango::AUTHORIZER => fn() => false ] , $binds ) ,
        ) ;
    }

    public function testSearchFieldAbsentFromProjectionStaysSearchable() :void
    {
        // `name` is searchable but not declared in the projection: nothing to
        // inherit, it stays searchable (fail-open, symmetric with filter — "search
        // on a value you do not display").
        $stub = $this->stub( [ 'name' ] ) ;
        $stub->fields = [ 'other' => [ Field::REQUIRES => 'x:y' ] ] ;
        $binds = [] ;

        $this->assertSame
        (
            '(LIKE(doc.name,@search_0,true))' ,
            $stub->prepareSearch( [ Arango::SEARCH => 'Marc' , Arango::AUTHORIZER => fn() => false ] , $binds ) ,
        ) ;
    }

    public function testProjectionGateComposesWithSearchRequires() :void
    {
        // Both gates must grant: Search::REQUIRES ('s:x') AND the projection's
        // Field::REQUIRES ('p:y'). The authorizer grants the search subject but
        // denies the projection one → the field is dropped (AND).
        $stub = $this->stub( [ 'name' , [ Search::KEY => 'salary' , Search::REQUIRES => 's:x' ] ] ) ;
        $stub->fields = [ 'salary' => [ Field::REQUIRES => 'p:y' ] ] ;
        $binds = [] ;

        $this->assertSame
        (
            '(LIKE(doc.name,@search_0,true))' ,
            $stub->prepareSearch( [ Arango::SEARCH => 'Marc' , Arango::AUTHORIZER => fn( $s ) => $s === 's:x' ] , $binds ) ,
        ) ;
    }

    public function testInheritedProjectionGateFailsOpenWithoutAuthorizer() :void
    {
        // No authorizer → the projection gate is disabled, the field stays searchable.
        $stub = $this->stub( [ 'salary' ] ) ;
        $stub->fields = [ 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
        $binds = [] ;

        $this->assertSame
        (
            '(LIKE(doc.salary,@search_0,true))' ,
            $stub->prepareSearch( 'Marc' , $binds ) ,
        ) ;
    }

    // ---------------------------------------------------------------- getSearchableSpecs

    public function testGetSearchableSpecsNormalizesEveryEntryShape() :void
    {
        $stub = $this->stub(
        [
            'name' ,                                                    // plain string
            [ Search::KEY => 'salary' , Search::REQUIRES => 'hr:s' ] ,  // list entry (Search::KEY)
            'email' => [ Search::REQUIRES => 'e:r' ] ,                  // map form (tolerated)
        ]) ;

        $method = new ReflectionMethod( $stub , 'getSearchableSpecs' ) ;

        $this->assertSame
        (
            [
                'name'   => [] ,
                'salary' => [ Search::REQUIRES => 'hr:s' ] ,
                'email'  => [ Search::REQUIRES => 'e:r' ] ,
            ] ,
            $method->invoke( $stub ) ,
        ) ;
    }

    // ---------------------------------------------------------------- empty words, spaces and wildcards

    /**
     * @return array<string, array{string, string, array<string, string>}>
     */
    public static function cleanedSearches() :array
    {
        return
        [
            'a final comma'         => [ Logic::OR  , 'wood,'     , [ 'search_0'   => '%wood%' ] ] ,
            'a first comma'         => [ Logic::OR  , ',wood'     , [ 'search_1'   => '%wood%' ] ] ,
            'spaces around a word'  => [ Logic::OR  , ' wood , '  , [ 'search_0'   => '%wood%' ] ] ,
            'spaces inside a term'  => [ Logic::OR  , 'oak wood'  , [ 'search_0'   => '%oak wood%' ] ] ,
            'any characters'        => [ Logic::OR  , '100%'      , [ 'search_0'   => '%100\\%%' ] ] ,
            'one character'         => [ Logic::OR  , 'plan_a'    , [ 'search_0'   => '%plan\\_a%' ] ] ,
            'a backslash'           => [ Logic::OR  , 'a\\b'      , [ 'search_0'   => '%a\\\\b%' ] ] ,
            'every word, wildcards' => [ Logic::AND , 'plan_a,%'  , [ 'search_0_0' => '%plan\\_a%' , 'search_1_0' => '%\\%%' ] ] ,
        ] ;
    }

    /**
     * @param array<string, string> $expected
     */
    #[DataProvider( 'cleanedSearches' )]
    public function testASearchBindsTheWordsAsTheyAreWritten( string $operator , string $search , array $expected ) :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator = $operator ;

        $binds = [] ;
        $this->assertNotNull( $stub->prepareSearch( $search , $binds ) ) ;
        $this->assertSame( $expected , $binds ) ;
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function emptySearches() :array
    {
        return
        [
            'a comma'              => [ Logic::OR  , ','   ] ,
            'spaces'               => [ Logic::OR  , '  '  ] ,
            'spaces and commas'    => [ Logic::OR  , ' , ' ] ,
            'a comma, every word'  => [ Logic::AND , ','   ] ,
            'spaces, every word'   => [ Logic::AND , '  '  ] ,
            'a no-break space'     => [ Logic::OR  , "\u{00A0}" ] ,
        ] ;
    }

    /**
     * Without any word, there is no search — as with an empty text. It used to match every text, or to write `()`.
     */
    #[DataProvider( 'emptySearches' )]
    public function testASearchWithoutAnyWordIsNoSearch( string $operator , string $search ) :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator = $operator ;

        $binds = [] ;
        $this->assertNull( $stub->prepareSearch( $search , $binds ) ) ;
        $this->assertSame( [] , $binds ) ;
    }

    /**
     * Separators only : something was asked for, and nothing holds it. It used to answer the whole list.
     */
    public function testASearchMadeOfSeparatorsFindsNothing() :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator   = Logic::AND ;
        $stub->searchSeparators = '-.' ;

        foreach ( [ '-' , '...' , ' - , .' ] as $search )
        {
            $binds = [] ;
            $this->assertSame( 'false' , $stub->prepareSearch( $search , $binds ) ) ;
            $this->assertSame( []      , $binds ) ;
        }

        // Beside a word, a term made of separators asks nothing.
        $binds = [] ;
        $this->assertStringContainsString( 'LIKE' , $stub->prepareSearch( '...,marc' , $binds ) ) ;
        $this->assertSame( [ '%marc%' ] , array_values( $binds ) ) ;
    }

    // ---------------------------------------------------------------- Search::ACROSS and Search::ACCENT

    /**
     * Only a boolean moves them : a misspelt value keeps the rule of today, and an absent key keeps the current one.
     */
    public function testInitializeSearchAcrossAndAccentReadTheirKey() :void
    {
        $stub = new SearchTraitStub() ;

        $this->assertFalse( $stub->searchAcross ) ;
        $this->assertTrue ( $stub->searchAccent ) ;

        $this->assertSame( $stub , $stub->initializeSearchAcross( [ Search::ACROSS => 'yes' ] ) ) ;
        $this->assertSame( $stub , $stub->initializeSearchAccent( [ Search::ACCENT => 'no'  ] ) ) ;
        $this->assertFalse( $stub->searchAcross ) ;
        $this->assertTrue ( $stub->searchAccent ) ;

        $stub->initializeSearchAcross( [ Search::ACROSS => true  ] )->initializeSearchAcross( [] ) ;
        $stub->initializeSearchAccent( [ Search::ACCENT => false ] )->initializeSearchAccent( [] ) ;
        $this->assertTrue ( $stub->searchAcross ) ;
        $this->assertFalse( $stub->searchAccent ) ;
    }

    public function testAcrossReadsTheFieldsAsOneText() :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator = Logic::AND ;
        $stub->searchAcross   = true ;

        $binds = [] ;
        $this->assertSame
        (
            "((LIKE(CONCAT_SEPARATOR('\\n',doc.name,doc.firstName),@search_0_0,true)"
            . " && LIKE(CONCAT_SEPARATOR('\\n',doc.name,doc.firstName),@search_0_1,true)))" ,
            $stub->prepareSearch( 'doe john' , $binds ) ,
        ) ;
        $this->assertSame( [ 'search_0_0' => '%doe%' , 'search_0_1' => '%john%' ] , $binds ) ;
    }

    /**
     * One word, one field, or the whole term as one block : there is nothing to look for elsewhere.
     */
    public function testAcrossChangesNothingWhenItHasNoEffect() :void
    {
        foreach ( [ [ Logic::AND , 'john' , null ] , [ Logic::AND , 'doe john' , [ 'name' ] ] , [ Logic::OR , 'doe john' , null ] ] as [ $operator , $search , $searchable ] )
        {
            $queries = [] ;

            foreach ( [ false , true ] as $across )
            {
                $stub = $this->stub() ;
                $stub->searchOperator = $operator ;
                $stub->searchAcross   = $across ;

                $binds     = [] ;
                $queries[] = [ $stub->prepareSearch( $search , $binds , $searchable ) , $binds ] ;
            }

            $this->assertSame( $queries[ 0 ] , $queries[ 1 ] ) ;
        }
    }

    /**
     * A locked field leaves the assembled text : it never helps to find a document.
     */
    public function testAcrossLeavesALockedFieldOut() :void
    {
        $stub = $this->stub( [ 'name' , 'firstName' , [ Search::KEY => 'salary' , Search::REQUIRES => 'hr:salary' ] ] ) ;
        $stub->searchOperator = Logic::AND ;
        $stub->searchAcross   = true ;

        $binds = [] ;
        $query = (string) $stub->prepareSearch( [ Arango::SEARCH => 'doe john' , Arango::AUTHORIZER => static fn() :bool => false ] , $binds ) ;

        $this->assertStringContainsString   ( 'doc.firstName' , $query ) ;
        $this->assertStringNotContainsString( 'salary'        , $query ) ;
    }

    public function testWithoutTheAccentsThePatternReplacesTheWildcards() :void
    {
        $stub = $this->stub() ;
        $stub->searchAccent = false ;

        $binds = [] ;
        $this->assertSame
        (
            '(REGEX_TEST(doc.name,@search_0,true) || REGEX_TEST(doc.firstName,@search_0,true))' ,
            $stub->prepareSearch( 'Chêne massif' , $binds ) ,
        ) ;
        $this->assertSame( [ 'search_0' => accentPattern( 'chene massif' ) ] , $binds ) ;
    }

    public function testAcrossAndAccentWorkTogether() :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator = Logic::AND ;
        $stub->searchAcross   = true ;
        $stub->searchAccent   = false ;

        $text  = "CONCAT_SEPARATOR('\\n',doc.name,doc.firstName)" ;
        $binds = [] ;
        $this->assertSame
        (
            '((REGEX_TEST(' . $text . ',@search_0_0,true) && REGEX_TEST(' . $text . ',@search_0_1,true))'
            . ' || REGEX_TEST(doc.name,@search_1_0,true) || REGEX_TEST(doc.firstName,@search_1_0,true))' ,
            $stub->prepareSearch( 'doe rené,pin' , $binds ) ,
        ) ;
        $this->assertSame( [ accentPattern( 'doe' ) , accentPattern( 'rene' ) , accentPattern( 'pin' ) ] , array_values( $binds ) ) ;
    }

    /**
     * Both signs of the apostrophe give one query, whatever was typed.
     */
    public function testAnApostropheIsSearchedWithBothSigns() :void
    {
        foreach ( [ "l'atelier" , 'l’atelier' ] as $search )
        {
            $binds = [] ;
            $this->assertSame
            (
                '(LIKE(doc.name,@search_0,true) || LIKE(doc.firstName,@search_0,true)'
                . ' || LIKE(doc.name,@search_1,true) || LIKE(doc.firstName,@search_1,true))' ,
                $this->stub()->prepareSearch( $search , $binds ) ,
                $search ,
            ) ;
            $this->assertSame( [ 'search_0' => "%l'atelier%" , 'search_1' => '%l’atelier%' ] , $binds , $search ) ;
        }
    }

    /**
     * With every word required, the words of one sign are never mixed with the words of the other.
     */
    public function testAnApostropheKeepsEveryWordRequired() :void
    {
        $stub = $this->stub() ;
        $stub->searchOperator = Logic::AND ;
        $stub->searchAcross   = true ;

        $text  = "CONCAT_SEPARATOR('\\n',doc.name,doc.firstName)" ;
        $binds = [] ;
        $this->assertSame
        (
            '((LIKE(' . $text . ',@search_0_0,true) && LIKE(' . $text . ',@search_0_1,true))'
            . ' || (LIKE(' . $text . ',@search_1_0,true) && LIKE(' . $text . ',@search_1_1,true)))' ,
            $stub->prepareSearch( 'bois d’ivoire' , $binds ) ,
        ) ;
        $this->assertSame( [ '%bois%' , "%d'ivoire%" , '%bois%' , '%d’ivoire%' ] , array_values( $binds ) ) ;
    }
}
