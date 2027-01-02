<?php

namespace oihana\arango\models\traits\aql;

use ReflectionException;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Logic;
use oihana\arango\enums\Arango;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\enums\Facet;
use oihana\arango\models\enums\filters\FilterArrayComparator;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\arango\models\traits\aql\facets\HasFacetArrayComplex;
use oihana\arango\models\traits\aql\facets\HasFacetEdge;
use oihana\arango\models\traits\aql\facets\HasFacetEdgeAggregate;
use oihana\arango\models\traits\aql\facets\HasFacetEdgeComplex;
use oihana\arango\models\traits\aql\facets\HasFacetField;
use oihana\arango\models\traits\aql\facets\HasFacetIn;
use oihana\arango\models\traits\aql\facets\HasFacetJoin;
use oihana\arango\models\traits\aql\facets\HasFacetJoinAggregate;
use oihana\arango\models\traits\aql\facets\HasFacetJoinComplex;
use oihana\arango\models\traits\aql\facets\HasFacetList;
use oihana\arango\models\traits\aql\facets\HasFacetListField;
use oihana\enums\Boolean;
use oihana\enums\Char;
use oihana\enums\Order;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;
use oihana\reflect\exceptions\ConstantException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use function oihana\arango\db\helpers\requestAlt;
use function oihana\arango\models\helpers\facets\facetExpression;
use function oihana\arango\models\helpers\facets\facetRead;
use function oihana\arango\models\helpers\facets\unknownFacet;
use function oihana\arango\models\helpers\isAttributeAuthorized;
use function oihana\arango\models\helpers\isAuthorized;
use function oihana\arango\models\helpers\permissions\isReadAuthorized;
use function oihana\arango\models\helpers\permissions\modelProjections;
use function oihana\arango\models\helpers\permissions\visibleKey;
use function oihana\core\date\formatDates;
use function oihana\core\strings\predicates;

/**
 * This trait defines all facet helpers in the Model class.
 */
trait FacetTrait
{
    use HasFacetArrayComplex  ,
        HasFacetEdge          ,
        HasFacetEdgeAggregate ,
        HasFacetEdgeComplex   ,
        HasFacetField         ,
        HasFacetIn            ,
        HasFacetJoin          ,
        HasFacetJoinAggregate ,
        HasFacetJoinComplex   ,
        HasFacetList          ,
        HasFacetListField     ;

    /**
     * The facet settings.
     */
    public ?array $facets = [] ;

    /**
     * The 'facets' parameter constant.
     */
    public const string FACETS = 'facets' ;

    /**
     * Initialize the 'facets' property.
     *
     * @param array $init
     *
     * @return static
     */
    public function initializeFacets( array $init = [] ):static
    {
        $this->facets = $init[ self::FACETS ] ?? $this->facets ;
        return $this ;
    }

    /**
     * Tells whether the facets asked for rank the documents, see {@see prepareFacetRank()}.
     *
     * @param array $init The init of the request : `Arango::FACETS`, and the authorizer.
     *
     * @return bool
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws UnsupportedOperationException
     * @throws ValidationException When the facets are not given by name, or the value of one cannot be read.
     */
    public function hasFacetRank( array $init = [] ) :bool
    {
        return $this->rankedFacets( $init ) !== [] ;
    }

    /**
     * Writes the order the {@see Facet::LIST_FIELD_SORTED} facets ask for : the documents that hold the first value asked
     * for come first, then those that hold the second one.
     *
     * {@see \oihana\arango\models\traits\aql\SortTrait::prepareSort()} puts it before the default sort. It is never part of the
     * `FILTER` : a `SORT` written there takes in every condition that follows.
     *
     * @param array      $init   The init of the request : `Arango::FACETS`, and the authorizer.
     * @param array|null $binds  The bind variables, populated by reference.
     * @param string     $docRef The document reference the facets are read from.
     *
     * @return array<int,string> One criterion per facet, in the order of the request.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws UnsupportedOperationException
     * @throws ValidationException When the facets are not given by name, or the value of one cannot be read.
     */
    protected function prepareFacetRank( array $init , ?array &$binds = null , string $docRef = AQL::DOC ) :array
    {
        $binds ??= [] ;
        $orders  = [] ;
        foreach( $this->rankedFacets( $init ) as $key => [ $facet , $alt , $values ] )
        {
            $orders[] = $this->facetInRank( (string) $key , $values , $alt , $binds , $facet , $docRef , $init ) . Char::SPACE . Order::ASC ;
        }
        return $orders ;
    }

    /**
     * Prepare the query with AQL facets definitions.
     *
     * A facet the request misspells is refused : dropped, it would answer the whole list as if it were the restricted
     * one. An empty facet chooses nothing, and adds no condition. A facet on a hidden field answers nothing.
     *
     * @param array|null $init            The init of the request : `Arango::FACETS`, and the authorizer.
     * @param ?array     $binds           The bind variables, populated by reference.
     * @param string     $docRef          The document reference the facets are read from.
     * @param string     $logicalOperator The operator that joins the facets.
     *
     * @return ?string The combined condition, or an empty value when nothing is chosen.
     *
     * @throws RequestValidationException    When the facets are not given by name, or the request names an unknown facet, or one
     *                                       whose value cannot be read.
     * @throws BindException                 When the declared name of a facet cannot be bound.
     * @throws ConstantException             When a declared traversal direction is unknown.
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException When a declared `Facet::ALT` names an unknown function.
     * @throws ValidationException           When the declaration of a facet cannot be read.
     */
    protected function prepareFacets
    (
        ?array $init ,
        ?array &$binds          = null ,
        string $docRef          = AQL::DOC ,
        string $logicalOperator = Logic::AND
    )
    :?string
    {
        $facets = $this->requestedFacets( $init ) ;
        if( $facets === [] )
        {
            return Char::EMPTY ;
        }

        $binds    ??= [] ;
        $predicates = [] ;
        foreach( $facets as $key => $value )
        {
            $key   = (string) $key ;
            $facet = $this->facets[ $key ] ?? null ;
            if( $facet === null )
            {
                throw unknownFacet( $key ) ;
            }

            facetExpression( $key , $facet ) ; // a computed facet that cannot be read is refused, whatever its type

            // Permission gate: a facet on a field hidden from the projection
            // (Field::REQUIRES of the attribute it reads, of its homonym, or declared
            // on the facet) is NEUTRALISED to `false` — a hidden field is not filterable
            // through a facet (no facet oracle). Never dropped: dropping an ANDed facet
            // would loosen the result, itself a leak.
            if ( !$this->isFacetAuthorized( $key , $facet , $value , $init ) )
            {
                $predicates[] = Boolean::FALSE ;
                continue ;
            }

            $predicate = match ( $facet[ Facet::TYPE ] ?? null )
            {
                Facet::ARRAY_COMPLEX        => $this->prepareFacetArrayComplex    ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::EDGE                 => $this->prepareFacetEdge            ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::EDGE_AGGREGATE       => $this->prepareFacetEdgeAggregate   ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::EDGE_COMPLEX         => $this->prepareFacetEdgeComplex     ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::IN                   => $this->prepareFacetIn              ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::JOIN                 => $this->prepareFacetJoin            ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::JOIN_AGGREGATE       => $this->prepareFacetJoinAggregate   ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::JOIN_COMPLEX         => $this->prepareFacetJoinComplex     ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::LIST                 => $this->prepareFacetList            ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::LIST_FIELD           => $this->prepareFacetListField       ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::LIST_FIELD_SORTED    => $this->prepareFacetListFieldSorted ( $key , $value , $binds , $facet , $docRef , $init ) ,
                /* Facet::FIELD */ default  => $this->prepareFacetField           ( $key , $value , $binds , $facet , $docRef , $init ) ,
            };

            if( $predicate !== Char::EMPTY )
            {
                $predicates[] = $predicate ;
            }
        }

        return predicates( $predicates , $logicalOperator ) ;
    }

    /**
     * Tells whether the caller may read what a facet reads.
     *
     * @param string $key   The name of the facet.
     * @param array  $facet The declaration of the facet.
     * @param mixed  $value The value asked for.
     * @param array  $init  The init of the request, which carries the authorizer.
     *
     * @return bool
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    private function isFacetAuthorized( string $key , array $facet , mixed $value , array $init ) :bool
    {
        [ $path , $whole ] = facetRead( $key , $facet , $this->fieldFacetAlt( $facet , $value ) ) ;

        return isAuthorized( $facet , $init )
            && isAttributeAuthorized( $key , $this->fields ?? null , $init )
            && isReadAuthorized( $path , modelProjections( $this ) , $init , $whole )
            && $this->isFacetValueVisible( $key , $facet , $path , $whole , $init ) ;
    }

    /**
     * Tells whether the value a facet compares can leave out the list elements the response does not show (`Field::WHERE`).
     *
     * A facet on a related document checks the value on its own model, and a computed facet reads what its function writes.
     *
     * @param string $key   The name of the facet.
     * @param array  $facet The declaration of the facet.
     * @param string $path  The path the facet reads.
     * @param bool   $whole Whether the value is read, or only its length.
     * @param array  $init  The init of the request, which carries the authorizer.
     *
     * @return bool
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function isFacetValueVisible( string $key , array $facet , string $path , bool $whole , array $init ) :bool
    {
        $types = [ Facet::FIELD , Facet::IN , Facet::LIST , Facet::LIST_FIELD , Facet::LIST_FIELD_SORTED ] ;

        if( isset( $facet[ Facet::EXPRESSION ] ) || !in_array( $facet[ Facet::TYPE ] ?? Facet::FIELD , $types , true ) )
        {
            return true ;
        }

        $property = (string) ( $facet[ Facet::PROPERTY ] ?? $key ) ;

        return visibleKey( $property , Char::EMPTY , modelProjections( $this ) , $init , substr( $path , strlen( $property ) + 1 ) , whole : $whole ) !== null ;
    }

    /**
     * The facets asked for that rank the documents, with their `alt` chain and their values.
     *
     * Only `any.in` with two values or more has an order to give : with the other operators, or with a single value, every
     * document found has the same rank. A facet on a hidden field ranks nothing.
     *
     * @param array $init The init of the request.
     *
     * @return array<array-key,array{0:array,1:mixed,2:array<int,mixed>}>
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function rankedFacets( array $init ) :array
    {
        $ranked = [] ;

        foreach( $this->requestedFacets( $init ) as $key => $value )
        {
            $facet = $this->facets[ $key ] ?? null ;
            if( !is_array( $facet ) || ( $facet[ Facet::TYPE ] ?? null ) !== Facet::LIST_FIELD_SORTED )
            {
                continue ;
            }

            [ $op , $alt , $values ] = $this->readFacetIn( (string) $key , $value , $facet ) ;

            if( $op === FilterArrayComparator::ANY_IN && count( $values ) > 1 && $this->isFacetAuthorized( (string) $key , $facet , $value , $init ) )
            {
                $ranked[ $key ] = [ $facet , $alt , $values ] ;
            }
        }

        return $ranked ;
    }

    /**
     * Reads the facets of a request, each one by its name.
     *
     * Nothing, or an empty array, chooses nothing. Anything else is refused, a JSON text or an object included : dropped, it
     * would answer the whole list as if it were the restricted one.
     *
     * @param array|null $init The init of the request : `Arango::FACETS`.
     *
     * @return array<array-key,mixed> The facets asked for, empty when nothing is chosen.
     *
     * @throws RequestValidationException When the facets are not an array, or are a list.
     */
    private function requestedFacets( ?array $init ) :array
    {
        $facets = formatDates( $init[ Arango::FACETS ] ?? null ) ?? [] ;

        if( !is_array( $facets ) )
        {
            throw new RequestValidationException( sprintf( 'Facets are given by name — {"name":…} —, %s given.' , get_debug_type( $facets ) ) ) ;
        }

        if( $facets !== [] && array_is_list( $facets ) )
        {
            throw new RequestValidationException( 'Facets are given by name — {"name":…} —, a list was given.' ) ;
        }

        return $facets ;
    }

    /**
     * The `alt` chain a `Facet::FIELD` applies to its attribute : the one of the request when it carries one, else the
     * declared one. The other facets apply theirs to each element, and read the attribute whole.
     *
     * @param array $facet The declaration of the facet.
     * @param mixed $value The value asked for.
     *
     * @return mixed
     */
    private function fieldFacetAlt( array $facet , mixed $value ) :mixed
    {
        return match( true )
        {
            ( $facet[ Facet::TYPE ] ?? Facet::FIELD ) !== Facet::FIELD          => null ,
            is_array( $value ) && array_key_exists( FilterParam::ALT , $value ) => requestAlt( $value[ FilterParam::ALT ] ) ,
            default                                                             => $facet[ Facet::ALT ] ?? null ,
        } ;
    }
}
