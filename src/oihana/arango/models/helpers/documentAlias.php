<?php

namespace oihana\arango\models\helpers ;

use oihana\arango\db\enums\AQL;
use oihana\enums\Char;

use function oihana\arango\db\operations\aqlLet;

/**
 * Gives a second name to the document of a query, right after its `FOR`.
 *
 * The loop keeps the name `doc`, which the conditions of the model, the projection and the write read. The name chosen by the call
 * (`Arango::PREFIX`, or `Arango::DOC_REF` for a deletion) is added beside it, so that both can be written in the conditions. The server
 * uses the same indexes with one name or the other.
 *
 * @param string|null $alias The name chosen by the call.
 *
 * @return string The `LET` of the second name, an empty string when there is none to add.
 *
 * @example
 * ```php
 * documentAlias( 'user' ) ; // 'LET user = doc'
 * documentAlias( 'doc'  ) ; // ''
 * documentAlias( null   ) ; // ''
 * ```
 *
 * @package oihana\arango\models\helpers
 * @author  Marc Alcaraz (ekameleon)
 */
function documentAlias( ?string $alias ) :string
{
    return in_array( $alias , [ null , Char::EMPTY , AQL::DOC ] , true ) ? Char::EMPTY : aqlLet( $alias , AQL::DOC ) ;
}
