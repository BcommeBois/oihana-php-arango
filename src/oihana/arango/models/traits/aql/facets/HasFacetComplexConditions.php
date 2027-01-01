<?php

namespace oihana\arango\models\traits\aql\facets;

use oihana\arango\db\enums\AQL;
use oihana\arango\models\enums\Facet;
use oihana\enums\Boolean;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use function oihana\arango\db\helpers\alterExpression;
use function oihana\arango\db\helpers\assertAttributeName;
use function oihana\arango\db\helpers\resolveAltSides;
use function oihana\arango\db\operators\equal;
use function oihana\arango\db\operators\notEqual;
use function oihana\arango\models\helpers\facets\combineFacetTerms;
use function oihana\arango\models\helpers\facets\readFacetTerm;
use function oihana\arango\models\helpers\facets\unknownFacet;
use function oihana\arango\models\helpers\facets\unreadableFacet;
use function oihana\arango\models\helpers\permissions\alteredRead;
use function oihana\arango\models\helpers\permissions\isReadAuthorized;
use function oihana\arango\models\helpers\permissions\visibleKey;

/**
 * Shared builder for the per-field conditions of the "complex" existential
 * facets ({@see HasFacetArrayComplex}, {@see HasFacetEdgeComplex},
 * {@see HasFacetJoinComplex}): they match SEVERAL fields on the same embedded
 * element or related document, each field accepting a single value, a list (OR)
 * and per-value negation (`-` => `!=`).
 *
 * Only the iteration source differs between those facets (the elements of a
 * list, an edge traversal, a key-join), so the FILTER conditions are produced
 * once, here.
 *
 * @see FacetTrait The aggregate that composes the facet builders.
 */
trait HasFacetComplexConditions
{
    /**
     * Builds the list of AQL conditions for an object of `field: condition`
     * pairs, each tested on the same related document `$docRef`.
     *
     * A request only reads the sub-fields the facet declares in `AQL::FIELDS`
     * (a CSV text or a list) ; without a declaration, it reads none. A declared
     * sub-field the caller may not see answers nothing : its condition is
     * `false`, and its value reaches neither the query nor the binds.
     *
     * A field given a list keeps one of the wanted values, and none of the
     * excluded ones, in any order — see {@see combineFacetTerms()}. Negation
     * stays inline (`!=`) : every condition applies to the same document.
     *
     * A facet-wide `Facet::ALT` wraps EVERY sub-field comparison symmetrically —
     * its key-side chain wraps each related field, its value-side chain wraps
     * each bound value (e.g. `LOWER(v.value) == LOWER(@0)`). Per sub-field `alt`
     * is not (yet) supported.
     *
     * @param mixed  $value       The object of `field: condition` pairs.
     * @param string $docRef      The related-document variable (e.g. `doc_numbers`).
     * @param string $key         The facet key, used to namespace the bind names.
     * @param array  $binds       The bind variables, populated by reference.
     * @param array  $facet       The facet definition (`AQL::FIELDS`, `Facet::ALT`).
     * @param array  $projections The projections that carry the permissions of the sub-fields, empty when none is known.
     * @param array  $init        The init of the request, which holds the authorizer.
     * @param string $path        The path of the sub-fields in these projections, with its final dot.
     * @param bool   $numbers     Whether a negative number excludes its absolute value.
     *
     * @return array<int,string> The AQL conditions (to AND together), empty when the request chooses nothing.
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function prepareComplexConditions
    (
        mixed   $value ,
        string  $docRef ,
        string  $key ,
        array   &$binds ,
        array   $facet ,
        array   $projections = [] ,
        array   $init        = [] ,
        string  $path        = Char::EMPTY ,
        bool    $numbers     = false
    )
    :array
    {
        if( $value === null || $value === Char::EMPTY || $value === [] )
        {
            return [] ;
        }

        if( !is_array( $value ) || array_is_list( $value ) )
        {
            throw unreadableFacet( $key , 'an object of sub-fields is expected — {"name":…}' ) ;
        }

        // A facet-wide alt wraps every sub-field (left) and bound value (right);
        // legacy string/list alt only wraps the field. No per-sub-field alt yet.
        [ $keyChain , $valChain ] = resolveAltSides( $facet[ Facet::ALT ] ?? null ) ;

        $declared = $facet[ AQL::FIELDS ] ?? [] ;
        $declared = array_map( trim( ... ) , is_array( $declared ) ? $declared : explode( Char::COMMA , (string) $declared ) ) ;

        $filters = [] ;

        foreach( $value as $subKey => $terms )
        {
            $subKey = (string) $subKey ;

            if( !in_array( $subKey , $declared , true ) )
            {
                throw unknownFacet( $key , $subKey ) ;
            }

            assertAttributeName( $subKey ) ; // the name comes from the declaration, and is written into the query

            $isList = is_array( $terms ) ;

            if( $isList && !array_is_list( $terms ) )
            {
                throw unreadableFacet( $key , sprintf( 'the sub-field "%s" takes a value or a list of values' , $subKey ) ) ;
            }

            if( $terms === [] )
            {
                continue ;
            }

            // A list keeps only the elements the response shows (Field::WHERE).
            [ $read , $whole ] = alteredRead( $subKey , $facet[ Facet::ALT ] ?? null ) ;
            $visible           = visibleKey( $subKey , $docRef , $projections , $init , substr( $read , strlen( $subKey ) + 1 ) , rtrim( $path , Char::DOT ) , $whole ) ;

            if( $visible === null || !isReadAuthorized( $path . $subKey , $projections , $init ) )
            {
                $filters[] = Boolean::FALSE ;
                continue ;
            }

            $field    = alterExpression( $visible , $keyChain ) ;
            $bindName = $key . Char::UNDERLINE . str_replace( Char::DOT , Char::UNDERLINE , $subKey ) ;
            $wanted   = [] ;
            $excluded = [] ;

            foreach( $isList ? $terms : [ $terms ] as $index => $term )
            {
                [ $term , $negated ] = readFacetTerm( $term , $numbers ) ;

                // `a.b` and `a_b` ask for the same name : the second one draws a free one.
                $name = $isList ? $bindName . $index : $bindName ;
                $bind = alterExpression( $this->bind( $term , $binds , array_key_exists( $name , $binds ) ? null : $name ) , $valChain ) ;

                if( $negated ) { $excluded[] = notEqual( $field , $bind ) ; }
                else           { $wanted[]   = equal( $field , $bind ) ; }
            }

            $filters[] = $isList ? combineFacetTerms( $wanted , $excluded ) : ( $wanted[ 0 ] ?? $excluded[ 0 ] ) ;
        }

        return $filters ;
    }
}
