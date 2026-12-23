<?php

namespace oihana\arango\controllers;

use Exception;

use DI\Container;
use DI\DependencyException;
use DI\NotFoundException;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\controllers\traits\AuthorizationContextTrait;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Traversal;
use oihana\arango\enums\Arango;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\Edges;
use oihana\arango\controllers\enums\ModelOperation;

use oihana\auth\controllers\traits\CapabilityContextTrait;
use oihana\auth\controllers\traits\PermissionAuthorizerTrait;

use oihana\controllers\Controller;
use oihana\controllers\traits\ModelCallTrait;
use oihana\controllers\traits\prepare\PrepareFilter;

use oihana\enums\Char;
use oihana\enums\Output;
use oihana\enums\http\HttpStatusCode;
use oihana\exceptions\BindException;
use oihana\exceptions\http\Error400;
use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;
use oihana\reflect\exceptions\ConstantException;

use org\schema\constants\Schema;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

use ReflectionException;

use function oihana\arango\db\operators\logicalNot;
use function oihana\arango\models\helpers\permissions\edgeProjections;
use function oihana\core\container\resolveDependency;

/**
 * Navigates a **self-referential** edge (a graph whose two ends target the same
 * vertex collection, e.g. a category tree or an org chart) and returns the
 * traversed vertices, hydrated with the target collection's schema.
 *
 * A single instance exposes the four navigation methods — designed to be wired,
 * one route each, by a {@see \oihana\arango\routes\TraversalRoute} on a base
 * `/{collection}/{id}` path:
 *
 * | Method             | Direction | Transitive | Cardinality | Typical route  |
 * |--------------------|-----------|------------|-------------|----------------|
 * | {@see getParent}      | INBOUND   | no         | one/null    | `/{id}/parent`      |
 * | {@see getChildren}    | OUTBOUND  | no         | list        | `/{id}/children`    |
 * | {@see getAncestors}   | INBOUND   | yes        | list        | `/{id}/ancestors`   |
 * | {@see getDescendants} | OUTBOUND  | yes        | list        | `/{id}/descendants` |
 *
 * The edge is injected once through {@see self::EDGE}. The transitive methods
 * accept a `?depth=` query parameter, clamped to {@see self::DEFAULT_MAX_DEPTH}
 * (defaulting to the full sub-tree). Vertices hydrate through the edge's target
 * model (`Edges::get*Vertices()`), so a projected field survives the traversal.
 *
 * All four methods accept a `?filter=` predicate (the same JSON DSL as the
 * `Documents` surface) restricting the traversed vertices, and `?prune=` cutting
 * the whole branch under a non-matching vertex (rejected on the inbound methods).
 * Both are compiled by the edge model's gated engine — whitelist + authorizer —
 * never inlined raw.
 *
 * It carries an **authorization seat**: the four traversals are wrapped by the
 * {@see ModelCallTrait} hooks, so a consumer can impose a server-side scope the
 * caller cannot widen. {@see beforeModelCall()} runs **after** `?filter=` and
 * `?prune=` have been compiled in — last word to the scope — and the class poses
 * no scope of its own.
 *
 * **The payload differs from the other surfaces, and that is not a detail.** At
 * that point `AQL::FILTER` no longer holds a JSON predicate but a **list of
 * compiled AQL fragments** targeting the `vertex` variable, alongside their
 * `AQL::BINDS` — because `getVertices()` reads that slot and nothing else
 * (`Arango::CONDITIONS` is never consulted on the traversal path). An override
 * therefore appends a **fragment**, not a predicate; {@see compileVertexPredicate()}
 * is protected so it can compile one through the same whitelist and gate as the
 * client filter.
 *
 * @package oihana\arango\controllers
 * @author  Marc Alcaraz
 */
class TraversalController extends Controller
{
    /**
     * Creates a new TraversalController instance.
     *
     * @param Container $container The DI container reference.
     * @param array $init Supports {@see self::EDGE} : the self-referential `Edges`
     *                    model (service id or instance).
     *
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;

        $edges       = resolveDependency( $init[ self::EDGE ] ?? null , $container ) ;
        $this->edges = $edges instanceof Edges ? $edges : null ;

        // Resolve the capability enforcer and permission-subject resolver from the
        // container so `?filter=` can be gated by the request authorizer (fail-open
        // when no authorization stack is wired).
        $this->initializeAuthorizationContext( $init ) ;
    }

    use AuthorizationContextTrait ,
        CapabilityContextTrait    ,
        ModelCallTrait            ,
        PermissionAuthorizerTrait ,
        PrepareFilter             ;

    /**
     * Initialization key for the self-referential edge model.
     */
    public const string EDGE = 'edge' ;

    /**
     * The `?depth=` query-parameter name capping a transitive traversal.
     */
    public const string DEPTH_PARAM = 'depth' ;

    /**
     * The `?prune=` query-parameter name — a JSON predicate that cuts the whole
     * branch under a non-matching vertex. Rejected on inbound traversals.
     */
    public const string PRUNE_PARAM = 'prune' ;

    /**
     * The hard cap on the traversal depth.
     */
    public const int DEFAULT_MAX_DEPTH = 16 ;

    /**
     * The name of the {@see getParent} method — for a route method binding.
     */
    public const string GET_PARENT = 'getParent' ;

    /**
     * The name of the {@see getChildren} method — for a route method binding.
     */
    public const string GET_CHILDREN = 'getChildren' ;

    /**
     * The name of the {@see getAncestors} method — for a route method binding.
     */
    public const string GET_ANCESTORS = 'getAncestors' ;

    /**
     * The name of the {@see getDescendants} method — for a route method binding.
     */
    public const string GET_DESCENDANTS = 'getDescendants' ;

    /**
     * The self-referential edges model.
     */
    protected ?Edges $edges = null ;

    /**
     * Returns the **ancestors** lineage up to the root (INBOUND, transitive).
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args Route placeholders — expects {@see Schema::ID}.
     * @param array $init
     *
     * @return mixed
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function getAncestors( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->many( $request , $response , $args , inbound: true , transitive: true , init: $init ) ;
    }

    /**
     * Returns the direct **children** vertices (OUTBOUND).
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args Route placeholders — expects {@see Schema::ID}.
     * @param array $init
     *
     * @return mixed
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function getChildren( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->many( $request , $response , $args , inbound: false , transitive: false , init: $init ) ;
    }

    /**
     * Returns the full **descendants** sub-tree (OUTBOUND, transitive).
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args Route placeholders — expects {@see Schema::ID}.
     * @param array $init
     *
     * @return mixed
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function getDescendants( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->many( $request , $response , $args , inbound: false , transitive: true , init: $init ) ;
    }

    /**
     * Returns the single **parent** vertex (INBOUND, direct), or `null` for a root.
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args Route placeholders — expects {@see Schema::ID}.
     * @param array $init
     *
     * @return mixed
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function getParent( ?Request $request = null , ?Response $response = null , array $args = [] , array $init = [] ) :mixed
    {
        return $this->single( $request , $response , $args , inbound: true , init: $init ) ;
    }

    /**
     * Compiles one JSON predicate into an AQL fragment against the traversed
     * `vertex` variable (matching `aqlTraversal`'s `FOR vertex …` and
     * `getVertices`' `RETURN vertex`), accumulating its binds into `$binds`.
     *
     * The filterable attributes are those of the edges model ; the locks are its own and
     * those of the model of the vertices, so a field their list refuses is refused here too.
     *
     * Returns null when nothing is filterable — an undeclared attribute or an
     * empty `AQL::FILTERS` whitelist — so the caller drops the fragment.
     *
     * **Protected on purpose**: an override of {@see beforeModelCall()} posing a
     * server-side scope can compile its own JSON predicate through the very same
     * whitelist and `Field::REQUIRES` gate as the client `?filter=`, instead of
     * hand-writing AQL. Two things to know when calling it from a hook:
     * - the binds are **merged** into the array handed in, so pass (and give back)
     *   `$init[ AQL::BINDS ]` rather than overwriting it ;
     * - a `null` return means the attribute is **not declared filterable** — a
     *   wiring error, never "no scope". Treating it as the latter makes a
     *   mis-declared scope evaporate silently.
     *
     * @param array $predicate  The decoded JSON predicate.
     * @param mixed $authorizer The request-scoped authorizer (or null).
     * @param array $binds      The accumulating bind variables (by reference).
     * @param string $direction The direction of the traversal ; left out, the locks of the two ends count.
     *
     * @return string|null The compiled `vertex.<field> …` fragment, or null.
     *
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function compileVertexPredicate( array $predicate , mixed $authorizer , array &$binds , string $direction = Traversal::ANY ) :?string
    {
        $local    = [] ;
        $fragment = $this->edges->prepareFilter
        (
            [
                Arango::AUTHORIZER  => $authorizer ,
                Arango::FILTER      => $predicate ,
                Arango::PROJECTIONS => edgeProjections( $this->edges , $direction ) ,
            ] ,
            $local ,
            AQL::VERTEX
        ) ;

        if ( $fragment !== null && $local !== [] )
        {
            $binds = [ ...$binds , ...$local ] ;
        }

        return $fragment ;
    }

    /**
     * Answers an exception the way the document controllers do : the status it carries
     * when it is a client one (`400` for a refused parameter or filter), `500`
     * otherwise. It used to escape the method, and Slim's own error handler answers
     * `500` to any exception it does not know — a refused `?filter=` included.
     *
     * @param Request|null  $request
     * @param Response|null $response
     * @param Exception     $exception
     *
     * @return mixed
     */
    private function failFrom( ?Request $request , ?Response $response , Exception $exception ) :mixed
    {
        return $this->fail
        (
            request  : $request ,
            response : $response ,
            code     : HttpStatusCode::fromException( $exception ) ,
            details  : $exception->getMessage()
        ) ;
    }

    /**
     * Resolves the `{id}` placeholder, or fails.
     */
    private function id( array $args ) :?string
    {
        $id = $args[ Schema::ID ] ?? null ;
        return ( is_string( $id ) && $id !== Char::EMPTY ) ? $id : null ;
    }

    /**
     * Backs the list methods (children / ancestors / descendants).
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @param bool $inbound
     * @param bool $transitive
     * @param array $init
     *
     * @return mixed
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function many( ?Request $request , ?Response $response , array $args , bool $inbound , bool $transitive , array $init = [] ) :mixed
    {
        try
        {
            if ( !$this->prepareTraversal( $request , $response , $args , $inbound , $id , $prune , $failure ) )
            {
                return $failure ;
            }

            $modelInit = [] ;

            if ( $transitive )
            {
                $param = $request?->getQueryParams()[ self::DEPTH_PARAM ] ?? null ;
                $depth = is_numeric( $param ) ? (int) $param : 0 ;
                // A MAX_DEPTH without a MIN_DEPTH yields an invalid `IN ..N` traversal.
                $modelInit[ AQL::MIN_DEPTH ] = 1 ;
                $modelInit[ AQL::MAX_DEPTH ] = $depth > 0 ? min( $depth , self::DEFAULT_MAX_DEPTH ) : self::DEFAULT_MAX_DEPTH ;
            }

            $modelInit = $this->prepareVertexFilter( $request , $init , $modelInit , $inbound , $prune ) ;

            // Neither `list` nor `get`: the call goes to the edges model, and no FILTER over
            // the collection would describe what it does.
            $modelInit[ Arango::OPERATION ] = ModelOperation::TRAVERSE ;

            // The authorization seat, posed LAST : a scope must have the final word over
            // the client `?filter=` already compiled into AQL::FILTER by the line above.
            $this->beforeModelCall( $request , $modelInit ) ;

            $vertices = $inbound
                      ? $this->edges->getInboundVertices ( $id , $modelInit )
                      : $this->edges->getOutboundVertices( $id , $modelInit ) ;

            $this->afterModelCall( $request , $modelInit , $vertices ) ;

            $vertices = is_array( $vertices ) ? $vertices : [] ;

            // Not paginated : all traversed vertices ship in one response, so count == total.
            $total = count( $vertices ) ;

            return $this->success( $request , $response , $vertices , [ Output::COUNT => $total , Output::TOTAL => $total ] ) ;
        }
        catch ( Exception $e )
        {
            return $this->failFrom( $request , $response , $e ) ;
        }
    }

    /**
     * Resolves the traversal entry point shared by {@see self::single()} and
     * {@see self::many()} : the `{id}`, the decoded `?prune=` predicate, and the
     * three refusals both surfaces have in common — a missing `{id}`, an
     * unconfigured edge, and `?prune=` on an inbound traversal.
     *
     * The verdict travels through the **return value**, never through `$failure` :
     * {@see \oihana\controllers\traits\StatusTrait::fail()} yields `null` when no
     * `$response` was provided (a non-HTTP call), so a null `$failure` cannot tell
     * a refusal from a pass.
     *
     * @param Request|null $request The current PSR-7 request.
     * @param Response|null $response The PSR-7 response, or null out of HTTP.
     * @param array $args The route placeholders — expects {@see Schema::ID}.
     * @param bool $inbound Whether the traversal walks INBOUND.
     * @param string|null $id Receives the resolved `{id}` when the entry passes.
     * @param array|null $prune Receives the decoded `?prune=` predicate, or null.
     * @param mixed $failure Receives the failure response when the entry is
     *                                refused — itself null when `$response` is null.
     *
     * @return bool True when the traversal may proceed, false when it is refused.
     *
     * @throws RequestValidationException
     */
    private function prepareTraversal( ?Request $request , ?Response $response , array $args , bool $inbound , ?string &$id , ?array &$prune , mixed &$failure ) :bool
    {
        $prune   = null ;
        $failure = null ;

        if ( ( $id = $this->id( $args ) ) === null )
        {
            $failure = $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'Missing id' ) ;
            return false ;
        }

        if ( !$this->edges )
        {
            $failure = $this->fail( $request , $response , HttpStatusCode::INTERNAL_SERVER_ERROR , 'Traversal edge not configured' ) ;
            return false ;
        }

        $prune = $this->readPrune( $request ) ;

        if ( $prune !== null && $inbound )
        {
            $failure = $this->fail( $request , $response , HttpStatusCode::BAD_REQUEST , 'The ?prune= parameter is not supported on inbound traversals' ) ;
            return false ;
        }

        return true ;
    }

    /**
     * Folds the client `?filter=` and `?prune=` predicates (both a JSON predicate,
     * the same DSL as the `Documents` surface) into the traversal `$modelInit` —
     * as AQL fragments plus their binds — targeting the traversed `vertex`.
     *
     * Neither predicate reaches the traversal raw : `getVertices()` inlines its
     * `AQL::FILTER` slot, and `aqlTraversal()` its `AQL::PRUNE` slot, **verbatim**
     * (server-only knobs), so the JSON is first **compiled** by the edge model's
     * gated engine ({@see Edges::prepareFilter()}), which applies the model's
     * `AQL::FILTERS` whitelist and, through the request authorizer, the
     * `Field::REQUIRES` gate. An undeclared or hidden attribute therefore cannot be
     * probed through the traversal (no filter oracle).
     *
     * The two levers differ only on the descent:
     * - `?filter=` **hides** a non-matching vertex but the traversal still descends
     *   through it (a matching grand-child survives a filtered parent) ;
     * - `?prune=` **cuts** the whole branch under a non-matching vertex — the
     *   boundary vertex is excluded too (its condition also joins the `FILTER`) and
     *   its sub-tree is never walked (`PRUNE !( condition )`).
     *
     * They compose : every condition narrows the returned set (they `AND` in the
     * `FILTER`), and only the prune one also stops the descent.
     *
     * The same request-scoped authorizer is threaded under `Arango::AUTHORIZER`
     * so the vertex projection ({@see Edges::returnFields()}) is gated too — but
     * only when one exists : with no authorization stack it stays absent and the
     * projection falls open (backward compatible).
     *
     * @param Request|null $request The current PSR-7 request.
     * @param array $init The caller init (an `Arango::AUTHORIZER` here wins).
     * @param array $modelInit The traversal init being assembled.
     * @param bool $inbound Whether the traversal goes up.
     * @param array|null $prune The decoded `?prune=` predicate, or null.
     *
     * @return array The `$modelInit` enriched with `AQL::FILTER` / `AQL::PRUNE` /
     *               `AQL::BINDS` / `Arango::AUTHORIZER` when applicable.
     *
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws Error400
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function prepareVertexFilter( ?Request $request , array $init , array $modelInit , bool $inbound , ?array $prune = null ) :array
    {
        $authorizer = $init[ Arango::AUTHORIZER ] ?? $this->buildPermissionAuthorizer( $request ) ;

        if ( $authorizer !== null )
        {
            $modelInit[ Arango::AUTHORIZER ] = $authorizer ;
        }

        $conditions = [] ;
        $binds      = [] ;
        $direction  = $inbound ? Traversal::INBOUND : Traversal::OUTBOUND ;

        // ?filter= : hide a non-matching vertex, but keep descending through it.
        $params    = [] ;
        $urlFilter = $this->prepareFilter( $request , $init , $params ) ;

        if ( $urlFilter !== null )
        {
            $fragment = $this->compileVertexPredicate( $urlFilter , $authorizer , $binds , $direction ) ;

            if ( $fragment !== null )
            {
                $conditions[] = $fragment ;
            }
        }

        // ?prune= : cut the whole branch under a non-matching vertex — exclude the
        // boundary too (FILTER) and never walk its sub-tree (PRUNE on the negation).
        if ( $prune !== null )
        {
            $fragment = $this->compileVertexPredicate( $prune , $authorizer , $binds , $direction ) ;

            if ( $fragment !== null )
            {
                $conditions[]            = $fragment ;
                $modelInit[ AQL::PRUNE ] = logicalNot( $fragment , true ) ;
            }
        }

        if ( $conditions !== [] )
        {
            // Always a LIST, even for a single fragment : `aqlFilter()` joins a list
            // with ` && ` and renders a one-element list as the fragment itself, so
            // the emitted AQL is unchanged — but the hook contract becomes "absent,
            // or a list of fragments", where a bare string would make the natural
            // `$init[ AQL::FILTER ][] = …` of an override a fatal error.
            $modelInit[ AQL::FILTER ] = $conditions ;
        }

        if ( $binds !== [] )
        {
            $modelInit[ AQL::BINDS ] = $binds ;
        }

        return $modelInit ;
    }

    /**
     * Reads and decodes the `?prune=` query parameter (a JSON predicate).
     *
     * It follows the `?filter=` reader : absent, empty or the JSON `null` mean « no
     * prune » ; what is not JSON, or is JSON but neither an object nor a list, is
     * refused. It used to degrade to « no prune » — and the whole subtree came back.
     *
     * @param Request|null $request The current PSR-7 request.
     *
     * @return array|null The decoded predicate, or null.
     *
     * @throws RequestValidationException When the parameter cannot be read.
     */
    private function readPrune( ?Request $request ) :?array
    {
        $param = $request?->getQueryParams()[ self::PRUNE_PARAM ] ?? null ;

        if ( !is_string( $param ) || $param === Char::EMPTY )
        {
            return null ;
        }

        if ( !json_validate( $param ) )
        {
            throw new RequestValidationException( 'The prune parameter is not valid JSON.' ) ;
        }

        $value = json_decode( $param , true ) ;

        if ( $value !== null && !is_array( $value ) )
        {
            throw new RequestValidationException( sprintf( 'The prune parameter must be a JSON object or list, %s given.' , get_debug_type( $value ) ) ) ;
        }

        return $value ;
    }

    /**
     * Backs the single-vertex methods (the direct parent).
     *
     * @param Request|null $request
     * @param Response|null $response
     * @param array $args
     * @param bool $inbound
     * @param array $init
     * @return mixed
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function single( ?Request $request , ?Response $response , array $args , bool $inbound , array $init = [] ) :mixed
    {
        try
        {
            if ( !$this->prepareTraversal( $request , $response , $args , $inbound , $id , $prune , $failure ) )
            {
                return $failure ;
            }

            $modelInit = $this->prepareVertexFilter( $request , $init , [] , $inbound , $prune ) ;

            $modelInit[ Arango::OPERATION ] = ModelOperation::TRAVERSE_FIRST ;

            // The authorization seat, posed LAST — see many().
            $this->beforeModelCall( $request , $modelInit ) ;

            $vertex = $inbound ? $this->edges->getFirstInboundVertex ( $id , $modelInit ) : $this->edges->getFirstOutboundVertex( $id , $modelInit ) ;

            $this->afterModelCall( $request , $modelInit , $vertex ) ;

            return $this->success( $request , $response , $vertex ?: null ) ;
        }
        catch ( Exception $e )
        {
            return $this->failFrom( $request , $response , $e ) ;
        }
    }
}
