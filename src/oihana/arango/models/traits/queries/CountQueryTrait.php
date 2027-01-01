<?php

namespace oihana\arango\models\traits\queries;

use ReflectionException;
use DI\DependencyException;

use DI\NotFoundException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\enums\Arango;
use oihana\arango\models\traits\aql\ActiveTrait;
use oihana\arango\models\traits\aql\BindTrait;
use oihana\arango\models\traits\aql\FacetTrait;
use oihana\arango\models\traits\aql\FilterTrait;
use oihana\arango\models\traits\aql\SearchTrait;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;
use oihana\models\traits\ConditionsTrait;
use oihana\reflect\exceptions\ConstantException;

use function oihana\arango\db\functions\arrays\length;
use function oihana\arango\db\operations\aqlReturn;

/**
 * Provides an ArangoDB query to count the number of documents in a collection.
 *
 * Supports both optimized (the size of the collection) and filtered modes.
 *
 * @author Marc Alcaraz (eKameleon)
 * @since 1.0.0
 * @package oihana\arango\models\traits\queries
 */
trait CountQueryTrait
{
    use ActiveTrait ,
        ConditionsTrait ,
        BindTrait   ,
        FacetTrait  ,
        FilteredScopeTrait ,
        FilterTrait ,
        SearchTrait ;

    /**
     * Build the AQL query used to count documents.
     *
     * The query can be optimized (the size of the collection) or fully filtered depending on `$init`.
     * A model that declares conditions always gets the filtered one : its documents are not the whole collection.
     * Example AQL output:
     * <pre>
     * RETURN LENGTH(
     *   FOR doc IN @@collection
     *     FILTER doc.active == true && ...
     *     RETURN 1
     * )
     * </pre>
     *
     * @param array $init Initialization parameters.
     * @param array $bindVars Reference to bind variables.
     *
     * @return string The compiled AQL query string.
     *
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws DependencyException
     * @throws NotFoundException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function buildCountQuery( array $init = [] , array &$bindVars = [] ) : string
    {
        $optimized = $init[ Arango::OPTIMIZED ] ?? false ;

        // The size of the collection is the count of the model only when the model keeps every document of it.
        if( $optimized === true && $this->conditions === [] )
        {
            return aqlReturn( length( $this->bindCollection( $bindVars ) ) ) ;
        }

        // The FOR + conjunctive FILTER are the list's scope, so count() and
        // list() always agree. Shared by every list-family query.
        [ $for , $filter ] = $this->buildFilteredScope( $init , $bindVars ) ;

        // Full count with filtering layers
        return aqlReturn( length( [ $for , $filter , aqlReturn( 1 ) ] ) ) ;
    }
}