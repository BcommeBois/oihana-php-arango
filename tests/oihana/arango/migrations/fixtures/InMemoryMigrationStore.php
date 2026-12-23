<?php

namespace tests\oihana\arango\migrations\fixtures ;

use ArrayObject ;

use oihana\arango\clients\Database ;
use oihana\arango\migrations\enums\MigrationStatus ;
use oihana\arango\migrations\MigrationAction ;
use oihana\arango\migrations\MigrationStore ;

/**
 * A tracking store that keeps its rows in memory : what one run writes, the next one reads.
 *
 * `applied()` is the one of the library, on purpose : it is what the runs rely on.
 */
readonly class InMemoryMigrationStore extends MigrationStore
{
    /**
     * @param Database                             $database Never called.
     * @param ArrayObject<string, MigrationAction> $rows     The rows, keyed by version.
     */
    public function __construct( Database $database , public ArrayObject $rows = new ArrayObject() )
    {
        parent::__construct( $database ) ;
    }

    public function remove( string $version ) : void
    {
        unset( $this->rows[ $version ] ) ;
    }

    public function reserve( MigrationAction $action ) : bool
    {
        $row = $this->rows[ $action->_key ] ?? null ;

        if ( $row !== null && ( $row->actionStatus ?? null ) !== MigrationStatus::FAILED )
        {
            return false ;
        }

        $this->save( $action ) ;

        return true ;
    }

    public function save( MigrationAction $action ) : void
    {
        $this->rows[ $action->_key ] = clone $action ;
    }

    public function tracked() : array
    {
        return $this->rows->getArrayCopy() ;
    }
}
