<?php

namespace oihana\arango\helpers ;

use Throwable ;

/**
 * Runs an operation on every item, then throws the first failure.
 *
 * A plain loop stops at the first item that fails, and leaves the following ones untouched. Use this helper when each
 * item must be tried whatever happened to the others — removing a set of authorization rules, for example — and the
 * caller must still know that something failed.
 *
 * Only the first failure is thrown : the operation logs the others itself when they matter.
 *
 * @param iterable<mixed>       $items     The items.
 * @param callable(mixed):mixed $operation The operation, called with each item ; its result is ignored.
 *
 * @return void
 *
 * @throws Throwable The first failure, once every item was tried.
 *
 * @example
 * ```php
 * attemptAll( $keys , fn( string $key ) => $model->delete([ Arango::VALUE => $key ]) ) ;
 * ```
 *
 * @author  Marc Alcaraz
 * @package oihana\arango\helpers
 * @since   1.12.0
 */
function attemptAll( iterable $items , callable $operation ) :void
{
    $failure = null ;

    foreach( $items as $item )
    {
        try
        {
            $operation( $item ) ;
        }
        catch( Throwable $exception )
        {
            $failure ??= $exception ;
        }
    }

    if( $failure !== null )
    {
        throw $failure ;
    }
}
