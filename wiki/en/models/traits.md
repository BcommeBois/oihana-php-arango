# How a model is built — the traits

You do not need this page to use a model: [Declaring a model](declaration.md) is enough. It is for you if you read the code of the library, if you add a method to a model, or if you want to reuse a single part of it.

The `Documents` class holds little more than its constructor. Everything else comes from **traits**. In PHP, a trait is a group of methods and properties a class takes in with `use`, as if they were written in it. Each trait does one thing: read a document, write the `FILTER` part of a query, run a query.

The examples use the `users` collection of [Reading documents](reading.md), with three made-up users: Alice made 12 visits, Bob 3, and Zoé none.

## The path of a call

**The situation.** We call `$users->list()`. Here are the traits at work, in order.

| Step | What happens | Trait |
|---|---|---|
| 1 | The `list()` method receives the options of the call. | `DocumentsListTrait` |
| 2 | It has the query written, with its values apart. | `ListQueryTrait` |
| 3 | `FOR` and `FILTER`: the collection, then the conditions of the model, those of the client and those of the call. | `FilteredScopeTrait`, which uses `FilterTrait`, `FacetTrait`, `SearchTrait` and `ActiveTrait` |
| 4 | `SORT`: the order. | `SortTrait` |
| 5 | `RETURN`: the fields to return. | `FieldsTrait` |
| 6 | The query leaves for ArangoDB. | `ArangoTrait` |
| 7 | Each row received becomes an object of the class of the model, then goes through its alterations. | `ArangoTrait`, with `HydrationTrait` |

Every read of `Documents` follows this path in three steps: **a method**, **a query**, **a call to the server**. The folders of the code are arranged the same way.

| Folder of [`models/traits/`](../../../src/oihana/arango/models/traits/) | What it contains |
|---|---|
| `documents/` | The methods of `Documents`. |
| `edges/` | The methods of `Edges`, and the reading of its keys. |
| `joins/` | The reading of the `AQL::JOINS` key. |
| `queries/` | The writing of a whole query. |
| `aql/` | The writing of a part of a query. |
| at the root | What serves everywhere: sending the queries, the arrays of a document, the diagnosis. |

## What the constructor does

`new Documents( $container , $init )` reads the keys of the declaration one after the other. Each trait reads its own, in a method whose name starts with `initialize`.

The order matters:

1. **The database first.** The collection needs it.
2. **The collection next.** It is created at that moment if it does not exist: see [The collection](declaration.md#the-collection).
3. **The *View* after the collection and the search fields**, which it indexes.
4. **The signals, then the caches to invalidate**, which listen to these signals.

`Edges` does the same, with one more step: it finds the models of `AQL::FROM` and `AQL::TO`, and starts listening to their deletions. This is what makes it possible to [delete the links of a deleted document](../lifecycle-signals-cascade.md#layer-1--automatic-edge-purge).

The `$declaredKeys` property keeps the list of the keys you gave. `doctor` uses it to report a [misspelt key](declaration.md#when-a-key-is-misspelt).

## Adding a method to a model

**The situation.** Several places in the code need the users who come often. We give this read a name, instead of repeating its conditions.

```php
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

class Users extends Documents
{
    public function regulars( int $min = 1 ) :array
    {
        return $this->list
        ([
            Arango::CONDITIONS => [ 'doc.visits > @min' ] ,
            Arango::BINDS      => [ 'min' => $min ] ,
        ]) ;
    }
}
```

The class is declared like `Documents`, with the same keys:

```php
$users = new Users( $container , [ AQL::COLLECTION => 'users' , /* … */ ] ) ;

$users->regulars()    ; // Alice and Bob
$users->regulars( 5 ) ; // Alice
```

You can also replace a method, and call the original one with `parent::`.

- ⚠ **A replaced method only acts on its own calls.** `upsert()` creates a document without going through `insert()`: what you add to `insert()` will not be there.
- **To react to a write, prefer a signal**: it needs no new class. See [Connecting a listener](../lifecycle-signals-cascade.md#connecting-a-listener).

### Asking for a model without naming its class

A function that receives a model can ask for the `ArangoDocumentsModel` interface, which `Documents` implements. It brings together `DocumentsModel` and `UpdateManyModel`, from `oihana/php-models`, and adds `bounds()`, `facetCounts()` and `foundRows()`. A test can then give a fake model in place of the real one.

## Reusing a single trait

A class of yours can take in a trait without being a model.

**The situation.** A nightly job only needs the text of a list query. It will send it itself.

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

    public function build( array $conditions , array &$binds = [] ) :string
    {
        return $this->buildListQuery( [ Arango::CONDITIONS => $conditions ] , $binds ) ;
    }
}

$binds = [] ;
$query = new UserStatsBatch()->build( [ 'doc.active == true' ] , $binds ) ;
// $query : FOR doc IN @@collection FILTER doc.active == true RETURN doc
// $binds : [ '@collection' => 'users' ]
```

There is no model here, no container, no connection to ArangoDB: the trait writes the query and fills `$binds`.

### Giving it fields, filters and a sort

**The situation.** The same class must accept a filter and a sort, with the same rules as a model. It then calls the `initialize…` methods of the keys it needs.

```php
use DI\Container ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\enums\filters\FilterParam ;
use oihana\arango\models\enums\filters\FilterType ;
use oihana\arango\models\traits\queries\ListQueryTrait ;

class UsersQuery
{
    use ListQueryTrait ;

    public function __construct( Container $container , array $init )
    {
        $this->container  = $container ;
        $this->collection = 'users' ;
        $this->initializeQueryID ( 'users' )
             ->initializeFields  ( $init )
             ->initializeFilters ( $init )
             ->initializeSortable( $init ) ;
    }
}

$users = new UsersQuery( $container ,
[
    AQL::FIELDS   => [ 'name' => Filter::DEFAULT , 'city' => Filter::DEFAULT ] ,
    AQL::FILTERS  => [ 'city' => FilterType::STRING ] ,
    AQL::SORTABLE => [ 'name' ] ,
]) ;

$binds = [] ;
$query = $users->buildListQuery
([
    Arango::FILTER => [ FilterParam::KEY => 'city' , FilterParam::VAL => 'Lyon' ] ,
    Arango::SORT   => '-name' ,
    Arango::LIMIT  => 10 ,
] , $binds ) ;
```

```aql
FOR doc IN @@collection
  FILTER doc.city == @users_144396
  SORT doc.name DESC
  LIMIT 10
  RETURN { name: doc.name , city: doc.city }
```

The name of the variable starts with the identifier given, and ends with a random number. `$binds` holds its value, "Lyon".

### The pitfalls

- **Without `initializeQueryID()`, PHP raises an error**: the `$queryId` property has no value.
- **With `AQL::FIELDS`, the class needs the container**, in `$this->container`. Without declared fields, it does without.
- **The trait sends nothing.** To run the query, give it to a model: see [Running your own query](reading.md#running-your-own-query).
- ⚠ **Not every trait stands on its own.** `BoundsQueryTrait` and `FacetCountsQueryTrait` expect the class to take in `AQLQueryTrait` and `ConditionsTrait` too, for their filters and their conditions. `ListQueryTrait`, `GetQueryTrait`, `LastQueryTrait`, `CountQueryTrait`, `ExistQueryTrait` and `UpsertQueryTrait` can be used alone.
- **`CountQueryTrait` and `ExistQueryTrait` do not declare `$collection`.** Add the property to your class.

## All the traits, by folder

### At the root — what serves everywhere

| Trait | What it brings |
|---|---|
| `ArangoTrait` | Creates the collection, and sends the queries: `getDocuments()`, `getObject()`, `getFirstResult()`, `streamDocuments()`, `foundRows()`, `explain()`… |
| `AQLQueryTrait` | Gathers the traits of `aql/` that write a read: conditions, search, facets, groups, sort, limit. |
| `DoctorTrait` | `diagnose()` and `repair()`: compares the database with the declaration. |
| `DocumentsArrayTrait` | The methods of the arrays stored in a document: `arrayInsert()`, `arrayRemove()`, `arrayMove()`… See [Embedded array fields](../db/arrays.md). |
| `HydrationTrait` | Reads `AQL::HYDRATION`: how a row becomes an object. |
| `VerticesTrait` | Keeps the two models of an `Edges`, `AQL::FROM` and `AQL::TO`. |

### `documents/` — the methods of `Documents`

| Trait | The methods |
|---|---|
| `DocumentsListTrait` | `list()`, `explainList()` |
| `DocumentsStreamTrait` | `stream()` |
| `DocumentsGetTrait` | `get()` |
| `DocumentsLastTrait` | `last()` |
| `DocumentsCountTrait` | `count()` |
| `DocumentsExistTrait` | `exist()`, `existIn()`, `existByKey()` |
| `DocumentsBoundsTrait` | `bounds()` |
| `DocumentsFacetCountsTrait` | `facetCounts()`, `facetCount()` |
| `DocumentsInsertTrait` | `insert()` |
| `DocumentsUpdateTrait` | `update()`, `updateDate()` |
| `DocumentsUpdateManyTrait` | `updateMany()` |
| `DocumentsReplaceTrait` | `replace()` |
| `DocumentsUpsertTrait` | `upsert()` |
| `DocumentsRepsertTrait` | `repsert()` |
| `DocumentsDeleteTrait` | `delete()` |
| `DocumentsTruncateTrait` | `truncate()` |
| `DocumentsMethodsTrait` | Gathers all the previous ones, and prepares the signals. |
| `OnUpdateRelations` | Writes the links of a document after `insert()`, `update()`, `replace()`, `upsert()` and `repsert()`: see [`Arango::RELATIONS`](declaration.md#writing-the-links-of-a-document-along-with-it--arangorelations). |

### `edges/` and `joins/` — the links

| Trait | What it brings |
|---|---|
| `EdgesInsertTrait` | `insertEdge()` |
| `EdgesExistTrait` | `existEdge()`, `existEdgeFrom()`, `existEdgeTo()`, `hasOutboundVertex()`, `hasInboundVertex()`, `hasAnyVertex()` |
| `EdgesCountTrait` | `countEdges()`, `countVertices()` and its three shortcuts, `countBrokenEdges()` |
| `EdgesDeleteTrait` | `deleteEdge()`, `deleteEdgeFrom()`, `deleteEdgeTo()`, `deleteEdges()` |
| `EdgesGetTrait` | `getVertices()` and its six shortcuts |
| `PrepareTraversalTrait` | Prepares the starting point and the direction of a traversal. |
| `EdgesFromTrait`, `EdgesToTrait` | Read `AQL::FROM` and `AQL::TO`, and listen to the deletions of these models. |
| `OnDeleteVertex` | Deletes the links of a deleted document, and the documents at the other end if `AQL::PURGE` asks for it. |
| `EdgesPurgeTrait` | Reads `AQL::PURGE`. |
| `EdgesTrait` | Reads `AQL::EDGES`, the key by which a `Documents` model declares its links. |
| `JoinsTrait` | Reads `AQL::JOINS`. |

### `queries/` — a whole query

| Trait | The query |
|---|---|
| `ListQueryTrait` | A list, or grouped rows. |
| `GetQueryTrait` | A document. |
| `LastQueryTrait` | The last document. |
| `CountQueryTrait` | The number of documents. |
| `ExistQueryTrait` | The number of values found, each counted once. |
| `BoundsQueryTrait` | The smallest and the largest value. |
| `FacetCountsQueryTrait` | The number of documents by value. |
| `UpsertQueryTrait` | The write of `upsert()` and `repsert()`. |
| `FilteredScopeTrait` | The beginning the list, the count, the facets and the bounds have in common. Thanks to it, they bear on the same documents. |

### `aql/` — a part of a query

| Trait | What it writes or reads |
|---|---|
| `FieldsTrait` | `RETURN`: the fields of `AQL::FIELDS`, by skin and by permission. See [AQL field projection](../projection.md). |
| `FilterTrait` | The conditions of `?filter=`. See [Filters](../db/filter.md). |
| `FacetTrait` | The conditions of `?facets=`. See [Facets](../db/facets.md). |
| `SearchTrait` | The search of `?search=`, and the *View*. See [Search](../db/search/README.md). |
| `SortTrait` | `SORT`: the order asked for, the default order, the distance. See [Sorting](../db/sort.md). |
| `GroupTrait` | `COLLECT`: the groups and their calculations. |
| `LimitTrait` | `LIMIT`: how many documents, and from which one. |
| `BoundTrait` | Reads `AQL::BOUNDS`. See [Bounds](../db/bounds.md). |
| `ActiveTrait` | The condition on the `active` attribute, if the model declares `Arango::ACTIVABLE`. |
| `AqlConditionsTrait` | The conditions added to a write by `Arango::CONDITIONS`. |
| `IndexHintTrait` | The index advised to a list, or imposed on it. See [Indexes](../indexes.md). |
| `PrepareDocumentTrait` | The document to write: its dates, its empty values, its keys to remove. |
| `BindTrait` | Keeps a value apart from the query, and returns the name of its variable. |

### `aql/filters/` — one trait per type of filter

| Trait | What it handles |
|---|---|
| `HasFilterString`, `HasFilterNumber`, `HasFilterBoolean`, `HasFilterDate`, `HasFilterGeo`, `HasFilterArray` | An attribute declared `FilterType::STRING`, `FilterType::NUMBER`, `FilterType::BOOL`, `FilterType::DATE`, `FilterType::GEO` or `FilterType::ARRAY`. |
| `HasFilterConditions` | Several filters joined by "and", "or", "not". |
| `HasHierarchicalFilter` | A dotted key, such as `address.city`, which goes through an object, an array or a link. |
| `HasFilterDocumentation` | `documentFilterPaths()`: the list of the keys the model allows to filter. |

### `aql/facets/` — one trait per type of facet

| Trait | What it handles |
|---|---|
| `HasFacetField` | `Facet::FIELD` |
| `HasFacetIn` | `Facet::IN` |
| `HasFacetList` | `Facet::LIST` |
| `HasFacetListField` | `Facet::LIST_FIELD` and `Facet::LIST_FIELD_SORTED` |
| `HasFacetArrayComplex` | `Facet::ARRAY_COMPLEX` |
| `HasFacetEdge`, `HasFacetEdgeAggregate`, `HasFacetEdgeComplex` | `Facet::EDGE`, `Facet::EDGE_AGGREGATE`, `Facet::EDGE_COMPLEX` |
| `HasFacetJoin`, `HasFacetJoinAggregate`, `HasFacetJoinComplex` | `Facet::JOIN`, `Facet::JOIN_AGGREGATE`, `Facet::JOIN_COMPLEX` |
| `HasFacetSimpleConditions`, `HasFacetAggregateConditions`, `HasFacetComplexConditions` | The conditions several of the traits above write the same way. |

### Those that come from elsewhere

A model also takes in traits from other `oihana` libraries, and one from the `cache/` folder:

| Trait | Where it comes from | What it brings |
|---|---|---|
| `HasInsertSignals`, `HasUpdateSignals`, `HasReplaceSignals`, `HasUpsertSignals`, `HasDeleteSignals`, `HasTruncateSignals` | `oihana/php-models` | The [six pairs of signals](../lifecycle-signals-cascade.md#the-six-lifecycle-signals). |
| `SchemaTrait`, `AlterDocumentTrait` | `oihana/php-models` | The class of the documents, and their alterations. |
| `BindsTrait`, `ConditionsTrait` | `oihana/php-models` | The values and the conditions the model imposes. |
| `ContainerTrait`, `ConfigTrait`, `LazyTrait`, `QueryIDTrait`, `SortDefaultTrait`, `ToStringTrait` | `oihana/php-traits` | The container, the configuration, and small settings. |
| `DebugTrait` | `oihana/php-logging` | The log. |
| `DefaultLangTrait` | `oihana/php-controllers` | The default language, to sort a translated text. |
| `InvalidatesOnWriteTrait` | [`cache/`](../../../src/oihana/arango/cache/) folder | Reads [`Arango::INVALIDATES`](../lifecycle-signals-cascade.md#invalidating-dependent-caches-arangoinvalidates). |

## See also

- [`Documents` and `Edges` models](../models.md) — the entry page, and the list of the methods.
- [Declaring a model](declaration.md) — all the keys these traits read.
- [AQL helpers](../db/helpers.md) — the functions that write each piece of AQL.
- [Building an AQL query step by step](../aql/aql-building-queries.md) — writing a query without a model.
