<?php

namespace tests\oihana\arango\auth\mocks;

use RuntimeException;

use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;

/**
 * A live {@see Documents} model whose deletions fail on demand, as they do when the server stops answering.
 *
 * @package tests\oihana\arango\auth\mocks
 * @author  Marc Alcaraz
 */
class UnstableDocuments extends Documents
{
    /**
     * The `_key` of the documents whose deletion fails ; `null` lets every deletion through.
     *
     * @var array<string>|null
     */
    public ?array $undeletable = null ;

    /**
     * @inheritDoc
     */
    public function delete( array $init = [] ) :null|array|object
    {
        foreach( (array) ( $init[ Arango::VALUE ] ?? [] ) as $key )
        {
            if( in_array( (string) $key , $this->undeletable ?? [] , true ) )
            {
                throw new RuntimeException( 'connection lost' ) ;
            }
        }

        return parent::delete( $init ) ;
    }
}
