<?php

namespace oihana\arango\models\traits\aql;

use ReflectionException;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Logic;
use oihana\arango\enums\Arango;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\enums\Facet;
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
     * @throws RequestValidationException    When the request names an unknown facet, or one whose value cannot be read.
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
        $facets = $init[ Arango::FACETS ] ?? null ;
        if( !is_array( $facets ) || $facets === [] )
        {
            return Char::EMPTY ;
        }

        if( array_is_list( $facets ) )
        {
            throw new RequestValidationException( 'Facets are given by name — {"name":…} —, a list was given.' ) ;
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
            [ $path , $whole ] = facetRead( $key , $facet , $this->fieldFacetAlt( $facet , $value ) ) ;

            if ( !isAuthorized( $facet , $init )
              || !isAttributeAuthorized( $key , $this->fields ?? null , $init )
              || !isReadAuthorized( $path , modelProjections( $this ) , $init , $whole ) )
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
                Facet::IN                   => $this->prepareFacetIn              ( $key , $value , $binds , $facet , $docRef ) ,
                Facet::JOIN                 => $this->prepareFacetJoin            ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::JOIN_AGGREGATE       => $this->prepareFacetJoinAggregate   ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::JOIN_COMPLEX         => $this->prepareFacetJoinComplex     ( $key , $value , $binds , $facet , $docRef , $init ) ,
                Facet::LIST                 => $this->prepareFacetList            ( $key , $value , $binds , $facet , $docRef ) ,
                Facet::LIST_FIELD           => $this->prepareFacetListField       ( $key , $value , $binds , $facet , $docRef ) ,
                Facet::LIST_FIELD_SORTED    => $this->prepareFacetListFieldSorted ( $key , $value , $binds , $facet , $docRef ) ,
                /* Facet::FIELD */ default  => $this->prepareFacetField           ( $key , $value , $binds , $facet , $docRef ) ,
            };

            if( $predicate !== Char::EMPTY )
            {
                $predicates[] = $predicate ;
            }
        }

        return predicates( $predicates , $logicalOperator ) ;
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
