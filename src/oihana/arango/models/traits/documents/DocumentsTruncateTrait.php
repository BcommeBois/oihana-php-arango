<?php

namespace oihana\arango\models\traits\documents;

use Throwable;

use oihana\arango\db\enums\AQL;
use oihana\arango\models\traits\ArangoTrait;

use oihana\models\notices\AfterTruncate;
use oihana\models\notices\BeforeTruncate;
use oihana\models\traits\signals\HasTruncateSignals;

trait DocumentsTruncateTrait
{
    use ArangoTrait        ,
        HasTruncateSignals ;

    /**
     * Truncates the collection.
     * Warning: the method removes all documents.
     *
     * Emits `beforeTruncate`, then `afterTruncate` when the collection was emptied. Both are emitted at once, even
     * inside a transaction : a cache dropped before the commit can be filled again with the previous documents, and
     * has to be dropped once more after it.
     *
     * @param array{ collection?:null|string } $init
     *
     * @return bool `false` when the collection was not emptied.
     *
     * @throws Throwable Whatever a listener throws.
     */
    public function truncate( array $init = [] ) :bool
    {
        $this->beforeTruncate?->emit( new BeforeTruncate
        (
            target  : $this ,
            context : $init
        )) ;

        $truncated = $this->collectionTruncate( $init[ AQL::COLLECTION ] ?? $this->collection ) ;

        if ( $truncated )
        {
            $this->afterTruncate?->emit( new AfterTruncate
            (
                target  : $this ,
                context : $init
            )) ;
        }

        return $truncated ;
    }
}