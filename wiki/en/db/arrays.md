# Embedded array fields `AQL::ARRAYS`

> Manage an **array stored inside a document** (add, remove, move, reorder, edit, test) server-side, atomically, in a single AQL `UPDATE`.

The [`DocumentsArrayTrait`](../../../src/oihana/arango/models/traits/DocumentsArrayTrait.php) trait — composed by [`Documents`](../models.md) — exposes a small set of methods to mutate an embedded list field (e.g. `tracks`, `tags`, `hasPart`…) without fetching the array back into PHP. The behaviour of each field (ordering, uniqueness, optional length counter) is declared **once** on the model, through the `AQL::ARRAYS` option.

This page documents:

1. [When to use it](#when-to-use-it) (vs *edges*).
2. The [`AQL::ARRAYS` declaration](#the-aqlarrays-declaration) and the [ordering modes](#ordering-modes-arraymode).
3. [Targeting an element by its key](#targeting-an-element-by-its-key-arangoitem_key), for arrays of **objects**.
4. [Numbering the elements](#numbering-the-elements-arangoposition_key), for a drag and drop.
5. The [seven methods](#the-methods) and their `$init` keys.
6. The [signals](#signals) and the [parent propagation](#propagating-a-change-to-parent-documents).
7. The [migration](#migrating-from-listitemtrait--multifieldtrait) from the legacy traits.

## When to use it

This pattern fits **small ordered lists embedded** in a document: ordered references (`hasPart`, `itemListElement`), labels (`tags`), etc. — when *edges* would be too heavy and order matters.

For numerous, traversable or shared relations, prefer [*edges*](../edges-joins-projection.md).

## The `AQL::ARRAYS` declaration

Each array field is declared when the model is built, next to `AQL::FILTERS`, `AQL::EDGES`, etc.:

```php
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\models\enums\ArrayMode;

$playlists = new Documents( $container,
[
    AQL::COLLECTION => 'Playlist',

    AQL::ARRAYS =>
    [
        'tracks'   => [ ArrayMode::LIST , Arango::COUNTER => 'numberOfTracks' ], // ordered + counter kept
        'tags'     => ArrayMode::SET ,        // unique, insertion order (shorthand)
        'genres'   => ArrayMode::SORTED_SET , // unique + sorted by value
        'chapters' => [ ArrayMode::LIST , Arango::ITEM_KEY => 'id' ], // array of objects, targeted by their `id`
    ],
]);
```

Each entry is either:

- a **shorthand**: `'tags' => ArrayMode::SET`;
- or a **rich form**: `'tracks' => [ ArrayMode::LIST , Arango::COUNTER => 'numberOfTracks' ]`.

An **undeclared** field defaults to `ArrayMode::LIST`, without a counter.

### The counter (`Arango::COUNTER`)

If a field declares a `COUNTER`, the named attribute holds the number of elements of the array. This is handy to sort or filter on the list size without unwinding the array (e.g. `numberOfTracks`).

**The situation.** Alice creates a playlist of three tracks, then replaces it with a list of two. She never gives the counter.

```php
$playlists->insert( [ Arango::DOC => [ '_key' => 'summer' , 'tracks' => [ 'a' , 'b' , 'c' ] ] ] ) ;
// tracks : [ 'a' , 'b' , 'c' ] , numberOfTracks : 3

$playlists->update( [ Arango::VALUE => 'summer' , Arango::DOC => [ 'tracks' => [ 'x' , 'y' ] ] ] ) ;
// tracks : [ 'x' , 'y' ] , numberOfTracks : 2
```

The counter follows the [array methods](#the-methods), and every write that gives the whole array: `insert()`, `update()`, `updateMany()`, `replace()`, `upsert()` and `repsert()`.

**What you give by hand is replaced.** With `'tracks' => [ 'x' , 'y' ] , 'numberOfTracks' => 99`, the document is stored with `2`.

**Limit 1 — Without the array, the counter is not checked.** An `update()` that gives `numberOfTracks` without `tracks` stores the number given. Do not give that field yourself.

**Limit 2 — A document written in AQL is not counted.** When `Arango::DOC` is an AQL text, the library does not read what it holds: write the counter there too, with `LENGTH()`.

### Default value on creation

Declared array fields are **initialized to `[]` on document creation** (and their `counter` to `0`): `insert()` — and the INSERT branch of `upsert()` — seeds these defaults for any field declared in `AQL::ARRAYS` that the payload omits. A brand-new document is therefore always ready for `arrayInsert`/`arrayContains` with no missing-field special case. An array you provide is never overwritten, and its counter takes its length. With the `overwriteMode: "update"` option, `insert()` does not seed these defaults on a document that already exists: its arrays are kept.

## Ordering modes (`ArrayMode`)

The mode drives **both uniqueness AND sorting** with a single setting — so you never pass a `unique`/`sorted` flag at call time:

| Mode | Duplicates | Order | `arrayMove` | Insertion AQL |
|---|---|---|---|---|
| `ArrayMode::LIST` | allowed | insertion | ✅ | `APPEND(doc.f, @value)` |
| `ArrayMode::SET` | no | insertion | ✅ | `APPEND(doc.f, @value, true)` |
| `ArrayMode::SORTED_SET` | no | by value | ❌ (throws) | `SORTED_UNIQUE(APPEND(doc.f, @value, true))` |

> On a `SORTED_SET` field, anything touching the manual order is meaningless (sorting by value overrides any position) and throws an `UnsupportedOperationException`: [`arrayMove()`](#arraymove), [`arrayReorder()`](#arrayreorder), and the [numbering](#numbering-the-elements-arangoposition_key).

## Targeting an element by its key (`Arango::ITEM_KEY`)

By default, every operation designates an element by **value equality**: `REMOVE_VALUE(doc.tracks, @value)` removes the element whose value is, byte for byte, the one that was sent. For strings (`'jazz'`, `'track-A'`) that is perfect. For **objects**, it is a trap.

**The setting.** The `playlist-42` playlist carries chapters, and each chapter is an object:

```json
{
  "_key"     : "playlist-42",
  "chapters" : [ { "id": "c1", "title": "Intro", "rating": 3 } ]
}
```

**The situation.** The client wants to remove chapter `c1`. Without an item key, it has a single way to designate it: send the whole object back.

```php
$playlists->arrayRemove([
    Arango::OWNER => 'playlist-42',
    Arango::FIELD => 'chapters',
    Arango::VALUE => [ 'id' => 'c1' , 'title' => 'Intro' , 'rating' => 3 ], // its copy, in full
]);
```

Two things go wrong, and **silently**:

- **The copy ages.** As soon as a write has touched the chapter — a rating that changes, an attribute added by a migration — the copy the client holds no longer equals the one in the database. The equality fails, the operation matches nothing. And it does not complain: it returns an unchanged document, not an error.
- **The object does not fit in a URL.** `DELETE /playlists/42/chapters/{value}` expects a segment, not JSON. It has to travel in the request body, which closes the natural REST routes.

**The declaration.** A field may name the attribute that identifies each of its elements:

```php
AQL::ARRAYS =>
[
    'chapters' => [ ArrayMode::LIST , Arango::COUNTER => 'numberOfChapters' , Arango::ITEM_KEY => 'id' ],
    'tags'     => ArrayMode::SET , // no key declared → by-value targeting, as before
]
```

From then on, `Arango::VALUE` is no longer the element: it is **its key**.

```php
$playlists->arrayRemove([
    Arango::OWNER => 'playlist-42',
    Arango::FIELD => 'chapters',
    Arango::VALUE => 'c1', // two characters, which fit in a URL
]);
```

> Not to be confused with `Arango::KEY`, which identifies the **document** (`_key` by default). `Arango::ITEM_KEY` identifies an element **inside** one of its array fields.

### What it changes in the generated AQL

Both columns, side by side:

| Operation | Without a key (by value) | With `ITEM_KEY => 'id'` |
|---|---|---|
| [`arrayContains`](#arraycontains) | `POSITION(doc.f, @value)` | `doc.f[? FILTER CURRENT.id == @value]` |
| [`arrayRemove`](#arrayremove) | `REMOVE_VALUE(doc.f, @value)` | `doc.f[* FILTER CURRENT.id != @value]` |
| [`arrayMove`](#arraymove) | `REMOVE_VALUE(…)` then a rebuild, **guarded** by `POSITION(…)` | `FIRST(…)` then a **guarded** rebuild |
| [`arrayUpdate`](#arrayupdate) | *(refused — see below)* | `doc.f[* RETURN CURRENT.id == @value ? MERGE(CURRENT, @patch) : CURRENT]` |
| [`arrayInsert`](#arrayinsert) | `APPEND(doc.f, @value)` | *identical* — an insert carries the whole element, there is nothing to look up |
| [`arrayPurgeRef`](#arraypurgeref) | `REMOVE_VALUE(doc.f, @value)` | *identical* — see the [limits](#the-limits) |

**Backward compatibility.** A field declaring no `ITEM_KEY` keeps exactly its behaviour: the generated AQL is identical, byte for byte.

### A key that matches nothing

The two operations targeting an **existing** element — `arrayMove` and `arrayUpdate` — are **guarded**: when the element does not exist, the document is **not written**. Neither the array, nor its counter, nor the `modified` date changes. The returned array (`RETURN NEW`) is then enough to notice the miss — that is how the [HTTP controller](../controllers/README.md#arraypropertycontroller) answers `404` without a single extra query.

### Per-call override

The key can also be passed at call time, through `Arango::ITEM_KEY` in `$init`. It then wins over the field configuration — handy for an undeclared field, or for a call that knows better:

```php
$playlists->arrayRemove([
    Arango::OWNER    => 'playlist-42',
    Arango::FIELD    => 'members',
    Arango::VALUE    => 7,
    Arango::ITEM_KEY => 'memberId', // this field declares nothing, the call decides
]);
```

### The limits

One by one:

- **`arrayPurgeRef` stays by value.** The collection-wide purge ignores the `ITEM_KEY` and compares structurally. That is consistent with its use (purging a shared **reference**, usually a scalar), but it is a known gap: there is no purge by key yet.
- **The comparison is typed.** `CURRENT.id == @value` is strict in AQL: a numeric key `1` requested from a URL — hence `"1"`, a string — matches nothing. Declare textual keys, or convert before the call.
- **`arrayContains` takes one key, not a list.** Only `arrayRemove` accepts several keys at once (`CURRENT.id NOT IN @value`).
- **The key name is interpolated verbatim** into the AQL — the array-expansion helpers escape nothing. It is therefore validated by `assertAttributeName()` **whatever its origin** (configuration or per-call override): a name that is not a safe attribute identifier throws a `ValidationException` before it reaches any query.

## Numbering the elements (`Arango::POSITION_KEY`)

Picture a ring binder. There are two ways to keep its sheets in order.

- **The physical order**: you pull a sheet out and slip it back three slots higher. Nothing else to touch.
- **The number written at the top of each sheet**: as soon as you move one, you have to **erase and rewrite the number of all the others**.

An embedded array already knows the first one: ArangoDB preserves the element order, and [`arrayMove`](#arraymove) is enough to change it. The second one — a `position` attribute carried by each element — needs a full renumbering on every write. That is what `Arango::POSITION_KEY` declares.

> **Do you really need that attribute?** The array order comes back to you as it is: the rank is only needed when your elements are consumed **detached** from their parent document, when an existing schema mandates it, or when a client sorts on it. Otherwise `arrayMove` alone does the job, with nothing to erase.

**The setting.** An invoice carries its lines in an embedded array, each line carrying its rank:

```json
{
  "_key"  : "invoice-42",
  "lines" : [
    { "id": "l1", "label": "Alpha", "position": 0 },
    { "id": "l2", "label": "Beta" , "position": 1 },
    { "id": "l3", "label": "Gamma", "position": 2 }
  ]
}
```

**The situation.** The user drags `l3` to the top. The array order changes on its own — but the three `position` become wrong **at the same time**, not just the one of the moved line.

**The declaration.** The field names the attribute carrying the rank, next to the mode and the item key:

```php
AQL::ARRAYS =>
[
    'lines'  => [ ArrayMode::LIST , Arango::COUNTER => 'numberOfLines' , Arango::ITEM_KEY => 'id' , Arango::POSITION_KEY => 'position' ],
    'tracks' => [ ArrayMode::LIST ], // nothing declared → no element is ever renumbered
]
```

From then on, **every** write on `lines` renumbers the whole array from its indices:

```aql
LET __arr = …            -- whatever the operation produced (add, remove, move, edit…)
LET __pos = LENGTH(__arr) == 0 ? []
          : (FOR __i IN 0 .. LENGTH(__arr) - 1 RETURN MERGE(NTH(__arr, __i), { position: __i }))
UPDATE doc WITH { lines: __pos, numberOfLines: LENGTH(__pos), modified: … }
```

The numbering is **zero-based**, like `Arango::POSITION` and like `SLICE`/`NTH` in AQL.

### What gets renumbered

**Everything**, including the collection-wide purge:

| Operation | Effect on the ranks |
|---|---|
| [`arrayInsert`](#arrayinsert) | the added element takes its rank, the others are confirmed |
| [`arrayRemove`](#arrayremove) | the gap closes (`0,1,3` becomes `0,1,2`) |
| [`arrayMove`](#arraymove) / [`arrayReorder`](#arrayreorder) | the whole new order is rewritten |
| [`arrayUpdate`](#arrayupdate) | the patch applies, then the ranks are rewritten **over it** |
| [`arrayPurgeRef`](#arraypurgeref) | renumbers too — dropping a reference leaves no hole behind |

**Backward compatibility.** A field declaring no `POSITION_KEY` keeps its exact AQL, byte for byte.

### The empty-array guard

The `LENGTH(__arr) == 0 ? []` ternary is not cosmetic. On an empty array, `0 .. LENGTH(__arr) - 1` becomes `0 .. -1` — and AQL reads that range **backwards**, as a descent: it expands to `[0, -1]`. Without the guard, emptying the array would therefore write **two phantom `null` elements** into it, instead of leaving it empty.

### The order of operations

The renumbering is the **last** `LET`, applied to the array the operation has just produced. Two consequences, both intended:

- **The field invariant comes first.** On an `ArrayMode::SET`, `UNIQUE()` applies before: were the ranks written first, two identical elements would become distinct (`position: 0` and `position: 1`) and uniqueness would collapse nothing.
- **A patch never chooses its own rank.** `arrayUpdate` merges first, the renumbering rewrites afterwards — a request body carrying `"position": 99` therefore has no effect on the rank. The server stays the sole owner of the numbering.

### The limits

One by one:

- **Refused on a `SORTED_SET`.** Writing the rank **into** the element feeds the very sort that decides that rank: the order would never settle. The combination throws an `UnsupportedOperationException`.
- **The name must be flat.** A dotted item key (`meta.id`) is accepted, because it is only ever **read** — AQL walks one level down. A dotted position key is **refused**: it is **written back**, and in an AQL object the key is a string, not a path. `MERGE(CURRENT, { "meta.position": 3 })` would create an attribute whose *name* contains a dot, next to the real `meta` left stale — silently. A nested `MERGE` (`MERGE(CURRENT, { meta: MERGE(CURRENT.meta, { position: 3 }) })`) could support it one day; until then, a dotted key throws a `ValidationException`.
- **The base is 0, hard-coded.** There is no option to number from 1.
- **The name is interpolated verbatim** into the AQL, hence validated by `assertAttributeName()` whatever its origin — same rule as the item key.

## The methods

| Method | Role | Returns |
|---|---|---|
| [`arrayInsert`](#arrayinsert) | add one or several values | the changed document, [their list or `null`](#finding-the-document-by-another-attribute-arangokey) |
| [`arrayRemove`](#arrayremove) | remove one or several values | the same |
| [`arrayMove`](#arraymove) | move a value to a position | the same |
| [`arrayReorder`](#arrayreorder) | apply **a whole order** from a list of keys | the same |
| [`arrayUpdate`](#arrayupdate) | merge a patch into an element, **in place** | the same |
| [`arrayContains`](#arraycontains) | test the presence of a value | `bool` |
| [`arrayPurgeRef`](#arraypurgeref) | remove a value from **every** document that contains it | `object[]` or `int` |

### Common `$init` keys

| Key | Default | Description |
|---|---|---|
| `Arango::OWNER` | — | The value identifying the document to modify. |
| `Arango::KEY` | `_key` | The attribute used to locate the document (e.g. `Prop::ID`, `'name'`). See [finding the document by another attribute](#finding-the-document-by-another-attribute-arangokey). |
| `Arango::PREFIX` | `doc` | A [second name for the document](../models/reading.md#naming-the-document--arangoprefix) in your conditions, added to `doc`. |
| `Arango::FIELD` | — | The targeted array field. |
| `Arango::VALUE` | — | The element(s) involved — or **its key**, when the field declares an `ITEM_KEY`. |
| `Arango::ITEM_KEY` | *(field config)* | Per-call override of the attribute identifying an element. See [targeting by key](#targeting-an-element-by-its-key-arangoitem_key). |
| `Arango::POSITION_KEY` | *(field config)* | Per-call override of the attribute carrying the rank. See [numbering](#numbering-the-elements-arangoposition_key). |
| `Arango::CONDITIONS` | — | The conditions the document must meet to be written. See [writing under a condition](#writing-under-a-condition-arangoconditions). |
| `Arango::BINDS` | — | The values of the variables of those conditions. |
| `Arango::TOUCH` | `true` | Set `modified` to `DATE_ISO8601(DATE_NOW())`; `false` to leave it untouched. |
| `Arango::DEBUG` | `false` | Log the compiled AQL query. |

> **`OWNER`/`VALUE` convention**: here `OWNER` locates the document and `VALUE` is the array element. (Elsewhere in the library `VALUE` locates the document; `OWNER` disambiguates this for array operations.)

### Finding the document by another attribute (`Arango::KEY`)

The playlists of this example have a style, and two of them share the same one:

| `_key` | `style` | `tracks` |
|---|---|---|
| `morning` | `jazz` | `[ 'track-A' ]` |
| `evening` | `jazz` | `[ 'track-B' ]` |
| `sport` | *(none)* | `[ 'track-C' ]` |

**The situation.** You add a track to every jazz playlist. `Arango::KEY` names the attribute to compare, and `Arango::OWNER` gives the value to look for:

```php
$written = $playlists->arrayInsert([
    Arango::KEY   => 'style',
    Arango::OWNER => 'jazz',
    Arango::FIELD => 'tracks',
    Arango::VALUE => 'track-D',
]);
// a list: the playlists "morning" and "evening", with their new track
```

What `arrayInsert()`, `arrayRemove()`, `arrayMove()`, `arrayReorder()` and `arrayUpdate()` return depends on the number of documents that hold the value:

| Documents found | What the method returns |
|---|---|
| none | `null` |
| only one | the document |
| several | the list of the documents |

`_key` is unique: with the default attribute, you always receive one document or `null`.

A document found is in the list even if its array does not hold the element to move or to change: it is then returned as it is.

**The situation.** The value to look for comes from a variable, and that variable is empty:

```php
$playlists->arrayInsert([
    Arango::KEY   => 'style',
    Arango::OWNER => $style, // null
    Arango::FIELD => 'tracks',
    Arango::VALUE => 'track-D',
]);
// InvalidArgumentException: nothing is written
```

Without this refusal, the track would go into "sport", and into every playlist that has no style: for ArangoDB, a missing attribute is `null`. `arrayContains()` refuses the same call. With `_key`, `_id` and `_rev`, which every document has, a missing value finds no document.

### Writing under a condition (`Arango::CONDITIONS`)

Alice removes a track from a playlist at the moment Paul closes it. Alice's code has read the playlist and checked that it is open, but Paul closed it before the write: the track is removed from a closed playlist.

To avoid it, the check is made **inside the write**:

```php
use oihana\arango\db\enums\AQL ;

use function oihana\arango\db\operators\equal ;
use function oihana\core\strings\key ;

$playlist = $playlists->arrayRemove([
    Arango::OWNER      => 'playlist-42',
    Arango::FIELD      => 'tracks',
    Arango::VALUE      => 'track-A',
    Arango::CONDITIONS => [ equal( key( 'status' , AQL::DOC ) , '@status' ) ],
    Arango::BINDS      => [ 'status' => 'open' ],
]);

if ( $playlist === null )
{
    // The playlist does not exist, or it is no longer open: nothing was written.
}
```
```aql
FOR doc IN @@collection FILTER doc._key == @key && doc.status == @status
  LET __arr = REMOVE_VALUE(doc.tracks, @value)
  UPDATE doc WITH { … } IN @@collection RETURN NEW
```

- The five writes of a single document accept both keys: `arrayInsert`, `arrayRemove`, `arrayMove`, `arrayReorder` and `arrayUpdate`. They mean the same as for `update()` and `delete()`.
- When the document does not meet the conditions, the method returns `null`. The array, its counter and the `modified` date do not change.
- `arrayContains` and `arrayPurgeRef` do not read these keys.
- If two requests write the same document at the same instant, ArangoDB may refuse one of them: the method then throws a `ConflictException`, like any write.

### `arrayInsert`

Adds one or several values. `VALUE` accepts a scalar or an array (its elements are appended, never nested). Extra keys: `Arango::SIDE` (`Side::LEFT` to prepend, `Side::RIGHT` to append, the default), `Arango::MODE` (per-call mode override).

```php
use oihana\arango\models\enums\Side;

$playlists->arrayInsert([
    Arango::OWNER => 'playlist-42',
    Arango::FIELD => 'tracks',
    Arango::VALUE => [ 'track-A' , 'track-B' ],
]);
```
```aql
FOR doc IN @@collection FILTER doc._key == @key
  LET __arr = APPEND(doc.tracks, @value)
  UPDATE doc WITH { tracks: __arr, numberOfTracks: LENGTH(__arr), modified: DATE_ISO8601(DATE_NOW()) }
  IN @@collection RETURN NEW
```

- `tags` (SET) → `APPEND(doc.tags, @value, true)` (uniqueness applied automatically).
- `genres` (SORTED_SET) → `SORTED_UNIQUE(APPEND(doc.genres, @value, true))`.
- `Side::LEFT` → operands swapped: `APPEND(@value, doc.tracks)`.

### `arrayRemove`

Removes one or several values. Scalar → `REMOVE_VALUE`; array → `REMOVE_VALUES`.

```php
$playlists->arrayRemove([
    Arango::OWNER => 'playlist-42',
    Arango::FIELD => 'tracks',
    Arango::VALUE => 'track-A',
]);
// → LET __arr = REMOVE_VALUE(doc.tracks, @value)
```

On a field with an item key, `VALUE` holds the **key(s)** to drop:

```aql
LET __arr = doc.chapters[* FILTER CURRENT.id != @value]      -- one key
LET __arr = doc.chapters[* FILTER CURRENT.id NOT IN @value]  -- a list of keys
```

### `arrayMove`

Moves an existing value to a position (zero-based index, `Arango::POSITION` key). Unsupported on a `SORTED_SET` field.

```php
$playlists->arrayMove([
    Arango::OWNER    => 'playlist-42',
    Arango::FIELD    => 'tracks',
    Arango::VALUE    => 'track-A',
    Arango::POSITION => 2,
]);
```
```aql
LET __rm  = REMOVE_VALUE(doc.tracks, @value, 1)
LET __arr = APPEND( PUSH( SLICE(__rm, 0, 2), @value ), SLICE(__rm, 2) )
UPDATE doc WITH ( POSITION(doc.tracks, @value) ? { tracks: __arr, numberOfTracks: LENGTH(__arr), modified: … } : {} )
```

- **The duplicates stay.** When the list holds the value several times, the first one moves and the others do not: `A` at position 1 in `[A, B, A, C]` gives `[B, A, A, C]`.
- **Moving is not adding.** An absent value leaves the document as it is.

On a field with an item key, the element has to be **looked up** before it can be re-inserted — and the write is guarded on that lookup:

```aql
LET __el  = FIRST(doc.chapters[* FILTER CURRENT.id == @value])
LET __rm  = REMOVE_VALUE(doc.chapters, __el, 1)
LET __arr = APPEND( PUSH( SLICE(__rm, 0, 2), __el ), SLICE(__rm, 2) )
UPDATE doc WITH ( __el != null ? { chapters: __arr, numberOfChapters: LENGTH(__arr), modified: … } : {} )
```

An unknown key therefore leaves `__el` at `null`, and nothing is written — never a phantom `null` at the requested position.

### `arrayReorder`

Applies **a whole order at once**, from the list of item keys — where `arrayMove` moves a single element. This is the right shape when the client already knows the final order: it is idempotent, it fits in one round trip, and it leaves no ambiguity about the intent.

**The situation.** The user is done rearranging the lines of `invoice-42`; the interface sends the resulting order.

```php
$invoices->arrayReorder([
    Arango::OWNER => 'invoice-42',
    Arango::FIELD => 'lines',
    Arango::VALUE => [ 'l3' , 'l1' , 'l2' ], // the keys, in the wanted order
]);
```
```aql
LET __ord = (FOR __k IN @value
             LET __el = FIRST(doc.lines[* FILTER CURRENT.id == __k])
             FILTER __el != null
             RETURN __el)
LET __arr = APPEND(__ord, doc.lines[* FILTER CURRENT.id NOT IN @value])
```

**A partial list reorders, it does not delete.** The elements the list does not name are **kept** and appended behind it, in their relative order. Sending `[ 'l3' ]` brings `l3` to the top and leaves `l1`, `l2` after it — an interface bug sending only a subset therefore cannot wipe lines out.

The other edge cases go the same way:

| Sent | Result |
|---|---|
| an unknown key | skipped (`FILTER __el != null`), the rest applies |
| an empty list | nothing is named, so everything is a leftover: the array is untouched |
| a duplicated key | collapsed before the query, first occurrence winning |

> **Why collapse duplicates in PHP rather than with `UNIQUE()`.** Resolving the same key twice would push its element twice, while `NOT IN` removes it from the leftovers only once: the array would gain a clone. And the AQL `UNIQUE()` guarantees **no output order** — which is precisely what this operation is about.

**An item key is required** (like [`arrayUpdate`](#arrayupdate)): without an attribute identifying the elements there is nothing to order them by. And the operation is **refused on a `SORTED_SET`** (like [`arrayMove`](#arraymove)): sorting by value would override the requested order. Both cases throw an `UnsupportedOperationException`.

Finally, `arrayReorder` **does not re-apply** the field invariant: being a permutation of existing elements, it cannot introduce a duplicate that was not already there.

### `arrayContains`

Tests whether a value is present in a document's array. Returns a `bool`.

```php
$playlists->arrayContains([
    Arango::OWNER => 'playlist-42',
    Arango::FIELD => 'tags',
    Arango::VALUE => 'jazz',
]); // bool
```
```aql
RETURN LENGTH(FOR doc IN @@collection FILTER doc._key == @key && POSITION(doc.tags, @value) RETURN 1) > 0
```

On a field with an item key, the membership test becomes the boolean expansion operator — an object is thus found from its key alone:

```aql
… FILTER doc._key == @key && doc.chapters[? FILTER CURRENT.id == @value] …
```

### `arrayUpdate`

Merges a **partial patch** into the element carrying the given key — an **in-place** edit, where the other methods only add, remove or reorder whole elements. The patch travels through the `Arango::PATCH` key.

**The situation.** Chapter `c1` of `playlist-42` must move to rating 5, and gain an annotation. Nothing else may move.

```php
$playlists->arrayUpdate([
    Arango::OWNER => 'playlist-42',
    Arango::FIELD => 'chapters',
    Arango::VALUE => 'c1',                                // the element key
    Arango::PATCH => [ 'rating' => 5 , 'note' => 'live' ], // what changes
]);
```
```aql
LET __arr = doc.chapters[* RETURN CURRENT.id == @value ? MERGE(CURRENT, @patch) : CURRENT]
UPDATE doc WITH ( doc.chapters[? FILTER CURRENT.id == @value]
                  ? { chapters: __arr, numberOfChapters: LENGTH(__arr), modified: … }
                  : {} )
```

Every element is projected back, only the one carrying the key is merged. The merge is **partial**: `rating` is overwritten, `note` is added, `title` survives untouched — and both the array order and the siblings are preserved.

**An item key is mandatory.** On a field targeted by value, `arrayUpdate` throws an `UnsupportedOperationException` instead of serving a half-working operation:

> Designating the element by its value would require holding a byte-for-byte copy of it — which **the very patch being applied invalidates**. The second identical call would match nothing. Better to refuse than to emit an operation that only works once. (An `Arango::ITEM_KEY` passed at call time is enough to unblock an undeclared field.)

**The field invariant is re-applied.** A patch can make two elements identical, so `ArrayMode::SET` wraps the result in `UNIQUE()` and `ArrayMode::SORTED_SET` in `SORTED_UNIQUE()` — both accept objects. Unlike `arrayMove`, there is **no** `SORTED_SET` guard: an in-place edit does not fight the sort order.

Finally, an unknown key writes nothing, and the returned array lets the [HTTP controller](../controllers/README.md#arraypropertycontroller) answer `404`.

#### Erasing an attribute — `Arango::ERASE_NULL`

🔑 **A null erases nothing, unless asked to.** `MERGE()` keeps it: a patch saying `{ "note": null }` writes the attribute back **as `null`** instead of taking it away. An element rebuilt in place can therefore never lose an attribute it once carried — which turns into a trap as soon as you recompute a whole element rather than touching a corner of it.

**The metaphor.** `MERGE()` knows how to write on the board, not how to erase. `Arango::ERASE_NULL` is the cloth you hand it.

**The situation.** Chapter `c1` loses its annotation: we do not want `"note": null` in the document, we want the key gone.

```php
$playlists->arrayUpdate([
    Arango::OWNER      => 'playlist-42',
    Arango::FIELD      => 'chapters',
    Arango::VALUE      => 'c1',
    Arango::PATCH      => [ 'rating' => 5 , 'note' => null ], // 5 is written, note is taken away
    Arango::ERASE_NULL => true,
]);
```
```aql
LET __arr = doc.chapters[* RETURN CURRENT.id == @value ? UNSET(MERGE(CURRENT, @patch), "note") : CURRENT]
```

Two limits, stated up front:

- **Top level only**, like `UNSET()` itself: a null nested inside a sub-object of the patch (`{ "price": { "value": null } }`) stays a value the merge writes. An element loses one whole attribute at a time, never half of one.
- **The names travel as literals** in the AQL — `UNSET()` takes strings, not binds — so each of them goes through the same guard as every other attribute name emitted here. A doubtful name throws a `ValidationException` rather than reaching the server.

The flag is **opt-in**: without it, an element keeps every attribute it carries, exactly as before.

⚠️ **Three nulls live side by side in this library, and they do not speak about the same place.** Not to be confused:

| | Where | What it decides |
| :-- | :-- | :-- |
| `Arango::ERASE_NULL` | the `arrayUpdate` call | whether a null in the patch **takes the attribute away** from an **element** |
| `Arango::KEEP_NULL` | a payload field definition | whether a null sent by the client **survives** the compress pass |
| `Arango::OPTIONS` → `keepNull` | ArangoDB's `UPDATE` | what the server does with a null attribute **at document level** |

### `arrayPurgeRef`

Removes a value from **every** document of the collection that contains it — typically to purge a now-stale reference (an item deleted from the catalogue).

```php
// Track "track-A" is deleted: remove it from every playlist.
$playlists->arrayPurgeRef([
    Arango::FIELD => 'tracks',
    Arango::VALUE => 'track-A',
]);
```
```aql
FOR doc IN @@collection FILTER POSITION(doc.tracks, @value)
  LET __arr = REMOVE_VALUE(doc.tracks, @value)
  UPDATE doc WITH { tracks: __arr, numberOfTracks: LENGTH(__arr), modified: DATE_ISO8601(DATE_NOW()) }
  IN @@collection RETURN NEW
```

The return shape is **your choice**:

- by default → `object[]` (the modified documents);
- with `Arango::COUNT => true` → an `int` (the number of affected documents, without materialising the documents).

## Signals

The single-document write methods (`arrayInsert`/`arrayRemove`/`arrayMove`/`arrayReorder`/`arrayUpdate`) emit the `beforeUpdate` / `afterUpdate` signals of the [`HasUpdateSignals`](../lifecycle-signals-cascade.md#the-six-lifecycle-signals) trait, exactly like the other write methods of the model. `afterUpdate` carries what the method returns: the document, `null`, or the list of the documents when [several hold the value looked for](#finding-the-document-by-another-attribute-arangokey). `arrayContains` is a read: no signal. `arrayPurgeRef` emits none either — it is a collection-wide operation, which does not fit the "one updated document" contract.

## Propagating a change to parent documents

When a child changes, you may want to "touch" the parent documents that reference it (e.g. to invalidate a cache). **The library does not sweep the database for that**: it emits a signal, and it is up to your application to react.

```php
// When a "track" is updated, refresh the playlists that contain it.
$tracks->afterUpdate->connect( function( AfterUpdate $event ) use ( $playlists )
{
    if ( $event->data === null )
    {
        return ; // nothing was updated
    }

    $parents = $playlists->list
    ([
        Arango::CONDITIONS => [ '@track IN doc.tracks' ] ,
        Arango::BINDS      => [ 'track' => $event->data->_key ] ,
    ]) ;

    foreach ( $parents as $playlist )
    {
        $playlists->updateDate( [ Arango::VALUE => $playlist->_key ] ) ;
    }
});
```

`updateDate()` sets the `modified` date of the document to now, and emits no signal: the propagation stops there.

The benefit: propagation stays **explicit, testable and under your control**, rather than a massive AQL sweep hidden inside the model.

## Migrating from `ListItemTrait` / `MultiFieldTrait`

`DocumentsArrayTrait` replaces the legacy `ListItemTrait` and `MultiFieldTrait` traits (removed). Mapping:

| Legacy | New |
|---|---|
| `insertListItems` / `insertInMultiField` | `arrayInsert` |
| `deleteListItem` / `deleteListItemAll` / `deleteInMultiField` | `arrayRemove` |
| `updateInMultiField` | `arrayMove` |
| `existsInMultiField` | `arrayContains` |
| `deleteReverseInMultiField` | `arrayPurgeRef` |
| `updateDateParentMultiField` | *(removed — see [parent propagation](#propagating-a-change-to-parent-documents))* |

The counter (legacy `num`) and the insertion side (`left`/`right`) are now declared via `Arango::COUNTER` and the `Side` enum.

## See also

- [Declaring a model](../models/declaration.md) — all the keys of a model, by use.
- [Edges and joins projection](../edges-joins-projection.md) — the *edges* alternative for relations.
- [Enums reference](../enums.md) — `AQL`, `Arango`, `ArrayMode`, `Side`.
