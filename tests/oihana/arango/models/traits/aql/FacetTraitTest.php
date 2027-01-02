<?php

namespace tests\oihana\arango\models\traits\aql;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Traversal;
use oihana\arango\db\enums\Logic;
use oihana\arango\enums\Arango;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterLookup;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\exceptions\ValidationException;

use oihana\reflect\exceptions\ConstantException;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Characterization coverage for {@see FacetTrait} (initializeFacets + the
 * prepareFacets dispatcher) and the seven HasFacet* builders it composes.
 *
 * Bind names are always passed explicitly by the builders, so aqlBind() never
 * touches the query id — the emitted AQL and `$binds` side effects are fully
 * deterministic and asserted as exact strings.
 */
class FacetTraitTest extends TestCase
{
    private function stub() :FacetTraitStub
    {
        return new FacetTraitStub() ;
    }

    // ---------------------------------------------------------------- initializeFacets

    public function testInitializeFacetsSetsAndReturnsSelf() :void
    {
        $stub = $this->stub() ;
        $result = $stub->initializeFacets( [ 'facets' => [ 'x' => [ Facet::TYPE => Facet::FIELD ] ] ] ) ;

        $this->assertSame( $stub , $result ) ;
        $this->assertSame( [ 'x' => [ Facet::TYPE => Facet::FIELD ] ] , $stub->facets ) ;
    }

    public function testInitializeFacetsWithEmptyArrayKeepsExisting() :void
    {
        $stub = $this->stub() ;
        $stub->initializeFacets( [ 'facets' => [ 'x' => 1 ] ] ) ;
        $stub->initializeFacets( [] ) ;

        $this->assertSame( [ 'x' => 1 ] , $stub->facets ) ;
    }

    // ---------------------------------------------------------------- prepareFacets : empty / null

    public function testPrepareFacetsReturnsEmptyWhenNoFacetsKey() :void
    {
        $this->assertSame( '' , $this->stub()->callPrepareFacets( [] ) ) ;
    }

    public function testPrepareFacetsReturnsEmptyWhenNothingIsChosen() :void
    {
        $this->assertSame( '' , $this->stub()->callPrepareFacets( null ) ) ;
        $this->assertSame( '' , $this->stub()->callPrepareFacets( [ Arango::FACETS => null ] ) ) ;
        $this->assertSame( '' , $this->stub()->callPrepareFacets( [ Arango::FACETS => []   ] ) ) ;
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function unreadableFacets() :array
    {
        return
        [
            'a JSON text'     => [ '{"city":"Lyon"}'             , 'string given'     ] ,
            'another text'    => [ 'Lyon'                        , 'string given'     ] ,
            'an empty text'   => [ ''                            , 'string given'     ] ,
            'an integer'      => [ 12                            , 'int given'        ] ,
            'false'           => [ false                         , 'bool given'       ] ,
            'true'            => [ true                          , 'bool given'       ] ,
            'an object'       => [ (object) [ 'city' => 'Lyon' ] , 'stdClass given'   ] ,
            'an empty object' => [ (object) []                   , 'stdClass given'   ] ,
            'a list'          => [ [ 'Lyon' ]                    , 'a list was given' ] ,
        ] ;
    }

    /**
     * Left out, they would answer the whole list. The order a facet asks for reads them too, and says the same.
     */
    #[DataProvider( 'unreadableFacets' )]
    public function testFacetsThatAreNotGivenByNameAreRefused( mixed $facets , string $given ) :void
    {
        $stub  = $this->stub() ;
        $calls =
        [
            static fn() => $stub->callPrepareFacets( [ Arango::FACETS => $facets ] ) ,
            static fn() => $stub->hasFacetRank     ( [ Arango::FACETS => $facets ] ) ,
        ] ;

        foreach( $calls as $call )
        {
            try
            {
                $call() ;
                $this->fail( 'The facets were not refused.' ) ;
            }
            catch( RequestValidationException $error )
            {
                $this->assertSame( 400 , $error->getCode() ) ;
                $this->assertSame( 'Facets are given by name — {"name":…} —, ' . $given . '.' , $error->getMessage() ) ;
            }
        }
    }

    // ---------------------------------------------------------------- prepareFacets : dispatch / joining

    public function testPrepareFacetsDispatchesFieldType() :void
    {
        $stub = $this->stub() ;
        $stub->facets = [ 'withStatus' => [ Facet::TYPE => Facet::FIELD ] ] ;

        $binds = [] ;
        $aql   = $stub->callPrepareFacets( [ Arango::FACETS => [ 'withStatus' => 'draft' ] ] , $binds ) ;

        $this->assertSame( '(doc.withStatus =~ @withStatus_0)' , $aql ) ;
        $this->assertSame( [ 'withStatus_0' => 'draft' ] , $binds ) ;
    }

    public function testPrepareFacetsUnknownTypeFallsBackToFieldBuilder() :void
    {
        $stub = $this->stub() ;
        $stub->facets = [ 'w' => [ Facet::TYPE => 'weird_unhandled_type' ] ] ;

        $binds = [] ;
        $this->assertSame
        (
            '(doc.w =~ @w_0)' ,
            $stub->callPrepareFacets( [ Arango::FACETS => [ 'w' => 'draft' ] ] , $binds ) ,
        ) ;
    }

    public function testPrepareFacetsJoinsMultipleWithAnd() :void
    {
        $stub = $this->stub() ;
        $stub->facets = [ 'a' => [ Facet::TYPE => Facet::FIELD ] , 'b' => [ Facet::TYPE => Facet::FIELD ] ] ;

        $binds = [] ;
        $this->assertSame
        (
            '(doc.a =~ @a_0) && (doc.b =~ @b_0)' ,
            $stub->callPrepareFacets( [ Arango::FACETS => [ 'a' => 'x' , 'b' => 'y' ] ] , $binds , AQL::DOC , Logic::AND ) ,
        ) ;
    }

    public function testPrepareFacetsJoinsMultipleWithOr() :void
    {
        $stub = $this->stub() ;
        $stub->facets = [ 'a' => [ Facet::TYPE => Facet::FIELD ] , 'b' => [ Facet::TYPE => Facet::FIELD ] ] ;

        $binds = [] ;
        $this->assertSame
        (
            '(doc.a =~ @a_0) || (doc.b =~ @b_0)' ,
            $stub->callPrepareFacets( [ Arango::FACETS => [ 'a' => 'x' , 'b' => 'y' ] ] , $binds , AQL::DOC , Logic::OR ) ,
        ) ;
    }

    public function testPrepareFacetsWithoutTypeFallsBackToFieldBuilder() :void
    {
        // A facet definition missing Facet::TYPE resolves to null (no notice) and
        // routes to the default FIELD builder.
        $stub = $this->stub() ;
        $stub->facets = [ 'withStatus' => [] ] ;

        $binds = [] ;
        $this->assertSame
        (
            '(doc.withStatus =~ @withStatus_0)' ,
            $stub->callPrepareFacets( [ Arango::FACETS => [ 'withStatus' => 'draft' ] ] , $binds ) ,
        ) ;
    }

    // ---------------------------------------------------------------- HasFacetField

    public function testFieldSingleValue() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(doc.withStatus =~ @withStatus_0)' ,
            $this->stub()->callField( 'withStatus' , 'draft' , $binds , [] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'withStatus_0' => 'draft' ] , $binds ) ;
    }

    public function testFieldCommaSeparatedValuesAreOred() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(doc.withStatus =~ @withStatus_0 || doc.withStatus =~ @withStatus_1)' ,
            $this->stub()->callField( 'withStatus' , 'draft,review' , $binds , [] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'withStatus_0' => 'draft' , 'withStatus_1' => 'review' ] , $binds ) ;
    }

    public function testFieldNegativeValueUsesNotMatch() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(doc.withStatus !~ @withStatus_0)' ,
            $this->stub()->callField( 'withStatus' , '-draft' , $binds , [] , AQL::DOC ) ,
        ) ;
    }

    public function testFieldPropertyOverrideTargetsConfiguredProperty() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(doc._key =~ @id_0)' ,
            $this->stub()->callField( 'id' , '25' , $binds , [ Facet::PROPERTY => '_key' ] , AQL::DOC ) ,
        ) ;
    }

    public function testFieldOpEqUsesStrictEquality() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(doc.withStatus == @withStatus_0)' ,
            $this->stub()->callField( 'withStatus' , [ FilterParam::OP => 'eq' , FilterParam::VAL => 'draft' ] , $binds , [] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'withStatus_0' => 'draft' ] , $binds ) ;
    }

    public function testFieldOpGeOnNumericValue() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(doc.price >= @price_0)' ,
            $this->stub()->callField( 'price' , [ FilterParam::OP => 'ge' , FilterParam::VAL => 100 ] , $binds , [] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'price_0' => 100 ] , $binds ) ;
    }

    public function testFieldOpLikeUsesLikeOperator() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(doc.name LIKE @name_0)' ,
            $this->stub()->callField( 'name' , [ FilterParam::OP => 'like' , FilterParam::VAL => 'jo%' ] , $binds , [] , AQL::DOC ) ,
        ) ;
    }

    public function testFieldOpFromFacetDefinition() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(doc._key == @id_0)' ,
            $this->stub()->callField( 'id' , '25' , $binds , [ Facet::PROPERTY => '_key' , Facet::OP => 'eq' ] , AQL::DOC ) ,
        ) ;
    }

    public function testFieldNegationIsGenericPerOperator() :void
    {
        // op=eq + leading '-' => the negative counterpart (ne), group ANDed.
        $binds = [] ;
        $this->assertSame
        (
            '(doc.withStatus != @withStatus_0)' ,
            $this->stub()->callField( 'withStatus' , [ FilterParam::OP => 'eq' , FilterParam::VAL => '-draft' ] , $binds , [] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'withStatus_0' => 'draft' ] , $binds ) ;
    }

    public function testFieldNegativeNumberKeptWhenOperatorHasNoNegation() :void
    {
        // A numeric scalar keeps its type (no comma split) and `ge` has no
        // negative counterpart, so the negative number is preserved as-is.
        $binds = [] ;
        $this->assertSame
        (
            '(doc.temperature >= @temperature_0)' ,
            $this->stub()->callField( 'temperature' , [ FilterParam::OP => 'ge' , FilterParam::VAL => -5 ] , $binds , [] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'temperature_0' => -5 ] , $binds ) ;
    }

    /**
     * @return array<string, array{mixed, array<string, mixed>, string, array<string, mixed>}>
     */
    public static function fieldMembership() :array
    {
        $declared = [ Facet::OP => 'in' ] ;
        $mirror   = [ 'key' => 'lower' , 'val' => true ] ;

        return
        [
            'in, one value'          => [ [ 'op' => 'in'  , 'val' => 'Lyon' ]                    , []        , '(doc.city IN [@city_0])'                                , [ 'city_0' => 'Lyon' ] ] ,
            'in, a text'             => [ [ 'op' => 'in'  , 'val' => 'Lyon,Nantes' ]             , []        , '(doc.city IN [@city_0,@city_1])'                        , [ 'city_0' => 'Lyon' , 'city_1' => 'Nantes' ] ] ,
            'in, a list'             => [ [ 'op' => 'in'  , 'val' => [ 'Lyon' , 'Nantes' ] ]     , []        , '(doc.city IN [@city_0,@city_1])'                        , [ 'city_0' => 'Lyon' , 'city_1' => 'Nantes' ] ] ,
            'in, declared'           => [ [ 'Lyon' , 'Nantes' ]                                  , $declared , '(doc.city IN [@city_0,@city_1])'                        , [ 'city_0' => 'Lyon' , 'city_1' => 'Nantes' ] ] ,
            'in, numbers'            => [ [ 'op' => 'in'  , 'val' => [ 12 , -5 ] ]               , []        , '(doc.city IN [@city_0,@city_1])'                        , [ 'city_0' => 12 , 'city_1' => -5 ] ] ,
            'in, one excluded'       => [ [ 'op' => 'in'  , 'val' => '-Lyon' ]                   , []        , '(doc.city NOT IN [@city_0])'                            , [ 'city_0' => 'Lyon' ] ] ,
            'in, wanted, excluded'   => [ [ 'op' => 'in'  , 'val' => 'Lyon,-Nice,Nantes' ]       , []        , '(doc.city IN [@city_0,@city_2] && doc.city NOT IN [@city_1])' , [ 'city_0' => 'Lyon' , 'city_1' => 'Nice' , 'city_2' => 'Nantes' ] ] ,
            'in, both sides altered' => [ [ 'op' => 'in'  , 'val' => 'LYON,NICE' , 'alt' => $mirror ] , []   , '(LOWER(doc.city) IN [LOWER(@city_0),LOWER(@city_1)])'   , [ 'city_0' => 'LYON' , 'city_1' => 'NICE' ] ] ,
            'in, nothing chosen'     => [ [ 'op' => 'in'  , 'val' => [] ]                        , []        , ''                                                       , [] ] ,
            'nin, one value'         => [ [ 'op' => 'nin' , 'val' => 'Lyon' ]                    , []        , '(doc.city NOT IN [@city_0])'                            , [ 'city_0' => 'Lyon' ] ] ,
            'nin, a list'            => [ [ 'op' => 'nin' , 'val' => [ 'Lyon' , 'Nantes' ] ]     , []        , '(doc.city NOT IN [@city_0,@city_1])'                    , [ 'city_0' => 'Lyon' , 'city_1' => 'Nantes' ] ] ,

            // `nin` has no negative counterpart : the hyphen belongs to the value, as with `ne`.
            'nin, a hyphen'          => [ [ 'op' => 'nin' , 'val' => '-Lyon' ]                   , []        , '(doc.city NOT IN [@city_0])'                            , [ 'city_0' => '-Lyon' ] ] ,

            // A list given as one value is compared on its own, even when it is empty.
            'in, a list of a list'   => [ [ 'op' => 'in'  , 'val' => [ [ 'Lyon' , 'Nice' ] ] ]   , []        , '(doc.city IN @city_0)'                                  , [ 'city_0' => [ 'Lyon' , 'Nice' ] ] ] ,
            'in, an empty one'       => [ [ 'op' => 'in'  , 'val' => [ [] ] ]                    , []        , '(doc.city IN @city_0)'                                  , [ 'city_0' => [] ] ] ,
            'nin, a list of a list'  => [ [ 'op' => 'nin' , 'val' => [ [ 'Lyon' , 'Nice' ] ] ]   , []        , '(doc.city NOT IN @city_0)'                              , [ 'city_0' => [ 'Lyon' , 'Nice' ] ] ] ,
            'nin, a list and a value' => [ [ 'op' => 'nin' , 'val' => [ [ 'Lyon' ] , 'Nice' ] ]  , []        , '(doc.city NOT IN @city_0 && doc.city NOT IN [@city_1])' , [ 'city_0' => [ 'Lyon' ] , 'city_1' => 'Nice' ] ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $facet
     * @param array<string, mixed> $expectedBinds
     */
    #[DataProvider( 'fieldMembership' )]
    public function testFieldComparesAPropertyToTheListOfTheValues( mixed $value , array $facet , string $expected , array $expectedBinds ) :void
    {
        $binds = [] ;

        $this->assertSame( $expected , $this->stub()->callField( 'city' , $value , $binds , $facet , AQL::DOC ) ) ;
        $this->assertSame( $expectedBinds , $binds ) ;
    }

    // ---------------------------------------------------------------- HasFacetListField

    public function testListFieldBuildsAnyInExpression() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(@keywords_0 IN doc.keywords || @keywords_1 IN doc.keywords)' ,
            $this->stub()->callListField( 'keywords' , 'k1,k2' , $binds , [] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'keywords_0' => 'k1' , 'keywords_1' => 'k2' ] , $binds ) ;
    }

    public function testListFieldSortedWritesItsConditionAlone() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(@keywords_0 IN doc.keywords || @keywords_1 IN doc.keywords)' ,
            $this->stub()->callListFieldSorted( 'keywords' , 'k1,k2' , $binds , [] , AQL::DOC ) ,
        ) ;
    }

    // ---------------------------------------------------------------- HasFacetEdge

    public function testEdgeBuildsInboundTraversalLength() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_location IN INBOUND doc orgs_places FILTER doc_location != null FILTER doc_location._key == @location_0 RETURN doc_location._key) > 0' ,
            $this->stub()->callEdge( 'location' , 1234 , $binds , [ AQL::EDGE => 'orgs_places' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'location_0' => '1234' ] , $binds ) ;
    }

    public function testEdgeKeepsTheTypeOfANumberAndABoolean() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_area IN INBOUND doc orgs_places FILTER doc_area != null FILTER doc_area.area >= @area_0 RETURN doc_area._key) > 0' ,
            $this->stub()->callEdge( 'area' , [ FilterParam::OP => 'ge' , FilterParam::VAL => 100 ] , $binds , [ AQL::EDGE => 'orgs_places' , AQL::FIELDS => 'area' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'area_0' => 100 ] , $binds ) ;

        $binds = [] ;
        $this->stub()->callEdge( 'open' , false , $binds , [ AQL::EDGE => 'orgs_places' , AQL::FIELDS => 'open' ] , AQL::DOC ) ;
        $this->assertSame( [ 'open_0' => false ] , $binds ) ;
    }

    public function testANegativeNumberExcludesAKeyAndIsAValueAnywhereElse() :void
    {
        $binds = [] ;
        $this->assertStringEndsWith( ' == 0' , $this->stub()->callEdge( 'location' , -1234 , $binds , [ AQL::EDGE => 'orgs_places' ] , AQL::DOC ) ) ;
        $this->assertSame( [ 'location_0' => '1234' ] , $binds ) ;

        $binds = [] ;
        $this->assertStringEndsWith( ' > 0' , $this->stub()->callEdge( 'level' , -2 , $binds , [ AQL::EDGE => 'orgs_places' , AQL::FIELDS => 'level' ] , AQL::DOC ) ) ;
        $this->assertSame( [ 'level_0' => -2 ] , $binds ) ;
    }

    public function testEdgeComparesANumberToAKeyAsATextAndToAnotherFieldAsANumber() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_place IN INBOUND doc orgs_places FILTER doc_place != null FILTER (doc_place._key == @place_0 || doc_place.area == @place_0_1 || doc_place.floor == @place_0_1) RETURN doc_place._key) > 0' ,
            $this->stub()->callEdge( 'place' , 1234 , $binds , [ AQL::EDGE => 'orgs_places' , AQL::FIELDS => '_key,area,floor' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'place_0' => '1234' , 'place_0_1' => 1234 ] , $binds ) ;
    }

    public function testEdgeMultipleValuesAreOredInOneTraversal() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_location IN INBOUND doc orgs_places FILTER doc_location != null FILTER doc_location._key == @location_0 || doc_location._key == @location_1 RETURN doc_location._key) > 0' ,
            $this->stub()->callEdge( 'location' , '1234,5678' , $binds , [ AQL::EDGE => 'orgs_places' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'location_0' => '1234' , 'location_1' => '5678' ] , $binds ) ;
    }

    public function testEdgeNegativeValueExcludesViaZeroLength() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_location IN INBOUND doc orgs_places FILTER doc_location != null FILTER doc_location._key == @location_0 RETURN doc_location._key) == 0' ,
            $this->stub()->callEdge( 'location' , '-1234' , $binds , [ AQL::EDGE => 'orgs_places' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'location_0' => '1234' ] , $binds ) ;
    }

    public function testEdgeMixedPositiveAndNegativeAreAndedAndParenthesized() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(LENGTH(FOR doc_location IN INBOUND doc orgs_places FILTER doc_location != null FILTER doc_location._key == @location_0 RETURN doc_location._key) > 0 && LENGTH(FOR doc_location IN INBOUND doc orgs_places FILTER doc_location != null FILTER doc_location._key == @location_1 RETURN doc_location._key) == 0)' ,
            $this->stub()->callEdge( 'location' , '5678,-1234' , $binds , [ AQL::EDGE => 'orgs_places' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'location_0' => '5678' , 'location_1' => '1234' ] , $binds ) ;
    }

    public function testEdgeFollowsTheDeclaredDirection() :void
    {
        // A model whose edges LEAVE the document reaches its vertices OUTBOUND.
        // Followed the wrong way the traversal is valid AQL and matches nothing,
        // so the facet would filter everything out without a word.
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_location IN OUTBOUND doc orgs_places FILTER doc_location != null FILTER doc_location._key == @location_0 RETURN doc_location._key) > 0' ,
            $this->stub()->callEdge( 'location' , 1234 , $binds , [ AQL::EDGE => 'orgs_places' , AQL::DIRECTION => Traversal::OUTBOUND ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'location_0' => '1234' ] , $binds ) ;
    }

    public function testEdgeAcceptsAnyDirection() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_location IN ANY doc orgs_places FILTER doc_location != null FILTER doc_location._key == @location_0 RETURN doc_location._key) > 0' ,
            $this->stub()->callEdge( 'location' , 1234 , $binds , [ AQL::EDGE => 'orgs_places' , AQL::DIRECTION => Traversal::ANY ] , AQL::DOC ) ,
        ) ;
    }

    public function testEdgeDefaultDirectionIsUnchanged() :void
    {
        // Saying nothing must compile exactly like saying INBOUND.
        $silent = [] ;
        $spoken = [] ;
        $this->assertSame
        (
            $this->stub()->callEdge( 'location' , 1234 , $silent , [ AQL::EDGE => 'orgs_places' ] , AQL::DOC ) ,
            $this->stub()->callEdge( 'location' , 1234 , $spoken , [ AQL::EDGE => 'orgs_places' , AQL::DIRECTION => Traversal::INBOUND ] , AQL::DOC ) ,
        ) ;
    }

    public function testEdgeUnknownDirectionIsRefused() :void
    {
        // Never quietly replaced by the default: a typo must not become an
        // empty result set.
        $this->expectException( ConstantException::class ) ;
        $binds = [] ;
        $this->stub()->callEdge( 'location' , 1234 , $binds , [ AQL::EDGE => 'orgs_places' , AQL::DIRECTION => 'sideways' ] , AQL::DOC ) ;
    }

    public function testEdgeComplexFollowsTheDeclaredDirection() :void
    {
        $binds = [] ;
        $this->assertStringContainsString
        (
            'FOR doc_location IN OUTBOUND doc orgs_places' ,
            $this->stub()->callEdgeComplex( 'location' , [ 'name' => 'paris' ] , $binds , [ AQL::FIELDS => 'name' , AQL::EDGE => 'orgs_places' , AQL::DIRECTION => Traversal::OUTBOUND ] , AQL::DOC ) ,
        ) ;
    }

    public function testEdgeAggregateFollowsTheDeclaredDirection() :void
    {
        // The three edge builders honour one declaration, so a dimension counts
        // and filters on exactly the same relation — the promise the wiki makes.
        $binds = [] ;
        $this->assertStringContainsString
        (
            'FOR doc_reviews IN OUTBOUND doc has_review' ,
            $this->stub()->callEdgeAggregate( 'reviews' , 5 , $binds , [ AQL::EDGE => 'has_review' , AQL::DIRECTION => Traversal::OUTBOUND ] , AQL::DOC ) ,
        ) ;
    }

    public function testEdgeCustomFieldsTargetsConfiguredVertexProperty() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_location IN INBOUND doc orgs_places FILTER doc_location != null FILTER doc_location.name == @location_0 RETURN doc_location._key) > 0' ,
            $this->stub()->callEdge( 'location' , 'paris' , $binds , [ AQL::EDGE => 'orgs_places' , AQL::FIELDS => 'name' ] , AQL::DOC ) ,
        ) ;
    }

    public function testEdgeOpLikeOnSingleField() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_subjects IN INBOUND doc has_subject FILTER doc_subjects != null FILTER doc_subjects.name LIKE @subjects_0 RETURN doc_subjects._key) > 0' ,
            $this->stub()->callEdge( 'subjects' , 'art' , $binds , [ AQL::EDGE => 'has_subject' , AQL::FIELDS => 'name' , Facet::OP => 'like' ] , AQL::DOC ) ,
        ) ;
    }

    public function testEdgeMultiFieldOrIsTheThesaurusReplacement() :void
    {
        // the former THESAURUS: search a term across several vertex fields (OR), with `like`
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_subjects IN INBOUND doc has_subject FILTER doc_subjects != null FILTER (doc_subjects._key LIKE @subjects_0 || doc_subjects.name LIKE @subjects_0 || doc_subjects.alternateName LIKE @subjects_0) RETURN doc_subjects._key) > 0' ,
            $this->stub()->callEdge( 'subjects' , 'art' , $binds , [ AQL::EDGE => 'has_subject' , AQL::FIELDS => '_key,name,alternateName' , Facet::OP => 'like' ] , AQL::DOC ) ,
        ) ;
    }

    public function testEdgeMultiFieldMultiValue() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_subjects IN INBOUND doc has_subject FILTER doc_subjects != null FILTER (doc_subjects._key == @subjects_0 || doc_subjects.name == @subjects_0) || (doc_subjects._key == @subjects_1 || doc_subjects.name == @subjects_1) RETURN doc_subjects._key) > 0' ,
            $this->stub()->callEdge( 'subjects' , 'art,music' , $binds , [ AQL::EDGE => 'has_subject' , AQL::FIELDS => '_key,name' ] , AQL::DOC ) ,
        ) ;
    }

    /**
     * @return array<string, array{array<string, mixed>, string, string, array<string, mixed>}>
     */
    public static function edgeMembership() :array
    {
        return
        [
            'in, one value' =>
            [
                [ 'op' => 'in' , 'val' => 'Lyon' ] , 'name' ,
                'LENGTH(FOR doc_place IN INBOUND doc users_places FILTER doc_place != null FILTER doc_place.name IN [@place_0] RETURN doc_place._key) > 0' ,
                [ 'place_0' => 'Lyon' ] ,
            ] ,
            'in, a text' =>
            [
                [ 'op' => 'in' , 'val' => 'Lyon,Nantes' ] , 'name' ,
                'LENGTH(FOR doc_place IN INBOUND doc users_places FILTER doc_place != null FILTER doc_place.name IN [@place_0,@place_1] RETURN doc_place._key) > 0' ,
                [ 'place_0' => 'Lyon' , 'place_1' => 'Nantes' ] ,
            ] ,
            'in, a list' =>
            [
                [ 'op' => 'in' , 'val' => [ 'Lyon' , 'Nantes' ] ] , 'name' ,
                'LENGTH(FOR doc_place IN INBOUND doc users_places FILTER doc_place != null FILTER doc_place.name IN [@place_0,@place_1] RETURN doc_place._key) > 0' ,
                [ 'place_0' => 'Lyon' , 'place_1' => 'Nantes' ] ,
            ] ,
            'in, one excluded' =>
            [
                [ 'op' => 'in' , 'val' => 'Lyon,-Nantes' ] , 'name' ,
                '(LENGTH(FOR doc_place IN INBOUND doc users_places FILTER doc_place != null FILTER doc_place.name IN [@place_0] RETURN doc_place._key) > 0 && LENGTH(FOR doc_place IN INBOUND doc users_places FILTER doc_place != null FILTER doc_place.name IN [@place_1] RETURN doc_place._key) == 0)' ,
                [ 'place_0' => 'Lyon' , 'place_1' => 'Nantes' ] ,
            ] ,
            'in, several fields' =>
            [
                [ 'op' => 'in' , 'val' => [ 'Lyon' , 12 ] ] , 'name,_key' ,
                'LENGTH(FOR doc_place IN INBOUND doc users_places FILTER doc_place != null FILTER (doc_place.name IN [@place_0,@place_1] || doc_place._key IN [@place_0,@place_1_1]) RETURN doc_place._key) > 0' ,
                [ 'place_0' => 'Lyon' , 'place_1' => 12 , 'place_1_1' => '12' ] ,
            ] ,
            'in, both sides altered' =>
            [
                [ 'op' => 'in' , 'val' => 'LYON,NICE' , 'alt' => [ 'key' => 'lower' , 'val' => true ] ] , 'name' ,
                'LENGTH(FOR doc_place IN INBOUND doc users_places FILTER doc_place != null FILTER LOWER(doc_place.name) IN [LOWER(@place_0),LOWER(@place_1)] RETURN doc_place._key) > 0' ,
                [ 'place_0' => 'LYON' , 'place_1' => 'NICE' ] ,
            ] ,
            'in, a list of a list' =>
            [
                [ 'op' => 'in' , 'val' => [ [ 'Lyon' , 'Nice' ] ] ] , 'name' ,
                'LENGTH(FOR doc_place IN INBOUND doc users_places FILTER doc_place != null FILTER doc_place.name IN @place_0 RETURN doc_place._key) > 0' ,
                [ 'place_0' => [ 'Lyon' , 'Nice' ] ] ,
            ] ,
            'in, nothing chosen' =>
            [
                [ 'op' => 'in' , 'val' => [] ] , 'name' ,
                '' ,
                [] ,
            ] ,
            'nin, one value' =>
            [
                [ 'op' => 'nin' , 'val' => 'Lyon' ] , 'name' ,
                'LENGTH(FOR doc_place IN INBOUND doc users_places FILTER doc_place != null FILTER doc_place.name IN [@place_0] RETURN doc_place._key) == 0' ,
                [ 'place_0' => 'Lyon' ] ,
            ] ,
            'nin, a list' =>
            [
                [ 'op' => 'nin' , 'val' => [ 'Lyon' , 'Nantes' ] ] , 'name' ,
                'LENGTH(FOR doc_place IN INBOUND doc users_places FILTER doc_place != null FILTER doc_place.name IN [@place_0,@place_1] RETURN doc_place._key) == 0' ,
                [ 'place_0' => 'Lyon' , 'place_1' => 'Nantes' ] ,
            ] ,
            // The hyphen belongs to the value : `nin` has no negative counterpart.
            'nin, a hyphen' =>
            [
                [ 'op' => 'nin' , 'val' => '-Lyon' ] , 'name' ,
                'LENGTH(FOR doc_place IN INBOUND doc users_places FILTER doc_place != null FILTER doc_place.name IN [@place_0] RETURN doc_place._key) == 0' ,
                [ 'place_0' => '-Lyon' ] ,
            ] ,
            'nin, a list of a list' =>
            [
                [ 'op' => 'nin' , 'val' => [ [ 'Lyon' , 'Nice' ] ] ] , 'name' ,
                'LENGTH(FOR doc_place IN INBOUND doc users_places FILTER doc_place != null FILTER doc_place.name IN @place_0 RETURN doc_place._key) == 0' ,
                [ 'place_0' => [ 'Lyon' , 'Nice' ] ] ,
            ] ,
        ] ;
    }

    /**
     * @param array<string, mixed> $value
     * @param array<string, mixed> $expectedBinds
     */
    #[DataProvider( 'edgeMembership' )]
    public function testEdgeComparesAFieldToTheListOfTheValues( array $value , string $fields , string $expected , array $expectedBinds ) :void
    {
        $binds = [] ;

        $this->assertSame( $expected , $this->stub()->callEdge( 'place' , $value , $binds , [ AQL::EDGE => 'users_places' , AQL::FIELDS => $fields ] , AQL::DOC ) ) ;
        $this->assertSame( $expectedBinds , $binds ) ;
    }

    // ---------------------------------------------------------------- HasFacetEdgeComplex

    public function testEdgeComplexBuildsFilterPerSubKey() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_numbers IN INBOUND doc live_numbers FILTER doc_numbers != null FILTER doc_numbers.value == @numbers_value RETURN doc_numbers._key) > 0' ,
            $this->stub()->callEdgeComplex( 'numbers' , [ 'value' => '459' ] , $binds , [ AQL::FIELDS => 'value' , AQL::EDGE => 'live_numbers' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'numbers_value' => '459' ] , $binds ) ;
    }

    public function testEdgeComplexMultipleFieldsAreAndedOnSameVertex() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_numbers IN INBOUND doc live_numbers FILTER doc_numbers != null FILTER doc_numbers.value == @numbers_value && doc_numbers.kind == @numbers_kind RETURN doc_numbers._key) > 0' ,
            $this->stub()->callEdgeComplex( 'numbers' , [ 'value' => '459' , 'kind' => 'ear' ] , $binds , [ AQL::FIELDS => 'value,kind' , AQL::EDGE => 'live_numbers' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'numbers_value' => '459' , 'numbers_kind' => 'ear' ] , $binds ) ;
    }

    public function testEdgeComplexArrayFieldValuesAreOred() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_numbers IN INBOUND doc live_numbers FILTER doc_numbers != null FILTER (doc_numbers.value == @numbers_value0 || doc_numbers.value == @numbers_value1) RETURN doc_numbers._key) > 0' ,
            $this->stub()->callEdgeComplex( 'numbers' , [ 'value' => [ '459' , '460' ] ] , $binds , [ AQL::FIELDS => 'value' , AQL::EDGE => 'live_numbers' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'numbers_value0' => '459' , 'numbers_value1' => '460' ] , $binds ) ;
    }

    public function testEdgeComplexScalarNegationUsesNotEqualInline() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_numbers IN INBOUND doc live_numbers FILTER doc_numbers != null FILTER doc_numbers.value != @numbers_value && doc_numbers.kind == @numbers_kind RETURN doc_numbers._key) > 0' ,
            $this->stub()->callEdgeComplex( 'numbers' , [ 'value' => '-459' , 'kind' => 'ear' ] , $binds , [ AQL::FIELDS => 'value,kind' , AQL::EDGE => 'live_numbers' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'numbers_value' => '459' , 'numbers_kind' => 'ear' ] , $binds ) ;
    }

    public function testEdgeComplexArrayWithNegativeFlipsFieldGroupToAnd() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_numbers IN INBOUND doc live_numbers FILTER doc_numbers != null FILTER (doc_numbers.value == @numbers_value0 && doc_numbers.value != @numbers_value1) RETURN doc_numbers._key) > 0' ,
            $this->stub()->callEdgeComplex( 'numbers' , [ 'value' => [ '459' , '-460' ] ] , $binds , [ AQL::FIELDS => 'value' , AQL::EDGE => 'live_numbers' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'numbers_value0' => '459' , 'numbers_value1' => '460' ] , $binds ) ;
    }

    // ---------------------------------------------------------------- HasFacetJoinComplex

    public function testJoinComplexReverseOneToManyMatch() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_comments IN comments FILTER doc_comments.articleId == doc._key && doc_comments.status == @comments_status RETURN 1) > 0' ,
            $this->stub()->callJoinComplex( 'comments' , [ 'status' => 'approved' ] , $binds , [ AQL::FIELDS => 'status' , AQL::COLLECTION => 'comments' , AQL::KEY => 'articleId' , Facet::PROPERTY => '_key' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'comments_status' => 'approved' ] , $binds ) ;
    }

    public function testJoinComplexDefaultsKeyAndProperty() :void
    {
        // KEY defaults to _key, PROPERTY defaults to the facet key (one-to-one).
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_place IN places FILTER doc_place._key == doc.place && doc_place.name == @place_name RETURN 1) > 0' ,
            $this->stub()->callJoinComplex( 'place' , [ 'name' => 'Paris' ] , $binds , [ AQL::FIELDS => 'name' , AQL::COLLECTION => 'places' ] , AQL::DOC ) ,
        ) ;
    }

    public function testJoinComplexMultipleFieldsAreAnded() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_comments IN comments FILTER doc_comments.articleId == doc._key && doc_comments.status == @comments_status && doc_comments.score == @comments_score RETURN 1) > 0' ,
            $this->stub()->callJoinComplex( 'comments' , [ 'status' => 'approved' , 'score' => '5' ] , $binds , [ AQL::FIELDS => 'status,score' , AQL::COLLECTION => 'comments' , AQL::KEY => 'articleId' , Facet::PROPERTY => '_key' ] , AQL::DOC ) ,
        ) ;
    }

    public function testJoinComplexArrayValuesAreOred() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_comments IN comments FILTER doc_comments._key == doc.comments && (doc_comments.status == @comments_status0 || doc_comments.status == @comments_status1) RETURN 1) > 0' ,
            $this->stub()->callJoinComplex( 'comments' , [ 'status' => [ 'approved' , 'featured' ] ] , $binds , [ AQL::FIELDS => 'status' , AQL::COLLECTION => 'comments' ] , AQL::DOC ) ,
        ) ;
    }

    public function testJoinComplexNegationUsesNotEqualInline() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_comments IN comments FILTER doc_comments._key == doc.comments && doc_comments.status != @comments_status RETURN 1) > 0' ,
            $this->stub()->callJoinComplex( 'comments' , [ 'status' => '-spam' ] , $binds , [ AQL::FIELDS => 'status' , AQL::COLLECTION => 'comments' ] , AQL::DOC ) ,
        ) ;
    }

    public function testJoinComplexArrayVariantUsesIn() :void
    {
        // AQL::ARRAY => true joins on `doc_tags._key IN doc.tagIds`.
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_tags IN tags FILTER doc_tags._key IN doc.tagIds && doc_tags.label == @tags_label RETURN 1) > 0' ,
            $this->stub()->callJoinComplex( 'tags' , [ 'label' => 'php' ] , $binds , [ AQL::FIELDS => 'label' , AQL::COLLECTION => 'tags' , AQL::ARRAY => true , Facet::PROPERTY => 'tagIds' ] , AQL::DOC ) ,
        ) ;
    }

    public function testJoinComplexRejectsInjectionInSubField() :void
    {
        $binds = [] ;
        $this->expectException( ValidationException::class ) ;
        $this->stub()->callJoinComplex( 'comments' , [ 'a || 1==1' => 'x' ] , $binds , [ AQL::COLLECTION => 'comments' ] , AQL::DOC ) ;
    }

    // ---------------------------------------------------------------- AQL injection guards (complex sub-fields)

    public function testEdgeComplexRejectsInjectionInSubField() :void
    {
        $binds = [] ;
        $this->expectException( ValidationException::class ) ;
        $this->stub()->callEdgeComplex( 'numbers' , [ 'value == 1 || 1' => 'x' ] , $binds , [ AQL::EDGE => 'e' ] , AQL::DOC ) ;
    }

    public function testArrayComplexRejectsInjectionInSubField() :void
    {
        $binds = [] ;
        $this->expectException( ValidationException::class ) ;
        $this->stub()->callArrayComplex( 'workshops' , [ 'a)||LENGTH(FOR s IN secrets RETURN 1)>0||(b' => 'pig' ] , $binds ) ;
    }

    public function testPrepareFacetsRefusesAnInjectionAttempt() :void
    {
        $stub = $this->stub() ;
        $stub->facets = [ 'numbers' => [ Facet::TYPE => Facet::EDGE_COMPLEX , AQL::EDGE => 'e' , AQL::FIELDS => 'value' ] ] ;

        $binds = [] ;

        try
        {
            $stub->callPrepareFacets( [ Arango::FACETS => [ 'numbers' => [ 'a || 1==1' => 'x' ] ] ] , $binds ) ;
            $this->fail( 'A sub-field the facet does not declare must be refused.' ) ;
        }
        catch ( RequestValidationException )
        {
            $this->assertSame( [] , $binds ) ;
        }
    }

    // ---------------------------------------------------------------- HasFacetArrayComplex

    public function testArrayComplexMultipleValuesAreOred() :void
    {
        // The FOR..IN source iterates the embedded array property of the current
        // document (`doc.workshops`) — in scope at FILTER time — and returns 1 per
        // matching element (LENGTH(...) > 0 = existential). Validated live.
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_workshops IN (IS_ARRAY(doc.workshops) ? doc.workshops : []) FILTER (doc_workshops.breeding_alternateName == @workshops_breeding_alternateName0 || doc_workshops.breeding_alternateName == @workshops_breeding_alternateName1) RETURN 1) > 0' ,
            $this->stub()->callArrayComplex( 'workshops' , [ 'breeding_alternateName' => [ 'pig' , 'cattle' ] ] , $binds , [ AQL::FIELDS => 'breeding_alternateName' ] ) ,
        ) ;
        $this->assertSame
        (
            [ 'workshops_breeding_alternateName0' => 'pig' , 'workshops_breeding_alternateName1' => 'cattle' ] ,
            $binds ,
        ) ;
    }

    public function testArrayComplexScalarValueUsesEquality() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_workshops IN (IS_ARRAY(doc.workshops) ? doc.workshops : []) FILTER doc_workshops.breeding_alternateName == @workshops_breeding_alternateName RETURN 1) > 0' ,
            $this->stub()->callArrayComplex( 'workshops' , [ 'breeding_alternateName' => 'pig' ] , $binds , [ AQL::FIELDS => 'breeding_alternateName' ] ) ,
        ) ;
    }

    public function testArrayComplexScalarNegativeStringUsesNotEqual() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_w IN (IS_ARRAY(doc.w) ? doc.w : []) FILTER doc_w.p != @w_p RETURN 1) > 0' ,
            $this->stub()->callArrayComplex( 'w' , [ 'p' => '-pig' ] , $binds , [ AQL::FIELDS => 'p' ] ) ,
        ) ;
        $this->assertSame( [ 'w_p' => 'pig' ] , $binds ) ;
    }

    public function testArrayComplexScalarNegativeIntUsesAbsoluteAndNotEqual() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_w IN (IS_ARRAY(doc.w) ? doc.w : []) FILTER doc_w.p != @w_p RETURN 1) > 0' ,
            $this->stub()->callArrayComplex( 'w' , [ 'p' => -5 ] , $binds , [ AQL::FIELDS => 'p' ] ) ,
        ) ;
        $this->assertSame( [ 'w_p' => 5 ] , $binds ) ;
    }

    public function testArrayComplexKeepsTheWantedValueAndLeavesOutTheExcludedOne() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_w IN (IS_ARRAY(doc.w) ? doc.w : []) FILTER (doc_w.p == @w_p1 && doc_w.p != @w_p0) RETURN 1) > 0' ,
            $this->stub()->callArrayComplex( 'w' , [ 'p' => [ '-pig' , 'cattle' ] ] , $binds , [ AQL::FIELDS => 'p' ] ) ,
        ) ;
        $this->assertSame( [ 'w_p0' => 'pig' , 'w_p1' => 'cattle' ] , $binds ) ;
    }

    public function testArrayComplexArrayWithNegativeIntUsesAbsoluteValues() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_w IN (IS_ARRAY(doc.w) ? doc.w : []) FILTER (doc_w.p == @w_p1 && doc_w.p != @w_p0) RETURN 1) > 0' ,
            $this->stub()->callArrayComplex( 'w' , [ 'p' => [ -5 , 10 ] ] , $binds , [ AQL::FIELDS => 'p' ] ) ,
        ) ;
        $this->assertSame( [ 'w_p0' => 5 , 'w_p1' => 10 ] , $binds ) ;
    }

    public function testArrayComplexHonorsCustomDocReference() :void
    {
        // The base array is iterated off the supplied docRef, so a non-'doc'
        // reference (e.g. a joined alias) flows through to the FOR..IN source.
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_w IN (IS_ARRAY(p.w) ? p.w : []) FILTER doc_w.q == @w_q RETURN 1) > 0' ,
            $this->stub()->callArrayComplex( 'w' , [ 'q' => 'x' ] , $binds , [ AQL::FIELDS => 'q' ] , 'p' ) ,
        ) ;
    }

    // ---------------------------------------------------------------- HasFacetIn (membership primitive)

    public function testInDefaultIsAnyIn() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(@keywords_0 IN doc.keywords || @keywords_1 IN doc.keywords)' ,
            $this->stub()->callIn( 'keywords' , 'k1,k2' , $binds , [] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'keywords_0' => 'k1' , 'keywords_1' => 'k2' ] , $binds ) ;
    }

    public function testInArrayValueFormIsAccepted() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(@keywords_0 IN doc.keywords || @keywords_1 IN doc.keywords)' ,
            $this->stub()->callIn( 'keywords' , [ 'k1' , 'k2' ] , $binds , [] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'keywords_0' => 'k1' , 'keywords_1' => 'k2' ] , $binds ) ;
    }

    public function testInOpObjectSelectsAllIn() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'TO_ARRAY([@keywords_0,@keywords_1]) ALL IN doc.keywords' ,
            $this->stub()->callIn( 'keywords' , [ FilterParam::OP => 'all.in' , FilterParam::VAL => 'k1,k2' ] , $binds , [] , AQL::DOC ) ,
        ) ;
    }

    public function testInOpObjectSelectsNoneInWithArrayVal() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'TO_ARRAY([@keywords_0]) NONE IN doc.keywords' ,
            $this->stub()->callIn( 'keywords' , [ FilterParam::OP => 'none.in' , FilterParam::VAL => [ 'k1' ] ] , $binds , [] , AQL::DOC ) ,
        ) ;
    }

    public function testInConfiguredOpFromFacetDefinition() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'TO_ARRAY([@keywords_0,@keywords_1]) ALL IN doc.keywords' ,
            $this->stub()->callIn( 'keywords' , 'k1,k2' , $binds , [ Facet::OP => 'all.in' ] , AQL::DOC ) ,
        ) ;
    }

    /**
     * A value twice is looked up once, and bound once.
     */
    public function testInLooksAValueUpOnce() :void
    {
        $binds = [] ;
        $this->assertSame( '@keywords_0 IN doc.keywords' , $this->stub()->callIn( 'keywords' , 'k1,k1' , $binds , [] , AQL::DOC ) ) ;
        $this->assertSame( [ 'keywords_0' => 'k1' ] , $binds ) ;
    }

    /**
     * A `null`, or more values than an index looks up, keeps the array operator : the same documents, without the index.
     */
    public function testInKeepsTheArrayOperatorForAListThatIsNoLookup() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'TO_ARRAY([@keywords_0,@keywords_1]) ANY IN doc.keywords' ,
            $this->stub()->callIn( 'keywords' , [ 'k1' , null ] , $binds , [] , AQL::DOC ) ,
        ) ;

        $binds = [] ;
        $this->assertStringEndsWith
        (
            ']) ANY IN doc.keywords' ,
            $this->stub()->callIn( 'keywords' , range( 0 , FilterLookup::MAX_VALUES ) , $binds , [] , AQL::DOC ) ,
        ) ;
        $this->assertCount( FilterLookup::MAX_VALUES + 1 , $binds ) ;
    }

    public function testInPropertyAliasDecouplesUrlKeyFromDocumentProperty() :void
    {
        // The URL facet key (`id`) stays in the bind name while the document
        // property is taken from Facet::PROPERTY (`_key`). No magic id->_key
        // mapping: the alias is fully explicit.
        $binds = [] ;
        $this->assertSame
        (
            '@id_0 IN doc._key' ,
            $this->stub()->callIn( 'id' , '25' , $binds , [ Facet::PROPERTY => '_key' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'id_0' => '25' ] , $binds ) ;
    }

    public function testInIdWithoutPropertyTargetsDocId() :void
    {
        // Without an explicit Facet::PROPERTY, `id` now targets doc.id (the magic
        // id->_key special case was removed in favour of the PROPERTY alias).
        $binds = [] ;
        $this->assertSame
        (
            '@id_0 IN doc.id' ,
            $this->stub()->callIn( 'id' , '25' , $binds , [] , AQL::DOC ) ,
        ) ;
    }

    // ---------------------------------------------------------------- HasFacetList / HasFacetListField (aliases of HasFacetIn)

    public function testListStringValueDelegatesToAnyIn() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            '(@keywords_0 IN doc.keywords || @keywords_1 IN doc.keywords)' ,
            $this->stub()->callList( 'keywords' , 'k1,k2' , $binds , [] , AQL::DOC ) ,
        ) ;
    }

    public function testListSupportsOpObject() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'TO_ARRAY([@keywords_0,@keywords_1]) ALL IN doc.keywords' ,
            $this->stub()->callList( 'keywords' , [ FilterParam::OP => 'all.in' , FilterParam::VAL => 'k1,k2' ] , $binds , [] , AQL::DOC ) ,
        ) ;
    }

    // ---------------------------------------------------------------- HasFacetJoin (simple key-join)

    public function testJoinSingleFieldMatch() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_author IN authors FILTER doc_author._key == doc.authorId && doc_author.name == @author_0 RETURN 1) > 0' ,
            $this->stub()->callJoin( 'author' , 'alice' , $binds , [ AQL::COLLECTION => 'authors' , Facet::PROPERTY => 'authorId' , AQL::FIELDS => 'name' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'author_0' => 'alice' ] , $binds ) ;
    }

    public function testJoinMultipleValuesAreOredWithJoinPrefix() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_author IN authors FILTER doc_author._key == doc.authorId && (doc_author.name == @author_0 || doc_author.name == @author_1) RETURN 1) > 0' ,
            $this->stub()->callJoin( 'author' , 'alice,bob' , $binds , [ AQL::COLLECTION => 'authors' , Facet::PROPERTY => 'authorId' , AQL::FIELDS => 'name' ] , AQL::DOC ) ,
        ) ;
    }

    public function testJoinNegativeExcludesViaZeroLength() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_author IN authors FILTER doc_author._key == doc.authorId && doc_author.name == @author_0 RETURN 1) == 0' ,
            $this->stub()->callJoin( 'author' , '-spammer' , $binds , [ AQL::COLLECTION => 'authors' , Facet::PROPERTY => 'authorId' , AQL::FIELDS => 'name' ] , AQL::DOC ) ,
        ) ;
        $this->assertSame( [ 'author_0' => 'spammer' ] , $binds ) ;
    }

    public function testJoinComparesAFieldToTheListOfTheValues() :void
    {
        $facet = [ AQL::COLLECTION => 'authors' , Facet::PROPERTY => 'authorId' , AQL::FIELDS => 'name' ] ;
        $query = 'LENGTH(FOR doc_author IN authors FILTER doc_author._key == doc.authorId && doc_author.name IN [@author_0,@author_1] RETURN 1)' ;

        foreach ( [ 'in' => ' > 0' , 'nin' => ' == 0' ] as $op => $presence )
        {
            $binds = [] ;
            $this->assertSame( $query . $presence , $this->stub()->callJoin( 'author' , [ FilterParam::OP => $op , FilterParam::VAL => 'alice,bob' ] , $binds , $facet , AQL::DOC ) ) ;
            $this->assertSame( [ 'author_0' => 'alice' , 'author_1' => 'bob' ] , $binds ) ;
        }
    }

    public function testJoinMultiFieldOrWithLike() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_author IN authors FILTER doc_author._key == doc.authorId && (doc_author.name LIKE @author_0 || doc_author.alternateName LIKE @author_0) RETURN 1) > 0' ,
            $this->stub()->callJoin( 'author' , 'al' , $binds , [ AQL::COLLECTION => 'authors' , Facet::PROPERTY => 'authorId' , AQL::FIELDS => 'name,alternateName' , Facet::OP => 'like' ] , AQL::DOC ) ,
        ) ;
    }

    public function testJoinArrayVariantUsesIn() :void
    {
        $binds = [] ;
        $this->assertSame
        (
            'LENGTH(FOR doc_tags IN tags FILTER doc_tags._key IN doc.tagIds && doc_tags.label == @tags_0 RETURN 1) > 0' ,
            $this->stub()->callJoin( 'tags' , 'php' , $binds , [ AQL::COLLECTION => 'tags' , AQL::ARRAY => true , Facet::PROPERTY => 'tagIds' , AQL::FIELDS => 'label' ] , AQL::DOC ) ,
        ) ;
    }
}
