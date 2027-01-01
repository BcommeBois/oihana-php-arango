<?php

namespace oihana\arango\models\traits\aql\facets;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Comparator;
use oihana\arango\db\enums\Logic;
use oihana\arango\enums\Arango;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\enums\Boolean;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;

use oihana\exceptions\ValidationException;
use org\schema\constants\Prop;

use function oihana\arango\db\functions\arrays\length;
use function oihana\arango\db\helpers\alterExpression;
use function oihana\arango\db\helpers\resolveAltSides;
use function oihana\arango\db\operations\aqlFilter;
use function oihana\arango\db\operators\equal;
use function oihana\arango\db\operators\greaterThan;
use function oihana\arango\models\helpers\buildComparison;
use function oihana\arango\models\helpers\facets\assertFacetOperator;
use function oihana\arango\models\helpers\facets\facetFieldTerm;
use function oihana\arango\models\helpers\facets\facetTargetProjections;
use function oihana\arango\models\helpers\facets\readFacetTerm;
use function oihana\arango\models\helpers\facets\resolveFacetValue;
use function oihana\arango\models\helpers\facets\unreadableFacet;
use function oihana\arango\models\helpers\permissions\alteredRead;
use function oihana\arango\models\helpers\permissions\isReadAuthorized;
use function oihana\arango\models\helpers\permissions\visibleKey;
use function oihana\core\strings\betweenBrackets;
use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\compile;
use function oihana\core\strings\predicates;

/**
 * Shared builder for the "simple" existential facets ({@see HasFacetEdge},
 * {@see HasFacetJoin}): both keep documents that have at least one related
 * document (reached by an edge traversal or a key-join) whose field matches the
 * requested value.
 *
 * Only the iteration source differs (an `INBOUND` traversal vs a `FOR` over a
 * collection plus a join condition), so the value-matching logic lives here:
 *
 * - the comparison operator is configurable (`Facet::OP`, default `eq`,
 *   reusing {@see FilterComparator}: `eq`, `ne`, `gt`, `ge`, `lt`, `le`,
 *   `like`, `match`, …), and may be overridden per request with `{op, val}`;
 * - one or more fields can be searched (`AQL::FIELDS`, CSV or list, default
 *   `_key`); a value matches when ANY of the fields satisfies the operator (OR);
 * - a facet that names the model of the related document (`AQL::MODEL`) leaves
 *   out the fields the caller may not read, and answers `false` without any;
 * - a number or a boolean is compared with its type (see {@see facetFieldTerm()});
 * - comma-separated values are OR-ed; a leading `-` negates a value, excluding
 *   the document via a `LENGTH(...) == 0` clause ;
 * - `in` compares a field to the list of the values, in one condition. `nin` excludes each of them, as a leading `-`
 *   does : it keeps the documents linked to none of the values, those without any link included.
 *
 * @see FacetTrait The aggregate that composes the facet builders.
 */
trait HasFacetSimpleConditions
{
    /**
     * Builds a simple existential facet expression.
     *
     * Positive values are matched inside a `LENGTH(FOR … FILTER [prefix &&]
     * (… OR …) …) > 0` clause; negated values are excluded with a twin
     * `LENGTH(…) == 0` clause; both are AND-ed (and parenthesized) when present.
     *
     * @param mixed $value The facet value: a scalar, a CSV string, a list, or an `{op, val}` object.
     * @param array $facet The facet definition (`Facet::OP`, `AQL::FIELDS`).
     * @param string $forSource The compiled `FOR …` source (traversal or collection).
     * @param string|null $prefix An extra condition AND-ed inside the FILTER (e.g. a join match), or null.
     * @param string $docRef The related-document variable (e.g. `doc_location`).
     * @param string $key The facet key, used to namespace the bind names.
     * @param array $binds The bind variables, populated by reference.
     * @param string $return The compiled `RETURN …` clause.
     * @param array $init The request-level init. Reads `Arango::AUTHORIZER`.
     *
     * @return string
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function prepareSimpleConditions
    (
        mixed   $value ,
        array   $facet ,
        string  $forSource ,
        ?string $prefix ,
        string  $docRef ,
        string  $key ,
        array   &$binds ,
        string  $return ,
        array   $init = []
    )
    :string
    {
        $op  = $facet[ Facet::OP  ] ?? FilterComparator::EQ ;
        $alt = $facet[ Facet::ALT ] ?? null ;

        // A {op, val, alt} request object overrides the configured operator / alt
        // — shared with the IN facet. No `val` at all: the request is refused.
        $fromRequest = is_array( $value ) && ( $value[ FilterParam::OP ] ?? Char::EMPTY ) !== Char::EMPTY ;
        $resolved    = resolveFacetValue( $value , $op , $alt ) ;
        if( $resolved === null )
        {
            throw unreadableFacet( $key , 'a value is expected — {"op":…,"val":…}' ) ;
        }
        [ $op , $alt , $value ] = $resolved ;

        assertFacetOperator( $key , $op , FilterComparator::supported() , $fromRequest ) ;

        // `nin` excludes what `in` finds : the document is linked to none of the values.
        $isExclusion = $op === FilterComparator::NIN ;
        $isList      = $isExclusion || $op === FilterComparator::IN ;
        $comparator  = $isList ? Comparator::IN : FilterComparator::getAlias( $op ) ;

        // `alt` wraps the compared field (left) and/or the bound value (right):
        // alt:{ key:.. , val:.. } or val:true mirror. Legacy string/list = key only.
        [ $keyChain , $valChain ] = resolveAltSides( $alt ) ;

        $fields = $facet[ AQL::FIELDS ] ?? Prop::_KEY ;
        $fields = is_array( $fields ) ? $fields : array_map( trim( ... ) , explode( Char::COMMA , (string) $fields ) ) ;

        // A value matches ANY of the fields : one the caller may not read is left out, as in a
        // search. Without any left the facet answers `false`, never the whole list.
        $projections = facetTargetProjections( $facet , $this->container ) ;
        $reads       = [] ; // the key of each field : a list keeps only the elements the response shows (Field::WHERE)

        foreach( $fields as $field )
        {
            [ $path , $whole ] = alteredRead( $field , $alt ) ;

            $visible = isReadAuthorized( $path , $projections , $init , $whole )
                     ? visibleKey( $field , $docRef , $projections , $init , substr( $path , strlen( $field ) + 1 ) , whole : $whole )
                     : null ;

            if( $visible !== null )
            {
                $reads[ $field ] = $visible ;
            }
        }

        if( $reads === [] )
        {
            return Boolean::FALSE ;
        }

        // A string is split on commas, a list is kept, a scalar keeps its type — as in a FIELD facet.
        $values = match( true )
        {
            is_array ( $value ) => array_values( $value ) ,
            is_string( $value ) => explode( Char::COMMA , $value ) ,
            default             => [ $value ] ,
        } ;

        $bound     = [ Arango::BINDER => $this->binder( $binds ) ] ;
        $keysOnly  = array_all( $reads , static fn( string $read , string $field ) :bool => is_string( facetFieldTerm( $field , 0 ) ) ) ;
        $positives = [] ;
        $negatives = [] ;
        $lists     = [] ; // the values of `in` and of `nin`, by field : each one is compared as a whole list

        // The fields are joined with `||` : one of them is enough.
        $keep = static function( array $group , bool $negative ) use ( &$positives , &$negatives ) :void
        {
            $term = count( $group ) > 1 ? betweenParentheses( predicates( $group , Logic::OR ) , trim : false ) : $group[ 0 ] ;

            if( $negative ) { $negatives[] = $term ; }
            else            { $positives[] = $term ; }
        } ;

        foreach( $values as $index => $item )
        {
            // `-12` excludes a key, and is a value anywhere else. With `nin`, the hyphen belongs to the value.
            [ $item , $negative ] = $isExclusion ? [ $item , true ] : readFacetTerm( $item , $keysOnly ) ;

            $name  = $key . Char::UNDERLINE . $index ;
            $terms = [] ; // a value is bound once for each type its fields hold
            $group = [] ;

            foreach( $reads as $field => $read )
            {
                $term = facetFieldTerm( $field , $item ) ;
                $type = get_debug_type( $term ) ;

                $terms[ $type ] ??= alterExpression
                (
                    $this->bind( $term , $binds , $terms === [] ? $name : $name . Char::UNDERLINE . count( $terms ) ) ,
                    $valChain ,
                    $bound
                ) ;

                // A value that is a list already is compared on its own.
                if( $isList && !is_array( $item ) )
                {
                    $lists[ (int) $negative ][ $field ][] = $terms[ $type ] ;
                    continue ;
                }

                $group[] = buildComparison( alterExpression( $read , $keyChain , $bound ) , $comparator , $terms[ $type ] ) ;
            }

            if( $group !== [] )
            {
                $keep( $group , $negative ) ;
            }
        }

        foreach( $lists as $negative => $fieldLists )
        {
            $group = [] ;

            foreach( $fieldLists as $field => $items )
            {
                $group[] = buildComparison( alterExpression( $reads[ $field ] , $keyChain , $bound ) , $comparator , betweenBrackets( compile( $items , Char::COMMA ) ) ) ;
            }

            $keep( $group , (bool) $negative ) ;
        }

        $clauses = [] ;

        if( !empty( $positives ) )
        {
            $clauses[] = greaterThan( $this->simpleLength( $forSource , $prefix , $positives , $return ) , 0 ) ;
        }

        if( !empty( $negatives ) )
        {
            $clauses[] = equal( $this->simpleLength( $forSource , $prefix , $negatives , $return ) , 0 ) ;
        }

        if( empty( $clauses ) )
        {
            return Char::EMPTY ;
        }

        $result = predicates( $clauses , Logic::AND ) ;

        return count( $clauses ) > 1 ? betweenParentheses( $result ) : $result ;
    }

    /**
     * Wraps a set of OR-ed term groups into `LENGTH(FOR … FILTER [prefix &&] (…) RETURN …)`.
     *
     * @param string $forSource
     * @param string|null $prefix
     * @param array<int,string> $groups
     * @param string $return
     *
     * @return string
     */
    private function simpleLength( string $forSource , ?string $prefix , array $groups , string $return ) :string
    {
        $disjunction = predicates( $groups , Logic::OR ) ;

        if( $prefix !== null )
        {
            $filter = aqlFilter( [ $prefix , count( $groups ) > 1 ? betweenParentheses( $disjunction , trim : false ) : $disjunction ] ) ;
        }
        else
        {
            $filter = aqlFilter( $disjunction ) ;
        }

        return length( [ $forSource , $filter , $return ] ) ;
    }
}
