<?php

namespace oihana\arango\models\helpers\declarations;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\arango\models\enums\Search;
use oihana\enums\Param;

/**
 * Returns the keys a model reads in the options it is built with : {@see Edges} reads three more than {@see Documents}.
 *
 * A key read by a new `initialize…()` of the constructor is added here.
 *
 * @param Documents $model The model.
 *
 * @return array<int, string> The keys.
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\declarations\modelKeys;
 *
 * in_array( AQL::FILTERS , modelKeys( $users ) ) ; // true
 * in_array( AQL::FILTER  , modelKeys( $users ) ) ; // false : the option of a call
 * ```
 *
 * @package oihana\arango\models\helpers\declarations
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function modelKeys( Documents $model ) :array
{
    return
    [
        Arango::ACTIVABLE ,
        AQL::AGGREGATABLE ,
        AQL::AGGREGATABLE_POLICY ,
        Arango::ALTER_KEY ,
        AQL::ALTERS ,
        AQL::ARRAYS ,
        AQL::BINDS ,
        AQL::BOUNDS ,
        AQL::COLLECTION ,
        AQL::CONDITIONS ,
        AQL::DATABASE ,
        AQL::EDGES ,
        AQL::FACETS ,
        AQL::FIELDS ,
        AQL::FILTERS ,
        AQL::FORCE_INDEX_HINT ,
        AQL::GROUPABLE ,
        AQL::HYDRATION ,
        AQL::INDEX_HINT ,
        AQL::INDEXES ,
        AQL::JOINS ,
        AQL::LAZY ,
        AQL::MOCK ,
        AQL::OPTIONS ,
        AQL::QUERY_ID ,
        AQL::RAW_SKINS ,
        AQL::SCHEMA ,
        AQL::SEARCHABLE ,
        AQL::SKIN_FIELDS ,
        AQL::SORT_DEFAULT ,
        AQL::SORT_TIEBREAK ,
        AQL::SORTABLE ,
        AQL::TYPE ,
        AQL::VIEW ,
        Arango::DEBUG ,
        Arango::DEFAULT_LANG ,
        Arango::INVALIDATES ,
        Arango::LOGGER ,
        Param::CONFIG ,
        Search::ACCENT ,
        Search::ACROSS ,
        Search::OPERATOR ,
        Search::SEPARATORS ,
        ...( $model instanceof Edges ? [ AQL::FROM , AQL::PURGE , AQL::TO ] : [] ) ,
    ] ;
}
