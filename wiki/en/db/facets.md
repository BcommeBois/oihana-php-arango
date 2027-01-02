# HTTP facets `?facets=`

Alongside [`?filter=` filtering](filter.md), the framework exposes a **facets**
system on `GET` routes backed by a [`Documents`](../models.md) model. Where a
filter compares a **scalar field of the current document**, a facet answers
**relational or multi-valued** questions: "documents linked to this vertex",
"those whose array contains these values", "those having a joined document that
matches several fields"…

The client sends its intent as JSON in the `?facets=` URL parameter; the
framework turns it into AQL `FILTER` fragments with bind variables and runs it
against the target collection.

This page documents:

1. [Facets vs filters vs search](#facets-vs-filters-vs-search) — which one to use.
2. The [call in PHP](#in-php), then the [URL syntax](#url-syntax) `?facets=`.
3. The [model-side declaration](#model-side-declaration) (`Arango::FACETS` + `Facet::TYPE`).
4. The [facet type catalogue](#facet-type-catalogue), with concrete examples and generated AQL.
5. The [`op` operators](#op-operators), [negation](#negation) and [default behaviours](#default-behaviours).
6. [Security](#security-and-aql-injection) (injection guard).
7. [Facet counts `?facetCounts=`](#facet-counts-facetcounts) (breakdowns alongside the list).

> Every edge traversal also leaves out the deleted documents (`FILTER <vertex> != null`); the examples of this page omit it. See [An edge to a deleted document](../edges-joins-projection.md#an-edge-to-a-deleted-document).

## Facets vs filters vs search

The choice between the three, their differences and their shared foundation are explained in a single page: [Search & filtering](search-and-filtering.md#when-to-use-which).

## In PHP

**The situation.** The `users` collection holds three users:

| Name | `city` | `tags` |
|---|---|---|
| Alice | Lyon | `[ "sport" , "cooking" ]` |
| Bob | Lyon | `[ "sport" ]` |
| Zoé | Nantes | `[ "garden" ]` |

The `$users` model declares one facet for the city, and one for the tags:

```php
AQL::FACETS =>
[
    'city' => [ Facet::TYPE => Facet::FIELD , Facet::OP => FilterComparator::EQ ] ,
    'tags' => [ Facet::TYPE => Facet::IN ] ,
] ,
```

The user ticks "cooking" and "garden". In the URL:

```
?facets={"tags":"cooking,garden"}
```

In your code:

```php
use oihana\arango\enums\Arango ;

$users->list( [ Arango::FACETS => [ 'tags' => [ 'cooking' , 'garden' ] ] ] ) ; // Alice and Zoé
```

Both produce the same filter:

```aql
FILTER (@tags_0 IN doc.tags || @tags_1 IN doc.tags)
```

Each facet is given by its name:

| `Arango::FACETS =>` | What I get |
|---|---|
| `[ 'city' => 'Lyon' ]` | Alice and Bob |
| `[ 'city' => [ 'Lyon' , 'Nantes' ] ]` | all three: Lyon **or** Nantes |
| `[ 'city' => '-Lyon' ]` | Zoé: everyone but Lyon |
| `[ 'city' => 'Lyon' , 'tags' => 'cooking' ]` | Alice: both facets are required |
| `[ 'tags' => [ 'op' => 'all.in' , 'val' => [ 'sport' , 'cooking' ] ] ]` | Alice: **both** tags are there |

- **Prefer a list to a string with commas.** Both are accepted, but a string is cut at every comma. A city that contains one, such as `'Saint-Denis, Réunion'`, can therefore only be given in a list.
- **Give an array, not a JSON string.** A string, an object, a number or a boolean throws a `RequestValidationException`, with the code `400`. This holds for `list()`, `stream()`, `count()`, `last()`, `bounds()` and `facetCounts()`.
- **`null` and an empty array choose nothing.** Every document is returned, without an error.
- **A date is given as a string or as a `DateTime` object**, as in a filter: see [A date in PHP](filter.md#a-date-in-php).
- **An undeclared facet is refused**, as in the URL: a `RequestValidationException`, with the code `400`.

To count the documents of each value, see [`facetCounts()`](../models/reading.md#facetcounts--count-by-value). Your code calls the model without going through the controller: see [what is then up to it](search-and-filtering.md#calling-the-model-from-your-code).

## URL syntax

The `?facets=` parameter is a **JSON object** whose every key is the **name of a
facet declared** on the model, and the value the filtering intent:

```
?facets={"withStatus":"draft","keywords":"cuisine,jardin"}
```

- The JSON must be URL-encoded (most HTTP clients do it).
- A facet that cannot be read answers **`400`**, with a message that names it — see
  [A facet that cannot be read](#a-facet-that-cannot-be-read).

### A facet that cannot be read

A facet narrows a list. Left out in silence, it answers **more** documents than the
request asked for, and nothing tells the caller. So it is refused:

| The request | The answer |
|---|---|
| a key the model does not declare | `400` |
| a sub-field a complex facet does not declare | `400` |
| an unknown operator, or an unknown aggregator | `400` |
| an object without a value: `{"op":"eq"}` | `400` |
| a value of the wrong shape: a text where a complex facet expects an object, a list where an aggregate expects a number | `400` |

```
?facets={"withStatos":"draft"}
→ 400  The facet "withStatos" is not declared.
```

What chooses **nothing** is not an error — a form sends it when no box is ticked — and does
not filter: `null`, `""`, `[]`, `{}`, a `between` without any bound. An empty `op` keeps the
declared one.

A mistake in the **declaration** (unknown operator, aggregator, direction or `alt` function) is not
the fault of the caller: it raises its exception, and answers `500`.

In PHP:

```php
$facets = [ 'withStatus' => 'draft' , 'keywords' => 'cuisine,jardin' ] ;
$url    = '/articles?facets=' . urlencode( json_encode( $facets ) ) ;
```

## Model-side declaration

Every exposable facet is declared under the **`Arango::FACETS`** key (= `'facets'`)
at model construction. Each entry carries at least a **`Facet::TYPE`**:

```php
use oihana\arango\enums\Arango ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterComparator ;

$articles = new Documents( $container ,
[
    Arango::FACETS =>
    [
        'withStatus' => [ Facet::TYPE => Facet::FIELD ] ,
        'keywords'   => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'keywords' ] ,
        'location'   => [ Facet::TYPE => Facet::EDGE , AQL::EDGE => 'orgs_places' ] ,
        'author'     => [ Facet::TYPE => Facet::JOIN , AQL::COLLECTION => 'authors' , Facet::PROPERTY => 'authorId' , AQL::FIELDS => 'name' ] ,
    ]
]) ;
```

> The URL key (`"withStatus"`) and the targeted **document property** may differ:
> see `Facet::PROPERTY` below.

Common configuration keys:

| Key | Role | Default |
|---|---|---|
| `Facet::TYPE` | The facet type (required). | — |
| `Facet::PROPERTY` | The targeted document property (alias of the URL key). | the facet key |
| `Facet::EXPRESSION` | The function that writes the value of a [computed facet](#facetexpression--a-computed-value), in place of `Facet::PROPERTY` (`FIELD` only). | — |
| `Facet::OP` | The comparison operator (type-dependent). | `eq` (except `IN` → `any.in`, `FIELD` → `match`) |
| `AQL::FIELDS` | The searched field(s) (EDGE/JOIN), the sub-fields a request may read (`*_COMPLEX`), the fields it may aggregate (`*_AGGREGATE`) — CSV or list. | `_key` (EDGE/JOIN) ; none otherwise |
| `AQL::MODEL` | The target model, whose `Field::REQUIRES` protect the fields read on the related document: those of an `EDGE` / `JOIN` facet and of its count, the sub-fields (EDGE_COMPLEX / JOIN_COMPLEX) and the aggregated field. | — |
| `AQL::EDGE` | The edge collection (EDGE / EDGE_COMPLEX / EDGE_AGGREGATE). | — |
| `AQL::DIRECTION` | Which way the edges are followed (`INBOUND` / `OUTBOUND` / `ANY`). | `INBOUND` |
| `AQL::COLLECTION` | The joined collection (JOIN / JOIN_COMPLEX). | — |
| `AQL::KEY` | The field on the joined collection. | `_key` |
| `AQL::ARRAY` | Join on an **array** of keys (`IN`). | `false` |

## Facet type catalogue

The examples below use concrete collections (those of the `FacetIntegrationTest` harness).

### `Facet::FIELD` — scalar field comparison

Filters on a simple document property (status, id, price…). CSV values are `OR`-ed,
a leading `-` excludes a value. **Default operator: `match` (`=~`, regex)** — for exact
equality, set `op: eq`.

```php
'withStatus' => [ Facet::TYPE => Facet::FIELD ] ,
'price'      => [ Facet::TYPE => Facet::FIELD , Facet::OP => FilterComparator::GE ] ,
```
```
?facets={"withStatus":"draft"}                    // (doc.withStatus =~ @0)            ⚠ regex: "draft" also matches "predraft"
?facets={"withStatus":"draft,review"}             // (doc.withStatus =~ @0 || doc.withStatus =~ @1)
?facets={"withStatus":"-draft"}                    // (doc.withStatus !~ @0)
?facets={"withStatus":"new,open,-draft"}           // ((doc.withStatus =~ @0 || doc.withStatus =~ @1) && doc.withStatus !~ @2)
?facets={"withStatus":{"op":"eq","val":"draft"}}   // (doc.withStatus == @0)            exact
?facets={"price":{"op":"ge","val":100}}            // (doc.price >= @0)                 numeric (type preserved)
?facets={"name":{"op":"like","val":"jo%"}}         // (doc.name LIKE @0)
?facets={"withStatus":{"op":"in","val":"new,open"}} // (doc.withStatus IN [@0,@1])
```
Operators: `eq`, `ne`, `gt`, `ge`, `lt`, `le`, `like`, `nlike`, `match` (default), `nmatch`, [`in`, `nin`, `between`](#op-operators).

### `Facet::EXPRESSION` — a computed value

A `FIELD` facet may bear on a value no document stores: the state of a book, drawn from its publication date and its shelf. A function of the declaration writes it in AQL, and that same expression both **counts** and **filters**:

```php
use oihana\arango\enums\Field ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterComparator ;

use function oihana\arango\db\binds\aqlBind ;

'state' =>
[
    Facet::TYPE       => Facet::FIELD ,
    Facet::OP         => FilterComparator::EQ ,
    Field::REQUIRES   => 'books:state' ,
    Facet::EXPRESSION => fn( array &$binds , string $docRef ) :string =>
        $docRef . '.published == null ? "draft" : ( ' . $docRef . '.shelf IN ' . aqlBind( $publicShelves , $binds , 'publicShelves' ) . ' ? "open" : "held" )' ,
] ,
```
```
?facetCounts=state             // COLLECT value = (doc.published == null ? "draft" : …) WITH COUNT INTO count
?facets={"state":"open"}       // ((doc.published == null ? "draft" : …) == @state_0)
```

The function receives the bind variables **by reference** (the `&` is required) and the document reference. It may also be given by its name, as for a filter.

- **It is only called when the facet is written**, asked for in `?facetCounts=` or `?facets=`. So it may bind values: ArangoDB refuses a bound value nothing reads. It is called once per use.
- **The variables are shared by the whole query.** Two facets, or a filter and a facet, may bind the **same** value under the same name with `aqlBind()`; another value under a name already taken is an error.
- **The rest does not change**: the operators, `Facet::ALT`, `Facet::LIMIT` and `?facetCountsLimit=`, and counts computed over the same documents as the list, View search and `?metaOnly=` included.
- **The default operator is still `match`** (a regular expression): for states, set `Facet::OP => FilterComparator::EQ`.

> 🔒 **A computed facet is locked by hand.** The library cannot know which fields the expression reads: it inherits none of their locks. If one of them is reserved, the declaration has to carry `Field::REQUIRES`. Only the lock of a field that bears **the name of the facet** is inherited. See [Permission](#permission-requires).

What the function writes goes into the query as it is: a value that comes from outside is bound, never pasted into the text.

A declaration that cannot be read is the fault of the **model**, not of the client: `ValidationException`, `500`. That is a `Facet::EXPRESSION` that is not a function or gives no text, one set beside a `Facet::PROPERTY`, or one on a type other than `FIELD`.

### `Facet::IN` — array membership *(aliases `LIST`, `LIST_FIELD`, `LIST_FIELD_SORTED`)*

Filters on an **array** document property. **Default operator: `any.in`** (the
document has **at least one** of the values). Accepts a CSV, a list, or an
`{op, val}` object.

```php
'keywords' => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'keywords' ] ,
```
```
?facets={"keywords":"cuisine,jardin"}                        // (@0 IN doc.keywords || @1 IN doc.keywords)   (cuisine OR jardin)
?facets={"keywords":["cuisine","jardin"]}                    // array form, same result
?facets={"keywords":{"op":"all.in","val":"cuisine,jardin"}}  // ALL IN  : has BOTH
?facets={"keywords":{"op":"none.in","val":["cuisine"]}}      // NONE IN : has NEITHER
```
Operators (from `FilterArrayComparator`): `any.in` (default), `all.in`, `none.in`, `any.nin`, …

`any.in` reads an index declared on `keywords[*]`, up to 100 values and without `alt` — see
[A simple list](filter.md#a-simple-list--the-same-spelling). The other operators read every document.

> `LIST` and `LIST_FIELD` are **historical aliases** of `IN` (operator `any.in`).
> `LIST_FIELD_SORTED` keeps the same documents, and orders them too.

#### Order by the values asked for — `LIST_FIELD_SORTED`

**The situation.** With the users of the [beginning of the page](#in-php), we look for those who like the garden or sport, the gardeners first. The model is sorted by name:

```php
AQL::FACETS       => [ 'tags' => [ Facet::TYPE => Facet::LIST_FIELD_SORTED ] ] ,
AQL::SORTABLE     => [ 'name' ] ,
AQL::SORT_DEFAULT => 'name' ,
```
```
?facets={"tags":"garden,sport"}   // Zoé, then Alice and Bob
```

Zoé has the first value asked for, and comes first. Alice and Bob both have the second one: the default sort decides between them.

```aql
FILTER (@tags_0 IN doc.tags || @tags_1 IN doc.tags)
SORT MIN((doc.tags)[* FILTER POSITION([@tags_0,@tags_1],CURRENT) RETURN POSITION([@tags_0,@tags_1],CURRENT,true)]) ASC, doc.name ASC
```

- **A document that has several of the values counts for the first one asked for.** With `"cooking,sport"`, Alice has both: she is placed with "cooking".
- **A `?sort=` asked for by the client wins**: the order of the values is then not added. A View search ranked by relevance and a usable `?near=` win too.
- **Only `any.in` orders, from two different values on.** With `all.in`, `none.in` or a single value, the facet restricts the list without ordering it.
- **Two facets of this type follow each other** in the order they are written: the second one decides between the equal documents of the first.
- ⚠ **This sort reads no index**: it is computed for each document found.

### `Facet::EDGE` — existence of a linked vertex *(simple)*

"Keep documents linked (or not linked) to a vertex through an edge traversal".
Matches one or more vertex fields (`AQL::FIELDS`, OR), configurable operator. The
traversal follows `AQL::DIRECTION` — `INBOUND` by default, see
[Traversal direction](#traversal-direction-aqldirection).

```php
'location' => [ Facet::TYPE => Facet::EDGE , AQL::EDGE => 'orgs_places' ] ,
```
```
?facets={"location":1234}            // LENGTH(FOR doc_location IN INBOUND doc orgs_places FILTER doc_location._key == @0 RETURN doc_location._key) > 0
?facets={"location":"1234,5678"}     // … == @0 || … == @1 …                            (linked to 1234 OR 5678)
?facets={"location":"-1234"}         // LENGTH(…) == 0                                  (NOT linked to 1234)
?facets={"location":"1234,-5678"}    // (LENGTH(…>0) && LENGTH(…==0))                   (linked to 1234 AND not to 5678)
?facets={"location":{"op":"in","val":[1234,5678]}}   // … doc_location._key IN [@0,@1] … > 0    (linked to one of them)
?facets={"location":{"op":"nin","val":[1234,5678]}}  // … doc_location._key IN [@0,@1] … == 0   (linked to none of them)
```
**The type of the value counts**, as in a `FIELD` facet: a number of the JSON is compared to a number, a boolean to a
boolean. The attributes ArangoDB writes itself (`_key`, `_id`, `_rev`, `_from`, `_to`) are always texts: a number sent
for one of them is read there as a text, and `-1234` excludes it.
```
?facets={"area":{"op":"le","val":100}}   // AQL::FIELDS => 'area' : … doc_area.area <= 100   the areas of 100 at most
?facets={"area":{"op":"le","val":"100"}} // … doc_area.area <= "100"   every area: ArangoDB ranks the numbers before the texts
```
A field that keeps digits in a text (a zip code) is asked for between quotes: `{"zip":"97400"}`.

**Multi-field search (the former `THESAURUS`)** — search a term across several
vertex fields with `like`:
```php
'subjects' => [ Facet::TYPE => Facet::EDGE , AQL::EDGE => 'has_subject' ,
                AQL::FIELDS => '_key,name,alternateName' , Facet::OP => 'like' ] ,
```
```
?facets={"subjects":"art"}  // LENGTH(FOR doc_subjects IN INBOUND doc has_subject
                            //   FILTER (doc_subjects._key LIKE @0 || doc_subjects.name LIKE @0 || doc_subjects.alternateName LIKE @0)
                            //   RETURN doc_subjects._key) > 0
```
> The same declaration can be **counted**: `?facetCounts=` buckets the linked
> vertices, see [Counting linked documents](#counting-linked-documents-facetedge--facetjoin).

### `Facet::EDGE_COMPLEX` — linked vertex matching several fields *(complex)*

Like `EDGE`, but the value is an **object** `{field: condition}` and **all**
fields must match **the same vertex** (AND). Each field accepts a value, a list
(OR) and `-` negation (inline `!=`). A request only reads the
[sub-fields the facet declares](#the-sub-fields-a-request-may-read-aqlfields).

```php
'numbers' => [ Facet::TYPE => Facet::EDGE_COMPLEX , AQL::EDGE => 'livestocks_has_numbers' ,
               AQL::FIELDS => [ 'value' , 'kind' ] ] ,
```
```
?facets={"numbers":{"value":"459"}}                  // LENGTH(FOR doc_numbers IN INBOUND doc livestocks_has_numbers FILTER doc_numbers.value == @… RETURN doc_numbers._key) > 0
?facets={"numbers":{"value":"459","kind":"ear"}}     // … value == @ && kind == @ …      (same vertex)
?facets={"numbers":{"value":["459","460"]}}          // … (value == @0 || value == @1) …
?facets={"numbers":{"value":"-459","kind":"ear"}}    // … value != @ && kind == @ …      (negation inline on the same vertex)
```

#### The sub-fields a request may read (`AQL::FIELDS`)

The names of the sub-fields come from the **URL**. Left free, a facet would tell whether any field of the
linked document holds a given value, a field no answer ever serves included. The three `*_COMPLEX` facets are
therefore **closed**: they read the sub-fields of `AQL::FIELDS` (a CSV text or a list, a path such as
`breeding.alternateName` included), and answer `400` to any other. Without `AQL::FIELDS`, they read none.

A declared sub-field also follows the `Field::REQUIRES` of the model that describes it:

- `EDGE_COMPLEX` / `JOIN_COMPLEX`: the target model, when the facet names it (`AQL::MODEL`);
- `ARRAY_COMPLEX`: the model of the facet itself, through the `Field::FIELDS` of the list.

For a caller without the grant, the condition is `false`: the facet finds nothing, and the value never
reaches the query.

### `Facet::JOIN` — existence of a key-joined document *(simple)*

The **key-join** counterpart of `EDGE` (no edge: a join by attribute). "Keep
documents having at least one joined document whose field matches the value".
The join is `doc_join.<KEY> == doc.<PROPERTY>`.

```php
'author' => [ Facet::TYPE => Facet::JOIN , AQL::COLLECTION => 'authors' ,
              Facet::PROPERTY => 'authorId' , AQL::KEY => '_key' , AQL::FIELDS => 'name' ] ,
```
```
?facets={"author":"alice"}        // LENGTH(FOR doc_author IN authors FILTER doc_author._key == doc.authorId && doc_author.name == @0 RETURN 1) > 0
?facets={"author":"alice,bob"}    // … && (doc_author.name == @0 || doc_author.name == @1) …
?facets={"author":"-spammer"}     // … == 0                                              (excludes posts linked to "spammer")
?facets={"author":{"op":"like","val":"al"}}  // … doc_author.name LIKE @0 …
?facets={"author":{"op":"nin","val":"alice,bob"}}  // … doc_author.name IN [@0,@1] … == 0
```
- The type of the value counts, as for [`EDGE`](#facetedge--existence-of-a-linked-vertex-simple).
- `AQL::KEY`: the field on the joined collection (default `_key`). `Facet::PROPERTY`:
  the field on the main document (default the facet key).
- `AQL::ARRAY => true`: the join becomes `doc_join.<KEY> IN doc.<PROPERTY>` (the main
  document holds an **array** of keys).

> The same declaration can be **counted**: `?facetCounts=` buckets the joined
> documents, see [Counting linked documents](#counting-linked-documents-facetedge--facetjoin).

### `Facet::JOIN_COMPLEX` — joined document matching several fields *(complex)*

The key-join counterpart of `EDGE_COMPLEX`. **Object** value `{field: condition}`,
fields **AND-ed** on the same joined document. A request only reads the
[sub-fields the facet declares](#the-sub-fields-a-request-may-read-aqlfields).

```php
'comments' => [ Facet::TYPE => Facet::JOIN_COMPLEX , AQL::COLLECTION => 'comments' ,
                AQL::KEY => 'postId' , Facet::PROPERTY => '_key' , AQL::FIELDS => [ 'status' , 'score' ] ] ,
```
```
?facets={"comments":{"status":"approved"}}              // LENGTH(FOR doc_comments IN comments FILTER doc_comments.postId == doc._key && doc_comments.status == @… RETURN 1) > 0
?facets={"comments":{"status":"approved","score":"5"}}  // … status == @ && score == @ …
?facets={"comments":{"status":["a","b"]}}               // … (status == @0 || status == @1) …
?facets={"comments":{"status":"-spam"}}                 // … status != @ …                 (negation inline)
```
Topologies covered by `AQL::KEY` / `Facet::PROPERTY` / `AQL::ARRAY`: one-to-one
(the document holds the key), reverse one-to-many (joined docs reference the
document), one-to-many by array.

### `Facet::EDGE_AGGREGATE` / `Facet::JOIN_AGGREGATE` — aggregate over linked documents

Instead of testing for the mere **existence** of a linked document (`EDGE`/`JOIN` ⇒ `LENGTH(…) > 0`), these facets **aggregate a numeric field** over **all** linked documents and compare the result to a threshold:

```
AGG(FOR doc_x IN <source> [FILTER <join>] RETURN doc_x.<field>) <op> @threshold
```

- `EDGE_AGGREGATE` reaches linked vertices through an **`INBOUND doc <edge>`** traversal (no FILTER);
- `JOIN_AGGREGATE` iterates a collection with **`FILTER doc_x.<KEY> == doc.<PROPERTY>`** (or `IN` when `AQL::ARRAY`).

The request value is the object **`{agg, field, op, val}`**; every key is optional on the URL and falls back to the definition:

| Key | Role | Default |
|---|---|---|
| `agg` | the aggregator: `avg`, `sum`, `min`, `max`, `count` | `Facet::AGG`, else `count` |
| `field` | the aggregated numeric field of the linked document (ignored by `count`) — **must belong to the `AQL::FIELDS` whitelist** (see *Permission on the aggregated field*) | `AQL::FIELDS` (first entry) |
| `op` | the threshold comparator (`ge`, `gt`, `le`, `lt`, `eq`, `ne`) | `Facet::OP`, else `ge` |
| `val` | the threshold (numeric) — **required** in an object (otherwise `400`) | — |

A **scalar** value is read as the threshold directly (`?facets={"comments":5}` ⇒ defaults `count`/`ge`).

#### Example 1 — `JOIN_AGGREGATE` (key-join)

**Articles** and their **comments**; a comment points to its article through `articleId`. We want *"articles whose average comment score is ≥ 4"*.

```php
'comments' => [
    Facet::TYPE     => Facet::JOIN_AGGREGATE ,
    AQL::COLLECTION => 'comments' ,  // joined collection
    AQL::KEY        => 'articleId' , // joined side  (default _key)
    Facet::PROPERTY => '_key' ,      // main side    (default the facet key)
    Facet::AGG      => 'avg' ,       // default aggregator
    AQL::FIELDS     => 'score' ,     // default aggregated field
    Facet::OP       => 'ge' ,        // default comparator
] ,
```
```
?facets={"comments":{"agg":"avg","field":"score","op":"ge","val":4}}
// (LENGTH(FOR doc_comments IN comments FILTER doc_comments.articleId == doc._key RETURN 1) > 0
//  && AVERAGE(FOR doc_comments IN comments FILTER doc_comments.articleId == doc._key RETURN doc_comments.score) >= @comments_0)

?facets={"comments":{"val":4}}                       // same (config defaults: avg / score / ge)
?facets={"comments":{"agg":"count","val":3}}         // at least 3 comments
?facets={"comments":{"agg":"sum","field":"score","val":10}}    // sum of scores >= 10
?facets={"comments":{"agg":"min","field":"score","val":3}}     // worst score >= 3
?facets={"comments":{"agg":"count","op":"lt","val":2}}         // lightly commented (fewer than 2, but at least 1)
```
`AQL::ARRAY => true` switches the join to `doc_x.<KEY> IN doc.<PROPERTY>` (the main document holds an array of keys).

#### Example 2 — `EDGE_AGGREGATE` (edge graph)

**Organisations** and their yearly **balance sheets** linked by a `balance_edges` edge (the sheet points to the org). We want *"organisations whose average linked balance-sheet revenue is ≥ 1,000,000"*.

```php
'balanceSheets' => [
    Facet::TYPE => Facet::EDGE_AGGREGATE ,
    AQL::EDGE   => 'balance_edges' , // edge collection (INBOUND doc)
    Facet::AGG  => 'avg' ,
    AQL::FIELDS => 'revenue' ,
    Facet::OP   => 'ge' ,
] ,
```
```
?facets={"balanceSheets":{"agg":"avg","field":"revenue","op":"ge","val":1000000}}
// (LENGTH(FOR doc_balanceSheets IN INBOUND doc balance_edges RETURN 1) > 0
//  && AVERAGE(FOR doc_balanceSheets IN INBOUND doc balance_edges RETURN doc_balanceSheets.revenue) >= @balanceSheets_0)

?facets={"balanceSheets":{"agg":"sum","field":"revenue","val":5000000}}  // cumulative revenue >= 5M
?facets={"balanceSheets":{"agg":"count","op":"ge","val":3}}              // at least 3 balance sheets
?facets={"balanceSheets":{"agg":"max","field":"revenue","val":2000000}} // best year >= 2M
```

> **`count` generalizes the existential.** `{"agg":"count","op":"gt","val":0}` reproduces exactly the `LENGTH(…) > 0` of the `EDGE`/`JOIN` facets.

> ⚠️ **Empty linked sets.** An aggregate facet only ever matches documents that have **at least one** linked document (hence the `LENGTH(…) > 0 && …` guard in the AQL). This is deliberate: in AQL `AVERAGE([])`/`MIN([])`/`MAX([])` yield `null` (and `SUM([])`/`COUNT([])` yield `0`), and since `null` sorts **below** every number, a `lt`/`le` threshold would otherwise spuriously match documents with **no** linked document at all.
>
> Example: with three orgs `o1` (sheets 1.2M / 0.9M), `o2` (sheet 0.2M) and `o3` (no sheet), the query `?facets={"balanceSheets":{"agg":"min","field":"revenue","op":"lt","val":500000}}` returns **only `o2`** — `o3` is excluded by the guard, whereas without it `MIN([]) = null < 500000` would have surfaced it.
>
> **Linked documents without a value** count the same way: with `avg`, `min` and `max`, a `lt`/`le` threshold leaves out a document none of whose linked ones holds the field, since the aggregate is `null`. The AQL then asks for it directly (`AGG(…) > null && AGG(…) < @threshold`). `sum` is `0` in that case, and is compared as such.

> **No `-` negation and no `alt`** on aggregate facets: the `op` already carries the direction (`ne`/`lt`/…), and both the field and the threshold are numeric. A URL-provided `field` is validated (`assertAttributeName`) **and must belong to the `AQL::FIELDS` whitelist** (see below); an unknown `agg` is refused (`400`).

#### Permission on the aggregated field (`AQL::FIELDS` whitelist + `AQL::MODEL`)

The aggregated field can come from the **URL** (`{"field":"…"}`). Left free, it would be an **oracle**: `{"agg":"max","field":"salary",…}` plus a dichotomy on `val` reconstructs a **bound** of an otherwise hidden field. Two layers close it.

**Layer 1 — whitelist, fail-closed.** The URL may only pick a field **declared** in `AQL::FIELDS`: a **string** is the single allowed field, a **list** is the allowed set (its first entry being the default). A field outside the set — or any field when **nothing** is declared — **neutralises the facet** (`false`).

The setup. A facet that declares a single field, and a request asking for another:

```php
'balanceSheets' => [ Facet::TYPE => Facet::EDGE_AGGREGATE , AQL::EDGE => 'balance_edges' , AQL::FIELDS => 'revenue' ] ,
```
```
?facets={"balanceSheets":{"agg":"max","field":"revenue","val":X}}   // ✅ in the list → aggregates revenue
?facets={"balanceSheets":{"agg":"max","field":"salary","val":X}}    // ❌ outside → facet neutralised (false)
```
To allow several fields: `AQL::FIELDS => [ 'revenue' , 'ebitda' ]`.

**Layer 2 — read permission of the target field (opt-in `AQL::MODEL`).** When the facet declares its **target model**, the aggregated field inherits that model's `Field::REQUIRES`, **per request**:

```php
'balanceSheets' => [
    Facet::TYPE => Facet::EDGE_AGGREGATE , AQL::EDGE => 'balance_edges' ,
    AQL::FIELDS => [ 'revenue' , 'ebitda' ] , AQL::MODEL => Models::BALANCE ,
] ,
```

If `revenue` carries `Field::REQUIRES => 'finance:read'` in the `BALANCE` model, the facet is **neutralised** for a user without that grant (and aggregates normally for an authorized one). Without `AQL::MODEL`, this layer is **skipped** — only the whitelist applies.

> ⚠️ **Migration.** An aggregate facet that let the URL choose the `field` **without** declaring `AQL::FIELDS` must now declare it (the same *fail-closed* switch as `?sort=` / `?groupBy=`). A facet already declaring `AQL::FIELDS` and querying that same field is unchanged.

### `Facet::ARRAY_COMPLEX` — embedded array of objects *(complex)*

"Keep documents whose **embedded array** property holds at least one element
matching the conditions". **Object** value `{sub-field: condition}`. A request only
reads the [sub-fields the facet declares](#the-sub-fields-a-request-may-read-aqlfields).
A document without the list is left out.

```php
'workshops' => [ Facet::TYPE => Facet::ARRAY_COMPLEX , AQL::FIELDS => 'breeding.alternateName' ] ,
```
```
?facets={"workshops":{"breeding.alternateName":"pig"}}            // LENGTH(FOR doc_workshops IN (IS_ARRAY(doc.workshops) ? doc.workshops : []) FILTER doc_workshops.breeding.alternateName == @… RETURN 1) > 0
?facets={"workshops":{"breeding.alternateName":["pig","cattle"]}} // … == @0 || == @1 …    (an element pig OR cattle)
?facets={"workshops":{"breeding.alternateName":["-pig","cattle"]}}// … == @1 && != @0 …    (an element cattle AND not pig)
```

## `op` operators

Facets **reuse the filter vocabulary** — no bespoke codes:

- Scalar ([`FilterComparator`](filter.md#operators)): `eq`, `ne`, `gt`, `ge`, `lt`, `le`, `like`, `nlike`, `match`, `nmatch`.
- Array ([`FilterArrayComparator`](filter.md)): `any.in`, `all.in`, `none.in`, `any.nin`, `all.nin`, `none.nin`, …

`op` is set either in config (`Facet::OP`) or per request inside an
`{ "op": "…", "val": … }` object. An unknown `op` is **refused**: `400` in a request, a
`ValidationException` in the declaration.

**A maximum leaves out the documents without a value**, as [in a filter](filter.md#a-missing-value-is-under-no-maximum): `lt`, `le` and a `between` without `min` on `FIELD`, `EDGE` and `JOIN`. The array operators write the value **on the left** (`[@v] ANY >= doc.x`): `any.gt`, `any.ge`, `all.gt` and `all.ge` are the ones that give the property a maximum, and that leave out the documents without it.

The `FIELD` facet also accepts the **`between`** operator (inclusive range), with
`min`/`max` keys instead of `val`; an omitted bound drops its side (one-sided), and
without any bound the facet does not filter:

```
?facets={"price":{"op":"between","min":100,"max":200}}
// (doc.price >= @price_min && doc.price <= @price_max)
```

Two operators compare the property to **the whole list** of the values, on `FIELD`, `EDGE` and `JOIN`: `in` keeps the documents that hold one of them, `nin` those that hold none.

**The situation.** The user ticks two cities, "Lyon" and "Nantes", to see the users of these cities, or all the others.

```
?facets={"city":{"op":"in","val":["Lyon","Nantes"]}}
// (doc.city IN [@city_0,@city_1])

?facets={"city":{"op":"nin","val":["Lyon","Nantes"]}}
// (doc.city NOT IN [@city_0,@city_1])
```

- **`in` returns the same documents as `eq`** with the same list: `eq` compares the values one by one, `in` all together.
- **A document without a city is kept by `nin`**: it holds none of the excluded values.
- **An empty list does not filter**, as with the other operators of a facet. In a [filter](filter.md#operators), `in` with an empty list keeps no document.

**The situation.** Each user is linked to the places where they work: Alice to Lyon and to Nantes, Bob to Nantes. Zoé has no place yet. The `place` facet, of type `EDGE`, compares the name of the place:

| `?facets=` | What I get |
|---|---|
| `{"place":{"op":"in","val":["Lyon","Nantes"]}}` | Alice and Bob: linked to **one** of the places |
| `{"place":{"op":"nin","val":["Lyon"]}}` | Bob and Zoé: linked to **none** of the places |

- **Alice is left out by `nin`**, even with a link to Nantes as well: a single link to an excluded value is enough. It is the same rule as `"-Lyon"`.
- **Zoé is kept by `nin`**: without any place, no link leads to an excluded value.

## `alt` transformations

The engine is the one of the filters, and so are its rules: [a parameter supplied by a request is a value](filter.md#-a-parameter-supplied-by-a-request-is-a-value), and [an unknown name is refused](filter.md#a-name-the-catalog-does-not-carry-is-refused).

Like [filters](filter.md#alt-transformations), a facet can wrap the comparison with AQL functions (`lower`, `trim`, `abs`, `dateDay`…). `alt` acts on the **compared field** (left) and/or the **value** (right):

- `alt:"lower"` / `alt:["trim","lower"]` → **field only** (`LOWER(doc.x) == @v`).
- `alt:{ "key":<chain>, "val":<chain> }` → one chain per side.
- `alt:{ "key":<chain>, "val":true }` → `val:true` = **mirror** (same chain on both sides), for a symmetric comparison (e.g. case-insensitive equality).

### Two places, the URL wins

`alt` is declared **either in the model definition** (`Facet::ALT`, a default for every request), **or in the URL request** (`{op,val,alt}`, per request). When both are present, **the URL wins** — exactly like `op`.

**① Frozen in the definition** — the email is case-insensitive for everyone; the client sends a raw value:
```php
Arango::FACETS => [
    Prop::EMAIL => [
        Facet::TYPE => Facet::FIELD ,
        Facet::OP   => FilterComparator::EQ ,
        Facet::ALT  => [ 'key' => 'lower' , 'val' => true ] , // default applied to every request
    ] ,
]
```
```
?facets={"email":"JEAN@X.COM"}
// (LOWER(doc.email) == LOWER(@0))
```

**② Provided by the URL** — no `alt` in the definition, the client decides:
```
?facets={"email":{"op":"eq","val":"JEAN@X.COM","alt":{"key":"lower","val":true}}}
// (LOWER(doc.email) == LOWER(@0))
```

**③ The URL overrides the definition** — definition `upper`, request `lower` ⇒ it is `lower`:
```
?facets={"email":{"val":"jean@x.com","alt":{"key":"lower","val":true}}}
// (LOWER(doc.email) == LOWER(@0))
```

### On linked facets (EDGE / JOIN)

`alt` wraps the **linked-document field** and the value, inside the `LENGTH(…)`:
```php
Prop::LOCATION => [
    Facet::TYPE => Facet::EDGE , AQL::EDGE => 'orgs_places' ,
    AQL::FIELDS => 'name' , Facet::ALT => [ 'key' => 'lower' , 'val' => true ] ,
]
```
```
?facets={"location":"paris"}
// LENGTH(FOR v IN INBOUND doc orgs_places FILTER LOWER(v.name) == LOWER(@0) RETURN …) > 0
```

> ⚠️ **Extractors vs normalizers** — same rule as filters: for an **extractor** (`dateYear`, `count`…) the supplied value is *already* the target, keep the string form `alt:"dateYear"` (field only); for a **symmetric normalizer** (`lower`, `abs`…), use the object form or `val:true`.

### On complex facets (`EDGE_COMPLEX` / `JOIN_COMPLEX` / `ARRAY_COMPLEX`)

For complex facets, `alt` is declared **in the definition only** (`Facet::ALT`) and applies **globally to every sub-field** of the `{sub-field : condition}` object:

```php
Prop::NUMBERS => [
    Facet::TYPE => Facet::EDGE_COMPLEX , AQL::EDGE => 'has_numbers' , AQL::FIELDS => 'value,kind' ,
    Facet::ALT  => [ 'key' => 'lower' , 'val' => true ] , // applies to EVERY sub-field
]
```
```
?facets={"numbers":{"value":"459","kind":"EAR"}}
// LENGTH(FOR v IN … FILTER LOWER(v.value) == LOWER(@0) && LOWER(v.kind) == LOWER(@1) RETURN …) > 0
```
The structural join key (`doc_x.<KEY> == doc.<PROPERTY>` of a `JOIN_COMPLEX`) is **never** wrapped — only the sub-field conditions are.

> **Limitation (deliberate, Option A).** On complex facets `alt` is **global**: you cannot (yet) target a single sub-field, nor provide it per request from the URL. This covers the main use case ("this linked facet is case-insensitive"). **Per-sub-field** granularity (a `{sub-field:{val,alt}}` form in the URL) is technically possible but **not planned at this stage** — it can be added later if a concrete need arises.

### On the `Facet::IN` facet (array membership)

`Facet::IN` (and its `LIST` / `LIST_FIELD` / `LIST_FIELD_SORTED` aliases) accepts `alt` from the definition **and** the URL, like FIELD/EDGE/JOIN. One specificity: the compared property is an **array**, so the field side is **projected element-wise** (`doc.tags[* RETURN LOWER(CURRENT)]`) — a plain `LOWER(doc.tags)` would return `null`. The value side wraps each requested value; the order of `LIST_FIELD_SORTED` compares the same transformed values:

```
?facets={"tags":{"val":["TECH","News"],"alt":{"key":"lower","val":true}}}
// TO_ARRAY([LOWER(@0),LOWER(@1)]) ANY IN doc.tags[* RETURN LOWER(CURRENT)]
```

The property may also be a field read in a **list of objects**.

**The situation.** A product has two offers, one sold by "DUPONT", the other by "Martin". The `seller` facet reads the seller of each offer, and the user looks for "dupont" in lower case:

```php
'seller' => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'offers[*].seller' , Facet::ALT => [ 'key' => 'lower' , 'val' => true ] ] ,
```
```
?facets={"seller":"dupont"}   // the product is found
// TO_ARRAY([LOWER(@0)]) ANY IN (doc.offers[*].seller)[* RETURN LOWER(CURRENT)]
```

Covered: **`FIELD`, `EDGE`, `JOIN`, `IN`** (+ `LIST*` aliases) — field + value, from the definition **or** the URL — and **`EDGE_COMPLEX` / `JOIN_COMPLEX` / `ARRAY_COMPLEX`** (global, from the definition). No injection risk: function names are whitelisted (an unknown function is refused), only values are bound.

## Negation

The `-` prefix semantics **depend on the type**, deliberately:

| Type | `-value` means | AQL |
|---|---|---|
| `FIELD` | excludes the value, with the negative operator (`match`→`nmatch`, `eq`→`ne`, `like`→`nlike`, `in`→`nin`) | `doc.x !~ @` |
| `IN` | use `op: none.in` at the set level | `… NONE IN doc.x` |
| `EDGE` / `JOIN` *(simple)* | **exclusion**: the document is linked to none of the negated values | `LENGTH(…) == 0` |
| `EDGE_COMPLEX` / `JOIN_COMPLEX` / `ARRAY_COMPLEX` | **inline negation**: there exists a linked doc whose field **≠** value | `… != @ …` (inside `LENGTH(…) > 0`) |

> **Wanted and excluded values together.** The document holds **one of** the wanted
> values **and none of** the excluded ones, in any order: `"new,open,-draft"` reads
> `((x =~ new || x =~ open) && x !~ draft)`. The same rule applies to the list of
> a sub-field in a complex facet.

> For complex facets, negation is **inline existential** ("there exists an
> element ≠ X"), not "exclude documents containing X" — the only semantics
> consistent with matching several fields on the same linked document.

### Looking for a value that starts with a hyphen

In a facet, a hyphen placed before a value **excludes** it, even when the request gives an operator. There is a way to look for a value the hyphen really belongs to.

**The situation.** Three products have a code: the bike `A12`, the kite `-A12` and the tent `B7`. The `code` facet is of type `FIELD`, with the `eq` operator:

| `?facets=` | What I get |
|---|---|
| `{"code":"A12"}` | the bike |
| `{"code":"-A12"}` | the kite and the tent: all **but** `A12` |
| `{"code":{"op":"in","val":[["-A12"]]}}` | the kite: the code `-A12` itself |
| `{"code":"--A12"}` | the bike and the tent: all **but** `-A12` |

- **Both brackets count.** In a list placed **in a list**, each value is read as it is: `[["-A12","B7"]]` looks for one of these two codes. With a single bracket, `["-A12"]` still excludes `A12`.
- **Only the first hyphen excludes**: that is why `--A12` excludes `-A12`.
- **`EDGE` and `JOIN` follow the same rules** as `FIELD`.
- **`Facet::IN` and the `nin` operator do not read the hyphen**: `-A12` is always the code itself there.
- **A complex facet cannot look for such a value**: the hyphen always excludes there. Use a [filter](filter.md), where the hyphen is a character like any other.

## Default behaviours

| Type | default `op` | default field(s) | value shape |
|---|---|---|---|
| `FIELD` | `match` (`=~`) | the key (or `Facet::PROPERTY`) | scalar / CSV / `{op,val,alt}` |
| `IN` (+ aliases) | `any.in` | the key (or `Facet::PROPERTY`) | CSV / list / `{op,val,alt}` |
| `EDGE` | `eq` | `_key` (`AQL::FIELDS`) | scalar / CSV / `{op,val,alt}` |
| `JOIN` | `eq` | `_key` (`AQL::FIELDS`) | scalar / CSV / `{op,val,alt}` |
| `EDGE_COMPLEX` | `eq`/`!=` per field | none (`AQL::FIELDS` required) | object `{field:cond}` *(+ global `Facet::ALT`)* |
| `JOIN_COMPLEX` | `eq`/`!=` per field | none (`AQL::FIELDS` required) | object `{field:cond}` *(+ global `Facet::ALT`)* |
| `ARRAY_COMPLEX` | `eq`/`!=` per field | none (`AQL::FIELDS` required) | object `{field:cond}` *(+ global `Facet::ALT`)* |

Several facets in one request are joined with `&&`.

## Security and AQL injection

The contract is strict: **only bound values (`@bind`) are under user control**.

- **Values** always go behind a parameterized bind (never injectable).
- **Operators** are whitelisted (an unknown one → `400`).
- **Facet keys** are whitelisted (the model's `Arango::FACETS`; absent key → `400`).
- The **sub-field names** of the complex facets (coming from the URL and
  interpolated into `doc.<field>`) are whitelisted (`AQL::FIELDS`; any other name → `400`),
  and the declared names are validated by
  [`assertAttributeName`](helpers.md#injection-guard--isattributename--assertattributename).

## Permission (`REQUIRES`)

Like filters, a facet on a field **hidden from reading** (`Field::REQUIRES`) leaks: used as a filter it lets that field narrow the set; via `?facetCounts=` it returns its **distinct values and their counts in clear** (a direct oracle).

The permission is **inherited** from the attribute the facet reads — its `Facet::PROPERTY`, or else its name — and from the field that bears the name of the facet ([the field read, under all its names](../projection.md#what-a-lock-closes--the-field-read-under-all-its-names)), **or** from a `Field::REQUIRES` declared on the facet definition itself (it is already an array):

```php
public array $fields = [ 'name' => true , 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
public ?array $facets = [ 'salary' => [ Facet::TYPE => Facet::FIELD ] ] ; // inherits from $fields
// or explicit: 'salary' => [ Facet::TYPE => Facet::FIELD , Field::REQUIRES => 'hr:read' ]
```

| Surface | A refusal → |
|---|---|
| `?facets=` (facet-filter) | **neutralised to `false`** (like a filter — never loosened) |
| `?facetCounts=` (distribution) | **dimension dropped** (removes an output, loosens nothing) |

**A list shown in part.** When the projection shows only some elements of a list (`Field::WHERE`), a facet finds those alone — see [What a request reads](conditional-fields.md#what-a-request-reads).

> **Fail-open** as for filters (no `REQUIRES` or no authorizer → normal facet). **Aggregated field**: an aggregate facet's field is locked by a **whitelist** (`AQL::FIELDS`) and, optionally, by the **target model's** `Field::REQUIRES` (`AQL::MODEL`) — see *Permission on the aggregated field*. **Sub-fields of a complex facet**: the same two layers — see [The sub-fields a request may read](#the-sub-fields-a-request-may-read-aqlfields). **Relation facets** (EDGE/JOIN): locked with a `Field::REQUIRES` **on the facet** (no auto-inheritance from a homonymous relation), and by those of the **target model** when the facet names it (`AQL::MODEL`): a locked field is left out of the search, the facet finds nothing when none is left, and its count is not served. See [Field projection](../projection.md) and [Sorting](sort.md#sort-permission).

## Facet counts `?facetCounts=`

The facets above **filter** the list. To show, alongside the list, the **number
of documents per value** of each facet (the sidebar "Category: Cooking (42),
Travel (17)"), request **counts**. Counts **never restrict** the list — they
tally over whatever the list already shows, so they never conflict with
`?filter=` / `?facets=` (they *inherit* those filters):

```
GET /articles?facetCounts=category,keywords
```

- Dimensions are keys of the already-declared `Arango::FACETS` (the filterable facets become the counted facets); an unknown key is ignored.
- Supported types: `Facet::FIELD` (scalar field, or [computed value](#facetexpression--a-computed-value)), `Facet::IN` (array membership, unwound), **object-array sub-fields via `[*]`** (e.g. `offers[*].priceCurrency`) and the **linked** `Facet::EDGE` / `Facet::JOIN` facets (see below); other types are skipped.
- Counts are **conjunctive**: computed over the **already-filtered** set (same `?filter` / `?facets` / `?search` as the list). With an active [View search](search/overview.md), every counting sub-query iterates the View with the **same `SEARCH`** as the list, so the buckets reflect exactly the displayed set.

Buckets are returned under the `facets` key of the standard success envelope,
next to `total`, **without changing** the document list:

```json
{
  "status": "success",
  "url": "https://api.example.org/articles?facetCounts=category,keywords",
  "count": 50,
  "total": 120,
  "facets": {
    "category": [ {"value":"Cooking","count":42}, {"value":"Travel","count":17} ],
    "keywords": [ {"value":"bio","count":31}, {"value":"local","count":12} ]
  },
  "result": [ /* …filtered documents… */ ]
}
```

Generated AQL (one `LET` sub-query per dimension, see [`aqlCollect`](../aql/aql-operations.md#aqlcollect)):
```aql
LET category = (FOR doc IN @@articles FILTER <same filters> COLLECT value = doc.category WITH COUNT INTO count SORT count DESC RETURN { value, count })
LET keywords = (FOR doc IN @@articles FILTER <same filters> FOR item IN (IS_ARRAY(doc.keywords) ? doc.keywords : []) COLLECT value = item WITH COUNT INTO count SORT count DESC RETURN { value, count })
RETURN { category, keywords }
```

Every loop of a list facet (and every `[*]` hop below) walks `IS_ARRAY(x) ? x : []` : a document where the list is
missing, `null` or not an array counts nothing. A bare loop over such a value is an AQL error (1563) that would fail
the whole facet query.

### Counting an object-array sub-field (`[*]`)

The count side reaches the **same paths** the [filter](filter.md) and
[search](search/overview.md) sides already accept. A `Facet::PROPERTY` carrying the
`[*]` array-expansion marker (e.g. `offers[*].priceCurrency`) counts a **sub-field
of an embedded array of objects**: the array is unwound and the sub-field
projected, so **each element is counted as its own bucket**. This is pure
notation parity — it adds no new restricting power and does **not** couple facet
counts to `?filter=`.

Take a product with an embedded `offers` array:

```json
{ "_key": "prod-1", "category": "tools",
  "offers": [ { "priceCurrency": "EUR" }, { "priceCurrency": "USD" } ] }
```

Declare the counted facet, pointing at the array sub-field:

```php
Arango::FACETS => [
    'currency' => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'offers[*].priceCurrency' ] ,
]
```
```
GET /products?filter={"category":"tools"}&facetCounts=currency
```

The count sub-query unwinds the array and projects the sub-field (and still
inherits the list filter):

```aql
LET currency = (FOR doc IN @@products FILTER doc.category == @0
                FOR item IN (IS_ARRAY(doc.offers) ? doc.offers : [])
                COLLECT value = item.priceCurrency WITH COUNT INTO count
                SORT count DESC RETURN { value, count })
```
```json
"facets": { "currency": [ {"value":"EUR","count":120}, {"value":"USD","count":45} ] }
```

- The `[*]` marker is the signal: it **overrides** the declared `FIELD` / `IN` type.
- **Each `[*]` is one `FOR` hop**, so nested object arrays are counted per leaf element; the path between two markers descends within the element (`a[*].b.c[*].d`).
- The container and sub-field are guarded by [`assertAttributeName`](helpers.md#injection-guard--isattributename--assertattributename): a dangerous path fails the facet, never reaching the AQL.
- `offers[*]` with no sub-field counts the element itself (like a plain `IN` facet).
- When the projection shows only a part of the list (`Field::WHERE`), **only the elements it shows are counted** — see [What a request reads](conditional-fields.md#what-a-request-reads).

Nested arrays unwind one hop per marker — e.g. `offers[*].prices[*].currency`:

```aql
LET currency = (FOR doc IN @@products FILTER <same filters>
                FOR item  IN (IS_ARRAY(doc.offers) ? doc.offers : [])
                FOR item2 IN (IS_ARRAY(item.prices) ? item.prices : [])
                COLLECT value = item2.currency WITH COUNT INTO count
                SORT count DESC RETURN { value, count })
```

> This is the right tool for **several independent breakdowns** in one response.
> To turn the list itself into **one** aggregation, see [Grouping `?groupBy=` / `?group=`](grouping.md).

### Counting linked documents (`Facet::EDGE` / `Facet::JOIN`)

The situation. An article's **location** is not a field of the article: it is a
vertex reached through an edge, or a document joined by key. The facet already
**filters** on it (`?facets={"location":"1234"}`) — the sidebar now wants the
number **next to each value**: "Paris (12), Lyon (8)". A linked dimension counts
the documents at the **other end of the relation**, over the same filtered set as
any other count.

Declare which field of the **related** document becomes the bucket value with
`Facet::VALUE` (default `_key`) — everything else is the declaration the facet
already filters on:

```php
Arango::FACETS => [
    // Edge: the vertices reached by an INBOUND traversal
    'location' => [
        Facet::TYPE  => Facet::EDGE ,
        AQL::EDGE    => 'organizations_places' ,
        Facet::VALUE => 'name' ,  // the vertex field feeding `value` (default _key)
    ] ,
    // Key-join: the documents joined on doc.authorId == author._key
    'author' => [
        Facet::TYPE     => Facet::JOIN ,
        AQL::COLLECTION => 'authors' ,
        Facet::PROPERTY => 'authorId' , // main side, unchanged (the join, not the bucket)
        Facet::VALUE    => 'name' ,
    ] ,
]
```
```
GET /articles?facetCounts=location,author
```

The relation is the source of the count: an edge traversal needs no predicate —
it already targets the right vertices — while a join opens the collection and
narrows it with its match:

```aql
LET location = (FOR doc IN @@articles FILTER <same filters>
                FOR doc_location IN INBOUND doc organizations_places
                COLLECT value = doc_location.name WITH COUNT INTO count
                SORT count DESC RETURN { value, count })
LET author   = (FOR doc IN @@articles FILTER <same filters>
                FOR doc_author IN authors FILTER doc_author._key == doc.authorId
                COLLECT value = doc_author.name WITH COUNT INTO count
                SORT count DESC RETURN { value, count })
```
```json
"facets": { "location": [ {"value":"Paris","count":12}, {"value":"Lyon","count":8} ] }
```

- **`Facet::VALUE` names the bucket, never the join.** On a `JOIN`,
  `Facet::PROPERTY` keeps its meaning — the main side of the join predicate — so
  the two never compete. Bucketing on a **label** (`name`) rather than on the
  default `_key` makes the bucket self-sufficient: the UI has nothing left to
  resolve.
- **The join declaration is shared with the filtering facet**, so a dimension
  counts over exactly the relation it filters on: `AQL::KEY` (joined side,
  default `_key`) covers the reverse one-to-many, and `AQL::ARRAY => true` turns
  the predicate into a membership test when the main side holds an **array of
  keys** (`doc_tags._key IN doc.tagIds`).
- **`AQL::MODEL` names the related model**, whose locked fields (`Field::REQUIRES`) are
  then no longer counted. The collection alone does not lead to it.
- **`AQL::DIRECTION` says which way the edges are followed** — see
  [Traversal direction](#traversal-direction-aqldirection) below. It applies to
  the filtering builders too, so one declaration serves both.
- **A linked facet never unwinds the main document.** Its source is the relation,
  so a `[*]` marker in its `Facet::PROPERTY` is a mis-declaration and is
  **refused**, rather than silently counting the raw keys instead of the joined
  documents. The declared names — edge collection, joined collection, join keys
  and `Facet::VALUE` — are guarded by
  [`assertAttributeName`](helpers.md#injection-guard--isattributename--assertattributename);
  a **missing** collection is refused too, rather than compiling to a truncated
  `FOR … IN`.
- **Counts rows by default**, so see `Facet::DISTINCT` below — over-counting is
  more common here than on an array (two parallel edges to the same vertex, or
  several joined documents).
- The **aggregate** facets (`EDGE_AGGREGATE` / `JOIN_AGGREGATE`) compare a
  threshold rather than naming a dimension: there is no bucket to count, so they
  stay skipped, as do the `*_COMPLEX` facets.
- ⚠ **Permission**: the projection inheritance cannot speak for a field of
  **another** collection, so a linked dimension is gated by the `Field::REQUIRES`
  declared **on the facet itself** — exactly as on the filtering side. See
  [Permission](#permission-requires).
- **Works under a [View search](search/overview.md)**: when `?search=` is active the
  counting sub-query iterates the View and the traversal starts from the View row
  (`doc._key` is available, so `Facet::DISTINCT` works there too) — measured live.
  ⚠ On a **cluster**, a traversal inside a sub-query needs a `WITH` naming the
  vertex collections, which the query does not emit; the library targets a single
  server (the same already applies to an `EDGE` facet used as a filter).

### Traversal direction (`AQL::DIRECTION`)

The situation. An edge has a direction, and a facet has to follow it the right
way. If the vocabulary terms point **at** your documents (`term → document`),
they are reached `INBOUND`; if your documents point **at** the terms
(`document → term`), they are reached `OUTBOUND`.

This matters more than it looks, because **the wrong direction is silent**. The
traversal is still valid AQL; it simply matches nothing — so the dimension
answers an empty bucket list, in `200`, without a warning. Seen alone, that is
indistinguishable from "this relation has no values".

```php
Arango::FACETS => [
    // The document is the `_from`: the edges LEAVE it.
    'subject' => [
        Facet::TYPE    => Facet::EDGE ,
        AQL::EDGE      => 'articles_subjects' ,
        AQL::DIRECTION => Traversal::OUTBOUND ,
        Facet::VALUE   => 'name' ,
    ] ,
]
```
```aql
FOR doc_subject IN OUTBOUND doc articles_subjects
```

- **Values**: `Traversal::INBOUND` (the default), `Traversal::OUTBOUND`, and
  `Traversal::ANY` — linked either way, the right answer for a relation that is
  not oriented. ⚠ With `ANY`, a document linked **both** ways to the same vertex
  is reached twice, so `Facet::DISTINCT` earns its keep.
- **The default is `INBOUND`**, which is what every linked facet compiled before
  the option existed: a declaration that says nothing keeps its query byte for
  byte.
- **It applies to the filtering side too** (`Facet::EDGE`, `EDGE_COMPLEX`,
  `EDGE_AGGREGATE`) — one declaration, so a dimension still *counts exactly on
  the relation it filters on*.
- ⚠ **An unknown value is refused**, never quietly replaced by the default. A
  typo that fell back would turn into empty buckets, which is the failure this
  option exists to close.
- ⚠ The **edge surfaces** (`?edges=`, traversals, hierarchies) default to
  `OUTBOUND`, not `INBOUND`. The facet default differs for backward
  compatibility alone — so state the direction explicitly rather than relying on
  a default that is not the same everywhere.

### Counting distinct documents per bucket (`Facet::DISTINCT`)

The setup. A facet that **unwinds** — whether a `[*]` sub-field
(`offers[*].sellerId`), an `Facet::IN` membership facet (`keywords`) or a
**linked** `EDGE` / `JOIN` facet — counts the **rows** by default, not the
documents. If the **same** seller appears in 3 offers of the **same** product,
that product is counted **3 times** in the bucket.

That is consistent when you want "how many elements match". But a UI sidebar
usually expects "how many **documents** match" — the same number the equivalent
existence filter `?filter={"key":"offers[*].sellerId","val":"X"}` returns, which
counts **documents** (`LENGTH(...) > 0`). The per-element count then shows an
**inflated** number that does not match the filter's result count.

Take a product whose same `sellerId` repeats across several offers:

```json
{ "_key": "prod-1",
  "offers": [ { "sellerId": "acme" }, { "sellerId": "acme" }, { "sellerId": "globex" } ] }
```

- **Per-element** count (default): `acme` → 2, `globex` → 1.
- **Per-document** count: `acme` → 1, `globex` → 1 (the product appears once per
  bucket, as with `?filter=`).

To switch to per-document counting, set the **opt-in** option
`Facet::DISTINCT => true` on the facet declaration:

```php
Arango::FACETS => [
    'seller' => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'offers[*].sellerId' , Facet::DISTINCT => true ] ,
]
```

Only the **aggregation** changes: the `WITH COUNT INTO count` becomes an
`AGGREGATE count = COUNT_DISTINCT( doc._key )`. The unwind, the sort and the
`{ value, count }` projection stay identical:

```aql
LET seller = (FOR doc IN @@products FILTER <same filters>
              FOR item IN (IS_ARRAY(doc.offers) ? doc.offers : [])
              COLLECT value = item.sellerId AGGREGATE count = COUNT_DISTINCT( doc._key )
              SORT count DESC RETURN { value, count })
```

- **Opt-in, backward compatible**: without the flag the behaviour (per-element
  count) is **unchanged**.
- Applies to **every unwinding facet**: the `[*]` sub-fields (single- and
  multi-hop), the `Facet::IN` / `Facet::LIST` / `Facet::LIST_FIELD` /
  `Facet::LIST_FIELD_SORTED` family, **and** the linked `Facet::EDGE` /
  `Facet::JOIN` facets — where two parallel edges to the same vertex, or several
  joined documents, over-count exactly like a repeated array element.
- The distinct always targets the **root document** key (`doc._key`), whatever
  the `[*]` hop depth (`a[*].b[*].c` still counts distinct root documents).
- **No effect** on a scalar `Facet::FIELD` facet: it already emits one row per
  document, so the flag is ignored (the `WITH COUNT` is kept).
- Touches neither the `?metaOnly=` mode (nor its deprecated `?facetsOnly=` alias)
  nor the exact `total` — they already come from a dedicated `count()`.

### Keeping only the biggest buckets (`Facet::LIMIT`)

The situation. A dimension returns **every** value it finds. A sidebar shows ten
entries — and a linked vocabulary can hold thousands of them, all serialized,
all transferred, for a list nobody unrolls. `Facet::LIMIT => n` keeps the **n
biggest** buckets:

```php
Arango::FACETS => [
    'category' => [ Facet::TYPE => Facet::FIELD , Facet::LIMIT => 10 ] ,
]
```

Only the tail changes — the `LIMIT` closes it **after** the sort, so what
survives is the biggest buckets, not an arbitrary n of them:

```aql
LET category = (FOR doc IN @@articles FILTER <same filters>
                COLLECT value = doc.category WITH COUNT INTO count
                SORT count DESC LIMIT 10 RETURN { value, count })
```

- **Applies to every type** — the scalar field, the `Facet::IN` family, the `[*]`
  sub-fields and the linked `EDGE` / `JOIN` facets — because they all end on the
  same tail. It combines freely with `Facet::DISTINCT`: the count becomes
  per-document, and the limit still keeps the biggest of those buckets.
- **Opt-in, backward compatible**: without it, every bucket is returned as before.
- ⚠ **A non-positive or non-integer limit is refused**, not ignored. `LIMIT 0`
  would emit **no `LIMIT` clause at all** and silently return *everything* — the
  opposite of what the declaration asks. Omit the option for all the buckets.

#### Overriding it per request (`?facetCountsLimit=`)

The declaration is a **default**, not a ceiling: one request can raise it, lower
it, or cancel it. The sidebar takes the declared ten; the "all filters" panel
asks for everything.

```
GET /articles?facetCounts=keywords                      // the declaration decides
GET /articles?facetCounts=keywords&facetCountsLimit=25  // the 25 biggest buckets
GET /articles?facetCounts=keywords&facetCountsLimit=all // every bucket
```

- **Three distinct states**, and the middle one matters: *absent* hands the
  decision to the declaration, an *integer* overrides it, and `all` cancels it.
  Absent is therefore **not** the same as `all` — one obeys the model, the other
  overrules it.
- **One value for the whole query**: it applies to every dimension of the same
  `?facetCounts=`. A per-dimension limit would need a different syntax and is not
  supported.
- **No ceiling to enforce**, and that follows from how counts are built: the
  `COLLECT` computes every bucket whatever the limit, which only trims what
  travels. A request asking for more buckets than exist receives the ones that
  exist — exactly what it would get with no limit at all.
- ⚠ **`all` is a word, never `0`.** Same rule everywhere: a limit is a positive
  integer, and "every bucket" is said with the keyword. `?facetCountsLimit=0`
  (or `-5`, or `2.5`, or anything unreadable) is refused with a **`400`** naming
  what to write — where a faulty *declaration* earns a `500`, since the caller
  cannot fix it.
- **Ties are cut reproducibly.** Buckets are ordered `count DESC, value ASC`, so
  when the n-th and the (n+1)-th share a count, the bucket value decides — and
  the same request keeps the same subset every time. Without that second
  criterion the order of equal-count buckets is whatever the server produced
  (AQL guarantees no stable sort), and a top-N would quietly vary between two
  identical requests.
- The **total** is unaffected: it comes from a dedicated `count()`, not from the
  sum of the buckets — which a limited dimension can no longer provide anyway.

### Counts without the documents (`?metaOnly=`)

A faceted-search sidebar often needs **only the counts** — the documents are
fetched by a separate, paginated call. Add `?metaOnly=true` to **skip the
document-fetch query entirely**: the `result` array comes back empty while the
`facets` buckets, and an **exact `total`**, are still computed.

```
GET /products?facetCounts=category&metaOnly=true
```

```json
{
  "status": "success",
  "count": 0,
  "total": 120,
  "facets": {
    "category": [ {"value":"tools","count":80}, {"value":"garden","count":40} ]
  },
  "result": []
}
```

- **Why not `?limit=0`?** `limit=0` means **no limit** (return everything) — it is
  *not* "zero results". `?metaOnly=` is the dedicated, unambiguous signal.
- The `total` is **exact** in every case (scalar *and* array facets): it comes from
  a dedicated `count()` query that inherits the **same** `?filter=` / `?facets=` /
  `?search=` as the counts, never from summing the (possibly multi-valued) buckets.
- Accepts any boolean form: `true`, `1`, `yes`, `on`.
- Used **alone** (no `?facetCounts=`), it still returns the exact `total` with an
  empty `result` and no `facets` — a cheap "how many match?" probe.
- **Permissions are enforced.** This mode's counts and `total` go through the
  **same** `Field::REQUIRES` gates, of the field and of the facet, as the normal path: a
  dimension hidden from a user stays hidden here. `?metaOnly=` is **not** a back
  door to the counts of a forbidden field.

#### Making it the default of a dedicated endpoint

The situation. You expose a route that *is*, by nature, a facet probe — a sidebar,
a histogram, a bounds slider. There, returning the documents on every call makes no
sense: you want `metaOnly` to be **true by default**, without forcing every client
to append `?metaOnly=true`.

Rather than repeat it in the URL, set it once in the controller `$init` (its DI
definition), through the `Arango::META_ONLY` key:

```php
$init = [ Arango::META_ONLY => true , /* … */ ] ;
```

The controller stores that default at construction time (`initializeMetaOnly()`)
and `list()` reads it as the base value. The precedence, weakest to strongest:

1. `false` — the original default: **nothing changes** for existing controllers
   (backward compatible);
2. `Arango::META_ONLY => true` in `$init` — your durable default, scoped to that
   endpoint;
3. `?metaOnly=false` in the URL — the client always keeps the last word and gets
   the documents back.

In other words: the "facets" endpoint no longer returns the documents by default,
yet stays able to yield them on demand. Other controllers are untouched.

> **`?facetsOnly=` is deprecated — prefer `?metaOnly=`.** The older `?facetsOnly=`
> flag (counts only) is superseded by the generic `?metaOnly=`, which likewise
> skips the documents but **also** keeps the [bounds `?bounds=`](bounds.md), not
> only the counts. `?facetsOnly=` stays a truthy **alias** (the controller ORs the
> two flags) — no change for existing calls, but use `?metaOnly=` in any new code.

## See also

- [HTTP bounds `?bounds=`](bounds.md) — the `{ min, max }` extent of a numeric field, beside the list.
- [HTTP filters `?filter=`](filter.md) — comparators, `alt` transforms, compound conditions.
- [HTTP grouping `?groupBy=` / `?group=`](grouping.md) — turn the list into an aggregation.
- [AQL helpers `db/helpers/`](helpers.md) — `isAttributeName` / `assertAttributeName`, AQL introspection.
- [Bind variables `db/binds/`](binds.md) — safe placeholders.
- [Reading documents](../models/reading.md#facetcounts--count-by-value) — call `facetCounts()` in PHP.
- [Declaring a model](../models/declaration.md) — all the keys of a model, by use.
