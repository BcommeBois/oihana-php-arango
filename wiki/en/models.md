# `Documents` and `Edges` models

A model is the PHP object through which you read and write an ArangoDB collection. You tell it once which fields to return, filter, sort or search. It then writes the queries for you.

The controllers and the commands of the library rely on it: one model serves your PHP code, an HTTP route and the terminal.

## A first example

**The situation.** A `users` collection contains three made-up users: Alice and Bob live in Lyon, Zoé lives in Nantes. We want those of Lyon, in alphabetical order.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\filters\FilterParam ;
use oihana\arango\models\enums\filters\FilterType ;

$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::DATABASE   => 'arango' , // the identifier of the database in the container
    AQL::FIELDS     => [ '_key' => Filter::DEFAULT , 'name' => Filter::DEFAULT , 'city' => Filter::DEFAULT ] ,
    AQL::FILTERS    => [ 'city' => FilterType::STRING ] ,
    AQL::SORTABLE   => [ 'name' ] ,
]) ;

$users->list
([
    Arango::FILTER => [ FilterParam::KEY => 'city' , FilterParam::VAL => 'Lyon' ] ,
    Arango::SORT   => 'name' ,
]) ; // Alice, then Bob

$users->get( [ Arango::VALUE => 'zoe' ] ) ; // Zoé
```

The first array **declares** the model: it holds for every call. The one a method receives only holds for that call.

## Two classes

| Class | What it stores | Example |
|---|---|---|
| `Documents` | Documents. | users, roles, books |
| `Edges` | Links between the documents of two collections. ArangoDB calls them *edges*. | which user has which role |

`Edges` extends `Documents`: it has all its methods, and those of the links on top.

## What you want to do

| I want to… | The page |
|---|---|
| write my first model, or find a key again | [Declaring a model](models/declaration.md) |
| read, count or sum up documents | [Reading documents](models/reading.md) |
| create, change or delete documents | [Writing documents](models/writing.md) |
| link documents to one another, and read these links | [The links between documents](models/edges.md) |
| choose the fields returned, by skin or by permission | [AQL field projection](projection.md) |
| show the linked documents in a response | [AQL edge and join projection](edges-joins-projection.md) |
| let a client filter and search | [Search & filtering](db/search-and-filtering.md) |
| let a client sort | [Sorting](db/sort.md) |
| impose a condition the client cannot remove | [Internal filtering](db/filter-internal.md) |
| change an array stored in a document | [Embedded array fields](db/arrays.md) |
| act before or after a write, delete in cascade | [Signals & cascade](lifecycle-signals-cascade.md) |
| serve a model over HTTP | [Slim controllers](controllers/README.md) |
| use a model from the terminal | [Commands](commands.md) |
| add a method to a model, or reuse a part of it | [How a model is built](models/traits.md) |

## The methods of `Documents`

### Read

| Method | What it returns |
|---|---|
| [`list()`](models/reading.md#list--read-several-documents) | The list of the documents. |
| [`foundRows()`](models/reading.md#foundrows--the-total-of-a-list-in-pages) | The total of the last list, without its limit. |
| [`stream()`](models/reading.md#stream--read-the-documents-one-by-one) | The same documents, one by one, without holding them all in memory. |
| [`get()`](models/reading.md#get--read-a-document) | A document, or `null`. |
| [`last()`](models/reading.md#last--read-the-last-document) | The last document changed, or `null`. |
| [`count()`](models/reading.md#count--count-documents) | The number of documents. |
| [`exist()`, `existIn()`, `existByKey()`](models/reading.md#exist--know-whether-a-document-exists) | `true` if the documents exist. |
| [`bounds()`](models/reading.md#bounds--the-smallest-and-the-largest-value) | The smallest and the largest value of an attribute. |
| [`facetCounts()`, `facetCount()`](models/reading.md#facetcounts--count-by-value) | The number of documents by value. |
| [`getDocuments()`, `getFirstResult()`…](models/reading.md#running-your-own-query) | The result of a query you write. |

### Write

| Method | What it does |
|---|---|
| [`insert()`](models/writing.md#insert--create-a-document) | Creates a document. |
| [`update()`](models/writing.md#update--change-a-document) | Changes some attributes of a document. |
| [`updateDate()`](models/writing.md#updatedate--note-a-date) | Notes a date in a document. |
| [`updateMany()`](models/writing.md#updatemany--change-several-documents-all-or-none) | Changes several documents, all or none. |
| [`replace()`](models/writing.md#replace--replace-a-document) | Replaces a whole document. |
| [`upsert()`](models/writing.md#upsert--create-or-change) | Changes the document if it exists, creates it otherwise. |
| [`repsert()`](models/writing.md#repsert--create-or-replace) | Replaces the document if it exists, creates it otherwise. |
| [`delete()`](models/writing.md#delete--delete-documents) | Deletes one or several documents. |
| [`truncate()`](models/writing.md#truncate--empty-the-collection) | Empties the collection. |
| [`arrayInsert()`, `arrayRemove()`…](db/arrays.md) | Changes an array stored in a document. |

## The methods of `Edges`

| Method | What it does |
|---|---|
| [`insertEdge()`](models/edges.md#insertedge--create-a-link) | Creates a link. |
| [`existEdge()`](models/edges.md#existedge--know-whether-a-link-exists) | Says whether a link exists. |
| [`countEdges()`](models/edges.md#countedges--count-links) | Counts links. |
| [`deleteEdge()`](models/edges.md#deleteedge--delete-a-link) | Deletes a link. |
| [`deleteEdges()`](models/edges.md#deleteedges--delete-all-the-links-of-a-document) | Deletes all the links of a document. |
| [`getVertices()`](models/edges.md#getvertices--read-the-linked-documents) | Reads the documents linked to another one. |
| [`countVertices()`](models/edges.md#countvertices--count-the-linked-documents) | Counts these documents. |
| [`hasOutboundVertex()`](models/edges.md#hasoutboundvertex--know-whether-two-documents-are-linked) | Says whether two documents are linked. |
| [`countBrokenEdges()`](models/edges.md#countbrokenedges--count-the-broken-links) | Counts the links that lead to a deleted document. |

## See also

- [Enums reference](enums.md) — the lists of constants: `AQL`, `Arango`, `Filter`…
- [Indexes](indexes.md) — making a read fast.
- [Quickstart `ArangoDB`](db/quickstart.md) — the connection to the database, which the models rest on.
- [Client-side CRUD](clients/documents.md) — reading and writing without a model.
