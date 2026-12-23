<?php

namespace oihana\arango\models\enums;

use oihana\reflect\traits\ConstantsTrait;

/**
 * What the projections of a model say of a stored path, for one request.
 *
 * @see \oihana\arango\models\helpers\permissions\readAccess()
 *
 * @package oihana\arango\models\enums
 * @since   1.12.0
 * @author  Marc Alcaraz
 */
class ReadAccess
{
    use ConstantsTrait ;

    /**
     * The path is only served inside a wrapper (`Filter::WRAP`) the caller may not read.
     */
    public const string HELD = 'held' ;

    /**
     * No projection reads the path : there is nothing to inherit.
     */
    public const string NONE = 'none' ;

    /**
     * A projection of the path, of one of its parents or of one of its parts is locked for the caller.
     */
    public const string REFUSED = 'refused' ;

    /**
     * The caller reads the path in the answers.
     */
    public const string SERVED = 'served' ;
}
