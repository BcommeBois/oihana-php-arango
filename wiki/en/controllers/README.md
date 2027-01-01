# Slim controllers

The [`src/oihana/arango/controllers/`](../../../src/oihana/arango/controllers/) folder provides three ready-to-use HTTP controllers that expose a [`Documents` or `Edges` model](../models.md) as RESTful routes. The layer is designed for Slim 4 and a PSR-11 container, but does not depend on any specific implementation beyond the PSR contracts.

| Controller | Role | Typical routes |
|---|---|---|
| `DocumentsController` | Full CRUD on a document collection. | `GET /resource`, `GET /resource/{id}`, `POST /resource`, `PATCH /resource/{id}`, `PUT /resource/{id}`, `DELETE /resource/{id}`, `GET /resource/count`, `GET /resource/last` |
| `EdgesController` | CRUD on an edge collection. | Same verbs, edge semantics (validation `_from`/`_to`). |
| `PropertyController` | Exposes a specific property of a document (GET / PATCH). | `GET /resource/{id}/{property}`, `PATCH /resource/{id}/{property}` |
| `ArrayPropertyController` | Element-level operations of an [array-field](../db/arrays.md) property (add / remove / move / reorder / edit / contains). | `POST\|PUT /resource/{id}/{property}`, `DELETE\|PATCH\|PUT\|GET /resource/{id}/{property}/{value}` |
| `TraversalController` | Navigates a **self-referential** edge (a tree/graph): parent, children, ancestors, descendants. | `GET /resource/{id}/{parent\|children\|ancestors\|descendants}` |
| `ConceptSchemeController` | Exposes a hierarchical thesaurus's **roots** as a SKOS `ConceptScheme`. | `GET /resource/scheme` |

## Detailed pages in this folder

This page is the **controllers overview** (verb signatures, lifecycle hooks, injection traits). The **specialized mechanisms** consumed by the controllers are each documented on a dedicated page:

- [**Payloads**](payloads.md) — the `PayloadsTrait` layer that extracts, types and transforms the incoming HTTP *body*. `AQLType` catalog, `Arango::PAYLOAD` keys, pre-extraction i18n validation, `EDGE` type and recursive nesting.
- [**Rules**](rules.md) — the validation layer applied after payload preparation. `Arango::RULES` + `Arango::CUSTOM_RULES`, `rules() / min() / max() / between()` helpers, "final tag" pattern, vendor `Rules::*` catalog + project `CustomRules::*` catalog, 422 error format.
- [**Skins**](skins.md) — the *output* projection layer. Catalog of the 12 canonical *skins*, `Arango::SKINS` / `SKIN_DEFAULT` / `SKIN_METHODS` keys, `Skin::INTERNAL` special case (server-only projection).
- [**Capabilities**](capabilities.md) — fine gating of a parameter **value** (`?skin=`, `?filter=`) or a body **field**, orthogonal to Casbin. `Arango::CAPABILITIES`, 7 Capability traits, *authorizer* injection pattern toward the model (`AQL::REQUIRES`).

## `DocumentsController`

### Exposed HTTP methods

`DocumentsController` is composed by aggregating 8 CRUD traits, one per HTTP verb. Each maps the verb to the matching model method.

| Controller method | HTTP verb | Model method | Trait |
|---|---|---|---|
| `list()` | `GET /resource` | `list()` | `DocumentsControllerListTrait` |
| `get()` | `GET /resource/{id}` | `get()` | `DocumentsControllerGetTrait` |
| `last()` | `GET /resource/last` | `last()` | `DocumentsControllerLastTrait` |
| `count()` | `GET /resource/count` | `count()` | `DocumentsControllerCountTrait` |
| `post()` | `POST /resource` | `insert()` | `DocumentsControllerPostTrait` |
| `patch()` | `PATCH /resource/{id}` | `update()` | `DocumentsControllerPatchTrait` |
| `put()` | `PUT /resource/{id}` | `replace()` | `DocumentsControllerPutTrait` |
| `delete()` | `DELETE /resource/{id}` | `delete()` | `DocumentsControllerDeleteTrait` |

Every method shares the signature:

```php
public function <verb>
(
    ?Request  $request  = null ,
    ?Response $response = null ,
    array     $args     = []   ,
    array     $init     = []
) : mixed
```

The `$init` parameter is an extension point: an override can pre-fill it to change the call's behavior without touching the HTTP request.

### DI definition

```php
use DI\Container ;
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\enums\Arango ;
use oihana\controllers\enums\Skin ;

return
[
    Controllers::USERS => fn( Container $c ) => new DocumentsController( $c ,
    [
        Arango::MODEL        => Models::USERS         ,
        Arango::LIMIT        => 50                    ,
        Arango::SKINS        => [ Skin::DEFAULT , Skin::FULL ] ,
        Arango::SKIN_DEFAULT => Skin::DEFAULT         ,
        Arango::SKIN_METHODS =>
        [
            HttpMethod::list => Skin::DEFAULT ,
            HttpMethod::get  => Skin::FULL    ,
        ] ,
    ]) ,
] ;
```

Main configuration keys:

| Key | Description |
|---|---|
| `Arango::MODEL` | DI identifier of the consumed [`Documents`/`Edges`](../models.md) model. |
| `Arango::LIMIT` | Default pagination limit. |
| `Arango::SKINS` | Whitelist of *skins* accepted via `?skin=`. |
| `Arango::SKIN_DEFAULT` | *Skin* applied in the absence of `?skin=`. |
| `Arango::SKIN_METHODS` | Different default *skin* per verb (typically `default` for `list`, `full` for `get`). |
| `Arango::META_ONLY` | Durable default for the "metadata only" mode (no documents): `true` for a facet/bounds-probe endpoint. Still overridable per request with `?metaOnly=`. See [facets](../db/facets.md). |

### Declare routes

Controllers are consumed by Slim *routes* defined in `definitions/routes.php`. Convention:

```php
use oihana\routes\http\GetRoute    ;
use oihana\routes\http\PostRoute   ;
use oihana\routes\http\DeleteRoute ;

return
[
    // GET /users — list
    // Warning: GetRoute calls `get()` by default, so REQUIRED for listing
    Routes::USERS_LIST => fn( Container $c ) => new GetRoute( $c ,
    [
        Route::CONTROLLER_ID => Controllers::USERS ,
        Route::ROUTE         => '/users'            ,
        Route::METHOD        => 'list'              ,        // REQUIRED
    ]) ,

    // GET /users/{id}
    Routes::USERS_GET => fn( Container $c ) => new GetRoute( $c ,
    [
        Route::CONTROLLER_ID => Controllers::USERS         ,
        Route::ROUTE         => '/users/{id:[a-z0-9-]+}' ,
    ]) ,

    // POST /users
    Routes::USERS_POST => fn( Container $c ) => new PostRoute( $c ,
    [
        Route::CONTROLLER_ID => Controllers::USERS ,
        Route::ROUTE         => '/users'            ,
    ]) ,

    // ... etc.
] ;
```

> Classic pitfall: `GetRoute` defaults to the `get()` method. For **listing**, you must explicitly specify `Route::METHOD => 'list'`. Forgetting this detail causes `GET /users` (without `id`) to crash looking up a non-existing document.

## Extend `DocumentsController`

The recommended pattern to add custom logic (cross-cutting filter, validation, enrichment, authorization hooks) is to **subclass** the controller and override the appropriate verb — strictly preserving the parent signature.

```php
use oihana\arango\controllers\DocumentsController ;
use oihana\arango\controllers\traits\inject\InjectFilterTrait ;
use Psr\Http\Message\ServerRequestInterface as Request ;
use Psr\Http\Message\ResponseInterface as Response ;

final class MyUsersController extends DocumentsController
{
    use InjectFilterTrait ;

    public function list
    (
        ?Request  $request  = null ,
        ?Response $response = null ,
        array     $args     = []   ,
        array     $init     = []
    ) : mixed
    {
        $userKey = $this->getCurrentUserKey( $request ) ;
        $init    = $this->injectFilter( $init , 'agent' , $userKey ) ;

        return parent::list( $request , $response , $args , $init ) ;
    }
}
```

**Important**: respect the **exact signature** of the parent (including `$init = []` at the end). A degraded signature breaks polymorphism and prevents lifecycle hooks from firing.

## Lifecycle hooks

`DocumentsController` consumes [`ModelCallTrait`](https://github.com/BcommeBois/oihana-php-system/blob/main/src/oihana/controllers/traits/ModelCallTrait.php), which sets two *hooks* automatically invoked around every CRUD operation: `beforeModelCall` and `afterModelCall`.

```php
final class UsersController extends DocumentsController
{
    protected function beforeModelCall( ?Request $request , array &$init ) : void
    {
        parent::beforeModelCall( $request , $init ) ;
        // ... validation, cross-cutting filter (the permission authorizer is already posed by the base)
    }

    protected function afterModelCall
    (
        ?Request  $request          ,
        array     &$init            ,
        mixed     &$result
    ) : void
    {
        parent::afterModelCall( $request , $init , $result ) ;
        // ... response enrichment, logging, audit
    }
}
```

Advantage: **a single override covers all HTTP verbs**. No need to repeat cross-cutting logic in `list()`, `get()`, `post()`, etc.

### Knowing which call you are serving (`Arango::OPERATION`)

A single override covers every verb — but **one verb runs several model calls**, and the hooks are
invoked once per call. `$request->getMethod()` answers the same to all of them: `Arango::OPERATION`,
posed in the `$init`, is what tells them apart.

| Verb | `beforeModelCall` | `afterModelCall` | Operations announced, in order |
|---|:--:|:--:|---|
| `POST` | 2 | 2 | `insert`, then `get` (+ `afterWrite`) |
| `PATCH` | 3 | 2 | `exist`, `update`, `get` (+ `afterWrite`) |
| `PUT` | 3 | 2 | `exist`, `replace`, `get` (+ `afterWrite`) |
| `DELETE` | 1 | 1 | `delete` |
| `GET` one document | 1 | 1 | `get` |
| `GET` a list | 1 | 1 | `list` |
| `GET` a count | 1 | 1 | `count` |
| `GET` the last one | 1 | 1 | `last` |

An existence probe has **no** `afterModelCall`: it answers a boolean, so there is no result to hand
back.

The situation: acting on the creation, and **not** on the read that follows it.

```php
protected function beforeModelCall( ?Request $request , array &$init ) : void
{
    parent::beforeModelCall( $request , $init ) ;

    if ( ( $init[ Arango::OPERATION ] ?? null ) === ModelOperation::INSERT )
    {
        // The real insertion — not the `get` that hands the document back right after.
    }
}
```

On `afterModelCall`, the operation also states **what `$result` holds**: a document on `insert` /
`update` / `replace` / `get` / `last`, a list on `list`, an integer on `count`.

#### The read that follows a write is a `get`, flagged

After a write, the controller reads the document back to hand it through the projection. That read
announces `get` — not an operation of its own — and carries `Arango::AFTER_WRITE => true` as well.

Deliberately so: a hook scoping "every read" enumerates `get`, `list`, `count`, `last`. Were the
read-back named separately, it would be left out, and it would become the one door with no scope.
Flagged, the oversight falls on the safe side — and a hook that does need to tell them apart (an
audit trail, a cache) reads the flag.

#### The two irregularities, stated

- **`list` covers more than one query.** The count, the facet counts and the bounds answered
  alongside the list run under the **same** `$init`, and therefore under a single announcement.
- **`delete` covers its probe.** The existence probe of a deletion runs under the deletion's own
  `$init`, so the two cannot disagree on the scope the hook poses.

#### A list's `total` is fixed before `afterModelCall`

On a paginated list, the *full count* belongs to the cursor of the **last** query the shared
connection ran. The controller reads it **right after** `list()`, before invoking
`afterModelCall`: a hook may therefore query the model — read a document back, enrich every row —
without overwriting the `total` of the answer. Without a `limit`, the `total` is the number of
documents **after** the hook: a hook that removes rows from the page still lowers it.

#### The other controllers

| Controller | What is announced |
|---|---|
| `PropertyController` | `get`; and on `patch`: `exist`, `update`, `get` (+ `afterWrite`) |
| `ArrayPropertyController` | `exist` — the hook runs once, before the existence probe; the conditions it poses go into the array write too; plus `get` (+ `afterWrite`) when `RESPOND_WITH_OWNER` reads the owner back, or when the caller may not read the whole list |
| `EdgesController` | `delete` and `exist`, composed with `EdgesController::CALL`, which says **which collection** the call is about (`from`, `to`, `edges`) |
| `TraversalController` | `traverse` and `traverseFirst` — neither `list` nor `get`: the call goes to the edges model |
| `ConceptSchemeController` | `list` |

> Purely additive: the key is **posed at the construction of the `$init`**, so both hooks see it. A
> controller that ignores it behaves exactly as before.

### The four reads start from the same `$init`

`list()`, `count()`, `last()` and `get()` hand the model the same base: `Arango::ACTIVE`, `Arango::ARGS`,
`Arango::BINDS`, `Arango::CONDITIONS`, the language, and the operation. The first three add what the request asks for:
`Arango::FACETS`, `Arango::FILTER` and `Arango::SEARCH`. A list, its count and its last document therefore speak of the
same documents, and a hook written for the list holds for its count.

```php
// GET /shops/s1/products , /shops/s1/products/count , /shops/s1/products/last
protected function beforeModelCall( ?Request $request , array &$init ) : void
{
    $init[ Arango::CONDITIONS ][] = 'doc.shop == @shop' ;
    $init[ Arango::BINDS ][ 'shop' ] = $init[ Arango::ARGS ][ 'shop' ] ; // present in all three cases

    parent::beforeModelCall( $request , $init ) ;
}
```

A controller writing its own read starts from the same arrays: `prepareReadInit()` for one document,
`prepareScopeInit()` for several (trait `PrepareReadInitTrait`).

### ⚠️ `Arango::CONDITIONS` does not mean the same thing on every operation

That advantage has one sharp edge, and it is worth knowing before you write your first hook: `conditions` is spelled the same in every `$init`, but the model reads it with **two different dictionaries** depending on the operation.

> **Mostly resolved.** `Arango::CONDITIONS` now means AQL predicates on `update()` and `replace()` too, and the compression predicates have their own key, `Arango::OMIT_WHEN`. The table below describes the transition state: the old write meaning is still accepted, with a deprecation logged, until the next release.

| Operation | Expected type | Meaning |
|---|---|---|
| `get()`, `list()`, `last()`, `count()`, `exist()`, `delete()`, `update()`, `replace()` | `string[]` | AQL predicates appended to the query's `FILTER` |
| `insert()`, `update()`, `replace()`, `upsert()` | `callable[]` — **deprecated**, use `Arango::OMIT_WHEN` | which **attributes to drop from the payload** before writing (the null-compression guards) |

The situation. A hook posing a scope on every model call — the very pattern this section recommends:

```php
protected function beforeModelCall( ?Request $request , array &$init ) : void
{
    $init[ Arango::CONDITIONS ] = [ ...( $init[ Arango::CONDITIONS ] ?? [] ) , 'doc.published == @published' ] ;
    $init[ Arango::BINDS      ] = [ ...( $init[ Arango::BINDS      ] ?? [] ) , 'published' => true ] ;

    parent::beforeModelCall( $request , $init ) ;
}
```

It now does what you want on `GET`, on `PATCH` and on `PUT` alike — the predicate joins the write's `FILTER`, so an update aimed at a document outside the scope matches nothing and writes nothing. It used to reach `compress()`, which expects callables, and answer:

```
InvalidArgumentException: All conditions in the array must be callable.
→ HTTP 500
```

`POST` remains the exception, and always will: an `INSERT` creates a document, so there is no existing one to filter. Scope a creation by refusing it upstream, not by narrowing a query that has no `FILTER`.

**The write meaning now has a name of its own: `Arango::OMIT_WHEN`.** Use it for the compression predicates, and the shared key stops being ambiguous on your side:

```php
$model->update
([
    Arango::VALUE     => 'k1' ,
    Arango::DOC       => [ 'name' => 'Marc' , 'nickname' => null ] ,
    Arango::OMIT_WHEN => [ fn( $value ) => $value === null || $value === '' ] ,
]) ;
```

On an `upsert()` it holds for the two halves: the document created and the one updated.

`Arango::CONDITIONS` is still honoured on the four writes when it carries callables, with a deprecation logged so a migration can be measured rather than guessed. A mixed array is split rather than refused: the callables compress the payload, the strings go to the `FILTER`.

If you need to tell reads from writes inside a hook anyway — to pose a predicate only on reads, or a different one on each — write inits carry `Arango::DOC`, the payload about to be written, and read inits never do:

```php
protected function beforeModelCall( ?Request $request , array &$init ) : void
{
    if ( !array_key_exists( Arango::DOC , $init ) ) // a read
    {
        $init[ Arango::CONDITIONS ] = [ ...( $init[ Arango::CONDITIONS ] ?? [] ) , 'doc.published == @published' ] ;
        $init[ Arango::BINDS      ] = [ ...( $init[ Arango::BINDS      ] ?? [] ) , 'published' => true ] ;
    }

    parent::beforeModelCall( $request , $init ) ;
}
```

Consequence to accept if you do gate it that way: the write is then not scoped by its own `FILTER`, and must be gated upstream — probe the document through a scoped `exist()` before writing, which is the pattern [`PropertyController` applies](#scoping-a-property-controller). Unless you have a reason to, posing the predicate on both is simpler and scopes the write directly.

## Route args reach the model (`Arango::ARGS`)

Take the route `/workspaces/{workspace}/things/{id}`. Slim hands the action its
placeholders — `[ 'workspace' => 'w1' , 'id' => '42' ]` — as the `$args` argument.
Every handler folds them into the `$init` it passes to the model, under the
`Arango::ARGS` key:

```php
// DELETE /workspaces/w1/things/42
$init = [ Arango::ARGS => [ 'workspace' => 'w1' , 'id' => '42' ] , Arango::VALUE => [ '42' ] ] ;
```

Reads (`list`, `get`, `last`, `count`) do this; **writes do it too**: `post()` → `insert()`,
`patch()` / `put()` → `update()` / `replace()`, `delete()` → `delete()`, and the
existence probe (`exist()`) that guards the update and the delete alike. The key is
**always present** (an empty array when the route carries no placeholder), and the route
args **win** over an `Arango::ARGS` entry already sitting in the incoming `$init`.

Two consumers benefit:

- **`Filter::URL` fields**, whose `Field::PATH` placeholders are resolved from
  `Arango::ARGS` (see [URL fields](../db/helpers.md#url-fields--filterurl)) — the document
  returned by a write now carries the same `url` as the one returned by a read.
- **Your `beforeModelCall()` / `afterModelCall()` overrides and the model signals**
  (`BeforeInsert`, `AfterUpdate`, `BeforeDelete`, …), whose `context` *is* that `$init` —
  a tenant or workspace segment of the URL is readable there without touching the request
  again.

## `InjectFilterTrait`

**Namespace**: `oihana\arango\controllers\traits\inject\InjectFilterTrait`

Allows programmatic filter injection via `$init`. Injected filters are merged with URL filters but **do not appear** in the response URL (`url` field of the JSON).

```php
use oihana\arango\controllers\traits\inject\InjectFilterTrait ;
use oihana\arango\models\enums\filters\FilterComparator ;
use oihana\arango\models\enums\filters\FilterParam ;

// Simple filter
$init = $this->injectFilter( $init , 'userId' , $userKey ) ;

// With operator
$init = $this->injectFilter
(
    $init , 'created' , '2026-01-01' , FilterComparator::GE
) ;

// With alteration
$init = $this->injectFilter
(
    $init , 'name' , 'john' , FilterComparator::EQ , 'lower'
) ;

// Several filters at once
$init = $this->injectFilters( $init ,
[
    [ FilterParam::KEY => 'agent'   , FilterParam::VAL => $userKey ] ,
    [ FilterParam::KEY => 'method'  , FilterParam::VAL => 'DELETE' ] ,
    [ FilterParam::KEY => 'created' , FilterParam::VAL => '2026-01-01' , FilterParam::OP => FilterComparator::GE ] ,
]) ;
```

**How it works**: overrides `prepareFilter()` to merge URL filters (visible in the response URL) with injected filters (invisible, stored in `$init['__injectedFilters']`).

## `InjectAuthorizerTrait`

**Namespace**: `oihana\arango\controllers\traits\inject\InjectAuthorizerTrait`

Allows injecting an *authorizer* `Closure(string $subject): bool` that the AQL framework will consult to decide whether to include an `AQL::REQUIRES`-marked *edge* / *join*. See [Field projection](../projection.md#permission-gated-edges-and-joins--aqlrequires).

> **Note.** In production (Casbin + *request-scoped*) you usually have **nothing to wire**: `DocumentsController` already poses the permission authorizer automatically as soon as the authorization stack is registered in the DI container (see [Projection — automatic wiring](../projection.md#wiring-on-the-controller-side--automatic-from-the-base)). `InjectAuthorizerTrait` is only for a **stable** callable known at construction and not bound to the request (CLI batch, test, callable resolved straight from the container).

```php
final class BatchController extends DocumentsController
{
    use InjectAuthorizerTrait ;

    public function __construct( Container $container , array $init = [] )
    {
        parent::__construct( $container , $init ) ;
        $this->initializeArangoAuthorizer( $init , fn() : bool => true ) ;
    }

    protected function beforeModelCall( ?Request $request , array &$init ) : void
    {
        parent::beforeModelCall( $request , $init ) ;
        $this->injectAuthorizer( $init ) ;
    }
}
```

For the *request-scoped* pattern with Casbin (the most common in production), nothing to do: the base wires it automatically (see the note above).

## `EdgesController`

Variant of `DocumentsController` backed by an [`Edges`](../models/edges.md) model. Two verbs, `post()` and `delete()`:

- `post()` validates `_from`/`_to` before insertion, and only stores the fields of the link declared in `Arango::PAYLOAD`.
- `delete()` triggers the `afterDelete` *signal* cascade.
- Different parameterized routes: `/users/{from}/has-roles/{to}` to target a specific edge.

```php
return
[
    Controllers::USER_HAS_ROLES => fn( Container $c ) => new EdgesController( $c ,
    [
        EdgesController::EDGES => Models::USER_HAS_ROLES ,
        EdgesController::FROM  => Models::USERS ,
        EdgesController::TO    => Models::ROLES ,

        // What the client may write on the link. Without a payload, the body is ignored.
        Arango::PAYLOAD => [ HttpMethod::POST => [ 'since' => AQLType::STRING ] ] ,
    ]) ,
] ;
```

**The fields of the link.** The body of a `POST` follows the same rules as for a document: [`Arango::PAYLOAD`](payloads.md) says which fields are taken, and the [rules](rules.md) check them. **Without a payload, the body is ignored**: the client can choose neither the `_key` of the link nor any other field. `_from` and `_to` always come from the route.

**The answer** of both verbs is the link as it is stored (`_key`, `_from`, `_to`…), without the fields a `Field::REQUIRES` of the `Edges` model refuses to the caller.

### Scoping the links

A `POST` here **creates** a link and a `DELETE` removes one, so an unscoped edge controller does more than leak: it lets a caller attach a document its scope hides. Its three refusals also answered as an oracle — `404` source, `404` target, `409` edge exists tell a caller what a scoped `GET` withholds.

The controller carries the same **authorization seat** as the others, with one difference that matters: it talks to **three** models — the source vertices, the target vertices and the edges — and a predicate written for one is meaningless on the others. Each hook call therefore carries `EdgesController::CALL`, valued `FROM`, `TO` or `EDGES`:

```php
final class ScopedLinksController extends EdgesController
{
    protected function beforeModelCall( ?Request $request , array &$init ) : void
    {
        match ( $init[ self::CALL ] ?? null )
        {
            self::FROM , self::TO => $this->narrowVertex( $init ) ,  // Arango::CONDITIONS + Arango::BINDS
            self::EDGES           => $this->narrowEdge  ( $init ) ,  // AQL::FILTER + AQL::BINDS
            default               => null ,
        } ;

        parent::beforeModelCall( $request , $init ) ; // keeps the authorizer
    }
}
```

⚠ **The two halves read different keys.** A vertex probe is a `Documents::exist()` and reads `Arango::CONDITIONS`; the edge probe and the deletion are `Edges` calls and read `AQL::FILTER`. Posing the wrong one is silent — it simply never applies.

| Call | Hooked | What the scope does there |
|---|---|---|
| the source probe (`CALL = FROM`) | ✅ | a hidden source reads as absent: 404, and no link is created |
| the target probe (`CALL = TO`) | ✅ | same for the other end |
| `existEdge()` then `deleteEdge()` (`CALL = EDGES`) | ✅ | **one shared init**, so the probe and the deletion cannot disagree |
| the creation itself | ❌ | see below |

**Why the creation is left unhooked.** An `INSERT` has no `FOR` and no `FILTER`, so there is nothing to narrow — and `Edges::insertEdge()` forwards its init to the `existEdge()` uniqueness check, so a scope posed there would blind the `409` and let a duplicate through. A creation is refused upstream, by the two vertex probes. The request-scoped authorizer is still posed on it: the edge it returns holds no field a `Field::REQUIRES` refuses to the caller.

**Conditions that do not depend on the request need no subclass**: declare them once in the controller's `$init` and they reach both probes — `post()` and `delete()` used to drop that init entirely.

**A hidden edge is reported missing, never half-deleted.** Because the probe and the deletion share one init, the answer is a 404 and the edge survives — the "404 on the probe, 200 on a deletion that touched nothing" gap cannot appear here.


## `PropertyController`

Exposes **a specific property** of a document as a sub-resource. Useful for properties that have their own logic (validation, computation) without justifying a separate collection.

| Verb | Method | Trait |
|---|---|---|
| `get()` | `GET /resource/{id}/{property}` | `PropertyControllerGetTrait` |
| `patch()` | `PATCH /resource/{id}/{property}` | `PropertyControllerPatchTrait` |

```php
return
[
    Controllers::USERS_AVATAR => fn( Container $c ) => new PropertyController( $c ,
    [
        Arango::MODEL    => Models::USERS  ,
        Arango::PROPERTY => 'avatar'        ,
    ]) ,
] ;
```

### Scoping a property controller

A sub-resource route is a door onto the same document as `/resource/{id}`. If that main route is scoped — only some documents are visible to the caller — the sub-resource must be scoped too, otherwise `/resource/{id}/avatar` answers for documents `/resource/{id}` refuses to show.

`PropertyController` carries the same **authorization seat** as `DocumentsController`: it resolves the capability enforcer and the permission-subject resolver from the container, poses the request-scoped authorizer under `Arango::AUTHORIZER` (so the `Field::REQUIRES` / `AQL::REQUIRES` gates of the projection layer apply), and wraps its model reads in the [lifecycle hooks](#lifecycle-hooks).

The lib supplies the seat, never the rule. A consumer supplies the predicate:

```php
final class AvatarController extends PropertyController
{
    protected function beforeModelCall( ?Request $request , array &$init ) : void
    {
        $init[ Arango::CONDITIONS ] = [ ...( $init[ Arango::CONDITIONS ] ?? [] ) , 'doc.published == @published' ] ;
        $init[ Arango::BINDS      ] = [ ...( $init[ Arango::BINDS      ] ?? [] ) , 'published' => true ] ;

        parent::beforeModelCall( $request , $init ) ; // keeps the authorizer
    }
}
```

`Arango::CONDITIONS` lands in the query's `FILTER`, `Arango::BINDS` is merged into the bind variables — both are honoured by the model as-is, nothing else is needed.

Conditions that do not depend on the request need no subclass at all: declare them once in the controller's `$init` and they reach the read directly.

#### Where the hook runs

| Call | Hooked | What the scope does there |
|---|---|---|
| `get()` | ✅ | narrows the read |
| the `update()` of `patch()` | ✅ | narrows the write's own `FILTER`: out of scope → matches nothing → `RETURN NEW` is null → 404 |
| the post-`patch()` reload | ✅ | also a read — a write response that bypassed the scope would hand back what the scope withholds |
| the existence probe of `patch()` and of the six array operations | ✅ | reports the document missing before the operation runs |
| the five array writes themselves | ✅ | the conditions posed before the probe are in the write's own `FILTER` too: out of scope → nothing is written → 404 |

The `update()` and the probe are **both** scoped on purpose, and it is not redundant. Two queries can disagree: a document going out of scope between the probe and the write used to be updated anyway. Now the write re-checks the predicate itself, atomically, and answers 404 rather than writing.

The five array writes follow the same rule: `arrayInsert()`, `arrayMove()` and the three others [read `Arango::CONDITIONS`](../db/arrays.md#writing-under-a-condition-arangoconditions). Only `hasItem()`, which writes nothing, relies on the probe alone.

#### A filtered document answers 200, not 404

When the scope filters the document out, `get()` answers **200 with a null result** — exactly like an unknown identifier, and exactly like a visible document whose property is simply absent. The three cases are indistinguishable on purpose: answering 404 on the first two would tell a caller which one it hit, which is the inference the scope exists to prevent.

#### Without an authorization stack

No enforcer, no resolver, or no authenticated user (CLI, tests, an application that never wired auth) → no authorizer is posed and the projection layer falls open. A controller that does not subclass and does not carry the stack behaves exactly as it did before the seat existed.

## `ArrayPropertyController`

Extends [`PropertyController`](#propertycontroller) to expose the **element-level operations** of a property declared as an **embedded array field** ([`AQL::ARRAYS`](../db/arrays.md)): add, remove, move, reorder, edit an element, test its presence — on top of the inherited `get()` (read the whole array) and `patch()` (replace the whole array).

| Verb | Method | Route | Model operation |
|---|---|---|---|
| `addItem()` | `POST` | `/resource/{id}/{property}` | `arrayInsert` |
| `reorderItems()` | `PUT` | `/resource/{id}/{property}` | `arrayReorder` |
| `removeItem()` | `DELETE` | `/resource/{id}/{property}/{value}` | `arrayRemove` |
| `moveItem()` | `PATCH` | `/resource/{id}/{property}/{value}` | `arrayMove` |
| `updateItem()` | `PUT` | `/resource/{id}/{property}/{value}` | `arrayUpdate` |
| `hasItem()` | `GET` | `/resource/{id}/{property}/{value}` | `arrayContains` |

The six methods live in `ArrayPropertyControllerTrait`.

> `PATCH` and `PUT` share the **element** path, but not the same intent: the **verb** is what tells them apart — `PATCH` **moves** the element, `PUT` **edits** it. On the **property** path, `PUT` replaces the **order** of the whole array.

### Element value: URL or body

The element is resolved from the URL `{value}` placeholder (handy for **scalars**: ids, tags), otherwise from the request **body** (key `value`) — use the body for **complex** (object) values that cannot travel in a URL. `addItem` reads the value from the body (plus an optional `side` `left`/`right`); `moveItem` reads `position` from the body.

### Targeting an element by its key

When the model declares an [`Arango::ITEM_KEY`](../db/arrays.md#targeting-an-element-by-its-key-arangoitem_key) on the property, `{value}` is no longer the element: it is **its key**. That is precisely what makes an array of **objects** addressable over REST — `DELETE /playlists/42/chapters/c1` instead of a whole object in the body.

Two consequences on the HTTP side:

- `moveItem` and `updateItem` answer **`404`** when no element carries the requested key. The model turns both cases into a no-op (nothing merged, nothing reordered), so the document it returns is enough to notice: **no extra query**.
- Without an item key, `moveItem` answers **`404`** too when the list does not hold the value: it asks the server first, and writes nothing.
- The comparison is **strict**, like AQL's `==` on a document attribute. A numeric key requested from a URL (hence a string) matches nothing — neither in the database nor in the controller. Both say "not found" at the same moment.

### `updateItem`: the body IS the patch

`PUT /resource/{id}/{property}/{value}` merges a partial patch into the designated element. The request body **is** the patch, with no envelope:

```http
PUT /playlists/42/chapters/c1
Content-Type: application/json

{ "rating": 5 }
```

The verb already says the element is being edited: nothing needs to name it again in the body. The merge is partial — the patch attributes overwrite theirs, the others are kept.

### `reorderItems`: the whole order in one request

`PUT /resource/{id}/{property}` applies **a whole order at once**, where `moveItem` moves one element at a time — what a drag and drop interface needs once it knows the final order. The ordered keys travel in the **body**, under `value`, like `addItem` — the other operation targeting the **property** rather than one of its elements:

```http
PUT /invoices/42/lines
Content-Type: application/json

{ "value": [ "l3", "l1", "l2" ] }
```

A **partial** list reorders what it names and **keeps the rest**, appended behind it: an interface bug sending only a subset cannot wipe lines out. An unknown key is skipped, an empty list changes nothing. See [`arrayReorder`](../db/arrays.md#arrayreorder) for the details.

### What a write answers

By default: **the whole array property**, never the single element. An element edit renumbers its neighbours, so the array is the only truthful answer.

That stops being enough as soon as the owner document carries values **derived from** the array — a total, a count, a weight. They move on every element write, none of them can be recomputed from the array alone, and a client that needs them has no choice but to re-`GET` the document after each gesture. Two round trips per keystroke.

Two pieces answer that, and they go together:

| | What it does |
|---|---|
| `afterArrayWrite()` | a hook running **after** the write and **before** the response — where the owner's derived values are brought up to date |
| `RESPOND_WITH_OWNER` | makes the five writes answer the **owner document** instead of the array property |

```php
Controllers::INVOICE_LINES => fn( Container $c ) => new InvoiceLinesController( $c ,
[
    ArrayPropertyController::PROPERTY           => 'lines' ,
    ArrayPropertyController::RESPOND_WITH_OWNER => true ,
]) ;
```

```php
class InvoiceLinesController extends ArrayPropertyController
{
    protected function afterArrayWrite( ?Request $request , array $args , array $init , ?object $document ) : void
    {
        $this->refreshTotals( $args[ Arango::ID ] ?? null ) ;
    }
}
```

**The order is the point.** The hook writes, then the response is built — so the document answered states what the write really produced, rather than what stood one write ago. A response assembled before the hook would carry stale totals, silently, on exactly the writes that moved them.

🚨 **The owner is re-read, never handed back from the write.** An array write ends on `RETURN NEW`: the stored document, hydrated by the model's alters, but **never passed through `AQL::FIELDS`**. It carries no rebuilt `url`, ignores `Filter::TRANSLATE`, exposes stored attributes the projection filters out, and walks past the `Field::REQUIRES` gates. So the option re-reads the owner exactly as this controller's own `get()` would — same call, same projection, same scope, same gates.

⚠️ **The skin is the one `get()` would use**, not a fixed one. A surface serving its array only under a wider skin must declare that skin (`Arango::SKINS` / `Arango::SKIN_METHODS`), or the response comes back without the very property that was just written.

Two things the option leaves alone: `hasItem()` — a read, which touches nothing and reaches neither the hook nor the reload — and every failure. A `404` on an item key matching no element answers its status; the write was guarded into a no-op, so there is nothing to recompute and nothing to read back.

### Writing only if the document still allows it

An invoice no longer changes once it is sent. Checking it before the write is not enough: it may be sent in between. `beforeArrayWrite()` runs right before the write, and the conditions it adds are checked **by the write itself**.

```php
class InvoiceLinesController extends ArrayPropertyController
{
    protected function beforeArrayWrite( ?Request $request , array $args , array &$write ) : void
    {
        $write[ Arango::CONDITIONS ][]      = equal( key( 'status' , AQL::DOC ) , '@status' ) ;
        $write[ Arango::BINDS ][ 'status' ] = 'draft' ;
    }

    protected function respondNothingWritten( ?Request $request , ?Response $response , array $args , array $init ) : mixed
    {
        return $this->fail( $request , $response , HttpStatusCode::CONFLICT , 'This invoice is no longer a draft' ) ;
    }
}
```

- `$write` holds the whole write: `OWNER`, `FIELD`, `VALUE`, and `SIDE`, `POSITION` or `PATCH` depending on the operation. The value is already computed.
- These conditions apply to **the write only**. Neither `afterArrayWrite()` nor the reading of the owner document receives them: the write may have changed what they test.
- When the route finds the owner document by an attribute several documents share, all of them are written: `afterArrayWrite()` runs for each one, and the response shows the first.
- When nothing was written, `afterArrayWrite()` does not run, and the answer comes from `respondNothingWritten()`. It is a `404` by default: the library cannot tell whether the document was deleted or does not meet the conditions. Your controller can give the real reason.
- `hasItem()` writes nothing: neither method concerns it.

### A list the caller may not read

The six operations follow the lock of the list (`Field::REQUIRES`), and those of its elements. A write is always done: the right to write is the one of the route. Only the answer changes.

```php
AQL::FIELDS =>
[
    'labels'  => [ Field::REQUIRES => 'hr:read' ] ,                       // the whole list is locked
    'reviews' => [ Field::FILTER => Filter::MAP , Field::FIELDS =>        // targeted by its `id`
    [
        'id'    => [] ,
        'title' => [] ,
        'score' => [ Field::REQUIRES => 'hr:read' ] ,                     // one field of its elements is
    ]] ,
] ,
```

| Without `hr:read` | `labels` | `reviews` |
|---|---|---|
| `hasItem()` | `404`, whether the value is there or not | answers: only the `id` is read |
| a write | done, answers `null` | done, answers the list without the `score` |

The answer of a write is then a second read, the one a `PATCH` of the property already does. With the right, or without any lock, nothing changes. An operation that targets an **existing** element (`moveItem()`, `updateItem()`) still answers `404` when there is none: whoever may write must know that nothing was written.

### Error codes

| Code | When |
|---|---|
| `400 Bad Request` | the targeted property is not declared in the model's `AQL::ARRAYS` |
| `404 Not Found` | the owner document does not exist, or no longer meets the [conditions of the write](#writing-only-if-the-document-still-allows-it); or (`hasItem`) the value is absent from the array, or the caller may not read it; or (`moveItem`) the value is absent from the array; or (`moveItem`/`updateItem` by key) no element carries the requested key |
| `422 Unprocessable Entity` | the operation **does not exist** on that property: `moveItem`/`reorderItems` on a `sortedSet` field, `updateItem`/`reorderItems` on a property with no item key, or a property declared both `sortedSet` and [numbered](../db/arrays.md#numbering-the-elements-arangoposition_key) |

All six operations — `hasItem` included — run the owner existence probe first. It is the seam a [scope](#scoping-a-property-controller) acts on: an owner outside the scope is reported missing, and neither the write nor the membership answer is reached. A membership answer on a document the caller may not see would be a disclosure of its own.

**The 422 rule, in one sentence:** "this operation does not exist on that field" is a **request** the property cannot satisfy, not a server failure. The model states the rule **once** — it raises an `UnsupportedOperationException` — and the controller's shared skeleton turns every one of them into that same status. No guard is rewritten operation by operation.

> **Why `updateItem` and `reorderItems` refuse a property with no key.** For `updateItem`, the element could only be designated by a byte-for-byte copy of itself — which the patch being applied invalidates at once: the second identical call would match nothing. For `reorderItems`, without an attribute identifying the elements there is simply nothing to order. Better to refuse than to serve an operation that only works once, or not at all.

### Full wiring (model + controller + routes)

```php
use oihana\arango\controllers\ArrayPropertyController ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\enums\ArrayMode ;
use oihana\arango\routes\ArrayPropertyRoute ;
use oihana\routes\Route ;

// 1. The model declares the array field (mode + counter). Bonus: on document
//    creation (POST /playlists), `tracks` is seeded to [] automatically
//    (and `numberOfTracks` to 0).
//    An array of objects additionally declares the attribute identifying its
//    elements, which makes `{value}` addressable: Arango::ITEM_KEY => 'id'.
Models::PLAYLIST => fn( Container $c ) => new Documents( $c ,
[
    AQL::COLLECTION => 'Playlist' ,
    AQL::ARRAYS     => [ 'tracks' => [ ArrayMode::LIST , Arango::COUNTER => 'numberOfTracks' ] ] ,
]) ,

// 2. The controller, configured for the 'tracks' property.
Controllers::PLAYLIST_TRACKS => fn( Container $c ) => new ArrayPropertyController( $c ,
[
    Arango::MODEL    => Models::PLAYLIST ,
    Arango::PROPERTY => 'tracks' ,
]) ,

// 3. The routes: a single entry via ArrayPropertyRoute.
Routes::PLAYLIST_TRACKS => fn( Container $c ) => new ArrayPropertyRoute( $c ,
[
    Route::CONTROLLER_ID => Controllers::PLAYLIST_TRACKS ,
    Route::ROUTE         => '/playlists/{id}/tracks' ,
]) ,
```

Generates `POST|PUT /playlists/{id}/tracks` (addItem / reorderItems) and `DELETE|PATCH|PUT|GET /playlists/{id}/tracks/{value}` (removeItem / moveItem / updateItem / hasItem).

> `arrayPurgeRef` (remove a value from **every** document that references it) is **not** exposed over HTTP: it is a cascade operation, triggered application-side through an `afterUpdate`/`afterDelete` listener (see [Embedded array fields](../db/arrays.md#propagating-a-change-to-parent-documents)).

## `TraversalController`

Navigates a **self-referential** edge — a graph whose two ends target the same vertex collection (a category tree, an org chart, a comment thread) — and returns the traversed vertices, hydrated with the target collection's schema. A **single instance** exposes the four navigation methods; the edge is injected once through `TraversalController::EDGE`.

| Method | Verb | Route | Direction | Transitive |
|---|---|---|---|---|
| `getParent()` | `GET` | `/resource/{id}/parent` | INBOUND | no (one, or `null`) |
| `getChildren()` | `GET` | `/resource/{id}/children` | OUTBOUND | no (direct) |
| `getAncestors()` | `GET` | `/resource/{id}/ancestors` | INBOUND | yes (up to the root) |
| `getDescendants()` | `GET` | `/resource/{id}/descendants` | OUTBOUND | yes (full sub-tree) |

The transitive methods accept a `?depth=N` query parameter, clamped to `TraversalController::DEFAULT_MAX_DEPTH` (default: the full sub-tree). Vertices hydrate through the edge's target model (`Edges::get*Vertices()`), so a **query-projected field survives the traversal**.

The plural methods' envelope (children, ancestors, descendants) carries `count` **and** `total`, both equal to the number of traversed vertices: the traversal is not paginated, so `count == total`.

### Filtering the traversed vertices (`?filter=`)

All four methods accept a `?filter=` query parameter — the [same JSON DSL](../db/filter.md) as the `Documents` surface — restricting the traversal to the vertices that match:

`GET /categories/5/descendants?filter={"key":"status","op":"eq","val":"published"}` → only the published descendants.

**How it stays safe.** A traversal inlines its `FILTER` slot verbatim (a server-only knob), so the client JSON is **never** dropped in raw. It is first *compiled* by the edge model's gated engine, targeting the traversed `vertex`, into `FILTER vertex.status == @bind` — which means the two `Documents` guard rails apply unchanged:

- **Whitelist** — only the attributes declared in the edge model's `AQL::FILTERS` are filterable; an undeclared attribute is **refused** (`400`, the key named), so `?filter=` can never reach an unexposed field.
- **Readability** — a `?filter=` that is not JSON, or JSON that is neither an object nor a list, answers `400` (`The filter parameter is not valid JSON.`); it used to be ignored, and the whole traversal came back. An empty or `null` `?filter=` is still no filter.
- **Authorizer** — when an authorization stack is wired, the request authorizer gates `Field::REQUIRES` both on the compiled predicate and on the vertex projection (`returnFields()`): a hidden attribute cannot be probed through the traversal. The locks of the model of the vertices reached count, on top of those of the edges model. Without a stack it falls open (backward compatible).

**Semantics — `?filter=` hides, it does not prune.** On a transitive traversal (`ancestors` / `descendants`), a non-matching vertex is removed from the returned **flat list**, but the traversal still descends *through* it — so a matching grand-child survives even when its parent is filtered out. This is the correct behaviour for a flat list; to reconstruct a `children[]` tree from it, see the note on holes in [`buildTree()`](../edges-joins-projection.md).

### Cutting whole branches (`?prune=`)

Where `?filter=` hides a vertex but keeps descending, `?prune=` **cuts the whole branch under a non-matching vertex**. Same JSON DSL, same guard rails (whitelist + authorizer). Take `root(published) → A(published) → B(draft) → C(published)`:

| Query | Result | Why |
|---|---|---|
| `?filter={status:published}` | `root, A, C` | B hidden, but the traversal descends through it → C reappears |
| `?prune={status:published}` | `root, A` | the branch under B is cut → C is never reached |

`?prune=cond` excludes the non-matching **boundary** vertex too (its condition also joins the `FILTER`) and never walks its sub-tree — it compiles to `FILTER vertex.status == @b` **and** `PRUNE !( vertex.status == @b )`. So you get the clean sub-tree of matching vertices, no stray boundary leaves.

- **Readability** — like `?filter=`: a `?prune=` that is not JSON, or neither an object nor a list, answers `400` (`The prune parameter is not valid JSON.`); it used to be ignored, and the whole sub-tree came back. Empty or `null`: no pruning.
- **Direction** — `?prune=` is **rejected with `400`** on the inbound methods (`getParent`, `getAncestors`): pruning while climbing to the root is ill-defined. It applies to `getChildren` / `getDescendants` (on the direct `getChildren` it is a harmless no-op — there is nothing below depth 1).
- **Composes with `?filter=`** — both may be sent at once. Every condition narrows the returned set (they `AND` in the `FILTER`); only the prune one also stops the descent. E.g. `?filter={lang:fr}&prune={status:published}` returns the published sub-tree, further restricted to French vertices.

### Full wiring (edge + controller + routes)

The four sub-routes are declared in one entry with [`TraversalRoute`](../../../src/oihana/arango/routes/TraversalRoute.php), which maps each suffix to the matching controller method (via `Route::METHOD`, no magic strings) — the twin of `ArrayPropertyRoute`.

```php
use oihana\arango\controllers\TraversalController ;
use oihana\arango\routes\TraversalRoute ;
use oihana\routes\Route ;

// 1. The self-referential edge model (both ends target the same collection).
Models::CATEGORY_TREE => fn( Container $c ) => new Edges( $c ,
[
    AQL::COLLECTION => 'category_has_subcategory' ,
    // … from = to = the categories collection …
]) ,

// 2. The controller, configured with that edge.
Controllers::CATEGORIES_TRAVERSAL => fn( Container $c ) => new TraversalController( $c ,
[
    TraversalController::EDGE => Models::CATEGORY_TREE ,
]) ,

// 3. The four sub-routes, in a single entry. Register it BEFORE the generic
//    document route so the literal suffixes are matched first.
Routes::CATEGORIES_TREE => fn( Container $c ) => new TraversalRoute( $c ,
[
    Route::CONTROLLER_ID => Controllers::CATEGORIES_TRAVERSAL ,
    Route::ROUTE         => '/categories' ,
]) ,
```

Generates `GET /categories/{id:[0-9]+}/{parent|children|ancestors|descendants}`. The `{id}` placeholder is configurable via `Route::ROUTE_PLACEHOLDER`.

### Scoping the traversed vertices

`?filter=` and `?prune=` are the **caller's** levers. They cannot express "hide the vertices marked inactive, unless the caller holds that permission" — a rule the server imposes and the caller must not be able to widen.

The controller carries the same **authorization seat** as the others: the four traversals are wrapped by the [lifecycle hooks](#lifecycle-hooks), and `beforeModelCall()` runs **after** `?filter=` and `?prune=` have been compiled in, so the scope has the last word.

⚠ **The payload is not the same as on the other surfaces.** At that point `AQL::FILTER` no longer holds a JSON predicate but a **list of compiled AQL fragments** targeting the `vertex` variable, alongside their `AQL::BINDS` — because `getVertices()` reads that slot and **never** `Arango::CONDITIONS`. An override appends a *fragment*, not a predicate:

```php
final class PublicTreeController extends TraversalController
{
    protected function beforeModelCall( ?Request $request , array &$init ) : void
    {
        $init[ AQL::FILTER ] = [ ...( $init[ AQL::FILTER ] ?? [] ) , 'vertex.status == @scope' ] ;
        $init[ AQL::BINDS  ] = [ ...( $init[ AQL::BINDS  ] ?? [] ) , 'scope' => 'published' ] ;

        parent::beforeModelCall( $request , $init ) ;
    }
}
```

The fragments are joined by `&&`, and a compiled client group keeps its own parentheses, so a disjunctive `?filter=` renders as `FILTER ( a || b ) && vertex.status == @scope` — it can never degrade the scope into an alternative. A fragment you write yourself is your own responsibility: parenthesize it if it contains an `||`.

**Or compile your predicate through the gated engine.** `compileVertexPredicate()` is `protected` so a scope expressible in the [JSON DSL](../db/filter.md) can go through the same `AQL::FILTERS` whitelist and `Field::REQUIRES` gate as the client filter, instead of being hand-written AQL:

```php
$binds    = $init[ AQL::BINDS ] ?? [] ;
$fragment = $this->compileVertexPredicate( [ 'key' => 'status' , 'val' => 'published' ] , $init[ Arango::AUTHORIZER ] ?? null , $binds ) ;

if ( $fragment === null )
{
    throw new LogicException( 'the scope attribute is not declared filterable' ) ; // a wiring error, NOT "no scope"
}

$init[ AQL::FILTER ] = [ ...( $init[ AQL::FILTER ] ?? [] ) , $fragment ] ;
$init[ AQL::BINDS  ] = $binds ; // merged, never overwritten
```

Two rules when calling it: the binds are **merged** into the array you hand in, so pass (and give back) `$init[ AQL::BINDS ]`; and a `null` return means the attribute is not declared filterable — a wiring error, never "no scope", since reading it as the latter makes a mis-declared scope evaporate silently. An optional fourth argument gives the direction of the traversal (`Traversal::INBOUND` or `OUTBOUND`); without it, the locks of the models of both ends of the edge count.

**The scope joins the `FILTER`, not the `PRUNE`.** Pruning on a server-side scope would stop the walk at the first out-of-scope vertex and hide its in-scope descendants. `?prune=` remains the caller's lever, and stays rejected on the inbound traversals.

The request-scoped authorizer is posed **before** the hook (it gates the compilation of `?filter=`), so an override reads it from `$init` — which is what lets a scope be compiled under the caller's own permissions — and `parent::beforeModelCall()` reaches the trait's no-op. A caller-supplied `Arango::AUTHORIZER` still wins.

`afterModelCall( $request , $init , $result )` receives the vertices (a list) or the single vertex, and may replace them. A non-list replacement on the list verbs degrades to an empty result rather than breaking the envelope's `count`.

An out-of-scope vertex simply **disappears** from the result. No status code changes: `/parent` answers 200 with a null result, exactly as it does for a root — a 404 would tell the caller the vertex exists.

## `ConceptSchemeController`

Exposes a hierarchical thesaurus as a SKOS [`ConceptScheme`](https://www.w3.org/TR/skos-reference/#schemes): its `hasTopConcept` is the set of **roots** (the concepts that have no broader parent), assembled on the fly from the underlying `Documents` model. Read-only and generic — a single entry point, so a plain `GetRoute` is enough (no dedicated route class).

| Init key | Role | Default |
|---|---|---|
| `MODEL` | the thesaurus `Documents` model | — |
| `TITLE` | the scheme display name | `''` |
| `RELATION` | the broader relation key whose **absence** marks a root | `Oihana::BROADER` |
| `SKIN` | the skin used to project the roots | `Skin::FULL` |

It honours `?sort` (e.g. `id`, `name`, `created`, `modified`), `?search` and `?filter` on the roots — the model applies its own `SORTABLE` / `SEARCHABLE` / `AQL::FILTERS` whitelist. Nothing is persisted.

### Filtering the roots (`?filter=`)

The `?filter=` query parameter accepts the [same JSON DSL](../db/filter.md) as the `Documents` surface and narrows the roots. It is **ANDed** with the root constraint (« has no broader parent »), which always stays the first, non-negotiable operand:

`?filter={"key":"inScheme","op":"eq","val":"animals"}` → the roots **of the `animals` scheme**, conceptually `FILTER ( <is a root> ) && ( doc.inScheme == @value )`.

A client `or` group cannot loosen the scope: the URL filter enters as a **single** operand, so `["or", … ]` keeps its own parentheses — you get `root && ( a || b )`, never `root || a || b`. Same invariant as `InjectFilterTrait`.

Two guard rails, identical to the `Documents` controllers:

- **Whitelist** — only the attributes declared in the model's `AQL::FILTERS` are filterable; anything else is **refused** (`400`, the key named), so `?filter=` can never reach an undeclared field. A `?filter=` that is not JSON answers `400` too.
- **Authorizer** — when an authorization stack is wired (`CapabilityEnforcerInterface` + `PermissionSubjectResolverInterface` in the container), the request authorizer gates `Field::REQUIRES`: an attribute hidden from the caller neutralizes its predicate to `false` instead of leaking, closing the filter-oracle. Without a stack, it falls open (backward compatible).

### Scoping the roots

`?filter=` is the **caller's** lever. It cannot express "hide the concepts marked inactive, unless the caller holds that permission" — a rule the server imposes and the caller must not be able to widen.

`ConceptSchemeController` carries the same **authorization seat** as `PropertyController`: its `list()` call is wrapped by the [lifecycle hooks](#lifecycle-hooks), and the hook runs **after** `?filter=` has been folded in, so the scope always has the last word.

The lib supplies the seat, never the rule. A consumer supplies the predicate:

```php
final class PublicThesaurusController extends ConceptSchemeController
{
    protected function beforeModelCall( ?Request $request , array &$init ) : void
    {
        $scope  = [ FilterParam::KEY => 'status' , FilterParam::VAL => 'published' ] ;
        $filter = $init[ Arango::FILTER ] ?? null ;

        // ONE operand, never spliced : the client filter keeps its own parentheses.
        $init[ Arango::FILTER ] = $filter === null ? $scope : [ FilterLogic::AND , $scope , $filter ] ;

        parent::beforeModelCall( $request , $init ) ;
    }
}
```

Two levers, both honoured by `list()`:

| Lever | Shape | When |
|---|---|---|
| `Arango::FILTER` | a **structured** predicate (the same JSON DSL as `?filter=`) | the scope is expressible in the DSL — it then goes through the model's whitelist and the `Field::REQUIRES` gate |
| `Arango::CONDITIONS` | raw **AQL fragments** (`'doc.x == @x'`) + `Arango::BINDS` | anything the DSL cannot say — a sub-query, an `IN @allowed` |

⚠ Wrap, never splice. `[ FilterLogic::AND , $scope , $filter ]` keeps the caller's filter as a single operand; `[ $scope , ...$filter ]` would put the caller's `or` in head position and degrade the scope into an alternative (`scope || a || b`). Same invariant as `InjectFilterTrait`.

The request-scoped authorizer is posed **before** the hook (it gates the compilation of `?filter=`), so `parent::beforeModelCall()` reaches the trait's no-op: harmless, and the authorizer is already in place. An authorizer supplied by the caller in `$init` still wins over the one the controller builds.

`afterModelCall( $request , $init , $roots )` receives the roots and may replace them. A non-list replacement degrades to an empty `hasTopConcept` rather than breaking the envelope's `count`.

```php
use oihana\arango\controllers\ConceptSchemeController ;
use oihana\routes\http\GetRoute ;
use oihana\routes\Route ;

Controllers::CATEGORIES_SCHEME => fn( Container $c ) => new ConceptSchemeController( $c ,
[
    ConceptSchemeController::MODEL => Models::CATEGORIES ,
    ConceptSchemeController::TITLE => 'Product categories' ,
]) ,

Routes::CATEGORIES_SCHEME => fn( Container $c ) => new GetRoute( $c ,
[
    Route::CONTROLLER_ID => Controllers::CATEGORIES_SCHEME ,
    Route::ROUTE         => '/categories/scheme' ,
]) ,
```

Returns `{ "@type": "ConceptScheme", "name": "Product categories", "hasTopConcept": [ … roots … ] }`.

The response envelope also carries `count` **and** `total`, both equal to the number of top concepts (`count(hasTopConcept)`). The `/scheme` is not paginated — every root ships — so `count == total` and there is no `limit` / `offset`. Handy to show "N families" without recounting on the UI side.

## `PayloadsTrait`

**Namespace**: `oihana\arango\controllers\traits\PayloadsTrait`

Cross-cutting trait consumed by all controllers. Only takes from the body of the request the fields declared in `Arango::PAYLOAD`, with their type. Documented in detail in [Payloads](payloads.md).

## Trait summary catalog

| Trait | Family | Role |
|---|---|---|
| `DocumentsControllerListTrait` | Verb | `list()` |
| `DocumentsControllerGetTrait` | Verb | `get()` |
| `DocumentsControllerLastTrait` | Verb | `last()` |
| `DocumentsControllerCountTrait` | Verb | `count()` |
| `DocumentsControllerPostTrait` | Verb | `post()` |
| `DocumentsControllerPatchTrait` | Verb | `patch()` |
| `DocumentsControllerPutTrait` | Verb | `put()` |
| `DocumentsControllerDeleteTrait` | Verb | `delete()` |
| `DocumentsControllerUpdateTrait` | Verb | internal helper, factors `patch`/`put` |
| `PropertyControllerGetTrait` | Verb | property `get()` |
| `PropertyControllerPatchTrait` | Verb | property `patch()` |
| `PayloadsTrait` | Cross-cutting | Payload normalization and validation. |
| `InjectFilterTrait` | Extension | Transparent filter injection. |
| `InjectAuthorizerTrait` | Extension | *Authorizer* injection on *edges*/*joins*. |

## See also

- [`Documents` and `Edges` models](../models.md) — the underlying business layer.
- [HTTP filters `?filter=`](../db/filter.md) — URL syntax consumed by controllers.
- [Internal filtering](../db/filter-internal.md) — `InjectFilterTrait` and `AQL::CONDITIONS`.
- [Field projection](../projection.md) — `Skin`, `AQL::REQUIRES`, *authorizer*.
- [Symfony Console commands](../commands.md) — parallel CLI exposition.
