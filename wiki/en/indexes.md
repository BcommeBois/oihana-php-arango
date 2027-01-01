# Indexes and collection management

This page covers **collection and index management** on the framework side: how to create, drop, inspect; which index type to choose for the need; and the recommended *lazy* declaration pattern via `AQL::INDEXES` on a model.

The detail of **properties** of each `*IndexOptions` class is in the [AQL options reference](options.md#index-options--optionsindexes). The detail of **methods** `collection*` and `*Index` is in the [Quickstart `ArangoDB`](db/quickstart.md#manage-collections). This page focuses on **how to choose** and **how to deploy**.

## Choose an index type

ArangoDB exposes six index types usable by the framework. The right choice depends on access pattern, volume, and uniqueness constraints.

| Type | When to use | Typed fields | Caveat |
|---|---|---|---|
| `persistent` | Lookups by equality or range on a field. Uniqueness constraints (email, business identifier). | scalars, dates | Blocks writes during creation (unless `inBackground: true`). |
| `ttl` | Automatic document expiration (sessions, tokens, caches). | one date or timestamp field | The document is removed as soon as `field < now - expireAfter`. |
| `geo` | Geospatial queries (distance, *within bounding box*). | `[lat, lng]` or GeoJSON coordinates | Different from `geo_legacy`; use `geoJson: true` for the standard format. |
| `mdi` | Multi-dimensional lookups (timestamp + status + region simultaneously). | several fields | Complex to size; measure before adopting. |
| `vector` | Similarity search (*embeddings*, *cosine*). ArangoDB 3.12+. | float-array field | Requires Enterprise edition for some Faiss features. |
| `fulltext` *(deprecated)* | Simple text search. | one string field | Replaced by ArangoSearch views — avoid for new features. |

For advanced text search (linguistic analyzers, BM25, facets), prefer **ArangoSearch views** rather than a `fulltext` index. The client layer wraps both analyzers and views — see [clients/arangosearch.md](clients/arangosearch.md). For full-text on a **single** collection, the client layer also exposes an `InvertedIndex` ([clients/indexes.md](clients/indexes.md#invertedindex--modern-full-text-310)) that a model can also declare in `AQL::INDEXES` (see below).

## Management methods

`ArangoDB` exposes four methods for indexes, via [`CollectionManagementTrait`](../../src/oihana/arango/db/traits/CollectionManagementTrait.php).

| Method | Description |
|---|---|
| `createIndex( $collection , $options )` | Creates an index. Accepts a raw array, an `IndexOptions` instance (auto-serialized) or a client definition (`InvertedIndex`, `GeoIndex`…). Returns the server definition or `null` on error. |
| `dropIndex( $collection , $indexHandle )` | Drops an index by its *handle* (of the form `collection/index-id`). |
| `getIndex( $collection , $indexId )` | Returns an index definition. |
| `getIndexes( $collection )` | Lists all indexes of a collection. |

```php
use oihana\arango\db\options\indexes\PersistentIndexOptions ;

$index           = new PersistentIndexOptions() ;
$index->fields   = [ 'email' ] ;
$index->unique   = true        ;
$index->sparse   = true        ;
$index->name     = 'idx_users_email_unique' ; // optional but recommended for debug

$db->createIndex( 'users' , $index ) ;
```

> Always name an index (`name`) — otherwise ArangoDB generates one automatically and it becomes hard to identify in *logs* and admin tools.

## Recommended pattern — *lazy* declaration via `AQL::INDEXES`

Rather than manually calling `createIndex()` in a migration script, declare indexes in the model's `AQL::INDEXES`. They are automatically created **on first instantiation** of the model (and so on the first API call in production), only if they don't already exist.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\options\indexes\IndexOptions ;
use oihana\arango\db\options\indexes\PersistentIndexOptions ;
use oihana\arango\db\options\indexes\TTLIndexOptions ;

return
[
    Models::SESSIONS => fn( Container $container ) => new Documents( $container ,
    [
        AQL::COLLECTION => 'sessions'        ,
        AQL::DATABASE   => Databases::ARANGO ,
        AQL::INDEXES    =>
        [
            // Unique tokenHash lookup
            new PersistentIndexOptions
            ([
                IndexOptions::NAME   => 'idx_sessions_tokenHash' ,
                IndexOptions::FIELDS => [ 'tokenHash' ] ,
                IndexOptions::UNIQUE => true ,
                IndexOptions::SPARSE => true ,
            ]) ,

            // Automatic expiration
            new TTLIndexOptions
            ([
                IndexOptions::NAME         => 'idx_sessions_ttl' ,
                IndexOptions::FIELDS       => [ 'expiresAt' ] ,
                IndexOptions::EXPIRE_AFTER => 0 ,
            ]) ,
        ] ,
    ]) ,
] ;
```

> The `*IndexOptions` constructor accepts an **associative array** (keys = `IndexOptions::*` constants), applied by reflection — no need to instantiate then set each property one by one.

`AQL::INDEXES` expects a **list** (`IndexOptions[]`, client definitions such as `InvertedIndex`, or raw definitions). As a convenience a **single** `IndexOptions` or definition is accepted in place of a one-element list (a raw array always stays the list) — normalization is centralized in `ArangoTrait::initializeIndexes()`, so every consumer (lazy provisioning, `doctor`) always sees a list. An inverted index has no options class : it is declared through its client definition, `new InvertedIndex( fields : [ 'title' ] , name : 'byTitle' )`.

Advantages:

- **No separate migration script** — indexes follow the model.
- **Idempotent** — if the index already exists with the same name, `createIndex()` is a *no-op*.
- **Versioned with the code** — the index definition lives in the same DI *definition* as the collection.

Limit: creating a heavy `persistent` index can **block writes** for several minutes on a large collection. For this case, pass `inBackground: true` in the options.

> ⚠️ **Lazy provisioning only creates indexes when the collection is created.** An index added to `AQL::INDEXES` of an **already existing** collection is **never** created lazily (no error — queries silently fall back to full scans). The [`arangodb doctor`](commands/arangodb.md#doctor--structure-health-check) command reconciles the gap: `doctor` reports it, `doctor --apply` creates it (`--force` to rebuild a drifted index). To declare indexes **per collection**, independently of the models (several models on one collection), see the [collection-level index registry](commands/arangodb.md#indexes-declared-per-collection-autonomous-registry).

> 🚨 **An index the server refuses is named.** `createIndex()` answers `null` and leaves a warning saying what the server answered ; the lazy provisioning adds a log error naming the index and its collection — `The index "byOwner" of the collection "tasks" could not be created`. Without it, the collection was born without one of its indexes, and nothing pointed at it before the next `doctor`.

## Stored values — `storedValues`

A `persistent` index may keep, beside its fields, other attributes of the document : they serve neither a lookup nor a sort, but a query that needs nothing else is served **without reading a single document**. It is what turns an index that filters into one that also answers the sort or the tiebreak of a page.

```php
new PersistentIndexOptions
([
    IndexOptions::NAME          => 'byOwner' ,
    IndexOptions::FIELDS        => [ 'owner' ] ,
    IndexOptions::STORED_VALUES => [ 'due' , '_key' ] , // read in the index, never in the document
]) ;
```

> 🚨 The key is spelled `IndexOptions::STORED_VALUES` (`'storedValues'`). The former constant `STORED_VALUE` (`'storedValue'`, singular) filled nothing : the constructor ignores an unknown key, and the index was born without its stored values.

> ⚠️ ArangoDB **does not consider** `storedValues` when deciding whether an index already exists : asking again for an index of the same fields with other stored values answers the existing index, unchanged. `doctor` says so (« drop + recreate required »), and `doctor --apply --force` rebuilds it.

### When the database does not take the index that stores the right values

🚨 **The `storedValues` do not count when the optimizer chooses an index.** It estimates the cost of the filter and of the sort, then takes off 2 % per field of the index beyond the first. Between two indexes that serve the same filter equally well, it therefore takes the one with the most **fields**, even when the other one spares opening the documents.

```php
AQL::INDEXES =>
[
    new PersistentIndexOptions
    ([
        IndexOptions::NAME   => 'byOwner' ,
        IndexOptions::FIELDS => [ 'kind' , 'owner' , 'due' , '_key' ] , // 4 fields
    ]) ,
    new PersistentIndexOptions
    ([
        IndexOptions::NAME          => 'byDue' ,
        IndexOptions::FIELDS        => [ 'kind' , 'due' , '_key' ] ,    // 3 fields
        IndexOptions::STORED_VALUES => [ 'priority' , 'state' ] ,
    ]) ,
]
```

The list of the tasks of one `kind`, sorted by `priority`, finds everything it needs to sort in `byDue`. The optimizer takes `byOwner` nonetheless, and opens every task to read its priority. Moving the two stored values to the end of the fields is enough :

```php
IndexOptions::FIELDS => [ 'kind' , 'due' , '_key' , 'priority' , 'state' ] , // 5 fields : chosen
```

- The index keeps the same information and the same order : after `_key`, which is unique, a field has nothing left to settle.
- The list of a single `owner` still takes `byOwner` : its index serves two conditions instead of one, a gap far wider than 2 %.
- ⚠️ Move, do not copy : ArangoDB refuses an attribute both in `fields` and in `storedValues`.
- ⚠️ This is an internal rule of ArangoDB, read in the code of the versions 3.11.0, 3.12.4 and 3.12.9 : it may change. It only affects the response time, never the answer. The `EXPLAIN` says which index a query takes ([explain-and-profiling.md](db/explain-and-profiling.md)).
- An index that already exists is rebuilt with `doctor --apply --force`.

## Imposing an index on the lists of a model — `AQL::INDEX_HINT`

The optimizer chooses an index from estimates, and an estimate can be wrong in the direction that costs : a list narrowed on a very selective value and ordered on another field may be read through the index of the order, every document walked to keep a handful. The `EXPLAIN` says which index a query takes ([explain-and-profiling.md](db/explain-and-profiling.md)) ; when it takes the wrong one, the model can impose the right one :

```php
new Documents( $container ,
[
    AQL::COLLECTION       => 'tasks' ,
    AQL::INDEX_HINT       => 'byOwnerDue' ,   // a name, or a list of names in order of preference
    AQL::FORCE_INDEX_HINT => true ,           // optional : an error rather than another index
]) ;
```

| Query | What its `FOR` loop receives |
|---|---|
| the list | `OPTIONS {"forceIndexHint":true,"indexHint":"byOwnerDue"}` |
| the count, the facet counts, the bounds | `OPTIONS {"indexHint":"byOwnerDue"}` — a preference, never forced |
| a search through the View (`?search=`) | nothing : a View knows no `indexHint` |

- 🔑 **Nothing declared, nothing changed** : the query is the one it was, to the character.
- 🔑 **The same index for the four queries**, because they share their loop : a list and its count read the same set.
- 🚨 **But the list alone forces it.** An index may serve the list for its **sort** alone (`[ due ]` for « the tasks of one owner, by due date ») ; the count, the facet counts and the bounds sort nothing, and such an index is one they cannot use : forced, the server refuses the query (« could not use index hint to serve query », measured). They receive it as a preference, which the optimizer takes whenever the index serves their filter.
- ⚠️ **`forceIndexHint` makes the list fail when the index is missing** or cannot serve it. Declare the index in `AQL::INDEXES` before imposing it. Without `forceIndexHint`, a missing index is a preference the optimizer sets aside.
- Imposing an index **changes the path, never the answer** : the same documents, in the same order, the same count — what the live essay `IndexHintIntegrationTest` checks.

## What `doctor` compares

`doctor` (and `indexesDiff()`) compares every **declared** key with what the server answers ; a key the server adds without it being declared is not read. Two rules follow :

- an options class sends, for its risky keys, **only what is declared** (see the [options reference](options.md#index-options--optionsindexes)) — otherwise the comparison reads a difference nobody wanted ;
- **a number is compared by its value**, not by its PHP type : a lifetime declared `315361825.0` comes back from the server as the integer `315361825`, and a strict comparison announced a « drop + recreate » for a compliant index (measured).

The live essay `IndexDeclarationsIntegrationTest` creates every index type through its options class and checks that the comparison reads **no** difference right after.

## Class catalog by type

Detailed in [AQL options reference — Index options](options.md#index-options--optionsindexes). Summary of available classes:

| Class | Index type produced |
|---|---|
| `IndexOptions` | Abstract base (don't instantiate directly) |
| `PersistentIndexOptions` | `persistent` |
| `TTLIndexOptions` | `ttl` |
| `GeoIndexOptions` | `geo` |
| `MDIIndexOptions` | `mdi`, `mdi-prefixed` (through `type`) |
| `VectorIndexOptions` | `vector` |

All these classes:

- Inherit from `IndexOptions` (and therefore from the common properties `fields`, `name`, `type`).
- Implement `JsonSerializable` — `json_encode($options)` produces the JSON consumed by the ArangoDB engine.
- Add type-specific properties (`expireAfter` for TTL, `geoJson` for Geo, `params` for Vector...).

## Use cases by type

### Unique lookup — `persistent` + `unique`

```php
$idx           = new PersistentIndexOptions() ;
$idx->fields   = [ 'email' ] ;
$idx->unique   = true        ;
$idx->sparse   = true        ;

$db->createIndex( 'users' , $idx ) ;
```

The `sparse: true` option excludes documents where `email` is absent — useful to not block insertion of accounts being invited where the email is not yet defined.

### Composite — `persistent` multi-field

```php
$idx           = new PersistentIndexOptions() ;
$idx->fields   = [ 'status' , 'createdAt' ] ; // order matters
$idx->name     = 'idx_orders_status_created' ;

$db->createIndex( 'orders' , $idx ) ;
```

The field order determines which queries benefit from the index. An index on `[status, createdAt]` speeds up `FILTER status == @s AND createdAt > @d` but not `FILTER createdAt > @d` alone (prefix lookups only).

### Automatic expiration — `ttl`

```php
$ttl              = new TTLIndexOptions() ;
$ttl->fields      = [ 'expiresAt' ] ;
$ttl->expireAfter = 0               ; // expires as soon as expiresAt < now
$ttl->name        = 'idx_sessions_ttl' ;

$db->createIndex( 'sessions' , $ttl ) ;
```

The field must be a Unix timestamp (in seconds) or an ISO 8601 date. The expiration scan runs periodically server-side (every 30 seconds by default).

### Geospatial — `geo` + GeoJSON

```php
$geo          = new GeoIndexOptions() ;
$geo->fields  = [ 'location' ] ;
$geo->geoJson = true            ;
$geo->name    = 'idx_places_geo' ;

$db->createIndex( 'places' , $geo ) ;
```

Documents:

```json
{ "name": "Eiffel Tower", "location": { "type": "Point", "coordinates": [2.2945, 48.8584] } }
```

Typical query:

```aql
FOR p IN places
  FILTER GEO_DISTANCE([2.3522, 48.8566], p.location) < 5000  // < 5 km from Paris
  RETURN p
```

### Similarity search — `vector`

```php
$vec          = new VectorIndexOptions() ;
$vec->fields  = [ 'embedding' ] ;
$vec->params  =
[
    'dimension'    => 768          ,
    'metric'       => 'cosine'     ,
    FaithParam::N_LISTS => 1000     ,
] ;
$vec->name = 'idx_documents_vector' ;

$db->createIndex( 'documents' , $vec ) ;
```

The dimension must exactly match the vector size. The metric (`cosine`, `l2`, `innerProduct` — since ArangoDB 3.12.6) depends on the *embedding* model used to generate the vector. The server must run with `--experimental-vector-index`, or it refuses to create the index.

## Runtime inspection

```php
// List all indexes of a collection
$indexes = $db->getIndexes( 'users' ) ;

foreach ( $indexes as $idx )
{
    echo $idx[ 'id' ] . ' (' . $idx[ 'type' ] . ')' . PHP_EOL ;
}
```

Useful for *doctor* commands or admin reports. The list always includes implicit indexes (`primary` on `_key`, `edge` on `_from`/`_to` for *edge collections*).

## Best practices

- **Always name indexes** (`name`) for debug and tracking.
- **`inBackground: true`** on production collections with frequent writes.
- **Sparse when relevant** — `sparse: true` reduces index size if many documents lack the field.
- **`unique: true` sparingly** — increases write cost (validation).
- **Monitor selectivity** via `getIndexes()` + `estimates` (option to enable on `PersistentIndexOptions`).
- **No index on never-filtered fields** — every index costs space and write performance.

## See also

- [Quickstart `ArangoDB`](db/quickstart.md#manage-indexes) — `createIndex` / `dropIndex` / `getIndex` / `getIndexes` methods.
- [AQL options reference — Index options](options.md#index-options--optionsindexes) — property details per class.
- [Declaring a model](models/declaration.md#the-collection) — the `AQL::INDEXES` key, and the other keys of the collection.
- [Client-side indexes](clients/indexes.md) — the typed `readonly` index classes (`PersistentIndex`, `GeoIndex`, `TtlIndex`, `MDIIndex`, `VectorIndex`, `InvertedIndex`, `FulltextIndex`) used directly against `/_api/index`.
- [Official ArangoDB documentation — Working with indexes](https://docs.arangodb.com/stable/index-and-search/indexing/working-with-indexes/).
