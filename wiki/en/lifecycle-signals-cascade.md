# Signals & cascade (model lifecycle)

Every write on a `Documents` or `Edges` model — `insert`, `update`, `replace`, `upsert`, `repsert`, `delete`, `truncate` — emits a pair of **signals**, one *before* and one *after* the operation. A few writes [emit none](#the-writes-that-tell-nobody). A listener connected to these signals can **inspect** the incoming data, **react** to the result, or trigger a **side effect**.

The most powerful built-in side effect is the **delete cascade**. Deleting a vertex document automatically removes its edges, and — if you declared it — **purges the documents on the other end** in the direction you choose (`INBOUND` / `OUTBOUND` / `BOTH`). This is how you empty other collections by deleting a single document, without writing any application code.

The second one is quieter but just as useful: **invalidating dependent caches**. A service holding state derived from a collection must forget it as soon as the collection moves; `Arango::INVALIDATES` declares that on the model instead of re-coding it around every write.

```
            emit                       emit
   ┌──────────────────┐      ┌──────────────────┐
   │   beforeDelete   │      │   afterDelete    │
   └────────┬─────────┘      └────────┬─────────┘
            │                         │
   ─────────▼─────────  delete()  ────▼──────────────►  time
            │                         │
   (inspect / refuse)        (react / edges CASCADE)
```

> **The generic mechanism** (the `Signal` / `Payload` primitives, adding signals to an arbitrary model) is documented upstream in `oihana/php-models` → [Signals & notices](https://github.com/BcommeBois/oihana-php-models/blob/main/wiki/en/signals-notices.md). This page focuses on **what the `Documents`/`Edges` models of `oihana/php-arango` do with them**: the signals they emit and the delete cascade.

## Table of contents

1. [The six lifecycle signals](#the-six-lifecycle-signals)
   - [What a listener receives](#what-a-listener-receives)
   - [When a signal does not leave](#when-a-signal-does-not-leave)
   - [The writes that tell nobody](#the-writes-that-tell-nobody)
2. [Connecting a listener](#connecting-a-listener)
   - [Refusing a write](#refusing-a-write)
   - [When a listener fails](#when-a-listener-fails)
3. [The delete cascade](#the-delete-cascade)
   - [Layer 1 — automatic edge purge](#layer-1--automatic-edge-purge)
   - [Layer 2 — directional purge of linked documents (`Purge`)](#layer-2--directional-purge-of-linked-documents-purge)
4. [End-to-end example](#end-to-end-example)
5. [Invalidating dependent caches (`Arango::INVALIDATES`)](#invalidating-dependent-caches-arangoinvalidates)
   - [The `Invalidable` contract](#the-invalidable-contract)
   - [`DocumentFieldSetResolver` — a cached set of values](#documentfieldsetresolver--a-cached-set-of-values)
   - [`InheritedFieldSetResolver` — when membership runs downhill](#inheritedfieldsetresolver--when-membership-runs-downhill)
   - [What is silently skipped](#what-is-silently-skipped)
6. [Pitfalls & guarantees](#pitfalls--guarantees)
7. [See also](#see-also)

## The six lifecycle signals

A model announces each write twice: through a `before…` signal, just before it, and through an `after…` signal, just after it. Each signal is a public property of the model:

| Operation | *before* signal → notice | *after* signal → notice |
|---|---|---|
| `insert()`   | `$beforeInsert` → `BeforeInsert`     | `$afterInsert` → `AfterInsert`     |
| `update()`   | `$beforeUpdate` → `BeforeUpdate`     | `$afterUpdate` → `AfterUpdate`     |
| `replace()`  | `$beforeReplace` → `BeforeReplace`   | `$afterReplace` → `AfterReplace`   |
| `upsert()`, `repsert()` | `$beforeUpsert` → `BeforeUpsert` | `$afterUpsert` → `AfterUpsert` |
| `delete()`   | `$beforeDelete` → `BeforeDelete`     | `$afterDelete` → `AfterDelete`     |
| `truncate()` | `$beforeTruncate` → `BeforeTruncate` | `$afterTruncate` → `AfterTruncate` |

A listener receives a **notice**: a small object, whose class is in `oihana\models\notices`. It has four properties:

| Property | What it holds |
|---|---|
| `data` | The result of the write. Before the write, it is always `null`. |
| `context` | The array of options passed to the method. |
| `target` | The model that emitted the signal. |
| `type` | The name of the signal, for example `NoticeType::AFTER_DELETE`, which is `'afterDelete'`. |

The `Documents` and `Edges` models create their signals when they are built. So you can connect a listener at once, with no preliminary step.

### What a listener receives

The examples start from the same invented data. The `users` collection holds Alice and Bob, who are in Lyon, and Zoé, who is in Nantes. Alice has the roles `admin` and `editor`, Bob has the role `admin`, and Zoé has none.

**Before the write**, `data` is `null` for all the methods. To know what is about to be written or deleted, read `context`.

**After the write**, `data` holds what the method returns, except for `deleteEdge()`, its two shortcuts and `truncate()`:

| What I write | Signal | What `data` holds |
|---|---|---|
| `insert()` | `afterInsert` | the created document |
| `update()` or `replace()`, with a known key | `afterUpdate` or `afterReplace` | the changed document; with `Arango::RETURN => Clause::OLD`, the document as it was before |
| `update()` or `replace()`, with an unknown key | `afterUpdate` or `afterReplace` | `null` |
| `update()` or `replace()`, with `KEY => 'city'` , `VALUE => 'Lyon'` | `afterUpdate` or `afterReplace` | the list of Alice and Bob; the document if there is only one; `null` if there is none |
| `upsert()` or `repsert()` | `afterUpsert` | the written document; with `Clause::WITH_STATUS`, an object that holds `doc` and `type` |
| `arrayInsert()`, `arrayRemove()`, `arrayMove()`, `arrayReorder()`, `arrayUpdate()` (see [Array fields](db/arrays.md#signals)) | `afterUpdate` | the changed document; `null` if it does not exist; the list of the documents when several hold the value looked for |
| `delete()` with `VALUE => 'alice'` | `afterDelete` | the deleted document |
| `delete()` with `VALUE => 'unknown'`, or without a value | `afterDelete` | `null` |
| `delete()` with `VALUE => [ 'alice' , 'bob' ]` | `afterDelete` | the list of the deleted documents, even if there is only one; an empty list if there is none |
| `delete()` with `KEY => 'city'` , `VALUE => 'Lyon'` | `afterDelete` | the list of Alice and Bob; the document if there is only one; `null` if there is none |
| `truncate()` | `afterTruncate` | `null`: the signal does not say which documents have gone |
| `insertEdge()` | `afterInsert` | the created link |
| `deleteEdge()`, `deleteEdgeFrom()`, `deleteEdgeTo()`, `deleteEdges()` | `afterDelete` | **always a list**, even empty, even when the method returns only one link |

Both signals also leave when the write changed nothing, for example with an unknown key.

### When a signal does not leave

A write that fails emits no `after…` signal. The `before…` signal, however, has sometimes left already:

| What happens | `before…` | `after…` |
|---|---|---|
| The write goes through, even without changing anything | emitted | emitted |
| The database refuses the write: a key already taken, for example | emitted | no |
| `truncate()` returns `false`: the collection was not emptied | emitted | no |
| `insert()`, `update()` or `replace()` is called without a document | no | no |
| `upsert()` or `repsert()` is called without what to look for, without the document to create or without the change to write | no | no |
| `insertEdge()` finds a link that already exists | no | no |
| `deleteEdge()` is called without a document or a condition, or `deleteEdges()` with an empty list | no | no |

So do not rely on `before…` to know that a write took place: only `after…` says so.

### The writes that tell nobody

A few writes emit **no** signal:

| Write | What it does |
|---|---|
| `updateMany()` | changes several documents, all or none |
| `updateDate()` | updates a date |
| `arrayPurgeRef()` | removes a value from the lists of the whole collection |
| your own AQL query | everything you write with `getDocuments()` or its neighbours |

After one of them, it is up to you to do what the listener would have done. An AQL query that deletes Alice leaves her links in place, and a service declared in [`Arango::INVALIDATES`](#invalidating-dependent-caches-arangoinvalidates) keeps its old values.

A signal does not leave the model that emits it either. Another program, or a second model created on the same collection, hears nothing.

## Connecting a listener

A listener is a function connected to a signal with `connect()`. It receives the notice.

**The situation.** We want to keep a trace of each deleted user.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\models\notices\AfterDelete ;

$users = new Documents( $container , [ AQL::COLLECTION => 'users' ] ) ;

$users->afterDelete?->connect( function( AfterDelete $notice ) use ( $logger )
{
    // a document, a list or null : always turned into a list
    $deleted = is_array( $notice->data ) ? $notice->data : array_filter( [ $notice->data ] ) ;

    foreach ( $deleted as $user )
    {
        $logger->info( 'User deleted : ' . $user->_key ) ;
    }
} ) ;

$users->delete( [ Arango::VALUE => 'alice' ] ) ; // "User deleted : alice"
```

The listeners are called in the order in which they were connected. Two settings of `connect()` change that:

| Setting | What it does |
|---|---|
| `priority: 10` | The listener comes before those whose priority is smaller. It is `0` by default. |
| `autoDisconnect: true` | The listener is called only once, then removed. |

When a document is deleted, [the links](#layer-1--automatic-edge-purge) come before your usual listeners: their priority is `50`, in the constant `Edges::DELETE_VERTEX_PRIORITY`.

| The priority of your listener of `afterDelete` | When it is called |
|---|---|
| more than `50` | before the links are deleted |
| `0`, or nothing | after the links are deleted |

The detail of these settings is in the documentation of `oihana/php-models`, [Signals & notices](https://github.com/BcommeBois/oihana-php-models/blob/main/wiki/en/signals-notices.md#priorities-one-shot-listeners-and-cleanup).

### Refusing a write

A `before…` listener prevents the write by throwing an exception. Nothing is written, and the caller receives the exception.

**The situation.** The account of Alice must never be deleted.

```php
use oihana\models\notices\BeforeDelete ;

$users->beforeDelete?->connect( function( BeforeDelete $notice )
{
    if ( in_array( 'alice' , (array) ( $notice->context[ Arango::VALUE ] ?? [] ) , true ) )
    {
        throw new DomainException( 'This account cannot be deleted.' ) ;
    }
} ) ;

$users->delete( [ Arango::VALUE => 'alice' ] ) ;             // DomainException : Alice is still there
$users->delete( [ Arango::VALUE => [ 'alice' , 'bob' ] ] ) ; // DomainException : so is Bob
```

⚠ The listener only sees the **request**, not the documents it aims at. With `Arango::KEY => 'city'` and `Arango::VALUE => 'Lyon'`, nothing says that Alice is concerned, and she would be deleted. For a rule that must always hold, add a [condition](models/writing.md#delete--delete-documents) to the deletion, here `doc._key != "alice"`.

### When a listener fails

**The situation.** A listener of `afterDelete` sends an e-mail, and the mail server is down.

| What happens | Consequence |
|---|---|
| Alice is already deleted, and so are her links | The write is not undone. |
| The exception goes up to the caller | `delete()` returns nothing, and the caller believes that the deletion failed. |
| The next listeners are not called | A cache that should be emptied is not, for example. |

So catch the error in the listener when the write does not depend on it:

```php
$users->afterDelete?->connect( function( AfterDelete $notice ) use ( $mailer , $logger )
{
    try
    {
        $mailer->send( 'An account was deleted.' ) ;
    }
    catch ( Throwable $error )
    {
        $logger->error( $error->getMessage() ) ;
    }
} ) ;
```

### The pitfalls

- **A signal does not hold an object.** With `connect( [ $service , 'onDelete' ] )`, the signal does not prevent PHP from destroying `$service`. If nothing else keeps it, it hears nothing any more, without an error. An anonymous function, however, is kept.
- **The document in `data` is the one the method returns.** If the listener changes an attribute in it, the caller receives that change, but the database does not have it.
- **Changing `context` does not change the write.** The listener receives a copy of the array. A document passed as an object is an exception: changing it changes what is written.
- **A listener with a priority above `50` that fails leaves the links in place, broken.** It is called before they are deleted. A listener connected to the model **of the links** also stops the cascade when it fails: the other models of links are not called, and the [purge](#layer-2--directional-purge-of-linked-documents-purge) does not happen.
- **To read the links of a deleted document, listen to `beforeDelete`.** In a usual listener of `afterDelete`, they no longer exist.
- **Listen to the right model.** Two models created on the same collection each have their own signals. Always ask the container for the model: it returns the same one every time.

## The delete cascade

This is the answer to the question "how do I also delete what depends on a document?".

An `Edges` model stores the links between two collections: see [The links between documents](models/edges.md). It listens to the `afterDelete` signal of the models of its two sides. When a document disappears, it acts in **two layers**: it deletes its links, then, if you ask for it, the documents that were at the other end.

### Layer 1 — automatic edge purge

**The situation.** Alice has two roles. She is deleted, and no link must keep pointing to her.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Edges ;

$userHasRoles = new Edges( $container ,
[
    AQL::COLLECTION => 'user_has_roles' ,
    AQL::FROM       => $users , // the model of the documents the links leave from
    AQL::TO         => $roles , // the model of the documents the links lead to
]) ;

$users->delete( [ Arango::VALUE => 'alice' ] ) ;
// Alice and her two links are deleted. The roles admin and editor stay.
```

1. When it is built, `$userHasRoles` connects to the `afterDelete` signal of `$users` and of `$roles`.
2. `$users` deletes Alice, then emits `afterDelete`.
3. `$userHasRoles` receives the notice, and calls [`deleteEdges()`](models/edges.md#deleteedges--delete-all-the-links-of-a-document): all the links that leave from Alice, or lead to her, are deleted in one query.
4. `$userHasRoles` emits `beforeDelete` and `afterDelete` in its turn, with the list of the deleted links.

The cascade follows all the deleted documents. `delete()` with `Arango::KEY => 'city'` and `Arango::VALUE => 'Lyon'` deletes Alice, Bob, and their three links.

#### Loading the model of the links before deleting

A container creates a model only when it is asked for. As long as nobody has asked for `user_has_roles`, that model does not exist, and it listens to nothing.

| What the `users` model declares | `user_has_roles` is already created | The links of Alice |
|---|---|---|
| nothing | yes | deleted |
| nothing | no | **they stay, broken** |
| `AQL::EDGES => [ AQL::RESOLVE => [ 'user_has_roles' ] ]` | yes or no | deleted |
| `AQL::EDGES => [ 'roles' => [ AQL::MODEL => 'user_has_roles' ] ]` | yes or no | deleted |

In the last two cases, the `users` model names its links. `delete()` then asks the container for their model before deleting:

```php
$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::EDGES      => [ AQL::RESOLVE => [ 'user_has_roles' ] ] , // the identifier of the model in the container
]) ;
```

`AQL::RESOLVE` is for the links the document does not show. A relation that the document shows is already in `AQL::EDGES`, with its `AQL::MODEL`: there is nothing to add.

#### The pitfalls

- **Declare the links on both sides.** `users` names its links for the deletion of a user. For the deletion of a role, it is the `roles` model that must name them.
- **`AQL::RESOLVE` expects a list.** A text alone is ignored, without an error: the links stay.
- **A misspelt identifier is ignored, without an error.** The links stay too. The [`doctor`](commands/arangodb.md#the-notes) command reports both mistakes. [`countBrokenEdges()`](models/edges.md#countbrokenedges--count-the-broken-links) counts the links that have already stayed.
- **The class of the model must keep `_key`.** The cascade reads the key in the deleted document. If the class given in `AQL::SCHEMA` does not have that attribute, the links stay.
- **`truncate()` does not cascade**, and neither do the [writes that tell nobody](#the-writes-that-tell-nobody).

### Layer 2 — directional purge of linked documents (`Purge`)

**Optional, declared per vertex.** Beyond removing the edge, you can delete the **document on the other end**. This is exactly "deleting X empties collection Y". You enable it with the `AQL::PURGE` key at the `Edges` construction, fed by the [`Purge`](../../src/oihana/arango/models/enums/Purge.php) enum:

| `AQL::PURGE` | Direction | Effect |
|---|---|---|
| `Purge::OUTBOUND` | you delete the **`from`** | also purges the linked **`to`** |
| `Purge::INBOUND`  | you delete the **`to`**   | also purges the linked **`from`** |
| `Purge::BOTH`     | either side                | purges the other end in both cases |
| *(absent / `null`)* | — | **no** vertex purge: only the edges go (layer 1) |

Diagram, using a `WebAPI` linked to `Permission` documents through edges:

```
[FROM: WebAPI] ──edge──> [TO: Permission]

OUTBOUND   delete WebAPI      → also removes the linked Permission
INBOUND    delete Permission  → also removes the linked WebAPI
BOTH       delete WebAPI      → removes the Permission
           delete Permission  → removes the WebAPI
null       delete WebAPI      → removes ONLY the edges; Permission untouched
```

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Edges ;
use oihana\arango\models\enums\Purge ;

$apiHasPermissions = new Edges( $container ,
[
    AQL::COLLECTION => 'api_has_permissions' ,
    AQL::FROM       => $webAPI ,
    AQL::TO         => $permissions ,
    AQL::PURGE      => Purge::OUTBOUND ,   // deleting a WebAPI purges its Permission
]) ;

$webAPI->delete( [ AQL::VALUE => 'documents-api' ] ) ;
// 1) the api_has_permissions edges of 'documents-api' are removed (layer 1)
// 2) the Permission targeted by those edges are removed (layer 2, OUTBOUND)
```

> **The direction is resolved at delete time.** `onDeleteVertex()` compares the signal's `target` (the vertex actually deleted) to `from` / `to`, then applies the purge only in the authorized direction. A `Purge::OUTBOUND` therefore *never* purges the `from` when a `to` is deleted.

> **Vertex purge is recursive by construction.** It runs through a `delete()` on the other end's model — which in turn emits its own `afterDelete`. If that model is itself the source of further cascading edges, the deletion propagates step by step.

> ⚠️ **The purge does not check whether the document is still used.** With `Purge::OUTBOUND` on the links between users and roles, deleting Bob deletes the `admin` role, and Alice loses it too. Only use the purge for documents that belong to a single other one, like the sessions of an account.

> **Deleting a link purges nothing.** The purge follows the deletion of a **document**. `deleteEdge()` and `deleteEdges()` remove links, and leave the documents of both ends.

## End-to-end example

An account (`accounts`) linked to sessions (`sessions`) through `account_has_session` edges, with `OUTBOUND` purge: deleting an account must wipe its sessions.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;
use oihana\arango\models\enums\Purge ;
use oihana\models\notices\AfterDelete ;

$accounts = new Documents( $container , [ AQL::COLLECTION => 'accounts' , /* … */ ] ) ;
$sessions = new Documents( $container , [ AQL::COLLECTION => 'sessions' , /* … */ ] ) ;

$accountHasSession = new Edges( $container ,
[
    AQL::COLLECTION => 'account_has_session' ,
    AQL::FROM       => $accounts ,
    AQL::TO         => $sessions ,
    AQL::PURGE      => Purge::OUTBOUND ,
]) ;

// Optional observer: audit what goes.
$sessions->afterDelete?->connect(
    fn( AfterDelete $n ) => $logger->info( 'Purged sessions: ' . json_encode( $n->data ) )
) ;

$accounts->delete( [ AQL::VALUE => 'acc-42' ] ) ;
// Effect:
//   • account_has_session edges of 'acc-42' removed        (layer 1)
//   • targeted 'sessions' documents removed                (layer 2, OUTBOUND)
//   • $sessions afterDelete emitted → observer logs          (observable cascade)
```

## Invalidating dependent caches (`Arango::INVALIDATES`)

Some services hold state **derived** from a collection. A thesaurus exposes the list of its switched-off terms, which every listing must exclude; a directory exposes the keys of the suspended tenants. That set is small, it moves rarely, and a hot query needs it on every call — re-reading it each time costs one extra query per request. So it is resolved **once** and kept.

Which leaves the question that decides everything: **who tells the cache when the collection changes?** With no answer, a term switched back on this morning stays filtered out until the TTL expires, and nobody sees a thing — the failure is silent, which is the worst kind.

The usual answer is to decorate the model factory, by hand, to re-wire `invalidate()` onto every write. That is copy-paste, and its only failure mode is precisely forgetting it. `Arango::INVALIDATES` replaces it with a **declaration** on the model: the container ids of the services this collection feeds.

The situation. A `terms` model feeds the cache of the switched-off terms. The declaration sits in the `$init`, next to the model's other keys — there is **nothing else to write**:

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

$terms = new Documents( $container ,
[
    AQL::COLLECTION     => 'terms' ,
    Arango::INVALIDATES => [ 'thesaurus.disabledTerms' ] , // a bare string is accepted too
]) ;

$terms->update( [ Arango::DOC => [ 'disabled' => false ] , Arango::VALUE => 'term-42' ] ) ;
// → afterUpdate emitted → the container resolves 'thesaurus.disabledTerms' → invalidate()
//   The next read of the service rebuilds the set.
```

The wiring is **automatic**: `Documents` composes `InvalidatesOnWriteTrait` and calls `initializeInvalidations()` last in its constructor — after `initializeDocumentsMethods()`, which creates the signals it connects to. `Edges` inherits it. No subclass, no call to place.

The **six** `after*` write signals are wired to the same closure: `afterDelete`, `afterInsert`, `afterReplace`, `afterTruncate`, `afterUpdate` and `afterUpsert`. All these writes count as "the collection moved": a derived set has no reason to survive one more than another.

> ⚠️ **The [writes that tell nobody](#the-writes-that-tell-nobody) do not empty the cache, it is up to you.** Call `invalidate()` on the service after the write.

> ⚠️ **In a transaction, empty the cache a second time, after the commit.** The signal leaves as soon as the write is done, before the others can see it: a read made in between puts the previous data back in the cache.

> **The container is queried at emission time, never at wiring time.** This is deliberate, and not a performance detail: the invalidated service usually depends on the very model invalidating it — `thesaurus.disabledTerms` reads the `terms` collection. Resolving it inside the model constructor would close the loop and blow the container up. By the time a write finally emits the signal, the model is fully built and the resolution is safe.

### The `Invalidable` contract

An invalidable service implements [`oihana\interfaces\Invalidable`](https://github.com/BcommeBois/oihana-php-core/blob/main/src/oihana/interfaces/Invalidable.php), a single method:

```php
interface Invalidable
{
    public function invalidate() : void ;
}
```

That is the whole coupling. The model doing the invalidating does **not** know what the service caches, nor where, nor how — only that it must be made to forget. Memcached, an in-memory array or a file: the producer of the change never needs to hear about it.

### `DocumentFieldSetResolver` — a cached set of values

The lib ships the most common implementation: [`DocumentFieldSetResolver`](../../src/oihana/arango/cache/DocumentFieldSetResolver.php) resolves — and caches in Memcached — **the set of values taken by one field** across the documents of a filtered collection.

```php
use oihana\arango\cache\DocumentFieldSetResolver ;

$disabledTerms = new DocumentFieldSetResolver
(
    model    : $terms ,
    cache    : $memcached ,
    cacheKey : 'thesaurus.disabledTerms' ,  // required, unique per resolver
    filter   : [ 'key' => 'disabled' , 'op' => 'eq' , 'val' => true ] ,
    field    : 'id' ,                       // default: DocumentFieldSetResolver::DEFAULT_FIELD
    ttl      : 3600                         // default: 1 hour
) ;

$disabledTerms->values() ; // ['t-12', 't-40'] — de-duplicated, re-indexed
```

Three design decisions are worth knowing, because they turn against you if you take them the other way round in a hand-rolled resolver.

**The native type of each value is preserved, never normalised.** AQL does not coerce across types: `5 NOT IN ["5"]` is **true**. A set whose values were all "cleanly" cast to strings would therefore filter nothing at all — no error, no log, not the faintest sign. A numeric `id` stays an integer, and a leading-zero code (`'0608'`) stays a string.

**A failed read yields an empty set.** An unreachable database must not translate into "everything is excluded". An empty set means "nothing matched", and the caller should then pose **no** predicate at all rather than an always-true `NOT IN []`. The failure is logged when a logger was given, but it does not propagate: a cache outage does not take the request down. **This empty set is not cached**: the next call reads the collection again. Only a read that succeeds is kept, even when it finds nothing.

**The cache key is required, and unique per resolver.** Two resolvers behind one key would serve each other's set. There is no default value, precisely so none can be inherited by accident.

The TTL is not the refresh mechanism — it is a **safety net**. The normal path stays the signal-driven invalidation, which is immediate; the TTL bounds staleness in case an invalidation point was ever missed. A `ttl: 0` no longer writes to the cache, and so re-reads on every call: handy for debugging, ruinous in production. A value already in the cache is still served: call `invalidate()` first.

> **Memcached is shared by every worker**, so one invalidation reaches the whole fleet — not just the process that received the write.

### `InheritedFieldSetResolver` — when membership runs downhill

Some trees carry their hierarchy in the identifiers themselves: `410` is a branch, `41006` descends from it, `4100604` descends from `41006`. The parent is **computed**, never read. On such a tree, switching `410` off must switch its whole descent off — a term disappears if it is itself switched off **or one of its ancestors is**. The converse does not hold: a switched-off descendant masks nothing upwards.

The previous resolver cannot do that, for two entirely unrelated reasons. It only reads the filtered documents, when **every** term must be seen to know which ones inherit; and it does not know the parentage rule, which belongs to the consumer and has no business inside the lib. Hence the split: [`InheritedFieldSetResolver`](../../src/oihana/arango/cache/InheritedFieldSetResolver.php) provides the climbing mechanics, you provide the function that computes the parent.

**The situation.** A thesaurus whose codes go by two-character levels, where only `410` is marked disabled.

```php
use oihana\arango\cache\InheritedFieldSetResolver ;

$hiddenTerms = new InheritedFieldSetResolver
(
    model    : $terms ,
    cache    : $memcached ,
    cacheKey : 'thesaurus.hiddenTerms' ,     // required, unique per resolver
    filter   : [ 'key' => 'disabled' , 'op' => 'eq' , 'val' => true ] ,
    parent   : fn( int|string $id ) => strlen( (string) $id ) > 3
             ? substr( (string) $id , 0 , -2 )
             : null ,                        // null = this one is a root
    field    : 'id' ,                        // default: DEFAULT_FIELD
    ttl      : 3600                          // default: 1 hour
) ;

$hiddenTerms->values() ; // ['410', '41006', '41007', '4100604'] — the whole descent
```

`$filter` selects the **seed** set: the documents whose exclusion is declared. Everything else is derived from it. Note that it has lost its default value, unlike the sibling's: `parent` is required and follows it, and PHP forbids a required parameter after an optional one.

**Two reads at most, and the second one is conditional.** The nominal case — nobody is switched off — costs exactly one query and stops there: an empty seed set can make nothing inherit, so re-reading the collection to prove it would be pure waste. Only when the seed set holds something is the whole collection read, each value climbing its ancestors until one of them belongs to the seed set.

The walk **crosses missing levels**. If `41006` does not exist as a document, `4100604` still inherits from `410`: the identifiers are computed, and the walk does not stop at a gap.

> ⚠️ **The closure must return the type your documents carry.** Same rule as on the sibling, but it bites twice as hard here. AQL does not coerce across types — `5 NOT IN ["5"]` is **true** — and membership is tested strictly. A closure returning `'410'` when your `id`s are integers will match no ancestor at all: the set silently shrinks back to the seed, with no error and no log. Integer identifiers call for a closure computing in integers; leading-zero codes (`'0410'`) call for one working in strings.

**The walk is bounded.** A faulty closure can loop — returning its own input, or two identifiers pointing at each other. The climb stops dead if an identifier reappears on the same path, and in any case after `InheritedFieldSetResolver::MAX_DEPTH` levels (32). Both cases are logged as a `warning` and abandon that document; neither raises, and neither hangs a worker.

**Fail-open is graduated**, because a failing read must never **widen** the resolved set:

| What breaks | What is returned | Log |
|---|---|---|
| The seed read | `[]` — like the sibling: an unreachable database does not mean "everything is excluded" | `error` |
| The expansion read, or a raising closure | the **seed set alone** — the declared exclusions still hold, only the inheritance is missing | distinct `error` |
| A cyclic closure, or the maximum depth | that document does not join the set | `warning` |

In the first two cases, nothing is cached: the next call reads again.

Finally, both reads are **narrowed to the collected field alone**. The expansion reads the whole collection: without that, it would return every document in full, and with it the sub-query of every join and edge declared on the model.

Narrowing takes **two keys**, and the pair is not redundant — this is the trap of the projection machinery, and it reaches well beyond this resolver:

| Key | The question it answers |
|---|---|
| `Arango::QUERY_FIELDS` | "**which** field declaration?" — it **replaces** the model's |
| `Arango::IN` | "**which lines** of the surviving declaration?" — it **filters** it, replacing nothing |
| `Arango::FIELDS` | "and if **no** declaration survives?" — a list of names read raw (`doc.<name>`) |

The resolver therefore passes `Arango::IN` **and** `Arango::FIELDS`. `IN` keeps the model's declaration and retains only the collected key: when the model declares that key against another attribute — `[ 'termCode' => [ Field::NAME => 'id' ] ]` — the read renders `RETURN { termCode : doc.id }`, as it should. An empty `Arango::QUERY_FIELDS` would instead render `RETURN { termCode : doc.termCode }`, an attribute that does not exist: every value would come back `null`, the set would be empty, and **nothing would be excluded, with no error whatsoever**. `Arango::FIELDS` covers the opposite case, where the key is **not** declared: the intersection is then empty, no declaration survives, and the attribute is read as it is stored.

> ⚠️ The corollary holds for any call into the lib: **`Arango::FIELDS` alone is silently ignored** as soon as the model declares its own fields. `returnFields()` falls back on that declaration, takes its branch, and never reads `FIELDS` again. It works in a test against a bare model, and does nothing at all in production against a declared one.

A dotted field (`code.value`) is left un-narrowed — it would render as an unquoted `a.b` object key, which is not valid AQL; the wide read is slower, never wrong. All of it lives in a protected `listInit()`: a model whose `alter()` needs other fields disables it by overriding that method, with no extra constructor parameter to carry around.

For everything else — required cache key, TTL as a safety net, `ttl: 0` no longer writing to the cache, `invalidate()` wirable through `Arango::INVALIDATES` — the class behaves exactly like the one it extends.

### What is silently skipped

The wiring is **tolerant**: a dubious declaration is skipped, never fatal. An invalidation blowing up would turn a perfectly valid write into a 500.

| Declaration | Effect |
|---|---|
| `Arango::INVALIDATES` absent, `null`, `[]` | no signal connected — the model is untouched |
| A value that is neither an array nor a string (`42`, an object…) | treated as absent |
| A bare string (`'a.service'`) | accepted, normalized to `['a.service']` |
| A non-string id inside the array | skipped; the rest of the list still applies |
| An id unknown to the container | skipped; the rest of the list still applies |
| A resolved service not implementing `Invalidable` | skipped; the rest of the list still applies |

## Pitfalls & guarantees

| Point | Keep in mind |
|---|---|
| **Purge `null` by default** | Without `AQL::PURGE`, only the edges are removed; the other-end vertices remain. This is the safe (fail-safe) behaviour. |
| **The cascade fires on a vertex `delete()`** | It is wired to `afterDelete`. An `update()` / `replace()` triggers **no** edge cascade. |
| **Wiring = `from` / `to` provided** | The subscription only exists if the `Edges` knows its vertices (`AQL::FROM` / `AQL::TO`). An `Edges` with no vertices purges nothing automatically. |
| **`target` decides the direction** | The directional purge relies on the vertex actually deleted. `OUTBOUND`/`INBOUND` are respected even when `from` and `to` point to the same collection. |
| **The purge spreads** | A purge triggers a `delete()` that re-emits `afterDelete`. With `Purge::BOTH`, it starts again from each deleted document: every document linked step by step disappears, not only the direct neighbours. |
| **`truncate()` does not cascade** | Emptying the collection of a vertex leaves its edges in place. |
| **Keep the `Edges` model** | A signal does not hold its listeners. An `Edges` model nothing keeps any more — neither the container nor a variable — stops listening. |
| **Performance** | The purge deletes in **bulk** through an AQL `REMOVE` query (no PHP loop document by document). |
| **`?->` on signals** | The models initialize their signals but always emit through `?->emit()`: if a signal was released (`release*Signals()`), the emission is simply skipped, never an error. |
| **Invalidation is wired by default** | `Documents` calls `initializeInvalidations()` at the end of its constructor; with no `Arango::INVALIDATES` declared, nothing is connected and the model is unchanged. |
| **Invalidation does not follow the cascade** | It is wired to the writes of **the model declaring it**. A layer-2 purge emits the purged model's `afterDelete`: it is *that* model which must declare its own `Arango::INVALIDATES`. |
| **An invalidation never fails the write** | Unknown id, non-`Invalidable` service, malformed declaration: all silently skipped. The write itself was valid. |

## See also

- [`Documents` and `Edges` models](models.md) — the entry page, and the list of the methods.
- [Writing documents](models/writing.md) — what the listeners receive from each method.
- [Edges and joins projection](edges-joins-projection.md) — `AQL::EDGES`, `AQL::JOINS`, read traversals.
- [Embedded array fields](db/arrays.md) — atomic mutations and their `*Update` signals.
- [Glossary](getting-started/glossary.md#cascade) — *Cascade* and *Signal* entries.
- [`DocumentFieldSetResolver`](../../src/oihana/arango/cache/DocumentFieldSetResolver.php), [`InheritedFieldSetResolver`](../../src/oihana/arango/cache/InheritedFieldSetResolver.php) and [`InvalidatesOnWriteTrait`](../../src/oihana/arango/cache/InvalidatesOnWriteTrait.php) — the bricks of the `oihana\arango\cache` namespace.
- [Dependencies](getting-started/dependencies.md#oihanaphp-signals) — the role of `oihana/php-signals`.
- Upstream: [Signals & notices (`oihana/php-models`)](https://github.com/BcommeBois/oihana-php-models/blob/main/wiki/en/signals-notices.md) — `Signal` / `Payload` primitives, adding signals to a model.
