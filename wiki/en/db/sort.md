# Sorting (`?sort=` and `?near=`)

A list query does more than **restrict** (see [Search & filtering](search-and-filtering.md)): it **orders**. This page explains sorting by field (`?sort=`), sorting by [distance](#distance-sorting-near) to a geographic point (`?near=`), and above all the **guardrail** that decides *what* a client is allowed to sort on.

## The principle: fail-closed

**The analogy.** Like projection (`fields`) and filters, sorting has a doorkeeper. The model holds the **guest list** — the fields declared sortable in `AQL::SORTABLE`. A sort key that is not on the list does not get in: it is **silently dropped**. And a model that holds **no** list lets you sort on **nothing** — never "everything by default".

> This is the point to remember: a missing `AQL::SORTABLE` (`null`) means **nothing is sortable**, not "everything is sortable". The client never picks a field name the model has not explicitly opened.

## In PHP

**The situation.** The `users` collection holds Alice (12 visits), Bob (3 visits) and Zoé (no visit). The `$users` model declares `name` and `visits` in `AQL::SORTABLE`, and sorts by name when nothing is asked. We want the least frequent visitors first.

In the URL:

```
?sort=visits
```

In your code:

```php
use oihana\arango\enums\Arango ;

$users->list( [ Arango::SORT => 'visits' ] ) ; // Zoé, Bob, Alice
```

Both produce the same sort:

```aql
SORT doc.visits ASC
```

**The string is the one of the URL.** The whole grammar of this page is therefore usable in PHP, with the same rule: an undeclared key is ignored, without an error.

### An array writes the order itself

`Arango::SORT` also accepts an array. Its elements are then copied as they are into the `SORT` clause:

```php
$users->list( [ Arango::SORT => 'visits' ] ) ;              // checked: declaration and permission
$users->list( [ Arango::SORT => [ 'doc.visits DESC' ] ] ) ; // written as is: nothing is checked
```

- ⚠ **Never put a value received from a client in it.** No URL can produce this array: it is reserved for your code.
- **Write AQL in it, not keys.** `[ '-visits' ]` throws a `404` error: the database takes `visits` for the name of a collection.
- **The [tiebreaker](#total-order--aqlsort_tiebreak) of the model is added all the same**, without knowing what the array already names. `[ 'doc.id DESC' ]` with an `id` tiebreaker gives `doc.id DESC, doc.id ASC`: it is redundant, but changes no result.

Your code calls the model without going through the controller: see [what is then up to it](search-and-filtering.md#calling-the-model-from-your-code).

## The `?sort=` grammar

`?sort=` is a **comma-separated list of keys**; a leading `-` flips a key to descending.

```
?sort=name,-created   →   SORT doc.name ASC, doc.created DESC
```

Each key is resolved against the `AQL::SORTABLE` whitelist (URL key → AQL field). A key outside the whitelist is **dropped** (no error — it simply disappears from the `SORT` clause).

## Declaring sortable fields — `AQL::SORTABLE`

The whitelist resolves each `?sort=` key to an AQL field. Three interchangeable notations are accepted and **may be mixed in the same array**:

```php
// Indexed shorthand — the URL key equals the field (the common case):
AQL::SORTABLE => [ Prop::_FROM , Prop::_TO , Prop::CREATED , Prop::MODIFIED ]

// Indexed alias — the public key differs from the AQL field (?sort=name → doc.givenName):
AQL::SORTABLE => [ [ Prop::NAME => Prop::GIVEN_NAME ] , Prop::CREATED ]

// Associative (legacy) — still supported, unchanged:
AQL::SORTABLE => [ Prop::CREATED => Prop::CREATED , Prop::NAME => Prop::GIVEN_NAME ]
```

- The pair direction is always `[ urlKey => fieldPath ]`, identical across the three forms.
- A field value may be a multi-segment path (`[ 'address', 'city' ]` → `address.city`), in alias form too.

Normalisation (`oihana\arango\models\helpers\normalizeSortable()`) folds any of the three forms into the canonical `urlKey => fieldPath` map, once at construction. It is **idempotent** and **backward-compatible**: an existing associative map is returned untouched.

## The default sort goes through the whitelist too

`AQL::SORT_DEFAULT` sets the sort applied when no `?sort=` is given. It is written in **the same grammar** as `?sort=` (e.g. `'-created'`) and travels through **the same doorkeeper**.

> **The situation.** A model wants to sort by `created` by default but declares no `SORTABLE`.

```php
AQL::SORT_DEFAULT => Prop::CREATED ,   // and no AQL::SORTABLE
```

Since the whitelist is empty (fail-closed), the default `created` key is dropped as well: **the model sorts nothing**. The rule is single and exception-free: *everything named — by the client or by the default — must be in `SORTABLE`.*

```php
AQL::SORTABLE     => [ Prop::CREATED , Prop::NAME ] ,
AQL::SORT_DEFAULT => descKey( Prop::CREATED ) ,        // '-created' — the key is whitelisted: OK
```

Without a `?sort=`, three requests come before the default sort, in this order: the relevance of a [View search](search/overview.md), the distance of a [`?near=`](#distance-sorting-near), then the order of the values of a [`LIST_FIELD_SORTED` facet](facets.md#order-by-the-values-asked-for--list_field_sorted). The first two replace the default sort; the third one keeps it to decide between equal documents.

### A sort that resolved to nothing is worth no sort at all

**The situation.** A client asks for `?sort=-price` on a model that does not declare `price` sortable — or declares it behind a permission this reader does not hold. The criterion is dropped, as always. And if it was the only one, **no** criterion is left.

In that case the model **falls back on its default sort**, as though no `?sort=` had been sent at all.

```
?sort=-price      on a model with SORT_DEFAULT => 'year', price not sortable
→ SORT doc.year ASC          (and certainly not doc.price)
```

> 🚨 **Why this fallback exists.** Without it the query left with **no `SORT` whatsoever**: the default sort is only read when `?sort=` is **absent**, and a refused key is not an absence. The answer then came back in whatever order the store had at hand — and since ArangoDB guarantees no order without a `SORT`, a `LIMIT`/`OFFSET` walk could serve one document twice and another never. In `200`, without a word.

Three points that matter:

- **the refused key is never honoured** — the fallback sorts on what the **model** declares, never on what the client asked for; the default goes through the same doorkeeper anyway;
- **one surviving criterion is enough** for the fallback not to fire: `?sort=-name,price` sorts on `name` and drops `price`, without adding the default to it;
- **with no `SORT_DEFAULT`, nothing changes**: there is nothing to fall back on, and the answer stays unordered.

**And an empty `?sort=` counts as nothing asked for.** A bare `?sort=` — what a screen sends when its sort selector is blank — used to cost the model its default too, because `''` is not `null`. It now applies the default, like an absent parameter. The same reading holds for an empty array passed server-side.

## Total order — `AQL::SORT_TIEBREAK`

`limit` and `offset` ask for "the first fifty", then "the next fifty". The word **first** only means something under a **total** order: one that leaves no pair of documents undecided.

`SORT_DEFAULT` answers when nobody asks for anything. `SORT_TIEBREAK` answers when somebody does.

> **The situation.** A model sorts by `-year` by default, and a client asks for `?sort=name`. The `?sort=` **replaces** the default — a `??`, not a merge — so it takes away the criterion that broke its ties as well. What is left is `SORT doc.name ASC`: namesakes are level, the store is free to order them among themselves, and a `LIMIT`/`OFFSET` walk may serve one document twice and another never. In `200`, with nothing in the log.

```php
AQL::SORTABLE      => [ Prop::ID , Prop::NAME , Prop::YEAR ] ,
AQL::SORT_DEFAULT  => descKey( Prop::YEAR ) ,
AQL::SORT_TIEBREAK => Prop::ID ,
```

```
?sort=name       → SORT doc.name ASC, doc.id ASC
?sort=-year,name → SORT doc.year DESC, doc.name ASC, doc.id ASC
(no ?sort=)      → SORT doc.year DESC, doc.id ASC
?sort=id         → SORT doc.id ASC            (already total: nothing is appended)
?sort=-id        → SORT doc.id DESC           (same — the direction changes nothing)
```

### It closes an order; it is not set key by key

There is **one per model**, never one per sortable key: it is not a property of a criterion, it is what completes the list. And it applies to **every** sort the model serves, including the synthetic `distance` and `score` keys, where ties are the rule rather than the exception — two addresses equally far from a point, two documents holding a term equally often.

```
?near=…          → SORT DISTANCE(doc.geo.latitude, doc.geo.longitude, @lat, @lng) ASC, doc.id ASC
```

### The only exception: the order is already total

An order that already names the tiebreaker is not refined by naming it twice — that would be one comparison for nothing, and on a key an index serves, the whole index walk.

🚨 **And the key that closes an order is not the same everywhere.** `id` closes a collection of one type; on a collection mixing two under the same `id`, it closes nothing. Which is why the tiebreaker is **declared by the model**, and why no universal rule can stand in for it — neither in the library nor in the client.

A multi-key tiebreaker only appends what is missing:

```php
AQL::SORT_TIEBREAK => sortKeys( Prop::ID , Prop::ADDITIONAL_TYPE ) ,   // 'id,additionalType'
```

```
?sort=name → SORT doc.name ASC, doc.id ASC, doc.additionalType ASC
?sort=id   → SORT doc.id ASC, doc.additionalType ASC
```

### Three rules, and nothing more

- **it is appended last** — it never overrides what the caller asked for, it speaks only when everything else is level;
- **it travels the whitelist and the permission gate**, like any other criterion. 🚨 A tiebreaker missing from `SORTABLE` is dropped **in silence**: the query looks ordinary and the order reads as settled when it is not. Declare it in `SORTABLE`;
- **it is appended after the fallback** of the previous section: a sort that resolved to nothing falls back on the model's default and **then** closes — never on the tiebreaker alone.

> **`null` by default.** A model that declares nothing keeps exactly the behaviour it had: a named sort orders what it names, ties included. The mechanism is opted into model by model.

### What it costs

One more criterion can **take a sort away from an index**: when a `SORT` follows an index's columns exactly, ArangoDB walks the index and stops at the `LIMIT`; as soon as the `SORT` asks for a column the index does not carry at its tail, the whole filtered set must be sorted before the first page comes back.

The remedy lives in the index, not in the code: **extend the index with the tiebreaker key**.

```php
// the index ended on `modified`; it now ends the way the sort does
IndexOptions::FIELDS => [ Prop::ADDITIONAL_TYPE , Prop::MODIFIED , Prop::_KEY ] ,
```

Where no index served the sort — the common case, a sort on a label — the sort was already entirely in memory and the tiebreaker adds one comparison.

## Sorting through a relation

**The situation.** An article's author is not one of its fields: it lives in
another document, at the end of an edge. `?sort=author` used to be impossible —
the sort compiler knew a single shape, `doc.<path>`, a **stored** path and
nothing else.

It is possible when the relation is **projected**, and the reason is worth
knowing: projecting a `Filter::EDGE` field emits a `LET`, and the compiled query
places every `LET` **before** the `SORT`. Ordering on the related document is
therefore a matter of *naming that variable*, not of traversing a second time.
One traversal serves both the projection and the order.

Three declarations work together:

```php
AQL::FIELDS =>
[
    'title'  => [] ,
    'author' =>
    [
        Field::FILTER => Filter::EDGE ,   // ① singular relation
        Field::UNIQUE => 'authorRef' ,    // ② pin the LET variable
    ] ,
] ,

AQL::EDGES =>
[
    'author' =>
    [
        AQL::MODEL     => $articlesAuthors ,
        AQL::DIRECTION => Traversal::OUTBOUND ,
        AQL::FIELDS    => [ '_key' => [] , 'name' => [] ] ,
    ] ,
] ,

AQL::SORTABLE =>
[
    'title' ,
    'author' => [ AQL::EDGE => 'author' , Field::PATH => 'name' ] ,  // ③
] ,
```

```
?sort=title,-author
```
```aql
FOR doc IN @@articles
  LET authorRef = ( FOR v IN OUTBOUND doc articles_authors RETURN … )
  SORT doc.title ASC, FIRST(authorRef).name DESC
  RETURN { title: doc.title, author: … }
```

- **`AQL::EDGE` names the projected field**, not the edge collection. That is
  what lets the sort find the variable the projection already created.
- **`Field::PATH` names the field of the related document**, and may be a nested
  path (`[ 'address', 'city' ]` → `FIRST(authorRef).address.city`).
- **The relation must be projected**: the library never builds a traversal just
  to order. If you sort on it, you return it.
- **`Field::UNIQUE` is required.** Without it the `LET` variable is a generated
  random name (`author_e1626906831`), which no declaration can designate.

### What is refused, and how loudly

The frontier is the one the whole library draws: a **declaration** the model's
author must fix is refused loudly; a **client key** is dropped in silence.

| Situation | Reaction |
|---|---|
| The named field is not projected | **refused** (`500`) — there is no `LET` to name |
| The relation is plural (`Filter::EDGES`) | **refused** (`500`) — which of the related documents would decide? |
| No `Field::UNIQUE` on the relation | **refused** (`500`) — the variable cannot be designated |
| No `Field::PATH` on the entry | **refused** (`500`) — nothing says what orders the list |
| `?sort=` names an unknown key | **dropped**, silently — unchanged contract |
| The permission refuses the key | **dropped**, silently — no sort oracle |

**Permission** works as everywhere else: an explicit `Field::REQUIRES` on the
`SORTABLE` entry wins, otherwise the subject of the **projected relation** is
inherited. What you cannot read, you cannot order by — otherwise the order
betrays it.

> **With `?group=`**, a relational criterion is inert: after a `COLLECT` the
> document variables no longer exist, and the grouped sort only accepts the
> variables the `COLLECT` emits. The key is dropped like any other non-group key.

## Sorting a multilingual label

**The situation.** A catalogue keeps its labels per locale:
`{ "name": "Zinc-3000", "alternateName": { "fr": "Aspirateur", "en": "Hoover" } }`.
Declaring `'label' => 'alternateName.fr'` orders the translated documents nicely —
and piles up **in front, in an arbitrary order**, every document with no French:
they order on `null`. The query succeeds, the page renders, the list is wrong.

An entry may therefore aim at a locale and **fall back**:

```php
AQL::FIELDS =>
[
    'name'          => [] ,
    'alternateName' => Filter::TRANSLATE ,   // ① the translations object
] ,

AQL::SORTABLE =>
[
    'name' ,
    'label' =>
    [
        Field::PATH         => 'alternateName' , // ② the path of the object
        Field::ELSE         => 'name' ,          // ③ the last resort (optional)
        Field::DEFAULT_LANG => 'fr' ,            // ④ the fallback locale (optional)
    ] ,
] ,
```

`?sort=label&lang=en` then compiles to:

```aql
SORT NOT_NULL(doc.alternateName["en"], doc.alternateName["fr"], doc.name) ASC
```

**What marks the entry as multilingual** follows the two steps permission already
follows — inherited first, explicit second:

| Form | When |
|---|---|
| **inherited** — ① the field is declared `Filter::TRANSLATE` in `AQL::FIELDS` | the common case: the field is projected |
| **explicit** — `Field::FILTER => Filter::TRANSLATE` on the entry itself | the field is sortable but **not** projected |

⚠ Inheritance reads a **root** field. A translated field nested inside a structural
one is not walked into: declare `Field::FILTER` on the entry. A miss is not a hole —
the entry falls back to the stored path, which is what it always was.

### The fallback locale, and who declares it

Three places, from the most local to the most general; **the first that answers wins**:

| # | Where | Key |
|---|---|---|
| 1 | the sort entry | `Field::DEFAULT_LANG` |
| 2 | the model | `Arango::DEFAULT_LANG` at construction (or the container's `defaultLang` entry) |
| 3 | the host, pushed per call | `Arango::DEFAULT_LANG` in the init |

⚠ **The model outranks the host, on purpose.** What the host pushes is a *default*,
and a default must never override an explicit declaration — otherwise a model would
change behaviour depending on which site loads it, without a line of it moving.

⚠ Not to be confused with `Arango::LANG` (`?lang=`), the **requested** locale: that
one is an *instruction*, and it wins over all three. Both travel in the same init.

### Case by case

A French site (`defaultLang` = `fr`):

| Request | Emitted expression |
|---|---|
| `?sort=label&lang=en` | `NOT_NULL(doc.alternateName["en"], doc.alternateName["fr"], doc.name)` |
| `?sort=label&lang=fr` | `NOT_NULL(doc.alternateName["fr"], doc.name)` — **deduplicated** |
| `?sort=label` | same: no requested locale, the fallback answers |
| `?sort=label&lang=all` | same: `all` widens what is returned, it does not unplug the sort |
| `?sort=label&lang=zz` | same: the locale is filtered upstream by the controller whitelist |
| without `Field::ELSE` | `NOT_NULL(doc.alternateName["en"], doc.alternateName["fr"])` |
| no locale, no fallback, no `ELSE` | `doc.alternateName` — the stored path, like any ordinary entry |

`Field::ELSE` is **optional**: without it, a document with no translation at all
orders on `null`, exactly where it ordered before. And a declaration left without a
single link never drops the criterion in silence: it degrades to the stored path.

### The guards

A locale names an **attribute** of the translations object, and an attribute name
cannot be a bind parameter: it is written verbatim into the query. It is therefore
validated, and the blame follows where it came from — the frontier
`assertAttributeName()` already draws:

| What is wrong | Answer |
|---|---|
| an unreadable `?lang=` (outside the controller, which already filters) | `400` — the caller wrote something unreadable |
| `Field::DEFAULT_LANG => 'fr_FR'` (declared) | `500` — no caller can fix it |
| `Field::ELSE => 'name || 1==1'` | `500` — same reason |
| `Field::ELSE` naming a forbidden field | link **dropped** from the chain (no oracle) |

⚠ The locale is reached through a **bracket** accessor, uniformly
(`doc.alternateName["fr"]`) rather than a dotted one. A dashed tag (`pt-BR`) reads as
a subtraction in dot notation: one shape for every locale beats a shape that depends
on the locale.

⚠ **No index can serve this expression**: ArangoDB sorts the filtered set in memory.
Painless over a few thousand documents; on a large paginated collection, the remedy is
an attribute computed at write time (a *computed value*), which is indexable.

## The documents without a value, last — `Field::NULLS_LAST`

AQL ranks `null` **below** every other value: in an ascending sort, the documents missing the field come **first**. A list of tasks sorted by due date then shows every task without one first, and the nearest due dates only after them. A descending sort has no such problem: the empty ones already come last.

An explicit `AQL::SORTABLE` entry may send the empty ones to the end, in both directions:

```php
AQL::SORTABLE =>
[
    'due' => [ Field::PATH => 'dueDate' , Field::NULLS_LAST => true ] ,
] ,
// ?sort=due  → SORT IS_NULL(doc.dueDate) ASC, doc.dueDate ASC
// ?sort=-due → SORT IS_NULL(doc.dueDate) ASC, doc.dueDate DESC
```

The leading criterion is `false` for a document carrying the value and `true` for an empty one. `false` ranks before `true`: the valued documents come first whatever the direction, and the requested criterion orders them.

- **The option is opt-in.** An entry without it, an entry set to `false` or a plain path sorts exactly as before.
- **It holds wherever the entry serves**: the requested sort, the default sort (`SORT_DEFAULT`), a sort through a relation (`IS_NULL(FIRST(authorRef).name) ASC, …`), a multilingual label (the whole `NOT_NULL(…)` expression is tested).
- **A refused key yields neither criterion.** The permission gate runs first: an `IS_NULL()` alone would tell which documents carry the hidden value.
- **The tiebreaker stays last**, after both criteria.

⚠ **No index serves a sort on an expression**: ArangoDB sorts the filtered set in memory. Do not set the option on a sort an index used to serve — it would lose it. On a field no index sorts, it costs one more comparison.

## The values that have an order of their own — `Field::ORDER`

A priority or a status does not sort by its text: `high`, `low`, `normal` is the alphabetical order, not the order of urgency. The entry gives its values, in their order:

```php
AQL::SORTABLE =>
[
    'priority' => [ Field::ORDER => [ 'high' , 'normal' , 'low' ] ] ,
] ,
// ?sort=priority  → SORT POSITION(@list,doc.priority,true) < 0 ASC, POSITION(@list,doc.priority,true) ASC
// ?sort=-priority → SORT POSITION(@list,doc.priority,true) < 0 ASC, POSITION(@list,doc.priority,true) DESC
```

`POSITION()` answers the place of the value in the list, and `-1` for a value out of it. The leading criterion therefore sends to the end, **in both directions**, the documents whose value is unknown, null or missing; the second one orders the others.

- **The list is bound** (`@…`), never written in the query. A refused key binds nothing.
- **The comparison is strict**: `1` is not `"1"`, and a field that holds an array is an unknown value.
- **It holds wherever the entry serves**: `Field::PATH`, a relation (`AQL::EDGE`), `SORT_DEFAULT`, `SORT_TIEBREAK`.
- **A declaration that cannot be read throws** a `ValidationException`: an empty list, a map, a value that is neither a text nor an integer. A direct call to `prepareSort()` without the bind variables throws too.

⚠ As with `NULLS_LAST`, the sort is done in memory: no index serves it.

## The keys a key brings with it — `Field::THEN`

A key with few values leaves many documents level: all the urgent tasks, in which order? The entry says it once, instead of asking it of every client:

```php
AQL::SORTABLE =>
[
    'due' ,
    'name' ,
    'priority' => [ Field::ORDER => [ 'high' , 'normal' , 'low' ] , Field::THEN => sortKeys( 'due' , 'name' ) ] ,
] ,
```

| Request | Resulting order |
|---|---|
| `?sort=priority` | the priority, then `due` and `name` ascending |
| `?sort=-priority` | the priority **flipped**, then `due` and `name` still ascending |
| `?sort=priority,-name` | the priority, `due` ascending, then `name` **descending**: the caller keeps the last word |

- **The grammar is the one of `?sort=`**: keys separated by commas, a `-` before the descending ones. [`sortKeys()` and `descKey()`](../helpers.md) compose it.
- **The `-` of the key flips the key alone.** Each key it brings keeps the direction of its declaration.
- **A key the sort names itself is not brought**: it is sorted in the place, and the direction, the caller chose.
- **Each key brought passes the whitelist and the permission gate.** A key missing from `SORTABLE` is dropped in silence, as the tiebreaker is: declare it. When the main key is refused, it brings nothing.
- **One level only**: a key brought does not bring its own. The tiebreaker (`SORT_TIEBREAK`) comes after, unless it is already named.

## Sort permission

Whitelisting is not always enough. A field may be **hidden from reading** by a permission (`Field::REQUIRES` in the projection): if it stays sortable, the order of the results betrays its value. That is the **sort oracle** — sorting on `salary` without the right to read it, and guessing who earns the most just by looking at the order.

Sorting therefore closes at the same place as reading. The permission resolves two ways.

### Inherited (the common case)

**The situation.** The `salary` field is already gated in the projection; we want it sortable without repeating the permission.

```php
public array  $fields   = [ Prop::NAME => true , Prop::SALARY => [ Field::REQUIRES => 'hr:read' ] ] ;
public ?array $sortable = [ Prop::NAME , Prop::SALARY ] ;   // just the list
```

When `?sort=salary` arrives, sorting **inherits the permission of the target field in `$fields`, at the resolved path** — not only at the root. An alias to a deep path (`'salary' => 'address.salary'`) inherits the `Field::REQUIRES` of the **exact sub-field** `address.salary`, exactly like `?groupBy=` and `?bounds=`, whatever name the projection serves it under ([the field read, under all its names](../projection.md#what-a-lock-closes--the-field-read-under-all-its-names)). *"What you cannot read, you cannot sort on"* — automatically, with no duplicate declaration, and without hitting the wrong field (never the URL key's homonym).

| User **with** `hr:read` | User **without** `hr:read` |
|---|---|
| `?sort=salary` → `SORT doc.salary ASC` | `?sort=salary` → key **dropped**, no sort on that field |

### Explicit (a sort-only field, or a sort-specific rule)

**The situation.** A sortable field that does **not** exist in the projection — there is no permission to inherit. Declare it directly on the `SORTABLE` entry.

```php
AQL::SORTABLE =>
[
    Prop::NAME ,
    'rank' => [ Field::PATH => 'internal.rank' , Field::REQUIRES => 'staff:read' ] ,
] ,
```

The entry carries its own field (`Field::PATH` → `doc.internal.rank`) and its own permission (`Field::REQUIRES`). A permission written here **overrides** the one inherited from `$fields`.

> **Resolution rule.** The explicit permission on the `SORTABLE` entry wins; otherwise it is inherited from the **target field in `$fields`, at the resolved path** (depth included — never the URL key's homonym); otherwise no permission (the field sorts freely). No permission, or no authorizer injected → free sort (*fail-open* — exactly the `fields` semantics).

**A list shown in part.** When the projection shows only some elements of a list (`Field::WHERE`), the sort and the distance read those alone — see [What a request reads](conditional-fields.md#what-a-request-reads).

## The synthetic `distance` and `score` keys

Two sort keys name not a field but a **computation**, and are resolved **upstream** of the whitelist — so they sort even without a `SORTABLE`:

- **`distance`** — driven by `?near=` (see below). Without a `?near=` anchor, `?sort=distance` is dropped.
- **`score`** — the relevance of a View search (`?search=` on a declared View). See [View search](search/overview.md). An active search alone sorts by `score` descending by default (most relevant first).

## Distance sorting (`?near=`)

`?near=` ranks the list from nearest to farthest from a geographic point. It removes no document: to keep only those within a radius, add a [`geo` filter](filter.md#distance-operator-geolocation).

```
?near={"key":"geo","latitude":48.8566,"longitude":2.3522}
# → SORT DISTANCE(doc.geo.latitude, doc.geo.longitude, @lat, @lng) ASC
```

`?near=` provides the **anchor point** (a Schema.org `GeoCoordinates` attribute, short aliases `lat`/`lng`/`lon` accepted) and exposes the **synthetic `distance` sort key** driven by `?sort=` — which stays the **single ordering authority**:

| Request | Sort |
|---|---|
| `?near=…` alone | nearest first, even if the model or the controller has a default sort |
| `?near=…&sort=-distance` | farthest first |
| `?near=…&sort=distance,name` | distance then name (you pick the priority) |
| `?near=…&sort=name` | name only — distance **not** appended (explicit `?sort` decides) |
| `?near=…` and a View search, without `?sort=` | the relevance first; add `sort=distance` to rank by distance |
| `?sort=distance` without `?near=` | dropped (no anchor) — and since no criterion survives, the model's default sort applies |

### Distance sorting in PHP

**The situation.** Alice and Bob are in Lyon, Zoé in Nantes. We want to know who is the nearest to the centre of Nantes. The model declares `geo` in `AQL::SORTABLE`.

```php
$users->list
([
    Arango::NEAR => [ 'key' => 'geo' , 'latitude' => 47.2184 , 'longitude' => -1.5536 ] ,
]) ; // Zoé first, then Alice and Bob
```

- **Give an array, not a JSON string.** A string or an object throws a `RequestValidationException`, of code `400`.
- **For another order, add `Arango::SORT`**: it is read as in the URL.

### What is refused, and what is ignored

| The request | The answer |
|---|---|
| a `?near=` that is not a JSON object: `?near={"key"`, `?near="geo"`, `?near=[48.85,2.35]` | `400`, with the reason |
| a point without a `key`, or missing a coordinate | `400`, with the reason, even if `?sort=` asks for another order |
| a coordinate that is not a number (`"48.85"` is a text) | the same |
| a `key` absent from `AQL::SORTABLE`, or refused by a permission | the point is ignored: the list keeps its default sort |
| `?near=` empty, `null` or `{}` | nothing is asked for: the list keeps its default sort |

### The geo key is a sort dimension — so it is whitelisted

**The situation.** The `"key":"geo"` of the payload names the geo field the distance is measured from. It is a field the client picks: it passes **the same doorkeeper** as any sort key.

The geo key must therefore be **declared in `AQL::SORTABLE`**, and may be **permission-gated** like the rest:

```php
// Distance sorting open to everyone:
AQL::SORTABLE => [ Prop::NAME , 'geo' ] ,

// Distance sorting restricted (sensitive location):
AQL::SORTABLE => [ Prop::NAME , 'geo' => [ Field::PATH => 'geo' , Field::REQUIRES => 'geo:read' ] ] ,
```

| Geo key whitelisted (and allowed) | Geo key absent from `SORTABLE`, or refused |
|---|---|
| `?near={"key":"geo",…}` → distance sort | key **dropped**, no distance sort |

Typical combination — the 10 **nearest** museums within 5 km:

```
?near={"key":"geo","latitude":48.8566,"longitude":2.3522}
&filter=[{"key":"type","val":"museum"},{"key":"geo","op":"distance","val":{"latitude":48.8566,"longitude":2.3522},"max":5000}]
&limit=10
```

`DISTANCE` operates on two scalars → **index-accelerated** sort with a two-field [`GeoIndex`](../clients/indexes.md). Coordinates are bound only when a `distance` criterion is actually emitted (never an unused bind). See the [geospatial functions](../aql/aql-functions-geo.md).

## Limits

- ⚠ **The tiebreaker does not close a grouped list.** After a `COLLECT` (`?group=`), `doc` is out of scope: the criterion closing the order would have to be a **dimension** of the grouping, not a field of the document. `?group=year&sort=-sum_revenue` therefore stays without a total order, and paginating deep into it keeps the flaw described above.

## See also

- [Search & filtering](search-and-filtering.md) — the three levers that **restrict** the list.
- [Field projection](../projection.md) — `Field::REQUIRES`, skins and the permission system sorting inherits from.
- [Filters `?filter=`](filter.md) — including the [`distance` operator](filter.md#distance-operator-geolocation) that **bounds** a radius.
- [View search (ArangoSearch)](search/overview.md) — the `score` sort key.
- [Reading documents](../models/reading.md) — the list query, its options and its pages.
