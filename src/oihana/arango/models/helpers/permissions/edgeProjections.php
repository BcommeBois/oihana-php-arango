<?php

namespace oihana\arango\models\helpers\permissions;

use oihana\arango\db\enums\Traversal;
use oihana\arango\models\Edges;

/**
 * Gives the projections of the documents a traversal reaches : they carry the locks of what is read on them.
 *
 * `INBOUND` reaches the `from` end of the edges, `OUTBOUND` the `to` end. Any other direction may reach both, and a
 * lock of either one counts.
 *
 * @param Edges  $edges     The edges model.
 * @param string $direction The direction of the traversal ({@see Traversal}).
 *
 * @return array<int,array<array-key,mixed>>
 *
 * @example
 * ```php
 * use function oihana\arango\models\helpers\permissions\edgeProjections;
 *
 * // new Edges( $container , [ AQL::COLLECTION => 'leads' , AQL::FROM => $staff , AQL::TO => $teams ] )
 * edgeProjections( $leads , Traversal::INBOUND ) ; // the projections of $staff
 * ```
 *
 * @package oihana\arango\models\helpers\permissions
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
function edgeProjections( Edges $edges , string $direction ) :array
{
    return match( $direction )
    {
        Traversal::INBOUND  => modelProjections( $edges->from ) ,
        Traversal::OUTBOUND => modelProjections( $edges->to   ) ,
        default             => [ ...modelProjections( $edges->from ) , ...modelProjections( $edges->to ) ] ,
    } ;
}
