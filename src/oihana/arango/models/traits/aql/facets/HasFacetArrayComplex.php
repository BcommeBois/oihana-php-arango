<?php

namespace oihana\arango\models\traits\aql\facets;

use ReflectionException;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Logic;
use oihana\arango\models\enums\Facet;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;

use function oihana\arango\db\functions\arrays\length;
use function oihana\arango\db\helpers\aqlSafeArray;
use function oihana\arango\db\operations\aqlFilter;
use function oihana\arango\db\operations\aqlFor;
use function oihana\arango\db\operations\aqlReturn;
use function oihana\arango\db\operators\greaterThan;
use function oihana\arango\models\helpers\permissions\modelProjections;
use function oihana\arango\models\helpers\permissions\visibleItems;
use function oihana\core\strings\key;
use function oihana\core\strings\predicates;

/**
 * Builds the AQL filter fragment for a {@see Facet::ARRAY_COMPLEX} facet: it
 * keeps documents whose embedded array property holds at least one element
 * matching the requested sub-field conditions. Composed into the model via
 * {@see FacetTrait}.
 *
 * @see FacetTrait::prepareFacets() The dispatcher that invokes this builder.
 */
trait HasFacetArrayComplex
{
    use HasFacetComplexConditions ;

    /**
     * Prepares an array complex facet.
     *
     * Keeps documents whose embedded array property (`$docRef.$key`) holds at
     * least one element matching the requested sub-field conditions, expressed
     * as an existential traversal `LENGTH(FOR e IN $docRef.$key FILTER ... ) > 0`.
     * A document without the list is left out.
     * The value is an object of `subField: condition` pairs; each condition may
     * be a single value or a list, and any value may be negated with a leading
     * `-` (`!=`). Negation is inline in the existential, so it keeps documents
     * having an element that does NOT equal the value (not "exclude the value").
     *
     * @param string $key    The facet key, also the embedded array property name.
     * @param mixed  $value  The sub-field conditions (object of value or list).
     * @param array  $binds  The bind variables, populated by reference.
     * @param array  $facet  The facet definition : the sub-fields a request may read (`AQL::FIELDS`), and a facet-wide `Facet::ALT`, applied to every sub-field.
     * @param string $docRef The document reference the array is read from (default `doc`).
     * @param array|null $init The init of the request, which holds the authorizer : a sub-field inherits the `Field::REQUIRES` of the model.
     *
     * @return string
     *
     * @throws BindException
     * @throws ReflectionException
     * @throws ValidationException
     * @throws UnsupportedOperationException
     *
     * @example
     * Set the facetable definition in the model :
     * ```
     * Arango::FACETS =>
     * [
     *     Prop::WORKSHOPS =>
     *     [
     *         Facet::TYPE => Facet::ARRAY_COMPLEX ,
     *         AQL::FIELDS => [ 'breeding.alternateName' ]
     *     ]
     * ]
     * ```
     * Use the facet :
     * ```
     * ?facets={"workshops":{"breeding.alternateName":"pig"}}            // an element with breeding.alternateName == pig
     * ?facets={"workshops":{"breeding.alternateName":["pig","cattle"]}} // an element == pig OR == cattle
     * ?facets={"workshops":{"breeding.alternateName":["-pig","cattle"]}}// an element == cattle AND != pig
     * ```
     */
    protected function prepareFacetArrayComplex( string $key , mixed $value , array &$binds , array $facet = [] , string $docRef = AQL::DOC , ?array $init = null ) :string
    {
        $itemRef = AQL::DOC_PREFIX . $key ;

        $filters = $this->prepareComplexConditions
        (
            $value , $itemRef , $key , $binds , $facet ,
            modelProjections( $this ) , $init ?? [] , $key . Char::DOT , numbers : true
        ) ;

        if( $filters === [] )
        {
            return Char::EMPTY ;
        }

        // An element the response leaves out (Field::WHERE) answers nothing either.
        $visible = [] ;

        foreach( array_keys( (array) $value ) as $subKey )
        {
            $visible[] = visibleItems( $key , (string) $subKey , modelProjections( $this ) , $itemRef , $init ?? [] ) ?? Char::EMPTY ;
        }

        $filters = [ ...array_unique( array_filter( $visible ) ) , ...$filters ] ;

        // A document where the list is missing, null or not an array is left out : a bare FOR
        // over it is an AQL error (1563) that fails the whole query.
        // LENGTH( FOR doc_$key IN (IS_ARRAY($docRef.$key) ? $docRef.$key : []) FILTER cond1 && ... RETURN 1 ) > 0
        return greaterThan( length
        ([
            aqlFor    ( [ AQL::DOC_REF => $itemRef , AQL::IN => aqlSafeArray( key( $key , $docRef ) ) ] ) ,
            aqlFilter ( predicates( $filters , Logic::AND ) ) ,
            aqlReturn ( 1 )
        ]) , 0 ) ;
    }
}
