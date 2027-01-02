<?php

namespace oihana\arango\controllers\traits\documents;

use Exception;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use oihana\arango\controllers\traits\PrepareBoundsTrait;
use oihana\arango\controllers\traits\PrepareFacetCountsLimitTrait;
use oihana\arango\controllers\traits\PrepareFacetCountsTrait;
use oihana\arango\controllers\traits\PrepareFacetsOnlyTrait;
use oihana\arango\controllers\traits\PrepareGroupTrait;
use oihana\arango\controllers\traits\PrepareMetaOnlyTrait;
use oihana\arango\controllers\traits\PrepareNearTrait;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\arango\controllers\enums\ModelOperation;
use oihana\controllers\traits\BenchTrait;
use oihana\controllers\traits\CheckOwnerArgumentsTrait;
use oihana\controllers\traits\OutputDocumentsTrait;
use oihana\controllers\traits\StatusTrait;
use oihana\enums\http\HttpMethod;
use oihana\enums\http\HttpStatusCode;
use oihana\enums\Output;
use oihana\models\traits\ModelTrait;

use function oihana\arango\helpers\exceptionPath;
use function oihana\controllers\helpers\getQueryParamString;

trait DocumentsControllerListTrait
{
    use BenchTrait ,
        CheckOwnerArgumentsTrait ,
        ModelTrait ,
        OutputDocumentsTrait ,
        PrepareBoundsTrait ,
        PrepareFacetCountsLimitTrait ,
        PrepareFacetCountsTrait ,
        PrepareFacetsOnlyTrait ,
        PrepareGroupTrait ,
        PrepareMetaOnlyTrait ,
        PrepareNearTrait ,
        PrepareReadInitTrait ,
        StatusTrait;

    /**
     * List a set of elements with the model.
     *
     * Ex: ../element?search=film
     * Ex: ../element?near={"key":"geo","latitude":48.85,"longitude":2.35}
     * Ex: ../element?facets={"location":12}
     * Ex: ../element?facets={"type":"-event,visual/exhibition","eventStatus":"-scheduled"}
     *
     * @param ?Request $request
     * @param ?Response $response
     * @param array $args The route arguments
     * @param array $init ex: [ 'limit' => 0 ]
     *
     * @return mixed
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     */
    public function list( ?Request $request = null, ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        try
        {
            $this->checkOwnerArguments( $args ) ;

            $params    = $init[ Arango::PARAMS ] ?? [] ;
            $limit     = $this->prepareLimit( $request , $init , $params )  ;
            $timestamp = $this->startBench( $request , $init , $params ) ;

            // Read first, as the limit : the language is echoed only next to another parameter.
            $group = $this->prepareGroup( $request , $init , $params ) ;

            $modelInit =
            [
                // One announcement for the whole listing: the count, the facet counts
                // and the bounds below run under this same init, by design.
                ...$this->prepareScopeInit( ModelOperation::LIST , $request , $args , $init , $params ) ,
                Arango::GROUP  => $group ,
                Arango::LIMIT  => $limit ,
                Arango::OFFSET => $this->prepareOffset( $request , $init , $params ) ,
                Arango::SKIN   => $this->prepareSkin  ( $request , $init , $params , HttpMethod::list ) ,
                Arango::SORT   => $this->prepareSort  ( $request , $init , $params ) ,
                Arango::NEAR   => $this->prepareNear  ( $request , $init , $params ) ,
            ] ;

            $isDocuments = $this->model instanceof Documents && !$this->model->mock ;

            // Without a `?sort=`, the sort above is a default of the server : a point comes before it, and so does
            // the order a facet asks for. It stays the order of the list when the model cannot use the point.
            if( getQueryParamString( $request , Arango::SORT ) === null
             && ( $modelInit[ Arango::NEAR ] !== null || ( $isDocuments && $this->model->hasFacetRank( $modelInit ) ) ) )
            {
                $modelInit[ AQL::SORT_DEFAULT ] = $modelInit[ Arango::SORT ] ;
                $modelInit[ Arango::SORT      ] = null ;
            }

            // metaOnly = "the sidebar, not the documents". `?facetsOnly=` stays a
            // deprecated truthy alias.
            $metaOnly    = $this->prepareMetaOnly   ( $request , $init , $params )
                        || $this->prepareFacetsOnly ( $request , $init , $params ) ;
            $facetCounts = $this->prepareFacetCounts     ( $request , $init , $params ) ;
            $facetLimit  = $this->prepareFacetCountsLimit( $request , $init , $params ) ;
            $bounds      = $this->prepareBounds     ( $request , $init , $params ) ;

            // Inject the request-scoped authorizer BEFORE the meta-only branch:
            // meta-only still issues model calls (count/facetCounts/bounds), so
            // the permission gates must receive Arango::AUTHORIZER on every path.
            // Left in the `else` only, it never reached the meta-only queries and
            // every Field::REQUIRES / Facet::REQUIRES gate fell open. beforeModelCall
            // is idempotent (an authorizer already in $modelInit is kept).
            $this->beforeModelCall( $request , $modelInit ) ;

            if( $metaOnly )
            {
                // Meta-only mode: the document-fetch query is skipped. The list returns an empty result
                // set while `total` (exact, same filters, via count()) and the requested facet counts / bounds are still computed.
                $documents = [] ;
                $total     = $isDocuments ? $this->model->count( $modelInit ) : 0 ;
            }
            else
            {
                $documents = $this->model->list( $modelInit ) ;

                // The full count belongs to the LAST query the model ran: it is read
                // here, before the hook, so a hook that queries the same model again
                // cannot overwrite it. The unpaginated total stays
                // after the hook, which may still remove documents from the page.
                $paged     = $limit > 0 || ( $modelInit[ Arango::OFFSET ] ?? 0 ) > 0 ;
                $foundRows = $paged && $isDocuments ? $this->model->foundRows() : null ;

                $this->afterModelCall( $request , $modelInit , $documents ) ;

                $total = $foundRows ?? count( $documents ) ;
            }

            $options = [ Output::TOTAL => $total ] ;

            // Per-value facet counts alongside the list (faceted-search sidebar).
            if( !empty( $facetCounts ) && $isDocuments )
            {
                $options[ Arango::FACETS ] = $this->model->facetCounts
                ([
                    ...$modelInit ,
                    Arango::FACET_COUNTS       => $facetCounts ,
                    Arango::FACET_COUNTS_LIMIT => $facetLimit ,
                ]) ;
            }

            // Numeric { min, max } bounds alongside the list (range controls).
            if( !empty( $bounds ) && $isDocuments )
            {
                $options[ Arango::BOUNDS ] = $this->model->bounds( [ ...$modelInit , Arango::BOUNDS => $bounds ] ) ;
            }

            $this->endBench( $timestamp , $options ) ;

            return $this->outputDocuments( $request , $response , $documents , $params , $options ) ;
        }
        catch( Exception $e )
        {
            $this->warning( json_encode( exceptionPath( $e ) , JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) ;
            return $this->fail
            (
                request  : $request ,
                response : $response ,
                code     : HttpStatusCode::fromException( $e ) ,
                details  : $e->getMessage()
            ) ;
        }
    }
}