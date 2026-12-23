<?php

namespace oihana\arango\db\results;

/**
 * The edges of a collection that lead to a document that is gone — what
 * {@see \oihana\arango\models\traits\edges\EdgesCountTrait::countBrokenEdges()} counts.
 *
 * An edge that has lost both ends is counted once in `$broken`, and once in `$from` and in `$to`.
 *
 * @package oihana\arango\db\results
 * @author  Marc Alcaraz (ekameleon)
 * @since   1.12.0
 */
readonly class BrokenEdges
{
    /**
     * @param int $broken The edges that have lost at least one end.
     * @param int $from   The edges whose `_from` document is gone.
     * @param int $to     The edges whose `_to` document is gone.
     * @param int $total  Every edge of the collection.
     */
    public function __construct
    (
        public int $broken = 0 ,
        public int $from   = 0 ,
        public int $to     = 0 ,
        public int $total  = 0 ,
    )
    {
    }

    /**
     * The name of the count of the edges that have lost at least one end.
     */
    public const string BROKEN = 'broken' ;

    /**
     * The name of the count of the edges whose `_from` document is gone.
     */
    public const string FROM = 'from' ;

    /**
     * The name of the count of the edges whose `_to` document is gone.
     */
    public const string TO = 'to' ;

    /**
     * The name of the count of every edge.
     */
    public const string TOTAL = 'total' ;
}
