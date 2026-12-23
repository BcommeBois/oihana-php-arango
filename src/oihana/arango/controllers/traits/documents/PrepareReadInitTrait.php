<?php

namespace oihana\arango\controllers\traits\documents;

use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\arango\controllers\enums\ModelOperation;
use oihana\arango\enums\Arango;
use oihana\controllers\traits\PrepareParamTrait;
use oihana\exceptions\http\Error400;

/**
 * Builds what the read handlers of a controller hand to the model.
 *
 * `count()`, `get()`, `last()` and `list()` take the same things from the route, the server and the
 * request : they are written here once, so that an option added for one read reaches the others.
 * Each handler only adds what belongs to it alone — a page, a sort, an identifier.
 *
 * @package oihana\arango\controllers\traits\documents
 * @author  Marc Alcaraz
 * @since   1.12.0
 */
trait PrepareReadInitTrait
{
    use PrepareParamTrait ;

    /**
     * The options every read takes.
     *
     * @param string              $operation The model call it serves, see {@see ModelOperation}.
     * @param Request|null        $request   The current PSR-7 request.
     * @param array               $args      The route placeholders.
     * @param array               $init      The init of the handler : what the server decides.
     * @param array|null          $params    The parameters the response echoes, populated by reference.
     *
     * @return array The init of the model.
     */
    protected function prepareReadInit( string $operation , ?Request $request , array $args , array $init , ?array &$params ) :array
    {
        return
        [
            Arango::ACTIVE       => $this->prepareActive( $request , $init ) ,
            Arango::ARGS         => $args ,
            Arango::BINDS        => $init[ Arango::BINDS      ] ?? [] ,
            Arango::CONDITIONS   => $init[ Arango::CONDITIONS ] ?? [] ,
            // The site-wide fallback locale of the multilingual criteria. A default,
            // not an instruction : a model declaring its own outranks it.
            Arango::DEFAULT_LANG => $this->defaultLang ,
            Arango::LANG         => $this->prepareLang( $request , $init , $params ) ,
            Arango::OPERATION    => $operation ,
        ] ;
    }

    /**
     * The options of a read over several documents : the ones of every read, and what the request
     * narrows them with. The list, its count and its last document speak of the same documents.
     *
     * @param string              $operation The model call it serves, see {@see ModelOperation}.
     * @param Request|null        $request   The current PSR-7 request.
     * @param array               $args      The route placeholders.
     * @param array               $init      The init of the handler : what the server decides.
     * @param array|null          $params    The parameters the response echoes, populated by reference.
     *
     * @return array The init of the model.
     *
     * @throws Error400 If the facets or the filter of the request cannot be read.
     */
    protected function prepareScopeInit( string $operation , ?Request $request , array $args , array $init , ?array &$params ) :array
    {
        // Each step writes to $params, and the language is echoed only next to another parameter :
        // it comes after the facets and the filter, and before the search.
        return
        [
            Arango::FACETS => $this->prepareFacets( $request , $init , $params ) ,
            Arango::FILTER => $this->prepareFilter( $request , $init , $params ) ,
            ...$this->prepareReadInit( $operation , $request , $args , $init , $params ) ,
            Arango::SEARCH => $this->prepareSearch( $request , $init , $params ) ,
        ] ;
    }
}
