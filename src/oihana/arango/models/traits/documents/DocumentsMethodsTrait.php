<?php

namespace oihana\arango\models\traits\documents;

use oihana\arango\models\traits\documents\callbacks\OnUpdateRelations;

trait DocumentsMethodsTrait
{
    use DocumentsBoundsTrait   ,
        DocumentsCountTrait    ,
        DocumentsDeleteTrait   ,
        DocumentsExistTrait    ,
        DocumentsFacetCountsTrait ,
        DocumentsGetTrait      ,
        DocumentsInsertTrait   ,
        DocumentsLastTrait     ,
        DocumentsListTrait     ,
        DocumentsReplaceTrait  ,
        DocumentsRepsertTrait  ,
        DocumentsStreamTrait   ,
        DocumentsTruncateTrait ,
        DocumentsUpdateTrait   ,
        DocumentsUpdateManyTrait ,
        DocumentsUpsertTrait   ,
        OnUpdateRelations      ;

    /**
     * Initialize the Documents HTTP methods signals.
     * @return static
     */
    public function initializeDocumentsMethods() :static
    {
        return $this->initializeDeleteSignals   ()
                    ->initializeInsertSignals   ()
                    ->initializeReplaceSignals  ()
                    ->initializeTruncateSignals ()
                    ->initializeUpdateSignals   ()
                    ->initializeUpsertSignals   ()
                    // insert/replace/update/upsert/repsert -> auto update the edges relations
                    ->registerUpdateRelations   () ;
    }
}