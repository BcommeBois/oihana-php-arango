<?php

namespace oihana\arango\helpers ;

use Throwable;

/**
 * Tells where an error comes from : its class and its place, then every call that led to it.
 *
 * Unlike `Throwable::getTrace()`, it leaves the arguments of the calls out : they hold the searched texts, the identifiers
 * and the documents of a request, which a log must not keep.
 *
 * @param Throwable $error The error to locate.
 *
 * @return array<int, array<string, int|string>> The place of the error, then its calls, the closest first.
 *
 * @example
 * ```php
 * use function oihana\arango\helpers\exceptionPath;
 *
 * exceptionPath( $error ) ;
 * // [
 * //     [ 'class' => 'RuntimeException' , 'file' => '/app/src/Books.php' , 'line' => 42 ] ,
 * //     [ 'file' => '/app/src/Shelf.php' , 'line' => 12 , 'function' => 'find' , 'class' => 'app\Books' , 'type' => '->' ] ,
 * // ]
 * ```
 *
 * @author  Marc Alcaraz
 * @since   1.12.0
 * @package oihana\arango\helpers
 */
function exceptionPath( Throwable $error ) :array
{
    return
    [
        [ 'class' => $error::class , 'file' => $error->getFile() , 'line' => $error->getLine() ] ,
        ...array_map( static fn( array $call ) :array => array_diff_key( $call , [ 'args' => true ] ) , $error->getTrace() ) ,
    ] ;
}
