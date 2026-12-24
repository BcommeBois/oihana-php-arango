<?php

namespace oihana\arango\models\traits\aql\facets;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Clause;
use oihana\arango\db\enums\Comparator;
use oihana\arango\db\enums\Logic;
use oihana\arango\db\enums\Operation;
use oihana\arango\enums\Arango;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterArrayComparator;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;

use oihana\exceptions\ValidationException;
use function oihana\arango\db\functions\arrays\arrayMap;
use function oihana\arango\db\functions\arrays\position;
use function oihana\arango\db\functions\toArray;
use function oihana\arango\db\helpers\alterExpression;
use function oihana\arango\db\helpers\resolveAltSides;
use function oihana\arango\models\helpers\distinctLookupValues;
use function oihana\arango\models\helpers\facets\assertFacetOperator;
use function oihana\arango\models\helpers\facets\resolveFacetValue;
use function oihana\arango\models\helpers\facets\unreadableFacet;
use function oihana\arango\models\helpers\listLookup;
use function oihana\core\strings\betweenBrackets;
use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\compile;
use function oihana\core\strings\key;
use function oihana\core\strings\predicate;
use function oihana\core\strings\predicates;

/**
 * Builds the AQL filter fragment for an {@see Facet::IN} facet: array membership
 * between the requested values and a document array property `doc.<property>`,
 * driven by an operator (`op`) that reuses the filter vocabulary
 * ({@see FilterArrayComparator}: `any.in` default, `all.in`, `none.in`, …).
 *
 * This is the single primitive of the "field"-family list facets:
 * {@see HasFacetListField} (LIST_FIELD / LIST_FIELD_SORTED) and
 * {@see HasFacetList} (LIST) delegate here. Composed via {@see FacetTrait}.
 *
 * The default `any.in` is written as the lookup of each value, `@v0 IN doc.<property>`,
 * the spelling an index on the list serves ({@see listLookup()}).
 *
 * Elsewhere, operand orientation is `TO_ARRAY([@v0,@v1,...]) <op> doc.<property>` (the
 * requested values on the left), so `all.in` reads as "the document has ALL the
 * requested values" — the natural multi-select semantics, and intentionally the
 * mirror of the `?filter=` ARRAY orientation (`doc.field <op> [values]`).
 *
 * @see FacetTrait::prepareFacets() The dispatcher that invokes this builder.
 */
trait HasFacetIn
{
    /**
     * The operators that give the property of the document a maximum : the value is written on their left.
     */
    private const array PROPERTY_MAXIMUMS =
    [
        FilterArrayComparator::ALL_GE ,
        FilterArrayComparator::ALL_GT ,
        FilterArrayComparator::ANY_GE ,
        FilterArrayComparator::ANY_GT ,
    ] ;

    /**
     * Prepares an array membership facet.
     *
     * @param string $key The facet key (also the default document array property).
     * @param mixed $value Either a CSV string (`"a,b"`), a list (`["a","b"]`) or an `{op, val}` object selecting the operator per request.
     * @param array $binds The bind variables, populated by reference.
     * @param array $facet The facet definition (`Facet::PROPERTY`, `Facet::OP`).
     * @param string $doc The document reference the array is read from.
     * @param bool $sortable When true, append `SORT POSITION(...)` to order by the requested values.
     *
     * @return string
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     *
     * @example
     * Set the facetable definition in the model (operator optional, defaults to
     * `any.in`; it can also be overridden per request) :
     * ```php
     * Arango::FACETS =>
     * [
     *     Prop::KEYWORDS =>
     *     [
     *         Facet::TYPE     => Facet::IN ,
     *         Facet::PROPERTY => Prop::KEYWORDS ,
     *         Facet::OP       => FilterArrayComparator::ANY_IN // optional default
     *     ]
     * ]
     * ```
     * Value forms — a CSV string, a list, or an `{op, val}` object :
     * ```
     * ?facets={"keywords":"cuisine,jardin"}                        // ANY IN  : has cuisine OR jardin
     * ?facets={"keywords":["cuisine","jardin"]}                    // ANY IN  : array form, same result
     * ?facets={"keywords":{"op":"all.in","val":"cuisine,jardin"}}  // ALL IN  : has BOTH values
     * ?facets={"keywords":{"op":"none.in","val":["cuisine"]}}      // NONE IN : has NEITHER value
     * ?facets={"keywords":{"op":"any.nin","val":"cuisine,jardin"}} // ANY NOT IN
     * ```
     * Operator codes reuse the filter vocabulary ({@see FilterArrayComparator}):
     * `any.in` (default), `all.in`, `none.in`, `any.nin`, `all.nin`, `none.nin`, …
     *
     * Property aliasing — the URL facet key is decoupled from the document
     * property via {@see Facet::PROPERTY} (e.g. expose `id` but target `_key`):
     * ```
     * Arango::FACETS => [ 'id' => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => '_key' ] ]
     * ?facets={"id":"k1,k2"}   // => (@id_0 IN doc._key || @id_1 IN doc._key)
     * ```
     * Generated AQL (default `any.in`) :
     * ```aql
     * (@keywords_0 IN doc.keywords || @keywords_1 IN doc.keywords)
     * ```
     * With `$sortable = true` (the {@see Facet::LIST_FIELD_SORTED} entry point),
     * a `SORT POSITION(...)` clause is appended to rank by the requested order :
     * ```aql
     * (@keywords_0 IN doc.keywords || @keywords_1 IN doc.keywords) SORT POSITION([@keywords_0,@keywords_1],doc.keywords,true)
     * ```
     */
    protected function prepareFacetIn( string $key , mixed $value , array &$binds , array $facet , string $doc , bool $sortable = false ) :string
    {
        $op  = $facet[ Facet::OP  ] ?? FilterArrayComparator::ANY_IN ;
        $alt = $facet[ Facet::ALT ] ?? null ;

        // A {op, val, alt} request object overrides the configured operator / alt
        // — shared with the simple conditions. No `val` at all: the request is refused.
        $fromRequest = is_array( $value ) && ( $value[ FilterParam::OP ] ?? Char::EMPTY ) !== Char::EMPTY ;
        $resolved    = resolveFacetValue( $value , $op , $alt ) ;
        if( $resolved === null )
        {
            throw unreadableFacet( $key , 'a value is expected — {"op":…,"val":…}' ) ;
        }
        [ $op , $alt , $value ] = $resolved ;

        assertFacetOperator( $key , $op , FilterArrayComparator::supported() , $fromRequest ) ;

        // A lone number or boolean is kept with its type, as in a list.
        $values = match( true )
        {
            $value === null || $value === Char::EMPTY => [] ,
            is_array ( $value )                       => array_values( $value ) ,
            is_string( $value )                       => explode( Char::COMMA , $value ) ,
            default                                   => [ $value ] ,
        } ;

        if( empty( $values ) )
        {
            return Char::EMPTY ;
        }

        $comparator = FilterArrayComparator::getAlias( $op ) ;

        // `alt` wraps each requested value (val side) and the compared document
        // property (key side). Applying valChain to the items before they are
        // bracketed keeps the membership test and the SORT POSITION(...) clause
        // consistent.
        [ $keyChain , $valChain ] = resolveAltSides( $alt ) ;
        $bound = [ Arango::BINDER => $this->binder( $binds ) ] ;

        // `any.in` is written as the lookup of each value, the spelling an index serves. An
        // `alt` transforms what the index holds as it is : it keeps the array operator.
        $lookups = $op === FilterArrayComparator::ANY_IN && $keyChain === null && $valChain === null ? distinctLookupValues( $values ) : null ;
        $values  = $lookups ?? $values ;

        $property = $facet[ Facet::PROPERTY ] ?? $key ;
        $docProp  = key( $property , $doc ) ;

        // doc.<property> is an ARRAY: a field-side alt must map over each element
        // (LOWER(doc.tags) would be null; doc.tags[* RETURN LOWER(CURRENT)] is right).
        if( $keyChain !== null )
        {
            $docProp = arrayMap( $docProp , alterExpression( Clause::CURRENT , $keyChain , $bound ) ) ;
        }

        $items = [] ;
        foreach( $values as $index => $item )
        {
            $items[] = alterExpression( $this->bind( $item , $binds , $key . Char::UNDERLINE . $index ) , $valChain , $bound ) ;
        }
        $array = betweenBrackets( compile( $items , Char::COMMA ) ) ;

        $condition = $lookups !== null ? listLookup( $items , $docProp ) : compile( [ toArray( $array ) , $comparator , $docProp ] ) ;

        // The value comes first here : `[ @v ] ANY >= doc.<property>` gives the document a maximum, and a missing property is
        // under every one of them.
        if( in_array( $op , self::PROPERTY_MAXIMUMS , true ) )
        {
            $condition = betweenParentheses( predicates( [ predicate( $docProp , Comparator::GREATER_THAN , AQL::NULL ) , $condition ] , Logic::AND ) ) ;
        }

        // (@key_0 IN doc.$property || …) or TO_ARRAY([@key_0,…]) <op> doc.$property, then [ SORT POSITION(…) ]
        return compile
        ([
            $condition ,
            $sortable ? compile( [ Operation::SORT , position( $array , $docProp , true ) ] ) : null
        ]);
    }
}
