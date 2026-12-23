<?php

namespace oihana\arango\models\traits\documents;

use ReflectionException;

use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\arango\models\traits\ArangoTrait;
use oihana\arango\models\traits\queries\LastQueryTrait;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;
use oihana\models\traits\BindsTrait;
use oihana\reflect\exceptions\ConstantException;

/**
 * Provides a method to fetch the last document from an ArangoDB collection.
 *
 * @author Marc Alcaraz (eKameleon)
 * @since 1.0.0
 * @package oihana\arango\models\traits\queries
 */
trait DocumentsLastTrait
{
    use ArangoTrait    ,
        BindsTrait     ,
        LastQueryTrait ;

    /**
     * Returns the last document in the Documents collection.
     *
     * By default, the method search the last 'modified' document. It is the last of the documents
     * {@see DocumentsListTrait::list()} reads for the same init.
     *
     * @param array $init An associative array of optional settings to define the query:
     * <ul>
     * <li>**`active`** (`?bool`, optional) : Keeps the active, or the inactive, documents of an activable model.</li>
     * <li>**`binds`** (`array`, optional) : Custom bind variables.</li>
     * <li>**`conditions`** (`array<string>`, optional) : Additional AQL filter conditions.</li>
     * <li>**`cursorOptions`** (`array`, optional) : The cursor options sent to the server, see {@see Arango::CURSOR_OPTIONS}.</li>
     * <li>**`facets`**, **`filter`**, **`search`** (optional) : Narrow the documents, as in a list.</li>
     * <li>**`profile`** (`bool|int`, optional) : Runs the query profiled, see {@see Arango::PROFILE}.</li>
     * <li>**`property`** (`string`, optional) : The property used for sorting (default: `Schema::MODIFIED`).</li>
     * <li>**`fields`** (`array<string>`, optional) : Fields to return (handled by `returnFields()`).</li>
     * </ul>
     *
     * @return mixed The last document, or null when none matches.
     *
     * @throws ArangoException If there's an issue with the ArangoDB query execution.
     * @throws BindException If there's an error binding parameters to the AQL query.
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException If a reflection error occurs (e.g., during internal AQL building).
     * @throws UnsupportedOperationException
     * @throws ValidationException If the cursor options are refused.
     */
    public function last( array $init = [] ) :mixed
    {
        $bindVars = $this->prepareBindVars( $init ) ;
        $query    = $this->buildLastQuery( $init , $bindVars ) ;
        return $this->getFirstResult( $query , $bindVars , $this->cursorOptions( $init ) , context: $init ) ;
    }
}