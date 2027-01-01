# `Documents` and `Edges` models

The [`src/oihana/arango/models/`](../../src/oihana/arango/models/) folder provides the **high-level layer** of the framework: two pivot classes (`Documents` and `Edges`) that expose full CRUD, filtering, pagination, sorting, search, facets, *skin* projection, *edges* and *joins* — all the richness of a REST resource in a single definition.

The classes are composed by aggregating **~50 single-responsibility traits**. Each model is instantiated with a PSR-11 container and a configuration array using the [`AQL::*`](enums.md#aql) keys, which parameterizes the target collection, projection, filters, *edges*, etc.

## Overview

| Class | Role | Extends |
|---|---|---|
| `Documents` | Generic model for an ArangoDB **document** collection. | — |
| `Edges` | Specialization for an **edge** collection (`_from` vertex → `_to` vertex). | `Documents` |

Both classes consume the `traits/` sub-folder traits massively, each covering one responsibility (`DocumentsGetTrait`, `FilterTrait`, `SortTrait`, ...). You can consume an isolated trait for a specific use case without inheriting all of `Documents` — see [Fine composition](#fine-composition--reuse-an-isolated-trait).

## The `Documents` class

### Instantiation

```php
use oihana\arango\models\Documents ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Filter ;

$users = new Documents( $container ,
[
    AQL::COLLECTION   => 'users'                  ,
    AQL::DATABASE     => Databases::ARANGO        ,
    AQL::SCHEMA       => User::class              ,
    AQL::FIELDS       =>
    [
        Prop::_KEY    => Filter::DEFAULT  ,
        Prop::EMAIL   => Filter::DEFAULT  ,
        Prop::CREATED => Filter::DATETIME ,
        Prop::ACTIVE  => Filter::BOOL     ,
    ] ,
    AQL::FILTERS      =>
    [
        Prop::CREATED => FilterType::DATE   ,
        Prop::EMAIL   => FilterType::STRING ,
        Prop::ACTIVE  => FilterType::BOOL   ,
    ] ,
    AQL::SEARCHABLE   => [ Prop::EMAIL                          ] ,
    AQL::SORTABLE     => [ Prop::ID => Prop::_KEY , Prop::EMAIL ] ,
    AQL::SORT_DEFAULT => Prop::CREATED                            ,
]) ;
```

The container is used to resolve dependencies declared by service identifier: `DATABASE` resolves to an [`ArangoDB`](db/quickstart.md) instance, `SCHEMA` designates a mapping class, etc.

### Full `AQL::*` key catalog

| Key | Type | Role |
|---|---|---|
| `AQL::COLLECTION` | `string` | Target ArangoDB collection name. |
| `AQL::DATABASE` | `string` | DI identifier of the [`ArangoDB`](db/quickstart.md) service. |
| `AQL::SCHEMA` | `class-string\|Closure\|SchemaResolver` | Schema class for hydration (`Thing` or hydratable), or what picks it from the document (see [below](#one-class-per-type-of-document--schemaresolver)). |
| `AQL::FIELDS` | `array` | Exposed fields and their [`Filter::*`](enums.md#types) (see [Field](getting-started/glossary.md#field)). |
| `AQL::SKIN_FIELDS` | `array` | Per-skin alternative projections (`skin => fields` table, see [projection.md](projection.md#at-the-model-level--one-projection-per-skin-for-the-root)). |
| `AQL::FILTERS` | `array` | Fields filterable from URL and their `FilterType::*` (see [filter.md](db/filter.md)). |
| `AQL::SEARCHABLE` | `array` | Fields `?search=` operates on. |
| `AQL::SORTABLE` | `array` | Sort whitelist for `?sort=` (see [Sorting](db/sort.md)). |
| `AQL::SORT_DEFAULT` | `string` | Default sort in grammar format ([`sortKeys`](helpers.md)). |
| `AQL::SORT_TIEBREAK` | `string` | Criterion closing the order, appended last to every sort (see [Sorting](db/sort.md)). |
| `AQL::EDGES` | `array` | *Edge* definitions (see [edges-joins-projection.md](edges-joins-projection.md)). |
| `AQL::JOINS` | `array` | *Join* definitions (same page). |
| `AQL::RESOLVE` | `array` | Internal *edges* not exposed (used for cascade). |
| `AQL::REQUIRES` | `string\|array` | Permission required to expose an *edge*/*join*. |
| `AQL::FACETS` | `array` | Facet definitions (`?facet=`). |
| `AQL::ARRAYS` | `array` | Embedded array fields and their mode/counter (see [arrays.md](db/arrays.md)). |
| `AQL::ALTERS` | `array` | Post-query transformations on returned documents. |
| `AQL::INDEXES` | `array` | Indexes to create on first instantiation (lazy). |
| `AQL::INDEX_HINT` | `string\|array` | Index (or list of indexes, in order of preference) handed to the optimizer for the list, the count, the facet counts and the bounds (see [indexes.md](indexes.md#imposing-an-index-on-the-lists-of-a-model--aqlindex_hint)). |
| `AQL::FORCE_INDEX_HINT` | `bool` | Makes the index of `AQL::INDEX_HINT` mandatory — on the **list** alone. |
| `AQL::CONDITIONS` | `array` | Server-side injected AQL conditions (see [filter-internal.md](db/filter-internal.md)). |
| `AQL::BINDS` | `array` | Default values of the *bind variables*: every read receives them, the call has the last word. |

### One class per type of document — `SchemaResolver`

A collection may hold documents of several types. A `SchemaResolver` (`oihana/php-schema`) reads the type in the document and gives its class:

```php
AQL::SCHEMA => new SchemaResolver
(
    key     : Prop::ADDITIONAL_TYPE ,
    map     : [ Book::getSchemaType() => Book::class , Movie::getSchemaType() => Movie::class ] ,
    default : CreativeWork::class
) ,
```

⚠ **A property the class does not declare disappears from the response**, and the class is picked from the document **as read**: a read that does not project the key of the type (`Arango::QUERY_FIELDS`) gets the default class. That one must therefore declare every property those reads expect. [`doctor`](commands/arangodb.md#the-notes) reports the fields of the model its classes do not declare, and fails when a class does not exist.

### A vertex is read with its own model

On an `Edges` model, `AQL::SCHEMA`, `AQL::HYDRATION` and `AQL::ALTERS` describe **the edge**. A vertex read by `getVertices()` and its variants is a document of the model at the other end — `AQL::TO` outbound, `AQL::FROM` inbound, or the `AQL::TARGET` of the call — and that model says how to read it: its schema, its hydration mode, its alters, as its own `get()` would. The alters receive the `$init` of the call as their context.

- The `AQL::SCHEMA` given to the call wins over the one of the model.
- Without a known model (`Traversal::ANY` without `AQL::TARGET`), or in a raw read (`AQL::RAW`), the vertex is served as read: a plain object, no alter, unless the call gives a schema.
- ⚠ A traversal picks no skin: it projects **every** field of the model. An alter that reads the database again for each document therefore does so for each vertex too.

### Sorting — `AQL::SORTABLE` / `AQL::SORT_DEFAULT` / `AQL::SORT_TIEBREAK`

Sorting (`?sort=` and `?near=`) has its own **dedicated page**: [Sorting](db/sort.md). The essentials:

- **Fail-closed** — `AQL::SORTABLE` resolves each `?sort=` key to an AQL field (three mixable notations: indexed shorthand, alias, associative). A key outside the whitelist is **silently dropped**; **`null` (no whitelist) = nothing is sortable** (never "everything"). `AQL::SORT_DEFAULT` goes through the same whitelist and must therefore name declared keys.
- **Total order** — `AQL::SORT_TIEBREAK` appends, last, the criterion that **closes** the order, to every sort including an explicit `?sort=` (unless it already names it). Without it, paginating on a non-unique key may serve one document twice and another never. `null` by default: the mechanism is opted into model by model.
- **Permission** — a sort key may be **gated** (`Field::REQUIRES`), inherited from the field read or declared explicitly, so a field hidden from reading is not sortable (no sort oracle).

The three notations, the permission gate and distance sorting `?near=` are detailed in [Sorting](db/sort.md).

### Main methods

| Method | Returns | Description |
|---|---|---|
| [`list( $init )`](models/reading.md#list--read-several-documents) | `array` | Paginated, filtered, sorted list. |
| [`get( $init )`](models/reading.md#get--read-a-document) | `?object` | Single document by key. |
| [`last( $init )`](models/reading.md#last--read-the-last-document) | `?object` | The last modified document (or by `Arango::PROPERTY`) among the ones `list()` reads for the same `$init`. |
| [`count( $init )`](models/reading.md#count--count-documents) | `int` | Number of documents matching the filters. |
| [`exist( $init )`](models/reading.md#exist--know-whether-a-document-exists) | `bool` | Existence of one or several values of `_key`, or of the attribute `Arango::KEY`. All of them must be found; one is enough with `Arango::MATCH => ArrayComparator::ANY`. |
| [`existIn( $values , $match , $init )`](models/reading.md#exist--know-whether-a-document-exists) | `bool` | Existence of several `_key`: all of them by default, only one with `ArrayComparator::ANY`. |
| [`existByKey( $key , $init )`](models/reading.md#exist--know-whether-a-document-exists) | `bool` | Existence of the document of this `_key`. |
| [`insert( $init )`](models/writing.md#insert--create-a-document) | `?object` | New document insertion. |
| [`update( $init )`](models/writing.md#update--change-a-document) | `?object` | Partial update. |
| [`updateMany( $init )`](models/writing.md#updatemany--change-several-documents-all-or-none) | `array` | Update of several documents, all or none. |
| [`replace( $init )`](models/writing.md#replace--replace-a-document) | `?object` | Full replacement. |
| [`upsert( $init )`](models/writing.md#upsert--create-or-change) | `?object` | Insert or update depending on existence. |
| [`repsert( $init )`](models/writing.md#repsert--create-or-replace) | `?object` | Insert or replace depending on existence. |
| [`delete( $init )`](models/writing.md#delete--delete-documents) | `null\|array\|object` | Removal of one or several documents (cascade on *edges* if declared). What is returned depends on what is deleted. |
| [`truncate()`](models/writing.md#truncate--empty-the-collection) | `bool` | Empties the collection. Returns `false` when it was not emptied. |
| [`stream( $init )`](models/reading.md#stream--read-the-documents-one-by-one) | `Generator` | Lazy iteration (useful for large volumes). |
| [`foundRows()`](models/reading.md#foundrows--the-total-of-a-list-in-pages) | `int` | *Full count* after a paginated `list`: the total of the last read **of this model**. The queries its alterations (`Alter::MAP`, `Alter::GET`…) run through other models do not change it. |
| [`bounds( $init )`](models/reading.md#bounds--the-smallest-and-the-largest-value) | `array` | The smallest and the largest value of the attributes asked for. |
| [`facetCounts( $init )`](models/reading.md#facetcounts--count-by-value) | `array` | Number of documents per value, for each facet asked for. |
| [`facetCount( $dimension , $init )`](models/reading.md#facetcounts--count-by-value) | `array` | The same thing for a single facet, as "value => count". |

Each method accepts an `$init` array with `Arango::*` keys (different from the definition's `AQL::*`) that overrides behavior per call: `Arango::VALUE`, `Arango::LIMIT`, `Arango::OFFSET`, `Arango::SKIN`, `Arango::SORT`, `Arango::FILTER`, etc.

```php
$users->list([
    Arango::LIMIT  => 50              ,
    Arango::OFFSET => 0               ,
    Arango::SORT   => '-created,email' ,
]) ;

$users->get( [ Arango::VALUE => 'abc' , Arango::SKIN => Skin::FULL ] ) ;

$total = $users->count( [ Arango::FILTER => [ 'key' => 'active' , 'val' => true ] ] ) ;
```

### Reading, counting and summing up documents

[Reading documents](models/reading.md) explains each method that reads, with its query, what it returns, its options and its pitfalls: `list()`, `foundRows()`, `stream()`, `get()`, `last()`, `count()`, `exist()`, `bounds()` and `facetCounts()`. The page also explains how to run your own query, which options each method reads, and the [cursor options](models/reading.md#cursor-options--arangocursor_options) (`Arango::CURSOR_OPTIONS`): the batch size, the memory and the time of a read.

### Creating, changing and deleting documents

[Writing documents](models/writing.md) explains each method that writes, with its query, what it returns, what the listeners receive and its pitfalls: `insert()`, `update()`, `updateDate()`, `updateMany()`, `replace()`, `upsert()`, `repsert()`, `delete()` and `truncate()`. The page also explains their common settings: the dates `created` and `modified`, the empty values, and the AQL expressions.

The contract of `updateMany()` is `UpdateManyModel` (`oihana/php-models`), which `ArangoDocumentsModel` extends.

## The `Edges` class

Extends `Documents` with four specifics:

1. **`AQL::FROM` and `AQL::TO`** declare the vertex models on each side of the edge. An insertion does not check that both documents exist.
2. **Dedicated traits**: `EdgesGetTrait`, `EdgesCountTrait`, `EdgesInsertTrait`, `EdgesDeleteTrait`, `EdgesPurgeTrait`, `EdgesExistTrait`, plus `EdgesFromTrait` and `EdgesToTrait` which expose the automatic cascade.
3. **Cascade by signal**: a `Documents::delete()` on a vertex emits an `afterDelete` signal captured by `EdgesFromTrait`/`EdgesToTrait`, which remove the edges of the deleted vertex. The edge model must be loaded by then: see [Automatic edge purge](lifecycle-signals-cascade.md#layer-1--automatic-edge-purge).
4. **`AQL::PURGE`**: also removes the documents at the other end of the edges (see [Directional purge](lifecycle-signals-cascade.md#layer-2--directional-purge-of-linked-documents-purge)). To empty an edge collection, call `truncate()`.

```php
use oihana\arango\models\Edges ;

$userHasRoles = new Edges( $container ,
[
    AQL::COLLECTION => 'user_has_roles'   ,
    AQL::DATABASE   => Databases::ARANGO  ,
    AQL::FROM       => Models::USERS      ,
    AQL::TO         => Models::ROLES      ,
]) ;
```

### Creating, reading, counting and deleting links

[The links between documents](models/edges.md) explains each method of `Edges`, with its query and what it returns: `insertEdge()`, `existEdge()`, `countEdges()`, `deleteEdge()`, `deleteEdges()`, `getVertices()`, `countVertices()`, `hasOutboundVertex()` and `countBrokenEdges()`.

## Trait architecture

The framework's core. The ~50 traits are grouped into four families, each under a `traits/` sub-folder.

### CRUD traits `documents/` (15 traits)

One trait per operation. `DocumentsMethodsTrait` is an *umbrella* that aggregates everything, consumed by the `Documents` class.

| Trait | Method exposed |
|---|---|
| `DocumentsListTrait` | `list()` |
| `DocumentsGetTrait` | `get()` |
| `DocumentsLastTrait` | `last()` |
| `DocumentsCountTrait` | `count()` |
| `DocumentsExistTrait` | `exist()` |
| `DocumentsInsertTrait` | `insert()` |
| `DocumentsUpdateTrait` | `update()` |
| `DocumentsUpdateManyTrait` | `updateMany()` |
| `DocumentsReplaceTrait` | `replace()` |
| `DocumentsUpsertTrait` | `upsert()` |
| `DocumentsRepsertTrait` | `repsert()` |
| `DocumentsDeleteTrait` | `delete()` (with *edges* cascade) |
| `DocumentsTruncateTrait` | `truncate()` |
| `DocumentsStreamTrait` | `stream()` |
| `DocumentsMethodsTrait` | *Aggregates the above* |

### CRUD traits `edges/` (9 traits)

Target the specifics of an edge collection (`_from`/`_to` vertices).

| Trait | Method exposed |
|---|---|
| `EdgesGetTrait` | `getVertices()`, `getOutboundVertices()`, `getInboundVertices()`, `getAnyVertices()`, and their `getFirst…Vertex()` variants |
| `EdgesCountTrait` | `countEdges()`; `countVertices()` and its variants; `countBrokenEdges()`, the edges to a deleted document |
| `EdgesExistTrait` | `existEdge()`, `existEdgeFrom()`, `existEdgeTo()`, and `has…Vertex()` |
| `EdgesInsertTrait` | `insertEdge()` |
| `EdgesDeleteTrait` | `deleteEdge()`, `deleteEdgeFrom()`, `deleteEdgeTo()`, `deleteEdges()` |
| `EdgesPurgeTrait` | None: it reads the `AQL::PURGE` declaration |
| `EdgesFromTrait` | Source vertex `afterDelete` hook |
| `EdgesToTrait` | Target vertex `afterDelete` hook |
| `EdgesTrait` | None: it reads the `AQL::EDGES` declaration, the one of `Documents` |

### *Query builders* traits `queries/` (6 traits)

Generate the AQL text of a read operation. Independent from the high-level model: you can consume them in a custom service or controller to produce AQL without going through `Documents`.

| Trait | Produces |
|---|---|
| `ListQueryTrait` | Query `FOR ... [FILTER ...] [SORT ...] [LIMIT ...] RETURN ...` |
| `GetQueryTrait` | Single-document retrieval query |
| `LastQueryTrait` | Variant with reverse sort + `LIMIT 1` |
| `CountQueryTrait` | Counts the documents found (`RETURN LENGTH(FOR ... RETURN 1)`) |
| `ExistQueryTrait` | Counts the values found, each one once (`RETURN DISTINCT doc._key`) |
| `UpsertQueryTrait` | Parameterized `UPSERT` query |

### AQL composition traits `aql/` (10 + 22 sub-traits)

The big functional block: each trait brings one capability (filtering, sorting, search, projection, *binds*, ...).

| Trait | Brings |
|---|---|
| `FieldsTrait` | Builds the `RETURN { ... }` by routing each field to its [*field builder*](db/helpers.md#field-builders--fields-sub-folder). |
| `FilterTrait` | Converts `?filter=` JSON to `FILTER ...` AQL with *binds*. |
| `SortTrait` | Converts `?sort=` text grammar to `SORT ...`. |
| `SearchTrait` | Converts `?search=` to a multi-field `LIKE` filter (case-insensitive) over the `AQL::SEARCHABLE` fields. |
| `LimitTrait` | Pagination `LIMIT offset, count`. |
| `BindTrait` | Centralized *bind variable* accumulation. |
| `FacetTrait` | Facet generation (field aggregations). |
| `PrepareDocumentTrait` | Document validation and normalization before insert/update. |
| `ActiveTrait` | Helper to filter on the `active` field. |

**`aql/filters/` sub-traits** (8 traits): route filters by type — `HasFilterString`, `HasFilterNumber`, `HasFilterDate`, `HasFilterBoolean`, `HasFilterArray`, `HasFilterDocumentation`, `HasFilterConditions`, `HasHierarchicalFilter`.

**`aql/facets/` sub-traits** (7 traits) and **`aql/fields/`** (7 traits): specializations for facet and projection richness.

## Fine composition — reuse an isolated trait

The point of fine composition: you can inherit from a trait without consuming the whole `Documents` machinery. Example — a *batch* service that just needs to produce a `LIST` query:

```php
use oihana\arango\enums\Arango ;
use oihana\arango\models\traits\queries\ListQueryTrait ;

class UserStatsBatch
{
    use ListQueryTrait ;

    public function __construct()
    {
        $this->collection = 'users' ;
        $this->initializeQueryID( 'user_stats' ) ; // the prefix of the variables of the query
    }

    public function build( array $conditions , array &$binds = [] ) : string
    {
        return $this->buildListQuery( [ Arango::CONDITIONS => $conditions ] , $binds ) ;
    }
}

$binds = [] ;
$query = new UserStatsBatch()->build( [ 'doc.active == true' ] , $binds ) ;
// $query : FOR doc IN @@collection FILTER doc.active == true RETURN doc
// $binds : [ '@collection' => 'users' ]
```

No `Documents`, no container, no connection to ArangoDB: the trait writes the query and fills `$binds`, running them is up to you.

## DI integration

A typical convention: one file per model under `api/definitions/@arango/`. Each file returns an array of DI definitions.

```php
// api/definitions/@arango/models/users.php
use DI\Container ;
use oihana\arango\models\Documents ;

return
[
    Models::USERS => fn( Container $c ) => new Documents( $c ,
    [
        AQL::COLLECTION   => 'users'                  ,
        AQL::DATABASE     => Databases::ARANGO        ,
        AQL::SCHEMA       => User::class              ,
        AQL::FIELDS       => [ /* ... */ ]            ,
        AQL::FILTERS      => [ /* ... */ ]            ,
        AQL::SEARCHABLE   => [ /* ... */ ]            ,
        AQL::EDGES        => [ /* ... */ ]            ,
        AQL::SORT_DEFAULT => descKey( Prop::CREATED ) ,
    ]) ,
] ;
```

On the consumer side (controller, command, other model), the model resolves by its identifier:

```php
$users = $container->get( Models::USERS ) ;
$list  = $users->list( [ Arango::LIMIT => 50 ] ) ;
```

The recommended pattern is to keep *definitions* **flat** (one file = one model = one DI service) — composition happens by reference in `AQL::EDGES` and `AQL::JOINS`, never by inheritance between definition files.

## Lifecycle and hooks

CRUD operations go through lifecycle hooks consumable by subclassing or controller *traits*:

| Hook | Phase | Typical use |
|---|---|---|
| `beforeModelCall( $request , array &$init )` | Before each controller CRUD operation. | Filter injection, custom *authorizer* (the default is already posed by the base), cross-cutting validation. |
| `afterModelCall( $request , array &$init , mixed &$result )` | After each operation. | Response enrichment, *logging*, *audit*. |
| `afterDelete` (*signal*) | After a vertex `delete()`. | Edge cascade (`EdgesFromTrait`/`EdgesToTrait`). |

`beforeModelCall`/`afterModelCall` hooks come from the `ModelCallTrait` controller-side trait (cf. [Slim controllers](controllers/README.md)). The `afterDelete` signal comes from the [`oihana/php-signals`](getting-started/dependencies.md#oihanaphp-signals) *bus*.

> The table above only shows `afterDelete`; the models actually expose **6 signal pairs** (`before*`/`after*` for insert, update, replace, upsert, delete, truncate) and a **directional delete cascade** (edge purge + linked-document purge `Purge::INBOUND`/`OUTBOUND`/`BOTH`). All of it is detailed in [Signals & cascade](lifecycle-signals-cascade.md): [what a listener receives](lifecycle-signals-cascade.md#what-a-listener-receives), how to [refuse a write](lifecycle-signals-cascade.md#refusing-a-write), and the [writes that tell nobody](lifecycle-signals-cascade.md#the-writes-that-tell-nobody).

## See also

- [Field projection](projection.md) — `Field::SKINS` (also honored on nested sub-fields), `AQL::SKIN_FIELDS`, `AQL::REQUIRES`, `Field::ALTERS`.
- [Edge and join projection](edges-joins-projection.md) — `AQL::EDGES`, `AQL::JOINS`, `Field::SCOPE`, `Filter::WRAP`, hierarchical traversals.
- [Search & filtering](db/search-and-filtering.md) — overview of the 3 levers (`?search` / `?filter` / `?facets`).
- [HTTP search `?search=`](db/search/README.md) — multi-field `LIKE` search.
- [HTTP filters `?filter=`](db/filter.md) — URL filter syntax, `alt` transformations, operators.
- [HTTP facets `?facets=`](db/facets.md) — multi-select and relation existentials/aggregates.
- [Embedded array fields](db/arrays.md) — `AQL::ARRAYS`, atomic mutation of an array inside a document.
- [Internal filtering](db/filter-internal.md) — `AQL::CONDITIONS` + `AQL::BINDS` for server-only conditions.
- [Slim controllers](controllers/README.md) — HTTP exposition of the model.
- [Enums reference](enums.md#aql) — `AQL`, `Filter`, `Skin`, `Traversal` consumed here.
- [Client-side CRUD](clients/documents.md) — the lower-level layer this model is built on.
- [Client-side AQL](clients/aql.md) — `aql()` helper and lazy `Cursor` semantics underneath `prepare/execute`.
- [Quickstart `ArangoDB`](db/quickstart.md) — the underlying low-level layer.
