<?php

namespace oihana\arango\models\traits\aql\facets;

use oihana\arango\enums\Arango;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterParam;

use oihana\enums\Char;

use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use function oihana\arango\db\helpers\alterExpression;
use function oihana\arango\db\helpers\buildBetweenClauses;
use function oihana\arango\db\helpers\requestAlt;
use function oihana\arango\db\helpers\resolveAltSides;
use function oihana\arango\models\helpers\buildComparison;
use function oihana\arango\models\helpers\facets\assertFacetOperator;
use function oihana\arango\models\helpers\facets\combineFacetTerms;
use function oihana\arango\models\helpers\facets\facetExpression;
use function oihana\arango\models\helpers\facets\readFacetTerm;
use function oihana\arango\models\helpers\facets\unreadableFacet;
use function oihana\arango\models\helpers\facets\writeFacetExpression;
use function oihana\arango\models\helpers\permissions\alteredRead;
use function oihana\arango\models\helpers\permissions\modelProjections;
use function oihana\arango\models\helpers\permissions\visibleKey;
use function oihana\core\strings\betweenBrackets;
use function oihana\core\strings\compile;

/**
 * Builds the AQL filter fragment for a {@see Facet::FIELD} facet: a comparison
 * on a scalar document property `doc.<property>`, driven by an operator (`op`)
 * that reuses the filter vocabulary ({@see FilterComparator}: `eq`, `ne`, `gt`,
 * `ge`, `lt`, `le`, `like`, `nlike`, `match` default, `nmatch`, `in`, `nin`).
 *
 * The compact multi-select syntax is preserved: comma-separated values are
 * OR-ed, and a leading `-` negates a value by switching the operator to its
 * negative counterpart (`match`→`nmatch`, `eq`→`ne`, `like`→`nlike`, `in`→`nin`). A document
 * holds one of the wanted values, and none of the excluded ones, in any order.
 * `in` and `nin` compare the property to the list of the values, in one condition.
 * A {@see Facet::EXPRESSION} takes the place of the property : a computed value is filtered like a stored one.
 * Composed into the model via {@see FacetTrait}.
 *
 * @see FacetTrait::prepareFacets() The dispatcher that invokes this builder.
 */
trait HasFacetField
{
    /**
     * Prepares a field facet (scalar property comparison, `=~` match by default).
     *
     * The operator defaults to `match` (regex `=~`, backward compatible). It can
     * be set in the facet definition ({@see Facet::OP}) or overridden per request
     * with an `{op, val}` object. Operator codes reuse {@see FilterComparator}.
     *
     * @param string $key The facet key (also the default document property).
     * @param mixed $value A CSV string, a list, or an `{op, val}` object selecting the operator per request.
     * @param array $binds The bind variables, populated by reference.
     * @param array $facet The facet definition (`Facet::PROPERTY` or `Facet::EXPRESSION`, `Facet::OP`).
     * @param string $doc The document reference the property is read from.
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
     * `match`; it can also be overridden per request) :
     * ```php
     * Arango::FACETS =>
     * [
     *     Prop::WITH_STATUS => [ Facet::TYPE => Facet::FIELD ] ,                                  // =~ (default)
     *     Prop::ID          => [ Facet::TYPE => Facet::FIELD , Facet::PROPERTY => '_key' , Facet::OP => FilterComparator::EQ ] , // ==
     *     Prop::PRICE       => [ Facet::TYPE => Facet::FIELD , Facet::OP => FilterComparator::GE ] // >=
     * ]
     * ```
     * Default operator — regex match, comma-separated values are OR-ed :
     * ```
     * ?facets={"withStatus":"under_review"}            // (doc.withStatus =~ @0)
     * ?facets={"withStatus":"draft,under_review"}      // (doc.withStatus =~ @0 || doc.withStatus =~ @1)
     * ```
     * Negation — a leading `-` excludes the value, with the negative operator :
     * ```
     * ?facets={"withStatus":"-draft"}                  // (doc.withStatus !~ @0)
     * ?facets={"withStatus":"-under_review,-draft"}    // (doc.withStatus !~ @0 && doc.withStatus !~ @1)
     * ?facets={"withStatus":"new,open,-draft"}         // ((doc.withStatus =~ @0 || doc.withStatus =~ @1) && doc.withStatus !~ @2)
     * ```
     * Pick the operator per request with `{op, val}` :
     * ```
     * ?facets={"withStatus":{"op":"eq","val":"draft"}} // (doc.withStatus == @0)   exact, not regex
     * ?facets={"price":{"op":"ge","val":100}}          // (doc.price >= @0)
     * ?facets={"name":{"op":"like","val":"jo%"}}       // (doc.name LIKE @0)
     * ?facets={"withStatus":{"op":"eq","val":"-draft"}}// (doc.withStatus != @0)   negation, generic
     * ```
     * One of several values, or none of them :
     * ```
     * ?facets={"withStatus":{"op":"in","val":"new,open"}}  // (doc.withStatus IN [@0,@1])
     * ?facets={"withStatus":{"op":"nin","val":"new,open"}} // (doc.withStatus NOT IN [@0,@1])
     * ```
     * Supported operators: `eq`, `ne`, `gt`, `ge`, `lt`, `le`, `like`, `nlike`,
     * `match` (default), `nmatch`, `in`, `nin`, `between`. An unknown operator is refused.
     */
    protected function prepareFacetField( string $key , mixed $value , array &$binds , array $facet , string $doc , array $init = [] ) :string
    {
        $op  = $facet[ Facet::OP  ] ?? FilterComparator::MATCH ;
        $alt = $facet[ Facet::ALT ] ?? null ;

        $supported = [ ...FilterComparator::supported() , FilterComparator::BETWEEN ] ;

        assertFacetOperator( $key , $op , $supported , false ) ;

        // {op, val, alt} request object overrides the configured operator / alt.
        if( is_array( $value ) && !array_is_list( $value ) )
        {
            // An empty operator is a choice left blank in a form : the declared one, checked above, stays.
            $requested = $value[ FilterParam::OP ] ?? Char::EMPTY ;
            $op        = $requested === Char::EMPTY ? $op : $requested ;

            assertFacetOperator( $key , $op , $supported , true ) ;

            // The request chain is marked so the engine binds its parameters; the
            // declared one stays bare (see resolveFacetValue(), same rule).
            if ( array_key_exists( FilterParam::ALT , $value ) )
            {
                $alt = requestAlt( $value[ FilterParam::ALT ] ) ;
            }

            // `between` carries min/max instead of val — handle it before the val guard.
            if( $op === FilterComparator::BETWEEN )
            {
                return $this->prepareFacetFieldBetween( $key , $value , $binds , $facet , $doc , $alt , $init ) ;
            }

            if( !array_key_exists( FilterParam::VAL , $value ) )
            {
                throw unreadableFacet( $key , 'a value is expected — {"op":…,"val":…}' ) ;
            }
            $value = $value[ FilterParam::VAL ] ;
        }

        // A string is split on commas (multi-select); a scalar (int/float/bool)
        // is kept with its type so numeric comparisons bind a number, not a
        // string (`doc.price >= 100`, never `>= "100"` which AQL types wrong).
        $values = match( true )
        {
            is_array ( $value ) => array_values( $value ) ,
            is_string( $value ) => explode( Char::COMMA , $value ) ,
            default             => [ $value ] ,
        } ;

        if( empty( $values ) )
        {
            return Char::EMPTY ;
        }

        if( $op === FilterComparator::BETWEEN )
        {
            throw unreadableFacet( $key , 'a range is expected — {"min":…,"max":…}' ) ;
        }

        $negated = $this->negatedComparator( $op ) ;

        // `alt` wraps the compared field (left) and/or the bound value (right):
        // alt:{ key:.. , val:.. } or val:true mirror. Legacy string/list = key only.
        [ $keyChain , $valChain ] = resolveAltSides( $alt ) ;
        $bound = [ Arango::BINDER => $this->binder( $binds ) ] ;
        $left  = alterExpression( $this->facetFieldValue( $key , $facet , $binds , $doc , $alt , $init ) , $keyChain , $bound ) ;

        $wanted   = [] ;
        $excluded = [] ;
        $lists    = [] ; // the values of `in` and of `nin` : each one is compared as a whole list

        foreach( $values as $index => $item )
        {
            // A leading `-` negates the value, but only when the operator has a
            // negative counterpart (otherwise `-` is kept, e.g. negative numbers).
            [ $item , $isExcluded ] = $negated !== null ? readFacetTerm( $item ) : [ $item , false ] ;

            $operator = $isExcluded ? $negated : $op ;
            $right    = alterExpression( $this->bind( $item , $binds , $key . Char::UNDERLINE . $index ) , $valChain , $bound ) ;

            // A value that is a list already is compared on its own.
            if( in_array( $operator , [ FilterComparator::IN , FilterComparator::NIN ] , true ) && !is_array( $item ) )
            {
                $lists[ $operator ][] = $right ;
                continue ;
            }

            $condition = buildComparison( $left , FilterComparator::getAlias( $operator ) , $right ) ;

            if( $isExcluded || $operator === FilterComparator::NIN ) { $excluded[] = $condition ; }
            else                                                     { $wanted[]   = $condition ; }
        }

        foreach( $lists as $operator => $items )
        {
            $condition = buildComparison( $left , FilterComparator::getAlias( $operator ) , betweenBrackets( compile( $items , Char::COMMA ) ) ) ;

            if( $operator === FilterComparator::NIN ) { $excluded[] = $condition ; }
            else                                      { $wanted[]   = $condition ; }
        }

        return combineFacetTerms( $wanted , $excluded ) ;
    }

    /**
     * Writes the value a field facet compares : its property, or its computed expression.
     *
     * A list keeps only the elements the response shows (`Field::WHERE`). A value that cannot be restricted is refused before, see
     * {@see FacetTrait::prepareFacets()}.
     *
     * @param string $key The facet key.
     * @param array $facet The facet definition (`Facet::PROPERTY` or `Facet::EXPRESSION`).
     * @param array $binds The bind variables, populated by reference.
     * @param string $doc The document reference.
     * @param mixed $alt The `alt` of the facet, which may take one attribute of the elements.
     * @param array $init The request-level init, which carries the authorizer.
     *
     * @return string
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function facetFieldValue( string $key , array $facet , array &$binds , string $doc , mixed $alt , array $init ) :string
    {
        $property = (string) ( $facet[ Facet::PROPERTY ] ?? $key ) ;
        $expression = facetExpression( $key , $facet ) ;

        return $expression === null
             ? (string) visibleKey( $property , $doc , modelProjections( $this ) , $init , substr( alteredRead( $property , $alt )[ 0 ] , strlen( $property ) + 1 ) , whole : false )
             : writeFacetExpression( $key , $expression , $binds , $doc ) ;
    }

    /**
     * Returns the negative counterpart of an operator code, or null when it has
     * none (ordering operators, already-negative operators, …).
     *
     * @param string $op
     *
     * @return ?string
     */
    private function negatedComparator( string $op ) :?string
    {
        return match( $op )
        {
            FilterComparator::MATCH => FilterComparator::NMATCH ,
            FilterComparator::EQ    => FilterComparator::NE ,
            FilterComparator::LIKE  => FilterComparator::NLIKE ,
            FilterComparator::IN    => FilterComparator::NIN ,
            default                 => null ,
        } ;
    }

    /**
     * Builds an inclusive `between` (range) field facet: `(LEFT >= @min && LEFT <= @max)`.
     *
     * The compared property is alt-aware (the key-side chain wraps `doc.<property>`).
     * An omitted bound drops its side (one-sided range), mirroring the number/string
     * `?filter=` semantics; both omitted yields an empty fragment.
     *
     * @param string $key The facet key.
     * @param array $value The request object (`min`, `max`).
     * @param array $binds The bind variables, populated by reference.
     * @param array $facet The facet definition (`Facet::PROPERTY` or `Facet::EXPRESSION`).
     * @param string $doc The document reference.
     * @param mixed $alt The resolved `alt` parameter (request over definition).
     * @param array $init The request-level init, which carries the authorizer.
     *
     * @return string
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function prepareFacetFieldBetween( string $key , array $value , array &$binds , array $facet , string $doc , mixed $alt , array $init ) :string
    {
        // A bound is a VALUE, not a key: `{"min":null}` is an unfilled widget, not a
        // bound, and counting it compiled a comparison against null — which selects the
        // documents holding no value at all. See prepareFilterBetween().
        $min = ( $value[ FilterParam::MIN ] ?? null ) !== null ? $this->bind( $value[ FilterParam::MIN ] , $binds , $key . Char::UNDERLINE . FilterParam::MIN ) : null ;
        $max = ( $value[ FilterParam::MAX ] ?? null ) !== null ? $this->bind( $value[ FilterParam::MAX ] , $binds , $key . Char::UNDERLINE . FilterParam::MAX ) : null ;

        // Written last : what it binds must be read, and a range without any bound writes nothing.
        if( $min === null && $max === null )
        {
            return Char::EMPTY ;
        }

        [ $keyChain ] = resolveAltSides( $alt ) ;
        $left = alterExpression( $this->facetFieldValue( $key , $facet , $binds , $doc , $alt , $init ) , $keyChain , [ Arango::BINDER => $this->binder( $binds ) ] ) ;

        return buildBetweenClauses( $left , $min , $max ) ?? Char::EMPTY ;
    }
}
