# Writing documents — `insert()`, `update()`, `delete()`…

This page explains the methods of a `Documents` model that create, change and delete documents. For the links between documents, see [The links between documents](edges.md).

All the examples start from the same invented data. The `users` collection holds three users, Alice, Bob and Zoé:

| Key (`_key`) | `name` | `city` | `visits` | `settings` |
|---|---|---|---|---|
| `alice` | Alice | Lyon | `12` | `{ language : "fr" , theme : "dark" }` |
| `bob` | Bob | Lyon | `3` | *(absent)* |
| `zoe` | Zoé | Nantes | `0` | *(absent)* |

Each document also holds two dates: `created`, the day it was created, and `modified`, the day of its last change.

The `$users` model reads and writes these documents:

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

$users = new Documents( $container , [ AQL::COLLECTION => 'users' ] ) ;
```

In each table of results, every row starts again from these three documents.

## The methods at a glance

| I want to… | Method |
|---|---|
| create a document | [`insert()`](#insert--create-a-document) |
| change some attributes of a document | [`update()`](#update--change-a-document) |
| only note a date | [`updateDate()`](#updatedate--note-a-date) |
| change several documents, all or none | [`updateMany()`](#updatemany--change-several-documents-all-or-none) |
| replace the whole content of a document | [`replace()`](#replace--replace-a-document) |
| create a document, or change it when it exists | [`upsert()`](#upsert--create-or-change) |
| create a document, or replace it when it exists | [`repsert()`](#repsert--create-or-replace) |
| delete one or several documents | [`delete()`](#delete--delete-documents) |
| empty the collection | [`truncate()`](#truncate--empty-the-collection) |

To add, move or remove an item in a list stored inside a document, see [Array fields](../db/arrays.md).

**Change or replace?** This is the most important difference of this page. The same thing is given, `[ 'city' => 'Nantes' ]`, for Alice:

| Method | What is left of Alice |
|---|---|
| `update()` | her name, her visits and her settings are kept; only the city changes |
| `replace()` | the city, and nothing else: the name, the visits and the settings are lost |

## `insert()` — create a document

`insert()` adds a document to the collection, and returns it as it is stored.

**The situation.** Paul signs up. His city is not known yet.

```php
$paul = $users->insert
([
    Arango::DOC => [ 'name' => 'Paul' , 'city' => null , 'visits' => 1 ] ,
]) ;
```

### How it works

1. The model tells the listeners of `beforeInsert`.
2. It removes from the document the attributes that are `null`: here, `city`.
3. It adds the dates `created` and `modified`, set to the present moment. If the document already gives `created`, that date is kept.
4. One query writes the document. If you give no `_key`, the database chooses one.
5. It tells the listeners of `afterInsert`, with the created document.

### The query produced

```aql
INSERT @insert INTO @@collection
RETURN NEW
```

| Part | What it does |
|---|---|
| `INSERT @insert` | Writes the document. Your values travel apart, in `@insert`: they cannot change the query. |
| `INTO @@collection` | In the `users` collection. |
| `RETURN NEW` | Returns the created document, with its key and its dates. |

### What you get

| What I write in `Arango::DOC` | What happens | What I get |
|---|---|---|
| `[ 'name' => 'Paul' , 'city' => null ]` | the document is created, without `city` | that document, with its key and its dates |
| `[ '_key' => 'paul' , 'name' => 'Paul' ]` | the document is created, with that key | that document |
| `[ '_key' => 'alice' , 'name' => 'Paul' ]` | nothing: the key is already taken | an `ArangoException`, with the code `409` |
| `[]` | an empty document is created, with its dates only | that document |
| *(nothing: `Arango::DOC` is absent)* | nothing | an `InvalidArgumentException` |

A value already taken in a [unique index](../indexes.md#unique-lookup--persistent--unique) gives the same error `409`.

### The options

| Option | What it does |
|---|---|
| `Arango::DOC` | The document: an array, an object, or an [AQL expression](#writing-an-aql-expression). |
| `Arango::OMIT_WHEN` | Chooses the attributes to remove before the write: see [The empty values](#the-empty-values--arangoomit_when). |
| `Arango::REMOVE_KEYS` | The keys to [never write](#leaving-some-keys-out--arangoremove_keys). |
| `Arango::ENSURE` | A function that [completes the document](#completing-the-document--arangoensure) right before the write. |
| `Arango::TOUCH` | `false`: writes [no date](#the-dates--arangotouch), the document keeps its own. |
| `Arango::OPTIONS` | The options of the `INSERT`: `overwriteMode`, `waitForSync`… See [`InsertOptions`](../options.md#options-per-operation). |

**When the key already exists.** `overwriteMode` says what to do, instead of the error `409`:

| `Arango::OPTIONS` | What happens to Alice | What I get |
|---|---|---|
| `[ 'overwriteMode' => 'ignore' ]` | nothing, she is kept as she is | `null` |
| `[ 'overwriteMode' => 'update' ]` | her attributes are changed, the others are kept | Alice, changed |
| `[ 'overwriteMode' => 'replace' ]` | her whole content is replaced | Alice, replaced |

**The situation.** The new city of Alice comes in, and we do not know whether she is already registered.

```php
$alice = $users->insert
([
    Arango::DOC     => [ '_key' => 'alice' , 'city' => 'Nantes' ] ,
    Arango::OPTIONS => [ 'overwriteMode' => 'update' ] ,
]) ;
// name : "Alice" , city : "Nantes" , visits : 12 , …
```

Alice keeps her creation date, with `update` as with `replace`. Only a `created` given in the document changes it. `update` also keeps the lists declared in [`AQL::ARRAYS`](../db/arrays.md) that you do not give. If Alice did not exist, she would be created with the present date and empty lists.

### What the listeners receive

| Signal | What `data` holds |
|---|---|
| `beforeInsert` | `null`: nothing is written yet. |
| `afterInsert` | The created document. `null` when `overwriteMode: "ignore"` kept the one that existed. |

When the database refuses the write, only the listeners of `beforeInsert` have been told. When `Arango::DOC` is missing, the exception comes before the signals: no listener is told.

### The pitfalls

- **A `modified` given in the document is replaced by the present moment.** A given `created` is kept. To keep both, add [`Arango::TOUCH => false`](#the-dates--arangotouch).
- **With `Arango::TOUCH => false`, no date is added.** A document given without `created` is stored without a creation date. With `overwriteMode: "replace"`, the stored document loses its own too.
- **With `overwriteMode: "update"`, `Arango::ENSURE` receives what you give, not the stored document.** A function that sets `visits` to `0` when it is missing would therefore reset the counter of Alice to `0`. To complete the new documents only, use [`upsert()`](#upsert--create-or-change).
- **A `null` is also removed inside an object or a list.** The list `[ 'a' , null , 'b' ]` is stored as `[ 'a' , 'b' ]`.

## `update()` — change a document

`update()` changes the attributes you give, and keeps all the others.

**The situation.** Alice moves to Nantes.

```php
$alice = $users->update
([
    Arango::VALUE => 'alice' ,
    Arango::DOC   => [ 'city' => 'Nantes' ] ,
]) ;
```

### How it works

1. The model tells the listeners of `beforeUpdate`.
2. It adds the date `modified` to your changes.
3. One single query finds the document and writes the changes.
4. It tells the listeners of `afterUpdate`, with the changed document.

### The query produced

```aql
FOR doc IN @@collection
  FILTER doc._key == @key
  UPDATE doc WITH @update IN @@collection
  RETURN NEW
```

| Part | What it does |
|---|---|
| `FOR doc IN @@collection` | Goes through the `users` collection. |
| `FILTER doc._key == @key` | Keeps the document whose key is `alice`. |
| `UPDATE doc WITH @update` | Writes your changes in that document. |
| `RETURN NEW` | Returns the document as it is after the write. |

### What you get

| What I write | What happens | What I get |
|---|---|---|
| `VALUE => 'alice'` , `DOC => [ 'city' => 'Nantes' ]` | the city changes | Alice, whole and up to date |
| `VALUE => 'alice'` , `DOC => [ 'city' => null ]` | the city is now `null` | Alice, with `city: null` |
| `VALUE => 'alice'` , `DOC => [ 'settings' => [ 'theme' => 'light' ] ]` | the theme changes, the language is kept | Alice, up to date |
| `VALUE => 'unknown'` , `DOC => [ 'city' => 'Nantes' ]` | nothing | `null` |
| `KEY => 'city'` , `VALUE => 'Lyon'` , `DOC => [ 'zone' => 'B' ]` | Alice and Bob are changed | the list of both |
| `VALUE => 'alice'`, without `DOC` | nothing | an `InvalidArgumentException` |

So an object is completed, but a list is replaced as a whole. To add a single item to a list, see [Array fields](../db/arrays.md).

### The options

| Option | What it does |
|---|---|
| `Arango::VALUE` | The key of the document to change. |
| `Arango::KEY` | The attribute to compare, `_key` by default. Choose a **unique** attribute: see [the pitfalls](#the-pitfalls-of-update-and-replace). |
| `Arango::DOC` | The changes: an array, an object, or an [AQL expression](#writing-an-aql-expression). |
| `Arango::CONDITIONS` and `Arango::BINDS` | Conditions the document must also meet, and their values. |
| `Arango::PREFIX` | A [second name for the document](reading.md#naming-the-document--arangoprefix) in your conditions, added to `doc`. |
| `Arango::RETURN` | `Clause::NEW` by default: the document after the write. `Clause::OLD`: the document before it. |
| `Arango::TOUCH` | `false`: does not change [the date `modified`](#the-dates--arangotouch). |
| `Arango::OPTIONS` | The options of the `UPDATE`: `keepNull`, `mergeObjects`, `waitForSync`… See [`UpdateOptions`](../options.md#options-per-operation). |

`update()` also reads `Arango::OMIT_WHEN`, `Arango::REMOVE_KEYS` and `Arango::ENSURE`, explained in [The common settings](#the-common-settings).

To write a link along with the document, `insert()`, `update()`, `replace()`, `upsert()` and `repsert()` read `Arango::RELATIONS`: see [Writing the links of a document along with it](declaration.md#writing-the-links-of-a-document-along-with-it--arangorelations).

**The situation.** Two people change the same record. The city of Alice must change only if she is still in Lyon.

```php
$alice = $users->update
([
    Arango::VALUE      => 'alice' ,
    Arango::DOC        => [ 'city' => 'Nantes' ] ,
    Arango::CONDITIONS => [ 'doc.city == @from' ] ,
    Arango::BINDS      => [ 'from' => 'Lyon' ] ,
]) ;
// FILTER doc._key == @key && doc.city == @from
// null if Alice is no longer in Lyon: nothing is written
```

The document is checked and written by the same query. In a condition, its name is `doc`.

**The situation.** The city of Alice must be erased, not stored as `null`.

```php
$users->update
([
    Arango::VALUE   => 'alice' ,
    Arango::DOC     => [ 'city' => null ] ,
    Arango::OPTIONS => [ 'keepNull' => false ] ,
]) ;
// the city attribute no longer exists in the document
```

### What the listeners receive

| Signal | What `data` holds |
|---|---|
| `beforeUpdate` | `null`: nothing is written yet. |
| `afterUpdate` | What the method returns: the changed document, the list of the documents when the value is shared, or `null` when none was found. |

A listener of `afterUpdate` must therefore check `data` before using it: see [What a listener receives](../lifecycle-signals-cascade.md#what-a-listener-receives).

When `Arango::DOC` is missing, no listener is told, as for `insert()`.

### The pitfalls of `update()` and `replace()`

- **A shared value changes all the documents that hold it.** With `Arango::KEY => 'city'` and `Arango::VALUE => 'Lyon'`, Alice and Bob are both changed. The method then returns their list, not an object: plan for both, or choose a unique attribute. To give each document its own changes, use [`updateMany()`](#updatemany--change-several-documents-all-or-none).
- **Do not forget `Arango::VALUE` when you give `Arango::KEY`.** `Arango::KEY => 'nickname'` without a value, or with `null`, throws an `InvalidArgumentException`, before any write and any signal: the call would aim at all the documents that have no `nickname`. To change them, find them with `list()`, then use [`updateMany()`](#updatemany--change-several-documents-all-or-none). With `_key`, `_id` or `_rev`, which every document has, an absent value changes nothing and returns `null`.
- **A key is a text.** `Arango::VALUE => 12` does not find the document whose key is `'12'`, and returns `null`.
- **`null` means "not found or refused".** The method throws no error when the document does not exist or does not meet the conditions.

### `updateDate()` — note a date

`updateDate()` writes the present moment in an attribute, `modified` by default.

**The situation.** The last visit of Alice is noted. It is not a change of her record.

```php
$users->updateDate( [ Arango::VALUE => 'alice' , Arango::TOUCH => false ] , 'lastVisit' ) ;
```

| What I write | What changes |
|---|---|
| `updateDate( [ Arango::VALUE => 'alice' ] )` | `modified` |
| `updateDate( [ Arango::VALUE => 'alice' ] , 'lastVisit' )` | `lastVisit` **and** `modified` |
| `updateDate( [ Arango::VALUE => 'alice' , Arango::TOUCH => false ] , 'lastVisit' )` | `lastVisit` only |

The query is the one of `update()`, with the same refusals, and the method returns the same thing. **It tells no listener.**

## `updateMany()` — change several documents, all or none

`updateMany()` changes several documents in one single query. If one of them does not exist, none is changed.

**The situation.** The counter of Alice goes back to zero, and Bob moves.

```php
$changed = $users->updateMany
([
    Arango::DOCUMENTS =>
    [
        'alice' => [ 'visits' => 0 ] ,
        'bob'   => [ 'city' => 'Nantes' ] ,
    ] ,
]) ;
```

`Arango::DOCUMENTS` gives the changes of each document, by key. They are written as with `update()`: the other attributes are kept. All the documents receive the same date `modified`.

```aql
FOR item IN @items
  UPDATE item IN @@collection
  RETURN NEW
```

| What `Arango::DOCUMENTS` holds | What happens | What I get |
|---|---|---|
| `alice` and `bob` | both are changed | the list of both, up to date |
| `alice` and `unknown` | **nothing**: Alice is not changed either | an `ArangoException`, with the code `404` |
| `[]` | no query is sent | `[]` |

**The options.** `Arango::TOUCH => false` does not change `modified`. `Arango::OPTIONS` holds the options of the `UPDATE`. If a change holds a `_key`, the key of the array wins. The method reads neither `Arango::CONDITIONS`, nor `Arango::REMOVE_KEYS`, nor `Arango::OMIT_WHEN`.

**The situation.** All the users of Lyon move to Nantes. Their keys are read, then they are changed together.

```php
$lyon = $users->list( [ Arango::CONDITIONS => [ 'doc.city == @city' ] , Arango::BINDS => [ 'city' => 'Lyon' ] ] ) ;

$users->updateMany
([
    Arango::DOCUMENTS => array_fill_keys( array_column( $lyon , '_key' ) , [ 'city' => 'Nantes' ] ) ,
]) ;
```

### The pitfalls

- **No listener is told**, as for [other writes](../lifecycle-signals-cascade.md#the-writes-that-tell-nobody). Neither are the services declared in [`Arango::INVALIDATES`](../lifecycle-signals-cascade.md): call their `invalidate()` after the write.
- **The links are refused.** The method changes the attributes of the documents, nothing else. With a link in `Arango::RELATIONS`, it raises an `InvalidArgumentException` before any write.
- **`ignoreErrors: true` cancels the promise.** With this option, a document that is not found is skipped, and the others are changed.
- **On several servers, the promise has a limit.** When a collection is split into several pieces (*shards*), some of the documents may be written and not the others.

## `replace()` — replace a document

`replace()` replaces the whole content of a document with the one you give. What you do not give is lost.

**The situation.** The record of Alice is typed again, as a whole.

```php
$alice = $users->replace
([
    Arango::VALUE => 'alice' ,
    Arango::DOC   => [ 'name' => 'Alice' , 'city' => 'Nantes' ] ,
]) ;
// visits and settings no longer exist
```

The document keeps its key and its creation date: it is still the same document.

```aql
FOR doc IN @@collection
  FILTER doc._key == @key
  REPLACE doc WITH MERGE( KEEP( doc , "created" ) , @replace ) IN @@collection
  RETURN NEW
```

| Part | What it does |
|---|---|
| `FILTER …` | Keeps the document whose key is `alice`. |
| `KEEP( doc , "created" )` | Takes its creation date again. |
| `REPLACE doc WITH …` | Replaces all the rest with your attributes and the new date `modified`. |

| What I write | What happens | What I get |
|---|---|---|
| `VALUE => 'alice'` , `DOC => [ 'name' => 'Alice' ]` | only the name and the dates are left | Alice, replaced |
| `VALUE => 'alice'` , `DOC => [ 'name' => 'Alice' , 'city' => null ]` | the city is stored as `null` | Alice, with `city: null` |
| `VALUE => 'unknown'` , `DOC => [ 'name' => 'Alice' ]` | nothing: no document is created | `null` |
| `VALUE => 'alice'` , `DOC => []` | everything is erased, except the key and the dates | Alice, empty |
| `VALUE => 'alice'`, without `DOC` | nothing | an `InvalidArgumentException` |

`replace()` reads the same options as [`update()`](#the-options-1), except `keepNull` and `mergeObjects`, which make no sense here.

**What the listeners receive.** `beforeReplace` holds `null`. `afterReplace` holds what the method returns: the replaced document, the list of the documents when the value is shared, or `null`. Without `Arango::DOC`, no listener is told.

**The pitfalls.** They are [the ones of `update()`](#the-pitfalls-of-update-and-replace), and they cost more: with a shared value, all the documents that hold it receive the same content. There is one more: with `Arango::TOUCH => false`, the creation date is no longer taken again. Give it in the document.

## `upsert()` — create or change

`upsert()` looks for a document. If it exists, the method changes it; otherwise, it creates it.

**The situation.** Each sign-in counts as a visit. At the first one, the user does not exist yet.

```php
$user = $users->upsert
([
    Arango::SEARCH => [ 'name' => 'Alice' ] ,
    Arango::INSERT => [ 'name' => 'Alice' , 'visits' => 1 ] ,
    Arango::UPDATE => '{ visits : OLD.visits + 1 }' ,
]) ;
```

### How it works

1. You give three things: what to look for, the document to create, and the changes to write if it already exists.
2. The model tells the listeners of `beforeUpsert`.
3. One single query looks for the document, then creates or changes it.
4. It tells the listeners of `afterUpsert`, with the written document.

### The query produced

```aql
UPSERT @search
INSERT @insert
UPDATE MERGE( { visits : OLD.visits + 1 } , { modified : DATE_ISO8601( DATE_NOW() ) } )
IN users
RETURN NEW
```

| Part | What it does |
|---|---|
| `UPSERT @search` | Looks for a document whose name is "Alice". |
| `INSERT @insert` | If there is none, creates this one. |
| `UPDATE …` | If there is one, writes these changes. `OLD` is the document found. |
| `RETURN NEW` | Returns the document after the write. |

When `Arango::UPDATE` is an array, the query becomes `UPDATE @update`.

### What you get

| The name looked for | What happens | What I get |
|---|---|---|
| `Alice` | the counter goes from `12` to `13`, the rest is kept | Alice, up to date |
| `Paul` | a document is created, with `visits: 1` | that new document |

If `Arango::INSERT`, `Arango::UPDATE`, or something to look for is missing, the method throws an `InvalidArgumentException`.

### The options

| Option | What it does |
|---|---|
| `Arango::SEARCH` | The values the document must have. |
| `Arango::FILTER` and `Arango::BINDS` | The other way to look for it: conditions, and their values. The document looked for is named `$CURRENT` there. |
| `Arango::INSERT` | The document to create. |
| `Arango::UPDATE` | The changes to write: an array, an object, or an [AQL expression](#writing-an-aql-expression). |
| `Arango::RETURN` | `Clause::NEW` by default. `Clause::WITH_STATUS` also says what happened. |
| `Arango::RAW` | `true`: returns the result without passing it through the class or the alterations of the model. |
| `Arango::TOUCH` | `false`: writes [no date](#the-dates--arangotouch). |
| `Arango::RELATIONS` | The links to write along with the document, created or changed: see [Writing the links of a document along with it](declaration.md#writing-the-links-of-a-document-along-with-it--arangorelations). |
| `Arango::OPTIONS` | See [`UpsertOptions`](../options.md#options-per-operation). |

`Arango::REMOVE_KEYS` applies to the creation and to the change. `Arango::ENSURE` applies to the creation only.

**The situation.** We want to know whether the user was just created, to welcome them.

```php
use oihana\arango\db\enums\Clause ;

$result = $users->upsert
([
    Arango::SEARCH => [ 'name' => 'Paul' ] ,
    Arango::INSERT => [ 'name' => 'Paul' , 'visits' => 1 ] ,
    Arango::UPDATE => '{ visits : OLD.visits + 1 }' ,
    Arango::RETURN => Clause::WITH_STATUS ,
    Arango::RAW    => true ,
]) ;

$result->type ; // 'insert' : Paul was just created ( 'update' if he existed )
$result->doc  ; // the document
```

**The situation.** The search must ignore the capital letters.

```php
$users->upsert
([
    Arango::FILTER => [ 'LOWER( $CURRENT.name ) == @name' ] ,
    Arango::BINDS  => [ 'name' => 'alice' ] ,
    Arango::INSERT => [ 'name' => 'Alice' , 'visits' => 1 ] ,
    Arango::UPDATE => '{ visits : OLD.visits + 1 }' ,
]) ;
```

Write the condition between single quotes: between double quotes, PHP would take `$CURRENT` for one of its variables.

### What the listeners receive

| Signal | What `data` holds |
|---|---|
| `beforeUpsert` | `null`: nothing is written yet. |
| `afterUpsert` | What the method returns: the document, or the object `{ doc , type }` with `Clause::WITH_STATUS`. |

The listeners of `insert()` and `update()` are not told. A service that follows every write must therefore listen to `afterUpsert` too.

When what to look for, the document to create or the change to write is missing, the exception comes before the signals: no listener is told.

### The pitfalls

- **Put in `Arango::INSERT` what you look for.** Otherwise, the created document is not found the next time, and each call creates a new one.
- **Only one document is changed.** If several match, as with `[ 'city' => 'Lyon' ]`, the database takes one, without saying which.
- **Two calls at the same moment may create two documents.** Only a unique index on the attribute looked for prevents it: see [Indexes](../indexes.md#unique-lookup--persistent--unique).
- **With `Clause::WITH_STATUS`, add `Arango::RAW => true`** if the model declares a class (`AQL::SCHEMA`). Without it, the object `{ doc , type }` is read as if it were a document, and its content is lost.
- **`Arango::CONDITIONS` is not read.** Put your conditions in `Arango::FILTER`.
- **To write a link, the method must return the document.** With `Arango::RELATIONS`, keep `Clause::NEW`, or `Clause::WITH_STATUS` and `Arango::RAW => true`. Otherwise the document is written, the link is not, and the call raises an `UnexpectedValueException`.

## `repsert()` — create or replace

`repsert()` looks for a document, as `upsert()` does. If it exists, the method **replaces** its whole content; otherwise, it creates it.

**The situation.** The records of another software are copied. The copy must be faithful, with the original dates.

```php
$copy = [ 'name' => 'Alice' , 'city' => 'Lyon' , 'created' => '2024-05-12' , 'modified' => '2025-11-03' ] ;

$users->repsert
([
    Arango::SEARCH  => [ 'name' => 'Alice' ] ,
    Arango::INSERT  => $copy ,
    Arango::REPLACE => $copy ,
    Arango::TOUCH   => false ,
]) ;
```

Without `Arango::TOUCH => false`, each pass would date every record from the moment of the copy. The ones that really changed could no longer be seen.

```aql
UPSERT @search
INSERT @insert
REPLACE @replace
IN users
RETURN NEW
```

| The name looked for | What happens | What I get |
|---|---|---|
| `Alice` | her whole content is replaced: `visits` and `settings` are lost | Alice, replaced |
| `Paul` | a document is created | that new document |

Compared with [`upsert()`](#upsert--create-or-change):

- the changes are given in `Arango::REPLACE`, in place of `Arango::UPDATE`;
- with `Clause::WITH_STATUS`, `type` is `'replace'` or `'insert'`;
- without `Arango::TOUCH => false`, the replaced document keeps its creation date.

The other options, the signals (`beforeUpsert` and `afterUpsert`) and the pitfalls are the same.

## `delete()` — delete documents

`delete()` deletes one or several documents, and returns what was deleted.

**The situation.** Alice closes her account.

```php
$deleted = $users->delete( [ Arango::VALUE => 'alice' ] ) ;
```

### How it works

1. The model tells the listeners of `beforeDelete`.
2. One single query finds the documents and deletes them.
3. It tells the listeners of `afterDelete`, with what was deleted. The models of links are among them, and come before the usual listeners: they then remove the links of Alice.

### The query produced

```aql
FOR doc IN @@collection
  FILTER doc._key IN [ @value ]
  REMOVE { _key: doc._key } IN users
  RETURN OLD
```

| Part | What it does |
|---|---|
| `FOR doc IN @@collection` | Goes through the `users` collection. |
| `FILTER doc._key IN [ … ]` | Keeps the documents whose key is in the list. |
| `REMOVE …` | Deletes them. |
| `RETURN OLD` | Returns each document as it was before it was deleted. |

### What you get

| What I write | What is deleted | What I get |
|---|---|---|
| `VALUE => 'alice'` | Alice | Alice |
| `VALUE => 'unknown'` | nothing | `null` |
| `VALUE => [ 'alice' , 'zoe' ]` | Alice and Zoé | the list of both |
| `VALUE => [ 'alice' , 'unknown' ]` | Alice | a list, with Alice only |
| `VALUE => [ 'unknown' , 'absent' ]` | nothing | `[]` |
| `KEY => 'city'` , `VALUE => 'Lyon'` | Alice and Bob | the list of both |
| `KEY => 'city'` , `VALUE => 'Nantes'` | Zoé | Zoé |
| *(nothing: `Arango::VALUE` is absent)* | nothing, and no query is sent | `null` |

The rule holds in two lines:

- **several values**: always a list;
- **a single value**: the document when there is only one, their list when there are several, `null` when there is none.

### The options

| Option | What it does |
|---|---|
| `Arango::VALUE` | The value looked for, or a list of values. |
| `Arango::KEY` | The attribute to compare, `_key` by default. |
| `Arango::CONDITIONS` and `Arango::BINDS` | Conditions the documents must also meet, and their values. The document is named `doc` there. |
| `Arango::DOC_REF` or `Arango::PREFIX` | A [second name for the document](reading.md#naming-the-document--arangoprefix) in your conditions, added to `doc`. |

**The situation.** The users of Lyon who came fewer than ten times are deleted, and we want to know how many.

```php
$deleted = $users->delete
([
    Arango::KEY        => 'city' ,
    Arango::VALUE      => [ 'Lyon' ] ,
    Arango::CONDITIONS => [ 'doc.visits < @min' ] ,
    Arango::BINDS      => [ 'min' => 10 ] ,
]) ;
// only Bob is deleted: Alice came twelve times

$count = match( true )
{
    is_array( $deleted ) => count( $deleted ) ,
    $deleted === null    => 0 ,
    default              => 1 ,
} ;
```

A list of a single value counts as a single value: the result may be a document, a list or `null`. So all three must be expected.

### What the listeners receive

| Signal | What `data` holds |
|---|---|
| `beforeDelete` | `null`: nothing is deleted yet. |
| `afterDelete` | Exactly what the method returns: a document, a list, or `null`. |

Both signals leave even when nothing is deleted.

### The pitfalls

- **The links only disappear if their model is loaded.** It is the `Edges` model that listens to the deletion. If it is not in memory, the links stay, broken: see [the automatic purge](../lifecycle-signals-cascade.md#layer-1--automatic-edge-purge).
- **A key is a text.** `Arango::VALUE => 12` does not delete the document whose key is `'12'`.
- **An absent attribute is `null`.** `Arango::KEY => 'nickname'` with `Arango::VALUE => [ null ]` deletes all the documents that have no `nickname`.
- **An absent attribute also passes the "less than" test.** The condition `doc.visits < @min` takes a user who has no counter. Add `doc.visits != null` to keep them.

## `truncate()` — empty the collection

`truncate()` deletes all the documents of the collection. The collection and its indexes stay.

**The situation.** A test database is reset.

```php
$users->truncate() ; // true
```

It returns `true` when the collection was emptied, and `false` otherwise, for example when it does not exist.

**What the listeners receive.** `beforeTruncate`, then `afterTruncate` when the collection was emptied. These two signals hold no `data`: they do not say which documents disappeared.

**The pitfall.** The links are not deleted. After `$users->truncate()`, the ones of the `user_has_roles` collection all start from a user who no longer exists. Empty their collection too:

```php
$userHasRoles->truncate() ;
```

## The common settings

| Setting | `insert()` | `update()` | `replace()` | `upsert()`, `repsert()` | `updateMany()` |
|---|---|---|---|---|---|
| A `null` attribute is… | removed | written | written | removed at the creation, written otherwise | written |
| `Arango::OMIT_WHEN` | yes | yes | yes | yes | no |
| `Arango::REMOVE_KEYS` | yes | yes | yes | yes | no |
| `Arango::ENSURE` | yes | yes | yes | at the creation | no |
| `Arango::TOUCH` | yes | yes | yes | yes | yes |
| `Arango::DEBUG` | yes | yes | yes | yes | yes |

`Arango::DEBUG => true` writes the query and its values in the log of the model. `delete()` reads it too.

### What a write returns

A write method returns the document **as it is stored**, with all its attributes, even the ones the model does not declare in `AQL::FIELDS`. It then passes through the class (`AQL::SCHEMA`) and the alterations (`AQL::ALTERS`) of the model, which do not change the database.

To answer a client, read the document again with `get()`: the declared fields, the skins and the permissions only apply to a read. This is what [the controllers](../controllers/README.md) do.

### The empty values — `Arango::OMIT_WHEN`

`Arango::OMIT_WHEN` is a list of functions. Each value of the document is given to them; if one answers `true`, the attribute is not written.

**The situation.** A form sends empty fields. They must not erase what is stored.

```php
$users->update
([
    Arango::VALUE     => 'alice' ,
    Arango::DOC       => [ 'name' => 'Alice B.' , 'city' => '' ] ,
    Arango::OMIT_WHEN => [ fn( $value ) => $value === null || $value === '' ] ,
]) ;
// the name changes, the city is kept
```

| `Arango::OMIT_WHEN` | What is not written |
|---|---|
| `null` | the attributes that are `null`: this is the default choice of a creation |
| `[]` | nothing is removed: this is the default choice of the other writes |
| `[ fn( $value ) => … ]` | the attributes for which the function answers `true` |

### Leaving some keys out — `Arango::REMOVE_KEYS`

The given keys are removed from the document before the write, at any depth:

```php
$users->insert( [ Arango::DOC => [ 'name' => 'Paul' , 'token' => 'x' ] , Arango::REMOVE_KEYS => [ 'token' ] ] ) ;
// token is not written
```

With `update()`, the attribute already stored is not erased: it is simply not changed.

### Completing the document — `Arango::ENSURE`

`Arango::ENSURE` is a function. It receives the document right before the write, and must return it.

**The situation.** Every new user has a counter, even if nobody gave it.

```php
$users->insert
([
    Arango::DOC    => [ 'name' => 'Paul' ] ,
    Arango::ENSURE => function( array $doc ) :array
    {
        $doc[ 'visits' ] ??= 0 ;
        return $doc ;
    } ,
]) ;
// { name : "Paul" , visits : 0 , … }
```

**The pitfall.** With `update()`, the function receives your **changes**, not the stored document. The same function would therefore put the counter of Alice back to `0` at each change.

### The dates — `Arango::TOUCH`

A creation writes `created` and `modified`. The other writes only change `modified`, and keep `created`. A `PUT` route does the same.

**The situation.** Every night, the customers of another software are copied. Paul was created there on 12 May 2024, and he arrives here today.

```php
$customer = [ 'name' => 'Paul' , 'created' => '2024-05-12T00:00:00.000Z' ] ;

$users->upsert
([
    Arango::SEARCH => [ 'name' => 'Paul' ] ,
    Arango::INSERT => $customer ,
    Arango::UPDATE => $customer ,
]) ;
// created  : 2024-05-12T00:00:00.000Z , the date given
// modified : the present moment
```

The `created` date you give is always kept, at the creation as on the next passes. This applies to `insert()`, `upsert()`, `repsert()`, `update()` and `replace()`. A `null` date counts as a missing one when the document is given as an array or an object.

It is stored **as you write it**. Give it in the form of the example, in universal time (`Z`): dates are sorted as texts, and two different forms would be put in the wrong order.

`modified`, however, is always replaced by the present moment, except with `Arango::TOUCH => false`.

`Arango::TOUCH => false` leaves the dates alone. It is useful in two cases:

- **a copy**: the document keeps its original dates, with `insert()` if it is new, or [`repsert()`](#repsert--create-or-replace) if it may already exist;
- **a maintenance task**: a file stored elsewhere or an index computed again do not change the document for those who read it.

```php
$users->update
([
    Arango::VALUE => 'alice' ,
    Arango::DOC   => [ 'folder' => 'archive' ] ,
    Arango::TOUCH => false ,
]) ;
// modified has not moved
```

At the creation, give both dates in the document: none is added.

```php
$users->insert
([
    Arango::DOC   => [ 'name' => 'Paul' , 'created' => '2024-05-12T00:00:00.000Z' , 'modified' => '2025-11-03T00:00:00.000Z' ] ,
    Arango::TOUCH => false ,
]) ;
// created  : 2024-05-12T00:00:00.000Z
// modified : 2025-11-03T00:00:00.000Z
```

[`insertEdge()`](edges.md#insertedge--create-a-link) reads this option too, for a link. The relations received by a controller do not read it: the write of the document has already dated it.

### Writing an AQL expression

In place of an array, you can give a text: it is written as it stands in the query. The computation is then done in the database, from the stored value.

**The situation.** A visit is added to Alice, without reading her counter first.

```php
$users->update( [ Arango::VALUE => 'alice' , Arango::DOC => '{ visits : doc.visits + 1 }' ] ) ;
// UPDATE doc WITH MERGE( { visits : doc.visits + 1 } , { modified : DATE_ISO8601( DATE_NOW() ) } ) …
```

The document already stored is named `doc` in `update()` and `replace()`, and `OLD` in `upsert()` and `repsert()`. The dates are added as usual.

- ⚠ **Never put a value received from a client in it.** Pass it through `Arango::BINDS`: `'{ city : @city }'` with `[ 'city' => $city ]`.
- `Arango::OMIT_WHEN`, `Arango::REMOVE_KEYS` and `Arango::ENSURE` have no effect on an expression.

### An empty object becomes an empty list

PHP reads `{}` and `[]` as the same empty array. A field that holds `{}` in the database is therefore returned as `[]`, and writing it back after reading it stores `[]`. An empty array or `new stdClass` also give `[]`. Only an AQL expression keeps the object: `Arango::DOC => '{ settings : {} }'`.

## See also

- [Declaring a model](declaration.md) — a model step by step, all the keys, and what happens when one of them is missing.
- [Reading documents](reading.md) — read, count and sum up documents.
- [The links between documents](edges.md) — create, read and delete the links of an `Edges` model.
- [Signals & cascade](../lifecycle-signals-cascade.md) — connect a listener, refuse a write, and what happens to the links when a document is deleted.
- [Array fields](../db/arrays.md) — write a single item of a list.
- [Payloads](../controllers/payloads.md) — what a controller accepts to write from an HTTP request.
