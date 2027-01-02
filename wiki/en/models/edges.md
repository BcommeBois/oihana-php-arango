# The links between documents — `Edges`

An `Edges` model stores the links between two collections: which user has which role, which book is on which shelf. ArangoDB calls these links *edges*. Each one is a small document, with a start (`_from`), an end (`_to`), and the attributes you give it.

All the examples of this page start from the same invented data:

- the `users` collection holds three users, Alice, Bob and Zoé. Their keys (`_key`) are `alice`, `bob` and `zoe`;
- the `roles` collection holds two roles: `admin`, whose name (`name`) is "Administrator", and `editor`, whose name is "Editor";
- the `user_has_roles` collection holds the links, which say which user has which role, and since when (`since`). Zoé has no role.

| Link | `since` |
|---|---|
| Alice → `admin` | `2019-03-01` |
| Alice → `editor` | `2024-06-01` |
| Bob → `admin` | *(missing)* |

The `$userHasRoles` model reads and writes these links:

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Edges ;

$userHasRoles = new Edges( $container ,
[
    AQL::COLLECTION => 'user_has_roles' ,
    AQL::FROM       => $users , // the model of the start documents
    AQL::TO         => $roles , // the model of the end documents
]) ;
```

## The methods at a glance

| I want to… | Method |
|---|---|
| create a link | [`insertEdge()`](#insertedge--create-a-link) |
| know whether a link exists | [`existEdge()`](#existedge--know-whether-a-link-exists), `existEdgeFrom()`, `existEdgeTo()` |
| count links | [`countEdges()`](#countedges--count-links) |
| delete a link, or the ones on one side of a document | [`deleteEdge()`](#deleteedge--delete-a-link), `deleteEdgeFrom()`, `deleteEdgeTo()` |
| delete all the links of one or several documents | [`deleteEdges()`](#deleteedges--delete-all-the-links-of-a-document) |
| read the linked documents | [`getVertices()`](#getvertices--read-the-linked-documents) and its six shortcuts |
| count the linked documents | [`countVertices()`](#countvertices--count-the-linked-documents) and its three shortcuts |
| know whether two documents are linked | [`hasOutboundVertex()`](#hasoutboundvertex--know-whether-two-documents-are-linked), `hasInboundVertex()`, `hasAnyVertex()` |
| count the broken links | [`countBrokenEdges()`](#countbrokenedges--count-the-broken-links) |

The `…Edge` methods read the **links**. The `…Vertices` and `…Vertex` methods follow the links and read the **documents** at the end; ArangoDB calls them *vertices*.

An `Edges` model is also a `Documents` model: `get()`, `list()`, `update()` and the others read and write the links like any document.

## `insertEdge()` — create a link

`insertEdge()` links two documents, and refuses to create the same link twice.

**The situation.** Zoé becomes an `editor`. The date is noted on the link.

```php
$userHasRoles->insertEdge( 'zoe' , 'editor' , [ 'since' => '2026-09-01' ] ) ;
```

The third argument carries the attributes of the link. The fourth one carries the options.

### How it works

1. You give the key of the start document and the key of the end document. Both are required.
2. The model completes each key with the name of its collection: `zoe` becomes `users/zoe`.
3. A first query looks for an existing link. If there is one, the method throws a `409` error and stops there.
4. The model tells the listeners of `beforeInsert`.
5. A second query creates the link. The model adds the `created` and `modified` dates to it.
6. It tells the listeners of `afterInsert`, with the created link.

### The queries it produces

The first one counts the links that already exist:

```aql
RETURN LENGTH(
  FOR doc IN @@collection
    FILTER doc._from == @from && doc._to == @to
    RETURN 1
)
```

The second one writes the link and returns it:

```aql
INSERT @insert INTO @@collection
RETURN NEW
```

### What you get

Each row starts again from the three links above.

| What I write | What happens | What I get |
|---|---|---|
| `insertEdge( 'zoe' , 'editor' )` | the link is created | this link |
| `insertEdge( 'alice' , 'admin' )` | nothing: the link already exists | a `409` error (`Error409`) |
| `insertEdge( 'alice' , 'admin' , [] , [ AQL::UNIQUE => false ] )` | a second link Alice → `admin` is created | this second link |
| `insertEdge( '' , 'admin' )` | nothing | an `InvalidArgumentException` |

### The options

| Option | What it does |
|---|---|
| `AQL::UNIQUE` | `true` by default: refuses a link that already exists. `false`: does not look, and creates the link. |
| `AQL::FILTER` and `AQL::BINDS` | Say which existing link counts as a duplicate. |
| `Arango::OPTIONS` | The options of the `INSERT`: `overwriteMode`, `waitForSync`… See [`InsertOptions`](../options.md#options-per-operation). |
| `Arango::TOUCH` | `false`: writes neither `created` nor `modified`, the link keeps [the dates you give it](writing.md#the-dates--arangotouch). |

**The situation.** Alice can receive the `admin` role several times, but not twice on the same date.

```php
$userHasRoles->insertEdge( 'alice' , 'admin' , [ 'since' => '2026-09-01' ] ,
[
    AQL::FILTER => [ 'doc.since == @since' ] ,
    AQL::BINDS  => [ 'since' => '2026-09-01' ] ,
]) ;
// the link of 2019 does not have this date: it does not count as a duplicate, the new link is created
```

### What the listeners receive

| Signal | What `data` contains |
|---|---|
| `beforeInsert` | `null`: nothing is written yet. |
| `afterInsert` | The created link. `null` when the `overwriteMode: "ignore"` option kept a link that already had this key. |

When the link already exists, the `409` error comes before the signals: no listener is told.

### The pitfalls

- **The method does not check that both documents exist.** `insertEdge( 'unknown' , 'admin' )` creates a link that starts from nowhere. [`countBrokenEdges()`](#countbrokenedges--count-the-broken-links) counts these links.
- **Two calls at the same moment can create the same link twice.** The search and the write are two separate queries. Only a unique index on `_from` and `_to` prevents it: see [Indexes](../indexes.md).

## `existEdge()` — know whether a link exists

`existEdge()` answers yes or no: does this link exist?

**The situation.** Before showing a button, we want to know whether Alice is an `admin`.

```php
$userHasRoles->existEdge( 'alice' , 'admin' ) ; // true
```

The query counts the links it finds, like the first query of `insertEdge()`. The method returns `true` when there is at least one. It writes nothing, and tells no listener.

| What I write | The question asked | What I get |
|---|---|---|
| `existEdge( 'alice' , 'admin' )` | Is Alice an `admin`? | `true` |
| `existEdge( 'zoe' )` or `existEdgeFrom( 'zoe' )` | Does Zoé have a role? | `false` |
| `existEdge( null , 'admin' )` or `existEdgeTo( 'admin' )` | Is anyone an `admin`? | `true` |
| `existEdge()` | Does the collection hold a link? | `true` |

It reads the same [options](#the-options-of-a-search-for-links) as `countEdges()` and `deleteEdge()`.

**The pitfall.** The method reads the link, not the documents. If the `editor` role was deleted and the link remained, `existEdge( 'alice' , 'editor' )` still answers `true`. To check that the document is there, use [`hasOutboundVertex()`](#hasoutboundvertex--know-whether-two-documents-are-linked).

## `countEdges()` — count links

`countEdges()` counts the links between two documents, of a single document, or of the whole collection.

```php
$userHasRoles->countEdges( 'alice' ) ; // 2
```

```aql
RETURN LENGTH(
  FOR doc IN @@collection
    FILTER doc._from == @from
    RETURN 1
)
```

| What I write | What is counted | What I get |
|---|---|---|
| `countEdges( 'alice' )` | the links that start from Alice | `2` |
| `countEdges( null , 'admin' )` | the links that end at `admin` | `2` |
| `countEdges( 'zoe' )` | the links that start from Zoé | `0` |
| `countEdges()` | all the links | `3` |

### The options of a search for links

`existEdge()`, `countEdges()` and `deleteEdge()` read the same options. With the same options, what one finds is what the other deletes.

| Option | What it does |
|---|---|
| `AQL::FILTER` | Conditions the link must also meet. |
| `AQL::BINDS` | The values of these conditions. |
| `AQL::OPERATOR` | `Logic::AND` by default: the link joins both documents. `Logic::OR`: it touches one or the other. |
| `AQL::DOC_REF` | The name of the link in the query, `doc` by default. Your conditions must use the same name. |

**The situation.** We want to know how many roles would be removed, before removing them.

```php
$old =
[
    AQL::FILTER => [ 'doc.since < @date' ] ,
    AQL::BINDS  => [ 'date' => '2020-01-01' ] ,
] ;

$userHasRoles->countEdges( 'alice' , null , $old ) ; // 1
$userHasRoles->deleteEdge( 'alice' , null , $old ) ; // deletes that link
```

⚠ A condition is written as it is in the query. Never put a value received from a client in it: pass it through `AQL::BINDS`.

## `deleteEdge()` — delete a link

`deleteEdge()` deletes the link between two documents, or all the links that start from a document, or all the ones that end at it.

**The situation.** Alice changes jobs: she must no longer be an `admin`, but she stays an `editor`.

```php
$userHasRoles->deleteEdge( 'alice' , 'admin' ) ;
```

### How it works

1. You give the key of the start document, the key of the end document, or only one of them.
2. The model completes each key with the name of its collection: `alice` becomes `users/alice`. An identifier that is already complete is kept as it is.
3. It tells the listeners of `beforeDelete`.
4. A single query looks for the links and deletes them.
5. It tells the listeners of `afterDelete`, with the list of the deleted links.

### The query it produces

```aql
FOR doc IN @@collection
  FILTER doc._from == @from && doc._to == @to
  REMOVE { _key: doc._key } IN @@collection
  RETURN OLD
```

| Part | What it does |
|---|---|
| `FOR doc IN @@collection` | Goes through the links of `user_has_roles`. |
| `FILTER …` | Keeps the one that starts from `users/alice` and ends at `roles/admin`. |
| `REMOVE …` | Deletes it. |
| `RETURN OLD` | Returns the link as it was before being deleted. |

If you only give the start, the `FILTER` only tests `doc._from`. If you only give the end, it only tests `doc._to`.

### What you get

Each row starts again from the three links above.

| What I write | What is deleted | What I get |
|---|---|---|
| `deleteEdge( 'alice' , 'admin' )` | Alice → `admin` | this link |
| `deleteEdge( 'alice' )` | both links of Alice | **only one** of them |
| `deleteEdge( 'alice' , null , [ AQL::FIRST => false ] )` | both links of Alice | the list of both |
| `deleteEdge( null , 'admin' )` | Alice → `admin` and Bob → `admin` | **only one** of them |
| `deleteEdge( 'zoe' )` | nothing: Zoé has no link | `null` |
| `deleteEdge( 'zoe' , null , [ AQL::FIRST => false ] )` | nothing | `[]` |
| `deleteEdge()` | nothing | an `InvalidArgumentException` |

`deleteEdgeFrom( 'alice' )` is another way to write `deleteEdge( 'alice' )`, and `deleteEdgeTo( 'admin' )` another way to write `deleteEdge( null , 'admin' )`.

### The options

`AQL::FIRST` belongs to `deleteEdge()` alone: `true` by default, the method returns a single link; `false`, it returns them all. The query does not change.

The others are the [options of a search for links](#the-options-of-a-search-for-links): `AQL::FILTER`, `AQL::BINDS`, `AQL::OPERATOR` and `AQL::DOC_REF`.

**The situation.** The roles Alice received before 2020 are removed, and we want to know which ones.

```php
$removed = $userHasRoles->deleteEdge( 'alice' , null ,
[
    AQL::FILTER => [ 'doc.since < @date' ] ,
    AQL::BINDS  => [ 'date' => '2020-01-01' ] ,
    AQL::FIRST  => false ,
]) ;
// FILTER doc.since < @date && doc._from == @from
// $removed: the list, with a single link, Alice → admin
```

### What the listeners receive

| Signal | What `data` contains |
|---|---|
| `beforeDelete` | `null`: nothing is deleted yet. |
| `afterDelete` | The list of **all** the deleted links, even when the method returns only one. `[]` when no link was found. |

When `deleteEdge()` is called without any document or condition, the exception comes before the signals: no listener is told.

### The pitfalls

- **With a single document, several links can disappear.** Yet the method returns only one. Add `AQL::FIRST => false` to know them all.
- **A missing attribute passes the "smaller than" test.** For ArangoDB, a missing attribute is `null`, and `null` is smaller than any text. With the condition `doc.since < @date`, `deleteEdge( null , 'admin' , … )` therefore also deletes the link of Bob, which has no date. Add the condition `doc.since != null` to keep it.
- **Only the link is deleted.** Alice and the `admin` role stay in place. To delete the linked documents too, see [the directional purge](../lifecycle-signals-cascade.md#layer-2--directional-purge-of-linked-documents-purge): it starts from the deletion of a document, not of a link.
- **To empty the whole collection**, call `truncate()`. `deleteEdge()` refuses to do it.

## `deleteEdges()` — delete all the links of a document

`deleteEdges()` deletes the links that start from a document **and** the ones that end at it. It also accepts several documents.

**The situation.** Alice's account is closed. All her links are removed, without deleting Alice.

```php
$userHasRoles->deleteEdges( 'alice' ) ; // returns the list of both deleted links
```

```aql
FOR doc IN @@collection
  FILTER ( doc._from IN [ @id ] || doc._to IN [ @id ] )
  REMOVE { _key: doc._key } IN @@collection
  RETURN OLD
```

This is the method the library itself calls when a linked document is deleted: see [the automatic purge](../lifecycle-signals-cascade.md#layer-1--automatic-edge-purge).

| What I write | What is deleted | What I get |
|---|---|---|
| `deleteEdges( 'alice' )` | both links of Alice | the list of both |
| `deleteEdges( [ 'alice' , 'bob' ] )` | the links of Alice and Bob | the list of all three |
| `deleteEdges( 'admin' , [ AQL::CONTEXT => AQL::TO ] )` | the links that touch the `admin` role | the list of both |
| `deleteEdges( 'roles/admin' )` | the same ones | the same list |
| `deleteEdges( 'zoe' )` | nothing | `[]` |
| `deleteEdges( [] )` | nothing | an `InvalidArgumentException` |

It always returns a list. It also reads `AQL::FILTER`, `AQL::BINDS` and `AQL::DOC_REF`, like `deleteEdge()`.

**What the listeners receive.** `beforeDelete` carries `null`, and `afterDelete` the list of the deleted links, as for `deleteEdge()`. With an empty list, the exception comes before the signals: no listener is told.

**The pitfall.** A key on its own is completed with the **start** collection. `deleteEdges( 'admin' )` therefore looks for `users/admin`, finds nothing, and returns `[]` without any error. For an end document, give `AQL::CONTEXT => AQL::TO` or the complete identifier.

## `getVertices()` — read the linked documents

`getVertices()` follows the links of a document, and returns the documents at the end.

**The situation.** We show the roles of Alice, then the list of the administrators.

```php
$userHasRoles->getOutboundVertices( 'alice' ) ; // the roles of Alice: "Editor" and "Administrator"
$userHasRoles->getInboundVertices ( 'admin' ) ; // the users who have the admin role: Bob and Alice
```

### Choosing the direction

A link has a direction: it starts from a user and ends at a role. It can be followed that way, backwards, or both ways.

| Shortcut | Same as | We start from | We get |
|---|---|---|---|
| `getOutboundVertices( 'alice' )` | `getVertices( Traversal::OUTBOUND , 'alice' )` | a user | their roles |
| `getInboundVertices( 'admin' )` | `getVertices( Traversal::INBOUND , 'admin' )` | a role | its users |
| `getAnyVertices( 'alice' )` | `getVertices( Traversal::ANY , 'alice' )` | one or the other | the linked documents, whatever the direction |

The third one is mostly useful when a collection links documents of the same kind, like categories with each other.

`getFirstOutboundVertex()`, `getFirstInboundVertex()` and `getFirstAnyVertex()` return a single document instead of a list.

### The query it produces

```aql
WITH roles
FOR vertex IN OUTBOUND @startVertex @@edgeCollection
  FILTER vertex != null
  RETURN { _key: vertex._key , name: vertex.name }
```

| Part | What it does |
|---|---|
| `WITH roles` | Announces the collection the links lead to. ArangoDB needs it when it runs on several servers. |
| `FOR vertex IN OUTBOUND …` | Starts from `users/alice` and follows the links of `user_has_roles`. `vertex` is the document at the end. |
| `FILTER vertex != null` | Leaves out a link whose document was deleted. |
| `RETURN …` | Returns the fields the model of the roles declares in `AQL::FIELDS`. |

A linked document is read **as its own model reads it**: its fields, its default sort, its class and its alterations. The `AQL::SCHEMA`, `AQL::HYDRATION` and `AQL::ALTERS` keys of the `Edges` model describe the link. With `getAnyVertices()`, the documents can come from both collections: they are returned as they are stored.

### What you get

| What I write | What I get |
|---|---|
| `getOutboundVertices( 'alice' )` | the list of both roles |
| `getFirstOutboundVertex( 'alice' )` | a single role |
| `getOutboundVertices( 'zoe' )` | `[]` |
| `getFirstOutboundVertex( 'zoe' )` | `null` |
| `getOutboundVertices()` | an `InvalidArgumentException`: a start document is required |

### The options

| Option | What it does |
|---|---|
| `AQL::FILTER` and `AQL::BINDS` | Conditions on the linked document, named `vertex`, and their values. |
| `AQL::EDGE_REF` | Gives a name to the link, to use it in the conditions and in `AQL::RETURN`. |
| `AQL::VERTEX_REF` or `AQL::DOC_REF` | Changes the name of the linked document: see [below](#naming-the-linked-document--aqlvertex_ref). |
| `AQL::SORT` | The order, for example `'vertex.name ASC'`. Replaces the default sort of the linked model. |
| `AQL::LIMIT` and `AQL::OFFSET` | How many documents to return, and how many to skip before. |
| `AQL::FIRST` | `true`: returns a single document. This is what the `getFirst…` shortcuts do. |
| `AQL::RETURN` | What the query returns, in place of the fields of the model. |
| `AQL::RAW` | `true`: returns the documents as they are stored. |
| `AQL::SCHEMA` | The class of the documents returned, in place of the one of the linked model. |
| `AQL::MIN_DEPTH` and `AQL::MAX_DEPTH` | Follows the links over several levels. By default, only one. |
| `AQL::TARGET` | The model that reads the documents, useful with `getAnyVertices()`. |
| `AQL::ANY_REF` | With `getAnyVertices()`, the collection that completes a key on its own: `AQL::FROM` by default, or `AQL::TO`. |

**The situation.** We want the roles of Alice with the date, which is stored on the link.

```php
$userHasRoles->getOutboundVertices( 'alice' ,
[
    AQL::EDGE_REF => 'edge' ,
    AQL::SORT     => 'edge.since' ,
    AQL::RETURN   => '{ role : vertex.name , since : edge.since }' ,
]) ;
// [ { role : "Administrator" , since : "2019-03-01" } , { role : "Editor" , since : "2024-06-01" } ]
```

### Naming the linked document — `AQL::VERTEX_REF`

In the query, the linked document is named `vertex`. `AQL::VERTEX_REF` changes this name.

**The situation.** Your conditions are shared with other queries, and they name the role `role`.

```php
$userHasRoles->getOutboundVertices( 'alice' ,
[
    AQL::VERTEX_REF => 'role' ,
    AQL::FILTER     => [ 'role.name != @name' ] ,
    AQL::BINDS      => [ 'name' => 'Administrator' ] ,
    AQL::SORT       => 'role.name ASC' ,
]) ;
// FOR role IN OUTBOUND … FILTER role != null FILTER role.name != @name SORT role.name ASC RETURN …
```

- **The new name replaces `vertex`.** Use it everywhere: in `AQL::FILTER`, `AQL::SORT` and `AQL::RETURN`. A condition that still says `vertex` raises a `404` error.
- **`AQL::DOC_REF` does the same.** One of the two options is enough. If you give both, `AQL::VERTEX_REF` is read.
- **`countVertices()`, `hasOutboundVertex()` and their neighbours** read these options in the same way.
- **For the link, the option is `AQL::EDGE_REF`.** Give it another name than the one of the document.

### The pitfalls

- **Without a sort, the order is not guaranteed.** The "first" document of `getFirstOutboundVertex()` is therefore not chosen. Give an `AQL::SORT`.
- **Every declared field is returned**, even those a skin keeps for the full record. An alteration that reads the database again also does so for each linked document.
- **The `getFirst…` shortcuts read all the documents** before returning one. Add `AQL::LIMIT => 1` when the document has many links.
- **`AQL::FILTER`, `AQL::SORT` and `AQL::RETURN` are written as they are in the query.** Never put a text received from a client in them.
- **To add the linked documents to a response**, rather declare the relation in the model: see [Edge and join projection](../edges-joins-projection.md).

## `countVertices()` — count the linked documents

`countVertices()` follows the links like `getVertices()`, and returns the number of documents found.

```php
$userHasRoles->countOutboundVertices( 'alice' ) ; // 2: Alice has two roles
$userHasRoles->countInboundVertices ( 'admin' ) ; // 2: two users are admins
```

```aql
WITH roles
FOR vertex IN OUTBOUND @startVertex @@edgeCollection
  FILTER vertex != null
  COLLECT WITH COUNT INTO length
  RETURN length
```

The shortcuts are `countOutboundVertices()`, `countInboundVertices()` and `countAnyVertices()`. They read `AQL::FILTER`, `AQL::BINDS`, `AQL::EDGE_REF` and both depth options. Without a start document, they throw an `InvalidArgumentException`.

**`countEdges()` or `countVertices()`?** The first one counts the links, the second one the documents that still exist.

| The links of Alice | `countEdges( 'alice' )` | `countOutboundVertices( 'alice' )` |
|---|---|---|
| Alice → `admin`, Alice → `editor` | `2` | `2` |
| the same ones, but the `editor` role was deleted | `2` | `1` |
| the same ones, with a second link Alice → `admin` | `3` | `3` |

**The pitfall.** The last row shows it: a document linked twice is counted twice. To count it once, add:

```php
Arango::OPTIONS => [ 'order' => 'bfs' , 'uniqueVertices' => 'global' ]
```

## `hasOutboundVertex()` — know whether two documents are linked

`hasOutboundVertex()` answers yes or no: does a link lead from this document to that one, **and does the document at the end exist**?

| Method | What is given | Example | What I get |
|---|---|---|---|
| `hasOutboundVertex()` | the start, then the end | `hasOutboundVertex( 'alice' , 'admin' )` | `true` |
| `hasInboundVertex()` | the end, then the start | `hasInboundVertex( 'admin' , 'alice' )` | `true` |
| `hasAnyVertex()` | both documents, the link going one way or the other | `hasAnyVertex( 'alice' , 'admin' )` | `true` |

The query is the one of `countVertices()`, with one more condition on the identifier of the document looked for.

**`existEdge()` or `hasOutboundVertex()`?** When everything is in place, both give the same answer. If the `editor` role was deleted and the link remained, `existEdge( 'alice' , 'editor' )` answers `true`, and `hasOutboundVertex( 'alice' , 'editor' )` answers `false`.

**The pitfall.** With `hasAnyVertex()`, the first key is completed with the start collection. `hasAnyVertex( 'admin' , 'alice' )` looks for `users/admin` and answers `false`. Give the complete identifier, `roles/admin`.

## `countBrokenEdges()` — count the broken links

A link is broken when one of its two documents no longer exists. `countBrokenEdges()` counts them, without deleting anything.

**The situation.** The `editor` role was deleted directly in the database. The link Alice → `editor` remained.

```php
$report = $userHasRoles->countBrokenEdges() ;

$report->broken ; // 1: one link is broken
$report->from   ; // 0: none lost its start
$report->to     ; // 1: one link lost its end
$report->total  ; // 3: all the links of the collection
```

The query reads each link of the collection, and looks for its two documents:

```aql
FOR edge IN @@collection
  LET noFrom = DOCUMENT( edge._from ) == null
  LET noTo   = DOCUMENT( edge._to ) == null
  COLLECT AGGREGATE
    broken = SUM( noFrom || noTo ? 1 : 0 ) ,
    from   = SUM( noFrom ? 1 : 0 ) ,
    to     = SUM( noTo ? 1 : 0 ) ,
    total  = LENGTH( 1 )
  RETURN { broken , from , to , total }
```

**The pitfall.** On a large collection, it takes long: keep this call for maintenance. The [`doctor --edges`](../commands/arangodb.md#counting-the-broken-edges----edges) command makes this count for all your models.

## See also

- [Declaring a model](declaration.md) — a model step by step, all the keys, and what happens when one of them is missing.
- [Reading documents](reading.md) — read, count and sum up documents.
- [Writing documents](writing.md) — create, change and delete the documents that the links join.
- [Signals & cascade](../lifecycle-signals-cascade.md) — what happens to the links when a document is deleted.
- [Edge and join projection](../edges-joins-projection.md) — show the linked documents in a response.
- [Collections and documents](../clients/documents.md) — write links with the HTTP client, without a model.
