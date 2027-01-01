<?php

namespace oihana\arango\models\traits\aql\facets;

use DI\DependencyException;
use DI\NotFoundException;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Logic;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\facets\FacetAggregator;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\arango\exceptions\RequestValidationException;
use oihana\enums\Boolean;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\ValidationException;

use function oihana\arango\db\functions\arrays\length;
use function oihana\arango\db\helpers\assertAttributeName;
use function oihana\arango\models\helpers\buildComparison;
use function oihana\arango\models\helpers\facets\assertFacetOperator;
use function oihana\arango\models\helpers\facets\facetTargetProjections;
use function oihana\arango\models\helpers\facets\unreadableFacet;
use function oihana\arango\db\operations\aqlFilter;
use function oihana\arango\db\operations\aqlReturn;
use function oihana\arango\db\operators\greaterThan;
use function oihana\arango\models\helpers\permissions\isReadAuthorized;
use function oihana\arango\models\helpers\permissions\visibleKey;
use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\compile;
use function oihana\core\strings\func;
use function oihana\core\strings\predicate;
use function oihana\core\strings\predicates;

/**
 * Shared builder for the "aggregate" facets ({@see HasFacetEdgeAggregate},
 * {@see HasFacetJoinAggregate}): both keep documents whose related documents
 * (reached by an edge traversal or a key-join) satisfy an aggregate condition
 * over a numeric field — `AGG(FOR … [FILTER join] RETURN related.field) <op> @threshold`.
 *
 * Only the iteration source differs (an `INBOUND` traversal vs a `FOR` over a
 * collection plus a join condition), so the aggregation logic lives here. It
 * generalizes the existential `LENGTH(FOR … RETURN …) > 0` clause used by the
 * simple/complex facets: `count` + `op:gt` + `val:0` reproduces it exactly.
 *
 * The facet is driven by `{agg, field, op, val}`, each piece overridable per
 * request (URL) and falling back to the definition:
 *
 * - `agg`   — the aggregator ({@see FacetAggregator}: `avg`, `sum`, `min`,
 *   `max`, `count`); definition default `Facet::AGG`, global default `count`;
 * - `field` — the related numeric attribute to aggregate; definition default
 *   `AQL::FIELDS`; ignored by `count` (which returns `1`); URL-provided names
 *   are validated with {@see assertAttributeName()} against AQL injection;
 * - `op`    — the threshold comparator ({@see FilterComparator}: `ge`, `gt`,
 *   `le`, `lt`, `eq`, `ne`); definition default `Facet::OP`, global default `ge`;
 * - `val`   — the threshold; REQUIRED (absent ⇒ the facet is skipped). A bare
 *   scalar facet value is read as the threshold directly.
 *
 * Neither `-` negation (the `op` already carries the direction) nor `alt`
 * (field and threshold are numeric) apply to aggregate facets.
 *
 * The aggregate is guarded by `LENGTH(FOR … RETURN 1) > 0`, so an aggregate
 * facet only ever matches documents that have AT LEAST ONE related document.
 * This avoids the AQL empty-set surprise: `AVERAGE([])`/`MIN([])`/`MAX([])`
 * yield `null` (and `SUM([])`/`COUNT([])` yield `0`), and since `null` sorts
 * below every number, a `lt`/`le` threshold would otherwise spuriously match
 * documents with no related document at all.
 *
 * Under such a threshold, an average, a minimum or a maximum asks for a value
 * instead : related documents that hold none give `null` too.
 *
 * @see FacetTrait The aggregate that composes the facet builders.
 */
trait HasFacetAggregateConditions
{
    /**
     * The aggregators that answer `null` without any value ; a sum and a count answer `0`.
     */
    private const array NULLABLE_AGGREGATORS =
    [
        FacetAggregator::AVG ,
        FacetAggregator::MAX ,
        FacetAggregator::MIN ,
    ] ;

    /**
     * Builds an aggregate facet expression.
     *
     * Resolves the aggregator, field, comparator and threshold (URL overriding
     * the definition), then emits
     * `AGG(FOR … [FILTER prefix] RETURN related.field) <comparator> @<key>_0`.
     *
     * @param mixed $value The facet value: a scalar threshold, or an `{agg, field, op, val}` object.
     * @param array $facet The facet definition (`Facet::AGG`, `AQL::FIELDS`, `Facet::OP`).
     * @param string $forSource The compiled `FOR …` source (traversal or collection).
     * @param string|null $prefix An extra condition AND-ed inside the FILTER (e.g. a join match), or null.
     * @param string $docRef The related-document variable (e.g. `doc_comments`).
     * @param string $key The facet key, used to namespace the bind name.
     * @param array $binds The bind variables, populated by reference.
     * @param array $init
     * @return string The AQL fragment, or an empty string when no threshold is supplied.
     *
     * @throws BindException
     * @throws ValidationException When the aggregator is unknown or a non-count aggregate has no valid field.
     * @throws DependencyException
     * @throws NotFoundException
     */
    protected function prepareAggregateConditions
    (
        mixed   $value ,
        array   $facet ,
        string  $forSource ,
        ?string $prefix ,
        string  $docRef ,
        string  $key ,
        array   &$binds ,
        array   $init = []
    )
    :string
    {
        $agg = $facet[ Facet::AGG ] ?? FacetAggregator::COUNT ;
        $op  = $facet[ Facet::OP  ] ?? FilterComparator::GE ;

        // Declared aggregatable field(s) = the whitelist the URL may pick from: a
        // string is a single allowed field, a list is the allowed set (its first
        // entry being the default). Fail-closed — with nothing declared, the URL
        // cannot choose a field at all (no aggregate oracle on a free-form attribute).
        $declared = $facet[ AQL::FIELDS ] ?? null ;
        $allowed  = is_array( $declared ) ? array_values( $declared ) : ( $declared !== null ? [ $declared ] : [] ) ;
        $field    = $allowed[ 0 ] ?? null ;

        // Who wrote the aggregator and the operator : a wrong one is a fault of the request, or of the declaration.
        $isAggRequested = is_array( $value ) && isset( $value[ FilterParam::AGG ] ) ;
        $isOpRequested  = is_array( $value ) && ( $value[ FilterParam::OP ] ?? Char::EMPTY ) !== Char::EMPTY ;

        // {agg, field, op, val} request object overrides the configured defaults;
        // a bare scalar is read as the threshold directly.
        if( is_array( $value ) && !array_is_list( $value ) )
        {
            $agg = $value[ FilterParam::AGG ] ?? $agg ;

            // An empty operator is a choice left blank in a form : the declared one stays.
            $requested = $value[ FilterParam::OP ] ?? Char::EMPTY ;
            $op        = $requested === Char::EMPTY ? $op : $requested ;

            // Levier 1: a URL-provided field must belong to the declared whitelist,
            // otherwise the facet is neutralised to `false` (never dropped, and never
            // an arbitrary attribute).
            if( array_key_exists( FilterParam::FIELD , $value ) )
            {
                if( !in_array( $value[ FilterParam::FIELD ] , $allowed , true ) )
                {
                    return Boolean::FALSE ;
                }
                $field = $value[ FilterParam::FIELD ] ;
            }

            if( !array_key_exists( FilterParam::VAL , $value ) )
            {
                throw unreadableFacet( $key , 'a value is expected — {"op":…,"val":…}' ) ;
            }
            $value = $value[ FilterParam::VAL ] ;
        }

        if( $value === null || $value === Char::EMPTY || $value === [] )
        {
            return Char::EMPTY ;
        }

        if( is_array( $value ) )
        {
            throw unreadableFacet( $key , 'a single value is expected' ) ;
        }

        assertFacetOperator( $key , $op , FilterComparator::supported() , $isOpRequested ) ;

        $agg      = is_string( $agg ) ? $agg : get_debug_type( $agg ) ;
        $function = FacetAggregator::getAlias( $agg ) ;
        if( $function === null )
        {
            $message = "Unsupported facet aggregator '" . $agg . "'." ;

            throw $isAggRequested ? new RequestValidationException( $message ) : new ValidationException( $message ) ;
        }

        // `count` is field-less (RETURN 1); every other aggregator needs a
        // validated related field (RETURN related.<field>).
        if( $agg === FacetAggregator::COUNT )
        {
            $return = aqlReturn( 1 ) ;
        }
        else
        {
            // Levier 2 (opt-in): when the facet declares its target model, the
            // aggregated field inherits that model's Field::REQUIRES per request — a
            // refused field neutralises the facet. Absent AQL::MODEL → skipped (the
            // whitelist above already bounds the surface).
            $projections = facetTargetProjections( $facet , $this->container ) ;
            $read        = visibleKey( (string) $field , $docRef , $projections , $init ) ;

            if( $read === null || !isReadAuthorized( (string) $field , $projections , $init ) )
            {
                return Boolean::FALSE ;
            }

            assertAttributeName( $field , fromRequest: true ) ; // guard the (possibly URL-provided) field against AQL injection
            $return = aqlReturn( $read ) ;
        }

        $filter     = $prefix !== null ? aqlFilter( $prefix ) : Char::EMPTY ;
        $aggregate  = func( $function , compile( [ $forSource , $filter , $return ] ) ) ;
        $threshold  = is_numeric( $value ) ? $value + 0 : $value ;
        $bind       = $this->bind( $threshold , $binds , $key . Char::UNDERLINE . '0' ) ;
        $comparator = FilterComparator::getAlias( $op ) ;

        // An average, a minimum or a maximum of nothing is `null`, whether no document is related or none holds the field.
        // Under a maximum, the comparison asks for a value : it says more than the guard below, which is left out.
        if( in_array( $op , [ FilterComparator::LE , FilterComparator::LT ] , true ) && in_array( $agg , self::NULLABLE_AGGREGATORS , true ) )
        {
            return buildComparison( $aggregate , $comparator , $bind ) ;
        }

        $comparison = predicate( $aggregate , $comparator , $bind ) ;

        // Only match documents having AT LEAST ONE related document, so a `lt`/
        // `le` threshold never lets the empty-set sentinel (`null` for avg/min/
        // max, `0` for sum/count) slip through.
        $guard = greaterThan( length( compile( [ $forSource , $filter , aqlReturn( 1 ) ] ) ) , 0 ) ;

        return betweenParentheses( predicates( [ $guard , $comparison ] , Logic::AND ) ) ;
    }
}
