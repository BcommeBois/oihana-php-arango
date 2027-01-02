# HTTP grouping `?groupBy=` / `?group=`

Grouping turns a `list` query into an **aggregation**: instead of returning the documents, ArangoDB **groups** them by one or more keys and returns one row per group (count, sum, average…). It is the SQL `GROUP BY` equivalent, built on the AQL [`COLLECT`](../aql/aql-operations.md#aqlcollect) clause.

It is the right lever for **dashboards** and **counters**: "how many articles per category", "revenue per year", "average rating per author".

## Grouping vs facets vs filters

| Lever | Effect | Returns |
|---|---|---|
| `?filter=` / `?search=` | restricts the set | the **documents** |
| `?facets=` | restricts via relations/aggregates | the **documents** |
| `?groupBy=` / `?group=` | **groups and aggregates** | one **row per group** |

> ⚠️ Under `COLLECT`, the `doc` variable is out of scope: projection (`fields`, `skin`) and document sorting (`?sort=`) no longer apply. Group sorting is done via `Group::SORT` (see below).

## URL syntax

Two combinable parameters:

### `?groupBy=` — the shortcut

CSV of fields; **implies a per-group count** (the common faceted case):

```
GET /sales?groupBy=category
// COLLECT category = doc.category WITH COUNT INTO count
// → [ {"category":"A","count":3}, {"category":"B","count":2} ]
```

### `?group=` — the full JSON spec

A JSON object (URL-encoded) with short keys:

| Key | Role | Example |
|---|---|---|
| `by` | grouping field(s) | `"category"` · `"category,status"` · `"year"` |
| `agg` | aggregates | `{"total":"sum:amount","avg":"avg:amount"}` |
| `count` | per-group count | `true` or `"n"` (variable name) |
| `sort` | sort on group/aggregate variables | `"-count"` · `"category,-total"` |
| `alt` | grouping-key transforms | `{"year":"dateYear"}` |

> ⚠ A transformation parameter supplied by the URL is **bound**, not written into the query — so it can no longer name another field. See [A parameter supplied by a request is a value](filter.md#-a-parameter-supplied-by-a-request-is-a-value).

> ⚠ An `alt` naming a function the catalog does not carry is **refused** (`400`), not silently applied to the raw key. See [A name the catalog does not carry is refused](filter.md#a-name-the-catalog-does-not-carry-is-refused).

> ⚠ The name of an aggregate and the name of the count are written in the query: they are **identifiers**. A letter or an underscore, then unaccented letters, digits or underscores: `total_net`, not `total-net`. Any other name is **refused** (`400`), even when the aggregate would have been dropped.


```
GET /sales?group={"by":"year","alt":{"year":"dateYear"},"agg":{"total":"sum:amount"},"sort":"-total"}
// COLLECT year = DATE_YEAR(doc.created) AGGREGATE total = SUM(doc.amount) SORT total DESC RETURN {year, total}
```

The available aggregate functions (`agg`) are `sum`, `avg`, `min`, `max` (the `FacetAggregator` catalogue, shared with facets). The `"func:field"` form is equivalent to `["func","field"]`.

The **fields** a client may aggregate are declared in [`Arango::AGGREGATABLE`](#restricting-aggregatable-fields). ⚠ **Without that list, no field is aggregatable**: the examples of this page assume a model that declares `amount` and `speed.value`, as it declares its dimensions in `Arango::GROUPABLE`. There, `year` is the name given to the creation date: `[ 'category' => 'category' , 'status' => 'status' , 'year' => 'created' ]`.

## Model side

Without HTTP, pass the same spec via the `Arango::GROUP` key, using the [`Group`](../../../src/oihana/arango/models/enums/Group.php) vocabulary:

```php
use oihana\arango\enums\Arango;
use oihana\arango\models\enums\Group;

$model->list
([
    Arango::GROUP =>
    [
        Group::BY    => 'category' ,
        Group::AGG   => [ 'total' => 'sum:amount' ] ,
        Group::COUNT => 'n' ,
        Group::SORT  => '-total' ,
    ] ,
]) ;
// COLLECT category = doc.category AGGREGATE total = SUM(doc.amount), n = LENGTH(1) SORT total DESC RETURN {category, total, n}
```

## The three uses

### 1. Distinct values

```php
$model->list([ Arango::GROUP => [ Group::BY => 'status' ] ]) ;
// COLLECT status = doc.status RETURN { status }
```

### 2. Per-group count (facet counts)

```php
$model->list([ Arango::GROUP => [ Group::BY => 'category' , Group::COUNT => true , Group::SORT => '-count' ] ]) ;
// COLLECT category = doc.category WITH COUNT INTO count SORT count DESC RETURN { category, count }
```

### 3. Aggregation / reporting

```php
$model->list
([
    Arango::GROUP =>
    [
        Group::BY  => 'year' ,
        Group::ALT => [ 'year' => 'dateYear' ] ,
        Group::AGG => [ 'total' => 'sum:amount' , 'avg' => 'avg:amount' ] ,
    ] ,
]) ;
// COLLECT year = DATE_YEAR(doc.created) AGGREGATE total = SUM(doc.amount), avg = AVERAGE(doc.amount) RETURN { year, total, avg }
```

An aggregate is written in three ways, which give the same query: `'sum:amount'` , `[ 'sum' , 'amount' ]` or
`[ Group::FUNC => 'sum' , Group::FIELD => 'amount' ]`.

> **Count + aggregates.** `AGGREGATE` and `WITH COUNT INTO` are mutually exclusive in AQL. When a `count` accompanies aggregates, it is emitted as `n = LENGTH(1)` (not `WITH COUNT`).

## What a grouped query returns

A `COLLECT` replaces the documents by rows the query invented: the dimensions, the aggregates, the count. **A grouped row is therefore not a document**, and neither the model's schema nor its `alters` apply to it — their names are the collection's, the row's are the ones the client asked for.

`list()` and `stream()` read those rows **as they are**. They come back as plain objects carrying exactly the variables the `COLLECT` emitted:

```php
$model->list([ Arango::GROUP => [ Group::BY => 'year' , Group::AGG => [ 'total' => 'sum:speed.value' ] ] ]) ;
// [ { "year": 2023, "total": 150.5 } , { "year": 2024, "total": 20.5 } ]
```

A list **without** grouping does not change by one character: its documents go through the schema and the `alters` as before.

### ⚠ Why this is not a detail

For as long as those rows went through the schema, they lost everything the query had invented there. A `Thing`'s constructor copies only the keys matching a **declared public property** — and a collection class declares neither `year` nor `total`. Measured, with a schema declaring neither:

| what the server computed | what reached the reader |
|---|---|
| `{ "year": 2023, "total": 150.5 }` | `{ "@type": "Thing" }` |

Not "the aggregate is missing": **everything is missing**, the dimension included. And the answer came back in `200`, well-formed, carrying an `@type` the class held while the row was no longer a document.

🚨 **The dangerous case is the one where the name *does* match.** Those properties are typed, and PHP coerces:

| requested aggregate | computed | property hit | what reached the reader |
|---|---|---|---|
| `"name": "sum:speed.value"` | `150.5` | `name` (`string\|int\|null`) | **`150`** |
| `"active": "sum:amount"` | `10` | `active` (`?bool`) | **`true`** |

A sum of `10` answered as `true`. A wrong value does not show, where a missing key does.

### The switch follows the emitted `COLLECT`, not the requested `?group=`

A request whose **every** dimension is closed by the permission gate, and which carries neither aggregate nor count, emits no `COLLECT` at all: the query still returns documents, and they are still hydrated.

```php
// 'salary' is locked for this client, and there is neither aggregate nor count:
$model->list([ Arango::GROUP => [ Group::BY => 'salary' ] , Arango::AUTHORIZER => $authorizer ]) ;
// no COLLECT → documents, hydrated as usual
```

The [raw `Arango::COLLECT` spec](#raw-arangocollect-spec) is the other door into the same clause: it switches the read just the same.

### The sums come back rid of their float noise

`SUM` and `AVERAGE` add binary floats, and the store hands the result back as it is: a sum over documents holding cents comes back as `1380913.4299999992`. A grouped row goes through nothing, so that noise reached the reader.

`list()` and `stream()` therefore shed it on the **aggregates that add up** — the `sum` and the `avg` of the `?group=` spec, named by `summedAggregates()` — with `oihana\core\maths\shedFloatNoise()`: twelve significant digits, a scale that follows the size of the figure, and never a business rounding (the cents and the decimals of a quantity survive).

```php
$model->list([ Arango::GROUP => [ Group::BY => 'year' , Group::AGG => [ 'total' => 'sum:amount' , 'biggest' => 'max:amount' ] ] ]) ;
// [ { "year": 2025, "total": 1380913.43, "biggest": 202799.4000000001 } ]
//                    ▲ shed                ▲ untouched: a value some document holds
```

🔑 **Only what was computed is touched.** A `min` and a `max` return a value some document holds, a `count` an integer, a dimension a stored value: none carries noise, and a stored figure of thirteen significant digits would be altered by a blind pass. An integer sum stays an integer, a `null` stays `null`.

🔑 **The `?group=` door only.** A [raw `Arango::COLLECT` spec](#raw-arangocollect-spec) is code written by hand: its author decides what it serves, and nothing is shed on their behalf.

## Dotted fields and naming

A nested field becomes an underscore variable (a valid AQL identifier). That is the name `Arango::GROUPABLE` declares, here `[ 'address_city' => 'address.city' ]`, or simply `[ 'address.city' ]`:

```php
$model->list([ Arango::GROUP => [ Group::BY => 'address.city' ] ]) ;
// COLLECT address_city = doc.address.city RETURN { address_city }
```

To give the variable another name, declare it in the model: with `Arango::GROUPABLE => [ 'city' => 'address.city' ]`, `Group::BY => 'city'` gives `COLLECT city = doc.address.city`. The request only picks among the declared names: it can neither invent one nor tie it to another field.

## Group sorting

Document sorting (`?sort=`) does not work under `COLLECT`. Sort on the **group/aggregate variables** via `Group::SORT` (or `sort` in JSON), a CSV with `-` for descending:

```
?group={"by":"category","count":true,"sort":"-count"}   // SORT count DESC
```

## Overriding `RETURN`

The projection is derived automatically (group keys + aggregates + count). For a custom `RETURN`, pass `Arango::RETURN`:

```php
$model->list
([
    Arango::GROUP  => [ Group::BY => 'year' , Group::ALT => [ 'year' => 'dateYear' ] , Group::AGG => [ 't' => 'sum:amount' ] ] ,
    Arango::RETURN => '{ period: year, revenue: t }' ,
]) ;
```

## Raw `Arango::COLLECT` spec

For full control (free AQL expressions, `INTO`, `KEEP`, projection), bypass the `Group` vocabulary with the raw spec consumed by [`aqlCollect()`](../aql/aql-operations.md#aqlcollect):

```php
$model->list
([
    Arango::COLLECT =>
    [
        AQL::ASSIGN => [ 'author' => 'doc.authorId' ] ,
        AQL::INTO   => 'docs' ,
    ] ,
    Arango::RETURN => '{ author, count: LENGTH(docs), articles: docs }' ,
]) ;
```

> The raw spec is a **trusted AQL expression**: it is not validated. Never inject unsanitized user input into it.

## Security and AQL injection

A grouping field becomes `doc.<field>` *literally*. Every field of the `Group` layer (`by` and `agg`) is therefore validated by [`assertAttributeName()`](helpers.md): a non-conforming value (`category) RETURN doc //`) throws a `ValidationException`.

### Restricting groupable fields

**The situation.** A client may group the articles by category, by city and by author, and by nothing else. The model declares these fields:

```php
$articles = new Documents( $container ,
[
    Arango::COLLECTION => 'articles' ,
    Arango::GROUPABLE  => [ 'category' , 'address.city' , 'author' => 'createdBy' ] ,
]) ;
// ?groupBy=category      → COLLECT category = doc.category ...
// ?groupBy=address.city  → COLLECT address_city = doc.address.city ...
// ?groupBy=author        → COLLECT author = doc.createdBy ...
// ?groupBy=secret        → refused, error 400
```

An entry is written in three ways, which can be mixed:

| What is written | The name in the request | The field read |
|---|---|---|
| `'category'` | `category` | `category` |
| `'address.city'` | `address.city` or `address_city` | `address.city` |
| `'author' => 'createdBy'`, or `[ 'author' => 'createdBy' ]` in a list | `author` | `createdBy` |

- **A field alone keeps its name.** `[ 'category' ]` and `[ 'category' => 'category' ]` say the same thing.
- **A path alone trades its dots for `_`.** The result therefore carries the key `address_city`.
- **The name hides the field.** With `'author' => 'createdBy'`, the client asks for `author` and never sees `createdBy`.
- **A [field of a related document](#grouping-through-a-relation) needs a name**: it is not written alone in a list.

Without `Arango::GROUPABLE`, nothing is groupable, and every request to group by a field is refused (see *Permission* below).

#### An undeclared field is refused

**The situation.** A shop has three products. The model declares `category` as a grouping field, and not `color`.

| Product | `category` | `color` | `price` |
|---|---|---|---|
| 1 | shoe | red | 10 |
| 2 | shoe | blue | 20 |
| 3 | hat | blue | 30 |

```
?groupBy=category           → [ {"category":"hat","count":1}, {"category":"shoe","count":2} ]
?groupBy=color              → error 400: The group key "color" is not groupable.
?groupBy=category,color     → the same error
```

- **A single undeclared field is enough** to refuse the whole request. Returning the count by `category` alone would suggest that the colour was taken into account.
- **A typo shows at once**: `?groupBy=categorie` answers the same error.
- **The name quoted is the one to declare.** For `address.city`, it is `address_city`.
- **In PHP**, `list()` and `stream()` throw a `RequestValidationException`, with the code `400`.
- **A declared field that is locked** by a permission is not refused: it is dropped without an error, and the other fields of the group stay. See [Permission](#permission-requires).

### Restricting aggregatable fields

The two halves of `?group=` follow the same rule: nothing is groupable without `Arango::GROUPABLE`, **nothing is aggregatable without `Arango::AGGREGATABLE`**. Two reasons:

- **an aggregate reads the field.** A `max` returns a whole value, as a document holds it. It would therefore serve a field the projection does not show;
- **a wrong aggregate does not show.** Over a sub-field no document carries, it raises neither an error nor a warning: in AQL, `SUM` over `null`s is `0`.

```
?group={"by":"sensor","agg":{"total":"sum:pressure.value"}}
→ [ {"sensor":"A","total":0}, {"sensor":"B","total":0} ]
```

The answer would be well-formed, in `200`, and **wrong**: nothing tells "the sum is zero" apart from "this field has no total".

⚠ The list keys on the **field token**, not on the output name — that one (`total`) is chosen freely by the client, so whitelisting it would mean nothing:

```php
use oihana\arango\models\enums\AggregatablePolicy;

$measures = new Documents( $container ,
[
    Arango::COLLECTION          => 'measures' ,
    Arango::AGGREGATABLE        => [ [ 'speed' => 'speed.value' ] , 'weight' ] ,
    Arango::AGGREGATABLE_POLICY => AggregatablePolicy::STRICT ,
]) ;
// ?group={"agg":{"t":"sum:speed"}}           → AGGREGATE t = SUM(doc.speed.value)
// ?group={"agg":{"t":"sum:pressure.value"}}  → per the policy (below)
```

The three [`AQL::SORTABLE`](sort.md) notations are accepted and may be mixed: the indexed shorthand (`'weight'`, token equals field), the indexed alias (`[ 'speed' => 'speed.value' ]`) and the historical associative form.

#### The policy

| `Arango::AGGREGATABLE_POLICY` | An undeclared aggregate | For whom |
|---|---|---|
| `AggregatablePolicy::OPEN` | **passes** on its raw path (a declared alias still resolves) | a model with **nothing to hide**: the parent of a locked field and an unprojected field pass too |
| `AggregatablePolicy::DROP` *(default)* | **dropped**, without an error | a public API, where a missing column is seen at once |
| `AggregatablePolicy::STRICT` | `ValidationException` **naming the refused token** | an internal API, where a plain refusal beats a plausible zero |

A dropped aggregate takes nothing with it: the dimension, the count and the group sort stay intact (the sort never names a variable the `COLLECT` did not emit).

> **Migration.** A model without `AGGREGATABLE` took every aggregate; it no longer takes any. Declare the fields the clients aggregate, or `AggregatablePolicy::OPEN` to keep the former rule. An unknown policy code closes too, so a typo never reopens anything.

> ⚠ **A dropped aggregate may leave nothing.** With no dimension and no count beside it, the query no longer groups: it returns the ordinary list of documents.

> 🚨 **`STRICT` stops at the whitelist, never at the permission.** A whitelisted field refused by `Field::REQUIRES` is dropped **in silence**, even under `STRICT`: an error naming a protected field would tell the client that field exists — the very oracle the permission gate is there to close.


#### A computed aggregate: `AggregateExpression`

**The situation.** An aggregate compiles `FUNCTION(doc.path)` — one function, one path, nothing in
between. It can therefore read only **one place** in the document. Anything needing a composed read
is out of reach: summing three of the twelve readings stored in `pressure.values`, or summing the
difference between two arrays — a derived measure the source does not store.

An entry of `Arango::AGGREGATABLE` may therefore hold a **declared expression** instead of a path.
The library learns that an aggregate can be computed; **what** it computes stays the business of the
model that declares it.

```php
use oihana\arango\models\interfaces\AggregateExpression;

final class PressureWindow implements AggregateExpression
{
    public function paths() : array
    {
        return [ 'pressure.values' ] ; // what the expression READS
    }

    public function compile( string $docRef , array $init ) : ?string
    {
        $binder = $init[ Arango::BINDER ] ?? null ;
        $offset = is_callable( $binder ) ? $binder( 3 ) : 3 ; // a value is BOUND

        return sprintf( 'SUM(SLICE(%s.pressure.values,%s,3))' , $docRef , $offset ) ;
    }
}

Arango::AGGREGATABLE => [ 'pressureWindow' => new PressureWindow() ] ,
```

```
?group={"by":"sensor","agg":{"total":"sum:pressureWindow"}}
→ COLLECT sensor = doc.sensor AGGREGATE total = SUM(SUM(SLICE(doc.pressure.values,@q_0,3)))
```

🔑 **The expression is per document, the aggregation stays with the engine.** `compile()` returns a
scalar, and the engine wraps it in the requested function — exactly as it wraps a path. `sum`,
`avg`, `min` and `max` keep the meaning they had.

⚠ An expression is declared in the **associative** form (`'key' => new Expression()`). The two
indexed notations only accept a string or an array.

##### The two guards, and why `paths()` exists

**1. The name guard no longer applies.** `assertAttributeName()` protects a path against injection;
an expression is not an attribute name, by construction. What replaces it is not trust, it is
**origin**: an expression is **always** a declaration of your own code, never a value from a
request. The caller only supplies a **public key already on the whitelist** — the whitelist stays
the only door — and everything coming from the wire enters through `Arango::BINDER`, never through
concatenation. It is the distinction
[`AltChain`](filter.md#-a-parameter-supplied-by-a-request-is-a-value) already draws between a signed
chain and a request one.

**2. 🚨 The permission gate must interrogate *every* path read — that is what `paths()` is for.** A
path-based aggregate has exactly one path to check; an expression reads several, which is the whole
point. Checking none of them, or only the first, would make a derived expression the **way around
`Field::REQUIRES`**: a field closed to the projection would come back out as a sum, in silence,
without a single essay turning red. The engine therefore hands them **all** to the gate, and **one
refusal withdraws the whole aggregate**, without a word — naming the protected field would tell the
client it exists.

⚠ **An empty `paths()` withdraws the aggregate.** An expression declaring no path declares that it
reads nothing. Read as "nothing to gate", it would be exactly the hole above; read as a refusal, a
mis-declaration costs the aggregate and **shows**. Declare what you read.

##### `compile()` must be pure

`compile()` runs **more than once per request**: the `COLLECT` spec is resolved once to decide
whether the query groups at all (see [the switch](#the-switch-follows-the-emitted-collect-not-the-requested-group)),
then again to build it — and the binds of that first pass are thrown away. An implementation
counting its calls, incrementing a counter or caching its first answer would emit a query that does
not say what it means.

##### Withdrawing

`compile()` may return `null`: the aggregate is withdrawn and **nothing else** — the dimension, the
count and the sort survive. It is the rule already in place for a path that is not aggregatable,
inherited rather than reinvented. The count then reverts from `LENGTH(1)` to `WITH COUNT INTO`,
which is the same count by another clause.

> **Backward compatibility.** A string entry compiles today's AQL **byte for byte**, pinned by an
> essay. The `OPEN`/`DROP`/`STRICT` policy does not move: it answers for the whitelist, and an
> expression **is** on it — a declared key resolves whatever the policy code says.

## Grouping through a relation

**The situation.** "How many articles per author" — where the author is not a
field of the article, but a document at the end of an edge. Declare the relation
as a dimension, and the group label is read from the linked document:

```php
AQL::FIELDS =>
[
    'author' => [ Field::FILTER => Filter::EDGE ] ,   // ⚠ singular relation
] ,

AQL::EDGES =>
[
    'author' => [ AQL::MODEL => $articlesAuthors , AQL::DIRECTION => Traversal::OUTBOUND ] ,
] ,

AQL::GROUPABLE =>
[
    'title' => 'title' ,
    'author' => [ AQL::EDGE => 'author' , Field::PATH => 'name' ] ,
] ,
AQL::AGGREGATABLE => [ 'amount' => 'amount' ] ,
```

```
?group={"by":"author","agg":{"total":"sum:amount"},"count":true}
```
```aql
FOR doc IN @@articles
  COLLECT author = FIRST( FOR author_v IN OUTBOUND doc articles_authors OPTIONS { … } RETURN author_v.name )
  AGGREGATE total = SUM( doc.amount ), count = LENGTH(1)
  RETURN { author, total, count }
```

**Why the dimension carries its own traversal**, where a
[relational sort](sort.md#sorting-through-a-relation) merely names one: a grouped
query never projects. `doc` is consumed by the `COLLECT`, so `returnFields()` is
not called and no relation is projected — there is no `LET` to reach for. The
dimension is therefore a sub-query written inline in the `COLLECT`.

> **This is the composition the [facet counts](facets.md#counting-linked-documents-facetedge--facetjoin)
> cannot give you.** They already answer "how many per linked value"; what they
> cannot do is sit next to a `SUM` in the same pass.

- **`AQL::EDGE` names the field**, whose traversal is declared in `AQL::EDGES` —
  the same declaration the list projects, read through the same doors (depth
  range, `AQL::WHERE` / `AQL::PRUNE`, `AQL::EDGE_WHERE`, traversal options).
- **`Field::PATH` names the field of the related document**, and may be nested.
- **Permission** follows the relation: an explicit `Field::REQUIRES` on the
  dimension wins over the one of the relation field. The lock of its definition
  (`AQL::REQUIRES`) and those of the related model always count. Grouping by a
  hidden field would return its distinct values in clear.

### Only a singular relation, and the reason is arithmetic

A **plural** relation is refused, because neither way of grouping on one is
sound. Measured over three articles worth 10, 20 and 30 — one of them linked to
two authors:

| Approach | Result |
|---|---|
| Keep the sub-query as an **array** | buckets `["Alice"]`, `["Alice","Zoe"]`, `["Zoe"]` — three buckets for two authors, grouping by the *combination* |
| **Unwind** the relation before the `COLLECT` | `Alice: 30`, `Zoe: 40` — a **sum of 70** where the truth is **60**, the two-author article counted twice |

The second is the dangerous one: it silently inflates **every other aggregate of
the same `COLLECT`**, not just the count. So a plural relation is refused rather
than guessed at.

> ⚠ The guard reads the **declaration**, not the data. A relation declared
> singular whose data holds several vertices is resolved by `FIRST()`, which
> picks one arbitrarily — the same contract a singular `Filter::EDGE` projection
> already has.

### What is refused, and how loudly

| Situation | Reaction |
|---|---|
| The relation is not declared in `AQL::EDGES` | **refused** (`500`) — no traversal to compile |
| It is plural, or not a relation at all | **refused** (`500`) — see above |
| No `Field::PATH` on the dimension | **refused** (`500`) — nothing labels the group |
| `?group=` names an undeclared key | **refused** (`400`) — the request is wrong, not the model |
| The permission refuses the dimension | **dropped**, silently — no grouping oracle |

## Permission (`REQUIRES`)

`?groupBy=` is **fail-closed**: without a declared `AQL::GROUPABLE`, **nothing is groupable**, and the request is refused. And a whitelisted dimension on a field **hidden from reading** (`Field::REQUIRES`) is still an **oracle**: `COLLECT` reveals its distinct values and their counts; an aggregate (`MAX/MIN/AVG/SUM`) leaks a **bound**.

The permission is **inherited** from the attribute read, whatever name `$fields` serves it under ([the field read, under all its names](../projection.md#what-a-lock-closes--the-field-read-under-all-its-names)); when refused, the **dimension or aggregate is dropped** (removes an output, loosens nothing).

```php
public array  $fields       = [ 'category' => true , 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
public ?array $groupable    = [ 'category' => 'category' , 'salary' => 'salary' ] ;
public ?array $aggregatable = [ 'salary' => 'salary' ] ;
```

| User **with** `hr:read` | User **without** `hr:read` |
|---|---|
| `?group[group_by]=salary` → `COLLECT salary = doc.salary` | dimension **dropped** |
| `?group[group_agg][m]=max:salary` → `MAX(doc.salary)` | aggregate **dropped** |

> **Migration (BC).** `groupable = null` no longer means "everything groupable" but **nothing**: declare `AQL::GROUPABLE` with the keys a client may group on (the ones of `SORT_DEFAULT` included). **Fail-open**: with no `REQUIRES` / authorizer, a whitelisted field groups normally. **Depth**: a deep path (`address.city`) is gated at the **exact sub-field**, not only the root; and a whole object (`address`) is refused when it holds a locked field. See [Field projection](../projection.md) and [Sorting](sort.md#sort-permission).

**A list shown in part.** When the projection shows only some elements of a list (`Field::WHERE`), a group or an aggregate reads those alone — see [What a request reads](conditional-fields.md#what-a-request-reads).

## See also

- [Helpers: `aqlCollect()` / `aqlCollectReturn()`](../aql/aql-operations.md#aggregation) — the low-level AQL building blocks.
- [HTTP facets `?facets=`](facets.md) — filter via relations/aggregates (returns the documents).
- [Search & filtering](search-and-filtering.md) — overview of the levers.
