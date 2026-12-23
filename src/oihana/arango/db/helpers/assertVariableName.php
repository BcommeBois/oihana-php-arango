<?php

namespace oihana\arango\db\helpers;

use oihana\arango\exceptions\RequestValidationException;
use oihana\exceptions\ValidationException;

/**
 * Asserts that a string is a safe AQL **variable** name, throwing when it is not.
 *
 * The variable counterpart of {@see assertAttributeName()}, and not
 * interchangeable with it: an attribute name may be a path (`address.city`),
 * a variable name may not — `LET address.city = …` is a syntax error. Use this
 * one before interpolating an identifier into a `LET`, a `COLLECT` or a `WINDOW`.
 *
 * Like its counterpart, it blames who wrote the name: a declared one refuses with a
 * plain {@see ValidationException}, answered with a `500`; one coming from the wire
 * (the names of `?group=`) passes `$fromRequest`, answered with a `400`.
 *
 * @param mixed $value       The variable name to validate.
 * @param bool  $fromRequest Whether the name was supplied by the request rather than declared in code.
 *
 * @return void
 *
 * @throws ValidationException When `$value` is not a well-formed variable name — a
 *                             {@see RequestValidationException} (`400`) when it came from a request.
 *
 * @example
 * ```php
 * use function oihana\arango\db\helpers\assertVariableName;
 *
 * assertVariableName( 'authorRef'    ) ; // ok
 * assertVariableName( 'address.city' ) ; // throws
 * ```
 *
 * @package oihana\arango\db\helpers
 * @since   1.7.0
 * @author  Marc Alcaraz
 */
function assertVariableName( mixed $value , bool $fromRequest = false ): void
{
    if ( !isVariableName( $value ) )
    {
        $message = sprintf
        (
            'Invalid AQL variable name: "%s". Expected a single identifier — a letter or underscore, then letters, digits or underscores.' ,
            is_string( $value ) ? $value : get_debug_type( $value ) ,
        ) ;

        throw $fromRequest ? new RequestValidationException( $message ) : new ValidationException( $message ) ;
    }
}
