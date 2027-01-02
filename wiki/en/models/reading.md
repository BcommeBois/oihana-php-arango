# Reading documents — `list()`, `get()`, `count()`…

This page explains the methods of a `Documents` model that read documents, count them and sum them up. To create or change them, see [Writing documents](writing.md). To read the documents linked to another one, see [The links between documents](edges.md).

All the examples start from the same invented data. The `users` collection holds three users, Alice, Bob and Zoé:

| Key (`_key`) | `name` | `city` | `visits` | `settings` |
|---|---|---|---|---|
| `alice` | Alice | Lyon | `12` | `{ language : "fr" , theme : "dark" }` |
| `bob` | Bob | Lyon | `3` | *(absent)* |
| `zoe` | Zoé | Nantes | `0` | *(absent)* |

Each document also holds two dates, `created` and `modified`. Zoé is the last one created, and the last one changed.

The `$users` model declares what can be read, filtered, sorted and counted:

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterType ;
use oihana\controllers\enums\Skin ;

$users = new Documents( $container ,
[
    AQL::COLLECTION   => 'users' ,
    AQL::FIELDS       =>
    [
        '_key'     => Filter::DEFAULT ,
        'name'     => Filter::DEFAULT ,
        'city'     => Filter::DEFAULT ,
        'visits'   => Filter::DEFAULT ,
        'settings' => [ Field::FILTER => Filter::DEFAULT , Field::SKINS => [ Skin::FULL ] ] ,
    ] ,
    AQL::FILTERS      => [ 'city' => FilterType::STRING , 'visits' => FilterType::NUMBER ] ,
    AQL::SEARCHABLE   => [ 'name' ] ,
    AQL::SORTABLE     => [ 'name' , 'city' , 'visits' ] ,
    AQL::SORT_DEFAULT => 'name' ,
    AQL::FACETS       => [ 'city' => [ Facet::TYPE => Facet::FIELD ] ] ,
    AQL::BOUNDS       => [ 'visits' ] ,
]) ;
```

## The methods at a glance

| I want to… | Method |
|---|---|
| read several documents | [`list()`](#list--read-several-documents) |
| know the total of a list cut into pages | [`foundRows()`](#foundrows--the-total-of-a-list-in-pages) |
| read a very large number of documents, one by one | [`stream()`](#stream--read-the-documents-one-by-one) |
| read a single document | [`get()`](#get--read-a-document) |
| read the last changed document | [`last()`](#last--read-the-last-document) |
| count documents | [`count()`](#count--count-documents) |
| know whether a document exists | [`exist()`](#exist--know-whether-a-document-exists) |
| know the smallest and the largest value | [`bounds()`](#bounds--the-smallest-and-the-largest-value) |
| count the documents of each value | [`facetCounts()`](#facetcounts--count-by-value) |
| run my own query | [`getDocuments()`](#running-your-own-query) and its neighbours |

None of these methods tells a listener: the signals only concern the writes.

## `list()` — read several documents

`list()` returns the documents that meet your criteria, in the order you ask for.

**The situation.** The users of Lyon are displayed, the most regular ones first, ten per page.

```php
$lyon = $users->list
([
    Arango::FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ] ,
    Arango::SORT   => '-visits' ,
    Arango::LIMIT  => 10 ,
]) ;
```

### How it works

1. The model turns your criteria into conditions. It checks that each filtered attribute is declared.
2. It builds one single query, and sends it.
3. It passes each document through the class of the model (`AQL::SCHEMA`) and its alterations (`AQL::ALTERS`), if it declares any.
4. It returns an array, with all the documents in memory.

### The query produced

```aql
FOR doc IN @@collection
  FILTER doc.city == @value
  SORT doc.visits DESC
  LIMIT 10
  RETURN { _key:doc._key, name:doc.name, city:doc.city, visits:doc.visits, settings:doc.settings }
```

| Part | What it does |
|---|---|
| `FOR doc IN @@collection` | Goes through the `users` collection. |
| `FILTER …` | Keeps the documents that meet **all** your conditions. The values travel apart: they cannot change the query. |
| `SORT …` | Puts them in order. |
| `LIMIT 10` | Stops at the tenth. |
| `RETURN { … }` | Only returns the attributes declared in `AQL::FIELDS`. Without that declaration, the query returns the whole document. |

### What you get

| What I write | What I get |
|---|---|
| `list()` | Alice, Bob and Zoé, in the order of `AQL::SORT_DEFAULT` |
| `FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ]` | Alice and Bob |
| `FILTER => [ 'key' => 'visits' , 'op' => 'ge' , 'val' => 3 ]` | Alice and Bob: three visits or more |
| `SEARCH => 'ali'` | Alice: her name contains "ali" |
| `CONDITIONS => [ 'doc.city == "Paris"' ]` | `[]`: no document matches |
| `FILTER => [ 'key' => 'name' , 'val' => 'Bob' ]` | a `RequestValidationException`, with the code `400`: `name` is not in `AQL::FILTERS` |
| `SORT => '-country'` | all three, in the default order: a sort that is not declared is ignored |

An attribute that is declared but absent from the document is returned as `null`: Bob has `settings: null`.

### The options

| Option | What it does |
|---|---|
| `Arango::FILTER` | One filter, or several combined: see [Filters](../db/filter.md). |
| `Arango::SEARCH` | A text to look for in the attributes of `AQL::SEARCHABLE`: see [Search](../db/search/README.md). |
| `Arango::FACETS` | Values chosen in the facets: see [Facets](../db/facets.md). |
| `Arango::CONDITIONS` and `Arango::BINDS` | [Your own conditions](#adding-your-conditions--arangoconditions), and their values. |
| `Arango::ACTIVE` | `true` or `false`: see [The active documents](#the-active-documents--arangoactive). |
| `Arango::SORT` | The order: `'city,-visits'` sorts by city, then by visits from the largest to the smallest. See [Sorting](../db/sort.md). |
| `Arango::LIMIT` and `Arango::OFFSET` | The number of documents to return, and the number to skip before them. |
| `Arango::SKIN` | [The attributes to return](#choosing-the-attributes-returned--arangoskin). |
| `Arango::GROUP` | Groups the documents instead of returning them: see [Grouping](../db/grouping.md). |
| `Arango::CURSOR_OPTIONS` | [The cursor options](#cursor-options--arangocursor_options): batch size, memory, time. |

All the criteria **add up**. A document must meet the filter, the search, the facets and your conditions, all together.

To see how the database runs a list, without running it, see [`explainList()`](../db/explain-and-profiling.md).

### The pitfalls

- **Without `Arango::LIMIT`, everything is read.** The whole list goes into memory. For a large collection, use [`stream()`](#stream--read-the-documents-one-by-one).
- **`Arango::OFFSET` without `Arango::LIMIT` returns all that follows.** With `Arango::OFFSET => 1`, you receive Bob and Zoé. Think of the limit: on a large collection, what follows is large too. A negative number skips nothing.
- **An unknown sort throws no error**, while an unknown filter or facet throws one.
- **An array in `Arango::SORT` is written as it stands in the query.** The model does not check it: never put a value received from a client in it. Give a text.

## `foundRows()` — the total of a list in pages

`foundRows()` says how many documents the last list would have returned without its limit and its offset.

**The situation.** Two users are displayed per page, and we want to write "3 results".

```php
$page  = $users->list( [ Arango::LIMIT => 2 , Arango::OFFSET => 0 ] ) ;
$total = $users->foundRows() ;

count( $page ) ; // 2
$total ;         // 3
```

No other query is sent: the database counted while it was reading the page.

| After… | `foundRows()` returns |
|---|---|
| `list( [ LIMIT => 2 ] )` | `3` |
| `list( [ LIMIT => 2 , OFFSET => 20 ] )`, an empty page | `3` |
| `list( [ OFFSET => 1 ] )`, without a limit | `3` |
| `list()`, without a limit nor an offset | `0`: use `count()` on the returned array |
| `list( [ LIMIT => 2 ] )`, then `get()` or `count()` on the same model | `0` |

**The pitfall.** Read the total **right after** the list. Any other query of the same model, read or write, puts it back to zero. The queries of another model do not change it.

## `stream()` — read the documents one by one

`stream()` reads the same documents as `list()`, but gives them one by one, without keeping them all in memory.

**The situation.** Every night, all the users are written to a file.

```php
foreach ( $users->stream( [ Arango::SORT => 'name' ] ) as $user )
{
    $export->write( $user ) ;
}
```

The query and the options are the ones of [`list()`](#the-options). The difference is in what PHP keeps in memory: one batch of documents at a time, instead of all of them. The size of that batch [can be set](#bounding-what-php-holds-in-memory).

| | `list()` | `stream()` |
|---|---|---|
| Returns | an array | a `Generator`, to walk with `foreach` |
| In memory | all the documents | one batch |
| The query is sent | at once | on the first turn of the loop |

### The pitfalls

- **Nothing happens before the loop.** A refused filter throws its error on the first turn, not when `stream()` is called. Guard the loop, not the call.
- **The result can be walked only once.** A second loop on the same variable throws an exception. Call `stream()` again.
- **A loop that is too slow may lose its cursor**: see [Letting the cursor outlive a slow loop](#letting-the-cursor-outlive-a-slow-loop).

## `get()` — read a document

`get()` returns a single document, found by its key, or `null` if it does not exist.

**The situation.** The record of Alice is opened.

```php
$alice = $users->get( [ Arango::VALUE => 'alice' ] ) ;
```

```aql
FOR doc IN @@collection
  FILTER doc._key == @value
  RETURN { _key:doc._key, name:doc.name, city:doc.city, visits:doc.visits, settings:doc.settings }
```

| What I write | What I get |
|---|---|
| `VALUE => 'alice'` | Alice |
| `VALUE => 'unknown'` | `null` |
| `KEY => 'name'` , `VALUE => 'Alice'` | Alice |
| `KEY => 'city'` , `VALUE => 'Lyon'` | **only one** of the two users of Lyon |
| `VALUE => 'alice'` , `CONDITIONS => [ 'doc.city == "Nantes"' ]` | `null`: Alice is not in Nantes |
| `get()`, without a value | `null` |

### The options

| Option | What it does |
|---|---|
| `Arango::VALUE` | The value looked for. |
| `Arango::KEY` | The attribute to compare, `_key` by default. |
| `Arango::SKIN` | [The attributes to return](#choosing-the-attributes-returned--arangoskin). |
| `Arango::CONDITIONS` and `Arango::BINDS` | [Your own conditions](#adding-your-conditions--arangoconditions), and their values. |
| `Arango::ACTIVE` | See [The active documents](#the-active-documents--arangoactive). |

**The situation.** A user may only open the records of their own city.

```php
$user = $users->get
([
    Arango::VALUE      => $key ,
    Arango::CONDITIONS => [ 'doc.city == @city' ] ,
    Arango::BINDS      => [ 'city' => 'Lyon' ] ,
]) ;
// null if the record does not exist, or if it is from another city
```

### The pitfalls

- **`Arango::FILTER`, `Arango::SEARCH` and `Arango::FACETS` are not read.** `get()` returns Alice even if the filter asks for another city. Use `Arango::CONDITIONS`.
- **Do not forget `Arango::VALUE` when you give `Arango::KEY`.** `KEY => 'nickname'` without a value, or with `null`, throws an `InvalidArgumentException`: the call would aim at all the users who have no `nickname`. To find them, use `list()` with a filter. With `_key`, `_id` or `_rev`, which every document has, an absent value simply returns `null`.
- **With a shared value, the database chooses.** Nothing says which of the documents is returned. To have them all, use `list()`.
- **A key is a text.** `Arango::VALUE => 12` does not find the document whose key is `'12'`.

## `last()` — read the last document

`last()` returns the document whose date `modified` is the most recent.

**The situation.** "Last change: Zoé" is displayed at the top of a page.

```php
$latest = $users->last() ; // Zoé
```

```aql
FOR doc IN @@collection
  SORT doc.modified DESC
  LIMIT 1
  RETURN { … }
```

`Arango::PROPERTY` chooses another attribute. The "last" one is the one with the largest value:

| What I write | What I get |
|---|---|
| `last()` | Zoé, the last one changed |
| `last( [ PROPERTY => 'created' ] )` | Zoé, the last one created |
| `last( [ PROPERTY => 'visits' ] )` | Alice, the one with the most visits |
| `last( [ FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ] ] )` | Bob, the last one changed in Lyon |
| `last( [ CONDITIONS => [ 'doc.city == "Paris"' ] ] )` | `null` |

`last()` reads the same criteria as `list()`, and `Arango::SKIN`. It reads neither `Arango::SORT` nor `Arango::LIMIT`.

## `count()` — count documents

`count()` returns the number of documents that meet your criteria. No document is sent to PHP.

**The situation.** The number of users of Lyon is displayed.

```php
$users->count( [ Arango::FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ] ] ) ; // 2
```

```aql
RETURN LENGTH(
  FOR doc IN @@collection
    FILTER doc.city == @value
    RETURN 1
)
```

| What I write | What I get |
|---|---|
| `count()` | `3` |
| `count( [ FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ] ] )` | `2` |
| `count( [ CONDITIONS => [ 'doc.city == "Paris"' ] ] )` | `0` |
| `count( [ LIMIT => 1 ] )` | `3`: the limit is not read |

`count()` reads the same criteria as `list()`. With the same options, the count is the one of the list without its limit. If you have just read a page, [`foundRows()`](#foundrows--the-total-of-a-list-in-pages) gives that number without a new query.

**Counting the whole collection, very fast.** `Arango::OPTIMIZED => true` asks the database for the size of the collection, without going through it:

```php
$users->count( [ Arango::OPTIMIZED => true ] ) ; // RETURN LENGTH( @@collection )
```

- ⚠ **The criteria of the call are ignored**: with a filter added, the answer stays `3`.
- **On a model that declares `AQL::CONDITIONS`, the option has no effect.** The size of the collection would count documents the model leaves out: `count()` therefore counts normally. A model limited to the users of Lyon answers `2`.

## `exist()` — know whether a document exists

`exist()` answers `true` or `false`.

**The situation.** Before creating a user, we check that their name is free.

```php
$taken = $users->exist( [ Arango::KEY => 'name' , Arango::VALUE => 'Alice' ] ) ; // true
```

```aql
RETURN LENGTH(
  FOR doc IN @@collection
    FILTER doc.name IN [ @value ]
    RETURN DISTINCT doc.name
)
```

The query counts the **values** found. `DISTINCT` avoids counting the same value twice, when several documents hold it.

Two shortcuts exist for the key `_key`:

| What I write | What is checked | What I get |
|---|---|---|
| `existByKey( 'alice' )` | the document `alice` exists | `true` |
| `exist( [ VALUE => 'alice' ] )` | the same thing | `true` |
| `existIn( [ 'alice' , 'bob' ] )` | both exist | `true` |
| `existIn( [ 'alice' , 'unknown' ] )` | both exist | `false` |
| `existIn( [ 'alice' , 'unknown' ] , ArrayComparator::ANY )` | at least one exists | `true` |
| `exist( [ KEY => 'city' , VALUE => 'Lyon' ] )` | at least one user is in Lyon | `true` |
| `exist()` or `exist( [ VALUE => [] ] )` | nothing: no query is sent | `false` |

`ArrayComparator` is in `oihana\arango\db\enums`. With `exist()`, the same choice is written `Arango::MATCH => ArrayComparator::ANY`.

**The situation.** Alice changes her record. Her name must be free, without counting her own record.

```php
$taken = $users->exist
([
    Arango::KEY        => 'name' ,
    Arango::VALUE      => 'Alice' ,
    Arango::CONDITIONS => [ 'doc._key != @me' ] ,
    Arango::BINDS      => [ 'me' => 'alice' ] ,
]) ; // false : nobody else has this name
```

### The pitfalls

- **Between the question and the write, someone else may take the name.** Only a [unique index](../indexes.md#unique-lookup--persistent--unique) really prevents it.
- **Only `Arango::CONDITIONS` is read.** `Arango::FILTER`, `Arango::SEARCH`, `Arango::FACETS` and `Arango::ACTIVE` are ignored.
- **A key is a text.** `Arango::VALUE => 12` does not find the document whose key is `'12'`.

## `bounds()` — the smallest and the largest value

`bounds()` returns the smallest and the largest value of a numeric attribute.

**The situation.** A "number of visits" slider is being prepared, and we want to know where it starts and where it ends.

```php
$bounds = $users->bounds( [ Arango::BOUNDS => [ 'visits' ] ] ) ;

$bounds[ 'visits' ][ 'min' ]   ; // 0
$bounds[ 'visits' ][ 'max' ]   ; // 12
$bounds[ 'visits' ][ 'count' ] ; // 3 : the documents that have a value
```

```aql
FOR doc IN @@collection
  COLLECT AGGREGATE visits_min   = MIN(doc.visits) ,
                    visits_max   = MAX(doc.visits) ,
                    visits_count = SUM(doc.visits != null ? 1 : 0)
  RETURN { visits: { min: visits_min, max: visits_max, count: visits_count } }
```

`Arango::BOUNDS` gives the attributes to measure. Each one must be declared in `AQL::BOUNDS`. The other criteria are the ones of `list()`: they say which documents to measure.

| What I write | What I get |
|---|---|
| `BOUNDS => [ 'visits' ]` | `[ 'visits' => [ 'min' => 0 , 'max' => 12 , 'count' => 3 ] ]` |
| the same thing, with a filter on Lyon | `[ 'visits' => [ 'min' => 3 , 'max' => 12 , 'count' => 2 ] ]` |
| the same thing, but no document matches | `[ 'visits' => [ 'min' => null , 'max' => null , 'count' => null ] ]` |
| `BOUNDS => [ 'age' ]`, not declared | `[]`, and no query is sent |
| `bounds()` | `[]`, and no query is sent |

**The pitfall.** When no document matches, `count` is `null`, not `0`. Test it with `empty()`.

The declaration, the values to leave out and the measure of a linked document are explained in [Bounds](../db/bounds.md).

## `facetCounts()` — count by value

`facetCounts()` counts the documents of each value of an attribute.

**The situation.** Next to the list, "Lyon (2), Nantes (1)" is displayed.

```php
$counts = $users->facetCounts( [ Arango::FACET_COUNTS => [ 'city' ] ] ) ;

foreach ( $counts[ 'city' ] as $row )
{
    echo $row[ 'value' ] , ' (' , $row[ 'count' ] , ')' ; // Lyon (2), then Nantes (1)
}
```

```aql
LET city = (
  FOR doc IN @@collection
    COLLECT value = doc.city WITH COUNT INTO count
    SORT count DESC, value ASC
    RETURN { value, count }
)
RETURN { city }
```

The most frequent value comes first. `Arango::FACET_COUNTS` gives the facets to count: each one must be declared in `AQL::FACETS`. The other criteria are the ones of `list()`.

| What I write | What I get |
|---|---|
| `FACET_COUNTS => [ 'city' ]` | Lyon `2`, Nantes `1` |
| the same thing, with `CONDITIONS => [ 'doc.visits > 5' ]` | Lyon `1`: only Alice matches |
| the same thing, with `FACETS => [ 'city' => 'Lyon' ]` | Lyon `2`: Nantes is no longer counted |
| the same thing, with `FACET_COUNTS_LIMIT => 1` | Lyon `2`: only the most frequent value is kept |
| no document matches | `[ 'city' => [] ]` |
| `FACET_COUNTS => [ 'country' ]`, not declared | `[]`, and no query is sent |

`Arango::FACET_COUNTS_LIMIT` must be an integer greater than zero, or `false` to keep everything. Any other value throws a `ValidationException`.

**A single facet, in a simpler way.** `facetCount()` directly returns a "value => count" array:

```php
$users->facetCount( 'city' ) ; // [ 'Lyon' => 2 , 'Nantes' => 1 ]
```

### The pitfalls

- **A document without a city is counted too**, under the value `null`, by `facetCounts()`. `facetCount()` leaves it out.
- **Choosing a value makes the others disappear.** To keep "Nantes (1)" displayed when the user ticks Lyon, count without giving `Arango::FACETS`.
- **A document that holds several values is counted several times.** With a list of keywords, the sum of the counts is greater than the number of documents.

The types of facets that can be counted are given in [Facet counts](../db/facets.md#facet-counts-facetcounts).

## Running your own query

When no method suits you, the model can run a query that you write.

**The situation.** We want the sum of all the visits.

```php
$users->getFirstResult( 'RETURN SUM( FOR doc IN users RETURN doc.visits )' ) ; // 15
```

Each method takes the query, then its values. They differ by what they return:

| Method | What it returns | If the query finds nothing |
|---|---|---|
| `getDocuments( $query , $bindVars )` | the list of the results | `[]` |
| `getResult( $query , $bindVars )` | the same list | `null` |
| `getObject( $query , $bindVars )` | the first document | `null` |
| `getFirstResult( $query , $bindVars )` | the first result, even a number or a text | `null` |
| `streamDocuments( $query , $bindVars )` | a `Generator`, like `stream()` | an empty loop |

```php
$regulars = $users->getDocuments
(
    'FOR doc IN users FILTER doc.visits > @min SORT doc.visits RETURN doc' ,
    [ 'min' => 1 ]
) ; // Bob, then Alice
```

The results pass through the class and the alterations of the model. Add `raw: true` to receive them as they are.

### The pitfalls

- **The guards of the model do not apply.** Neither its conditions (`AQL::CONDITIONS`), nor its declared fields, nor its permissions: your query returns exactly what it asks for.
- ⚠ **Never write a value received from a client in the query.** Pass it in the second parameter.

## The common settings

| Option | `list()`, `stream()` | `last()` | `count()` | `bounds()`, `facetCounts()` | `get()` | `exist()` |
|---|---|---|---|---|---|---|
| `Arango::FILTER`, `SEARCH`, `FACETS` | yes | yes | yes | yes | no | no |
| `Arango::CONDITIONS`, `BINDS` | yes | yes | yes | yes | yes | yes |
| `Arango::ACTIVE` | yes | yes | yes | yes | yes | no |
| `Arango::SORT`, `LIMIT`, `OFFSET` | yes | no | no | no | no | no |
| `Arango::SKIN` | yes | yes | — | — | yes | — |
| `Arango::CURSOR_OPTIONS` | yes | yes | yes | yes | yes | yes |
| `Arango::DEBUG` | yes | yes | yes | yes | yes | yes |

An option that a method does not read is **ignored without an error**.

The conditions the model declares in `AQL::CONDITIONS` apply to all these methods. A model limited to the users of Lyon finds Zoé neither with `get()` nor with `exist()`.

`Arango::DEBUG => true` writes the query and its values in the log of the model.

### Adding your conditions — `Arango::CONDITIONS`

`Arango::CONDITIONS` is a list of conditions written in AQL. The document is named `doc` there. The values go in `Arango::BINDS`.

**The situation.** Your code imposes a criterion that the client must not be able to change.

```php
$users->list
([
    Arango::FILTER     => $filter ,                       // what the client asks for
    Arango::CONDITIONS => [ 'doc.visits >= @minimum' ] ,  // what your code imposes
    Arango::BINDS      => [ 'minimum' => 3 ] ,
]) ;
```

The conditions are added to the filter of the client: they do not replace it.

- ⚠ **Never write a value received from a client in them.** Pass it through `Arango::BINDS`.
- **Always write `doc.` before the attribute.** `city == "Lyon"` throws an error `404`: the database takes `city` for the name of a collection.

### Naming the document — `Arango::PREFIX`

In a condition, the document is named `doc`. `Arango::PREFIX` gives it a second name, and both are then valid.

**The situation.** Your conditions are written in a function shared by several queries, and they name the user `user`.

```php
$users->get
([
    Arango::VALUE      => 'alice' ,
    Arango::PREFIX     => 'user' ,
    Arango::CONDITIONS => [ 'user.visits >= @minimum' ] ,
    Arango::BINDS      => [ 'minimum' => 3 ] ,
]) ;
// FOR doc IN @@collection LET user = doc FILTER user._key == @key && user.visits >= @minimum RETURN …
```

- **These methods read the option**: `get()` and `exist()` for reading, `update()`, `updateDate()`, `replace()` and `delete()` for writing, and the [methods of the array fields](../db/arrays.md). `delete()` also accepts the name `Arango::DOC_REF`.
- **`list()`, `stream()`, `last()` and `count()` do not read it**: a condition that uses `user` there raises a `404` error.
- **The conditions of the model do not change.** Those of `AQL::CONDITIONS` are always written with `doc`.
- ⚠ **Never put there a value received from a client.** The name is written as it is in the query.

### Choosing the attributes returned — `Arango::SKIN`

A skin is the name of a presentation of the document. Here, `settings` is kept for the skin `Skin::FULL`: see the declaration at the top of the page.

| What I write | What I get for Alice |
|---|---|
| `SKIN => Skin::DEFAULT` | the key, the name, the city and the visits |
| `SKIN => Skin::FULL` | the same thing, and `settings` |
| *(no skin)* | all the declared attributes, `settings` included |

**The pitfall.** Giving no skin does not mean "the lightest one": all the declared attributes are returned. Give a skin as soon as the model keeps attributes for one of them.

The declaration of the skins and of the permissions is explained in [Field projection](../projection.md).

### The active documents — `Arango::ACTIVE`

`Arango::ACTIVE => true` keeps the active documents, and `false` the inactive ones.

The option only works if the model declares `Arango::ACTIVABLE => true`. Without it, it is ignored, and all the documents are returned.

| `active` in the database | `Arango::ACTIVE => true` | `Arango::ACTIVE => false` |
|---|---|---|
| `true` or `1` | kept | left out |
| `false` or `0` | left out | kept |
| `null`, absent, or another value | left out | left out |

**The pitfall.** A document without an `active` attribute is neither active nor inactive: neither value returns it. Give `active` a value from the creation.

## Cursor options — `Arango::CURSOR_OPTIONS`

When a model reads, it opens a **cursor** on the server: ArangoDB computes the result and sends it back in batches. `Arango::CURSOR_OPTIONS` sets that cursor: the batch size, how long it lives between two batches, a memory or time ceiling, the streaming mode. It is an array, whose keys are the constants of `CursorField`.

`list()`, `stream()`, `get()`, `last()`, `count()`, `exist()`, `bounds()` and `facetCounts()` read this option.

| Option | Constant | Type | What it sets |
|---|---|---|---|
| `batchSize` | `CursorField::BATCH_SIZE` | integer > 0 | the number of rows per batch |
| `ttl` | `CursorField::TTL` | integer > 0 | the seconds the cursor survives **between two batches** |
| `memoryLimit` | `CursorField::MEMORY_LIMIT` | integer > 0 | the memory ceiling of the query, in bytes |
| `maxRuntime` | `CursorField::MAX_RUNTIME` | number > 0 | the time ceiling of the query, in seconds |
| `stream` | `CursorField::STREAM` | boolean | the server computes each batch when it is asked for, instead of computing everything up front |

The examples of this part use another invented collection, `events`: a log of two million events. Every night, a job goes through it with `stream()` and writes each event to a file. The configuration of the application sets `batchSize = 80000`.

### Bounding what PHP holds in memory

**The situation.** With `batchSize = 80000`, the batches are huge. `stream()` gives the rows one by one, but the batch they come from stays whole in memory while it is walked.

```php
use oihana\arango\clients\cursor\enums\CursorField ;

foreach ( $events->stream( [ Arango::CURSOR_OPTIONS => [ CursorField::BATCH_SIZE => 1000 ] ] ) as $event )
{
    $export->write( $event ) ;
}
```

PHP now holds only a thousand events at a time. The option of the call replaces the value of the configuration, which is only a default. This is true for `maxRuntime` too.

### Letting the cursor outlive a slow loop

**The situation.** The export sends each event to a remote service, and each sending takes time. Between two batches, the cursor waits on the server. If it waits longer than its time to live, the server deletes it, and the next batch answers "cursor not found".

```php
$options = [ CursorField::BATCH_SIZE => 1000 , CursorField::TTL => 600 ] ;

foreach ( $events->stream( [ Arango::CURSOR_OPTIONS => $options ] ) as $event )
{
    $remote->send( $event ) ; // up to ten minutes to finish a batch of a thousand
}
```

The `ttl` is set from **the time spent processing one batch**, not from the length of the whole read.

### Letting the server compute as it goes

**The situation.** The server must not prepare the two million events at once.

```php
$events->stream( [ Arango::CURSOR_OPTIONS => [ CursorField::STREAM => true , CursorField::BATCH_SIZE => 1000 ] ] ) ;
```

⚠ **Measure this mode on your data before adopting it.** A streaming cursor keeps its query alive on the server during the whole walk. A read that already exceeded a time limit may exceed it again.

A loop left on the way, by a `break` or an exception, **closes its cursor on the server**. The query does not stay alive until the end of its `ttl`.

### Capping a read

**The situation.** A dashboard sorts the whole collection. A plain error is preferred to a query that runs away.

```php
$events->list
([
    Arango::SORT           => '-date' ,
    Arango::LIMIT          => 50 ,
    Arango::CURSOR_OPTIONS => [ CursorField::MEMORY_LIMIT => 256_000_000 , CursorField::MAX_RUNTIME => 5 ] ,
]) ;
```

`bounds()` and `facetCounts()` go through all the documents kept: a ceiling is useful to them too.

Beyond a ceiling, the read throws an `HttpException`:

| What is exceeded | Code |
|---|---|
| `memoryLimit` | `500` |
| `maxRuntime` | `410` |
| `ttl` | `404`, on the next batch, in the middle of the loop |

### What is refused

The server **says nothing** about an option it does not know, nor about a value of the wrong type. `batchsize`, without its capital letter, would be ignored without a word. So the model checks the options itself, and throws a `ValidationException`:

| What I give | Why it is refused |
|---|---|
| an option outside the five | the server would ignore it without a word |
| a value of the wrong type, `null`, zero or a negative number | the same reason |
| `query`, `bindVars` | they would replace the query the model builds, and all its guards with it |
| `fullCount` | the read decides it: it feeds [`foundRows()`](#foundrows--the-total-of-a-list-in-pages) |
| `profile` | it goes through [`Arango::PROFILE`](../db/explain-and-profiling.md) |
| `count` | no read of the model returns the count of the cursor |
| `stream: true` with `Arango::LIMIT` or `Arango::OFFSET` (`list()`, `stream()`) | in streaming mode, the server does not count the documents left out: `foundRows()` would return `0` |

### The pitfalls

- **`batchSize` does not lighten `list()`.** It gathers all the batches before returning its array: smaller batches mean more round trips, not less memory. Only `stream()` benefits from it.
- **An expired cursor gives a code `404`.** If a controller of your application passes that code on, the client will believe that the document does not exist.
- **`stream()` refuses a wrong option on the first turn of the loop**, not when it is called.
- **`memoryLimit` does not stop a plain read.** A count, or a record read by its key, uses too little to reach it. This ceiling protects from the reads that sort, group or gather.

## See also

- [Declaring a model](declaration.md) — a model step by step, all the keys, and what happens when one of them is missing.
- [Writing documents](writing.md) — create, change and delete documents.
- [The links between documents](edges.md) — read the documents linked to another one.
- [Search & filtering](../db/search-and-filtering.md) — choose between a filter, a search and a facet.
- [Field projection](../projection.md) — the fields, the skins and the permissions.
- [Explaining and profiling queries](../db/explain-and-profiling.md) — know why a read is slow.
