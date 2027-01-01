<?php

namespace oihana\arango\models\traits\aql\facets;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Clause;
use oihana\arango\db\enums\Comparator;
use oihana\arango\db\enums\Logic;
use oihana\arango\db\enums\Operation;
use oihana\arango\enums\Arango;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterArrayComparator;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;

use oihana\exceptions\ValidationException;
use function oihana\arango\db\functions\arrays\arrayMap;
use function oihana\arango\db\functions\arrays\position;
use function oihana\arango\db\functions\numerics\min;
use function oihana\arango\db\functions\toArray;
use function oihana\arango\db\helpers\alterExpression;
use function oihana\arango\db\helpers\resolveAltSides;
use function oihana\arango\models\helpers\distinctLookupValues;
use function oihana\arango\models\helpers\facets\assertFacetOperator;
use function oihana\arango\models\helpers\facets\resolveFacetValue;
use function oihana\arango\models\helpers\facets\unreadableFacet;
use function oihana\arango\models\helpers\listLookup;
use function oihana\arango\models\helpers\permissions\modelProjections;
use function oihana\arango\models\helpers\permissions\visibleKey;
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
     * @param array $init The request-level init, which carries the authorizer.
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
     */
    protected function prepareFacetIn( string $key , mixed $value , array &$binds , array $facet , string $doc , array $init = [] ) :string
    {
        [ $op , $alt , $values , $lookup ] = $this->readFacetIn( $key , $value , $facet ) ;

        if( $values === [] )
        {
            return Char::EMPTY ;
        }

        $comparator = FilterArrayComparator::getAlias( $op ) ;

        // `alt` wraps each requested value (val side) and the compared document
        // property (key side).
        [ $keyChain , $valChain ] = resolveAltSides( $alt ) ;
        $bound = [ Arango::BINDER => $this->binder( $binds ) ] ;

        $stored  = key( $facet[ Facet::PROPERTY ] ?? $key , $doc ) ;
        $docProp = $this->facetInList( $key , $facet , $doc , $init ) ;

        // doc.<property> is an ARRAY: a field-side alt must map over each element
        // (LOWER(doc.tags) would be null; doc.tags[* RETURN LOWER(CURRENT)] is right).
        if( $keyChain !== null )
        {
            // A bracket written after `doc.offers[*].seller` bears on each seller, not on their list : the parentheses close it.
            $list    = str_contains( $docProp , Char::LEFT_BRACKET ) ? betweenParentheses( $docProp ) : $docProp ;
            $docProp = arrayMap( $list , alterExpression( Clause::CURRENT , $keyChain , $bound ) ) ;
        }

        $items = $this->bindFacetIn( $key , $values , $valChain , $binds ) ;
        $array = betweenBrackets( compile( $items , Char::COMMA ) ) ;

        $condition = $lookup ? listLookup( $items , $docProp , $docProp === $stored ? null : $stored ) : compile( [ toArray( $array ) , $comparator , $docProp ] ) ;

        // The value comes first here : `[ @v ] ANY >= doc.<property>` gives the document a maximum, and a missing property is
        // under every one of them.
        if( in_array( $op , self::PROPERTY_MAXIMUMS , true ) )
        {
            $condition = betweenParentheses( predicates( [ predicate( $docProp , Comparator::GREATER_THAN , AQL::NULL ) , $condition ] , Logic::AND ) ) ;
        }

        // (@key_0 IN doc.$property || …) or TO_ARRAY([@key_0,…]) <op> doc.$property
        return $condition ;
    }

    /**
     * Writes the rank of a document among the values asked for : the place of the first one its list holds.
     *
     * It belongs to the `SORT` of the query, never to its `FILTER` : {@see FacetTrait::prepareFacetRank()} gives it to
     * the sort.
     *
     * The list is read between parentheses : a path that already expands a list (`offers[*].sellerId`) is then ranked as a
     * whole, not one item at a time.
     *
     * @param string $key The facet key.
     * @param array $values The values asked for, in their order.
     * @param mixed $alt The `alt` chain applied to both sides, as in the condition.
     * @param array $binds The bind variables, populated by reference. The values take the names the condition gives them.
     * @param array $facet The facet definition (`Facet::PROPERTY`).
     * @param string $doc The document reference the array is read from.
     * @param array $init The request-level init, which carries the authorizer.
     *
     * @return string
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     *
     * @example
     * ```aql
     * MIN((doc.tags)[* FILTER POSITION([@tags_0,@tags_1],CURRENT) RETURN POSITION([@tags_0,@tags_1],CURRENT,true)])
     * ```
     */
    protected function facetInRank( string $key , array $values , mixed $alt , array &$binds , array $facet , string $doc , array $init = [] ) :string
    {
        [ $keyChain , $valChain ] = resolveAltSides( $alt ) ;

        $array = betweenBrackets( compile( $this->bindFacetIn( $key , $values , $valChain , $binds ) , Char::COMMA ) ) ;
        $item  = $keyChain === null ? Clause::CURRENT : alterExpression( Clause::CURRENT , $keyChain , [ Arango::BINDER => $this->binder( $binds ) ] ) ;
        $list  = betweenParentheses( $this->facetInList( $key , $facet , $doc , $init ) ) ;

        return min( $list . betweenBrackets( compile
        ([
            Char::ASTERISK    ,
            Operation::FILTER , position( $array , $item ) ,
            Operation::RETURN , position( $array , $item , true ) ,
        ])) ) ;
    }

    /**
     * Reads the request of an array membership facet, without binding anything.
     *
     * @param string $key The facet key.
     * @param mixed $value The value asked for : a CSV string, a list, or an `{op, val, alt}` object.
     * @param array $facet The facet definition (`Facet::OP`, `Facet::ALT`).
     *
     * @return array{0:string,1:mixed,2:array<int,mixed>,3:bool} The operator, the `alt` chain, the values — `[]` when nothing is
     *         chosen —, and whether each one is looked up on its own ({@see distinctLookupValues()}).
     *
     * @throws ValidationException When the operator is unknown, or when the request carries no value.
     * @throws RequestValidationException
     */
    protected function readFacetIn( string $key , mixed $value , array $facet ) :array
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

        // `any.in` is written as the lookup of each value, the spelling an index serves. An
        // `alt` transforms what the index holds as it is : it keeps the array operator.
        $lookups = $op === FilterArrayComparator::ANY_IN && resolveAltSides( $alt ) === [ null , null ] ? distinctLookupValues( $values ) : null ;

        return [ $op , $alt , $lookups ?? $values , $lookups !== null ] ;
    }

    /**
     * Binds each value of an array membership facet, as `@<key>_<index>`, and applies the `alt` chain of the value side.
     *
     * @param string $key The facet key.
     * @param array $values The values asked for.
     * @param mixed $valChain The `alt` chain of the value side, or `null`.
     * @param array $binds The bind variables, populated by reference.
     *
     * @return array<int,string>
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function bindFacetIn( string $key , array $values , mixed $valChain , array &$binds ) :array
    {
        $bound = [ Arango::BINDER => $this->binder( $binds ) ] ;
        $items = [] ;
        foreach( $values as $index => $item )
        {
            $items[] = alterExpression( $this->bind( $item , $binds , $key . Char::UNDERLINE . $index ) , $valChain , $bound ) ;
        }
        return $items ;
    }

    /**
     * The list a facet compares, with only the elements the response shows (`Field::WHERE`). A value that cannot be restricted is refused
     * before, see {@see FacetTrait::prepareFacets()}.
     *
     * @param string $key The facet key.
     * @param array $facet The facet definition (`Facet::PROPERTY`).
     * @param string $doc The document reference the array is read from.
     * @param array $init The request-level init, which carries the authorizer.
     *
     * @return string
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function facetInList( string $key , array $facet , string $doc , array $init ) :string
    {
        return (string) visibleKey( (string) ( $facet[ Facet::PROPERTY ] ?? $key ) , $doc , modelProjections( $this ) , $init , whole : false ) ;
    }
}
