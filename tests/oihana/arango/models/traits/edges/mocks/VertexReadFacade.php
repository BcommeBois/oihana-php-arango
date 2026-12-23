<?php

namespace tests\oihana\arango\models\traits\edges\mocks;

use Closure;

use oihana\arango\db\ArangoDB;
use oihana\arango\db\enums\Hydration;

use org\schema\helpers\SchemaResolver;

/**
 * An {@see ArangoDB} façade that answers the same rows to every query, and hydrates them for real.
 *
 * @package tests\oihana\arango\models\traits\edges\mocks
 * @author  Marc Alcaraz
 */
class VertexReadFacade extends ArangoDB
{
    /**
     * @param array<int,array<string,mixed>> $rows The rows every query answers.
     */
    public function __construct( public array $rows ) {}

    public function execute() :static
    {
        return $this ;
    }

    public function getFoundRows() :int
    {
        return count( $this->rows ) ;
    }

    public function getResult( null|SchemaResolver|Closure|string $schema = null , string $hydration = Hydration::CONSTRUCTOR ) :?array
    {
        return array_map( fn( array $row ) :mixed => $this->hydrateDocument( $row , $schema , $hydration ) , $this->rows ) ;
    }

    public function prepare( array $data = [] ) :static
    {
        return $this ;
    }
}
