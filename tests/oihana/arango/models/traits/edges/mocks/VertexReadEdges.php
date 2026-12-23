<?php

namespace tests\oihana\arango\models\traits\edges\mocks;

use DI\Container;

use oihana\arango\db\ArangoDB;
use oihana\arango\models\Edges;

/**
 * An edges model whose reads run for real down to the façade : only the server is replaced ({@see VertexReadFacade}).
 *
 * Where {@see MockEdges} replaces the read itself — enough to look at a query — this one lets the schema, the hydration
 * mode and the alters apply, which is what a vertex read through an edge is about.
 *
 * @package tests\oihana\arango\models\traits\edges\mocks
 * @author  Marc Alcaraz
 */
class VertexReadEdges extends Edges
{
    public function __construct( ArangoDB $arangodb )
    {
        $this->arangodb   = $arangodb ;
        $this->collection = 'follows' ;
        $this->container  = new Container() ;
        $this->debug      = false ;
        $this->mock       = false ;
        $this->queryId    = 'q' ;
    }
}
