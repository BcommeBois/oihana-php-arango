# HTTP filters `?filter=`

> `?filter=` is one of a model's three filtering levers. For the overview (differences and shared foundation with [`?search=`](search/README.md) and [`?facets=`](facets.md), "when to use which"), see [**Search & filtering**](search-and-filtering.md).

The framework exposes a declarative filtering system on `GET` routes backed by a [`Documents`](../models.md) model. The client sends its intent as JSON in the `?filter=` URL parameter, the framework converts it into a `FILTER` AQL clause with *bind variables*, and executes it on the target collection.

This page documents:

1. The [call in PHP](#in-php), then the **URL syntax** of the `?filter=` parameter.
2. The available **operators** and **filter types**.
3. The **`alt` transformations** applied to the value before comparison (full catalog by type).
4. The **complex conditions** (array, AND/OR, nesting).
5. The **DI declaration** (`AQL::FILTERS` on a model).
6. The **best practices** and pitfalls (indexes, performance).

For **server-only** filtering (never exposed to the URL — sensitive fields, internal conditions), see [Internal filtering `AQL::CONDITIONS` + `AQL::BINDS`](filter-internal.md).

> Every edge traversal also leaves out the deleted documents (`FILTER <vertex> != null`); the examples of this page omit it. See [An edge to a deleted document](../edges-joins-projection.md#an-edge-to-a-deleted-document).

## In PHP

A filter does not always come from a URL: your code can give it to the model itself.

**The situation.** The `users` collection holds Alice (Lyon, 12 visits), Bob (Lyon, 3 visits) and Zoé (Nantes, no visit). The `$users` model declares `city` and `visits` in `AQL::FILTERS`. We want the users of Lyon.

In the URL:

```
?filter={"key":"city","val":"Lyon"}
```

In your code:

```php
use oihana\arango\enums\Arango ;

$users->list( [ Arango::FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ] ] ) ; // Alice and Bob
```

Both produce the same filter:

```aql
FILTER doc.city == @value
```

**The PHP array is the JSON of the URL, once decoded.** Every JSON example of this page is therefore written the same way in PHP, with the same rules and the same refusals. To combine several of them, see [Several conditions in PHP](#several-conditions-in-php).

- **Give an array, not a JSON string.** A string throws a `RequestValidationException`, with the code `400`.
- **Respect the type of the attribute.** `'val' => '12'` does not find Alice, whose visits are the number `12`. Convert a value read from a form first.
- **A date is given as a string or as a `DateTime` object**: see [A date in PHP](#a-date-in-php).
- **`get()` and `exist()` do not read `Arango::FILTER`.** The table of the [common settings](../models/reading.md#the-common-settings) says which method reads which option.

Your code calls the model without going through the controller: see [what is then up to it](search-and-filtering.md#calling-the-model-from-your-code).

### A date in PHP

**The situation.** The same users have a registration date, `created`, which the library writes in full, and a birth date, `birthDate`, stored as the **day alone**. The model declares both with `FilterType::DATE`. We look for those registered since June 1st.

| Name | `created` | `birthDate` |
|---|---|---|
| Alice | `2026-05-20T10:00:00.000Z` | `1990-03-12` |
| Bob | `2026-06-01T00:00:00.000Z` | `1995-06-01` |
| Zoé | `2026-07-10T10:00:00.000Z` | `2001-09-30` |

A date is given as a string, or as a `DateTime` or `DateTimeImmutable` object:

```php
$since = new DateTimeImmutable( '2026-06-01' , new DateTimeZone( 'UTC' ) ) ;

$users->list( [ Arango::FILTER => [ 'key' => 'created' , 'op' => 'ge' , 'val' => $since ] ] ) ; // Bob and Zoé
```

The object is converted to a string, in the form of the dates the library stores: in UTC, with the milliseconds.

```aql
FILTER doc.created >= @value // "2026-06-01T00:00:00.000Z"
```

The object is accepted wherever a value is: `val`, `min`, `max`, a list, a `match`, a parameter of `alt`. A [facet](facets.md#in-php) accepts it too.

- ⚠ **On a day alone, give the string.** The database compares strings, and `1995-06-01` comes before `1995-06-01T00:00:00.000Z`. For the people born since June 1st 1995, an object only finds Zoé, without an error. `$date->format( 'Y-m-d' )` does find Bob and Zoé.
- **State the timezone of the object.** `new DateTime( '2026-06-01' )` takes the one of PHP. In Paris, it is midnight in Paris, hence `2026-05-31T22:00:00.000Z`.
- **`tz` does not change an object**, which already carries its timezone. This setting only serves the dates written as strings.
- **Elsewhere, write the string**: a value of `Arango::BINDS` or the `Arango::VALUE` of `get()` is not converted.

## URL syntax

### Base format

Each condition is a JSON object with the following four keys:

| Key | Required | Description |
|---|---|---|
| `key` | yes | Name of the field to filter (must be present in the model's `AQL::FILTERS`). |
| `val` | yes | Comparison value (scalar or array depending on operator). |
| `op` | no | Operator (`eq` by default). |
| `alt` | no | Transformation applied to `doc.<key>` before comparison; the object form `{key,val}` also applies it to the value (see below). |

```
?filter={"key":"email","val":"john@example.com"}
```

A single condition is enough. To combine several conditions, see [Complex conditions](#complex-conditions).

### URL encoding

The JSON must be URL-encoded. Most HTTP clients do it automatically:

```bash
# cURL example
curl 'https://api.example.com/users?filter=%7B%22key%22%3A%22email%22%2C%22val%22%3A%22john%40example.com%22%7D'
```

In PHP:

```php
$filter = [ 'key' => 'email' , 'val' => 'john@example.com' ] ;
$url    = '/users?filter=' . urlencode( json_encode( $filter ) ) ;
```

### The pipeline

```
URL ?filter={"key":"email","val":"john"}
  → JSON decoding
  → validation against AQL::FILTERS (per-key whitelist)
  → FilterType resolution for the key
  → alt application if present
  → AQL predicate generation: FILTER LOWER(doc.email) == @email
  → bind addition: { email: 'john' }
  → execution
```

Any key absent from `AQL::FILTERS` is **refused**: `400`, `The filter key "country" is not filterable.` — the key never reaches the AQL (no injection possible on a non-whitelisted field), and the caller learns it on the first request. It used to be ignored in silence, see [What is refused](#what-is-refused-and-what-yields-null).

## Operators

The `op` values are defined by the `FilterComparator` enum.

| `op` | Semantics | Equivalent AQL output |
|---|---|---|
| `eq` (default) | Equal to | `doc.x == @val` |
| `ne` | Not equal to | `doc.x != @val` |
| `gt` | Greater than | `doc.x > @val` |
| `ge` | Greater than or equal | `doc.x >= @val` |
| `lt` | Less than ([a missing value does not answer](#a-missing-value-is-under-no-maximum)) | `(doc.x > null && doc.x < @val)` |
| `le` | Less than or equal (same) | `(doc.x > null && doc.x <= @val)` |
| `like` | *Wildcard* match (`%`, `_`) | `LIKE(doc.x, @val, false)` |
| `sw` | Starts with (**literal** prefix, no wildcards) | `STARTS_WITH(doc.x, @val)` |
| `nsw` | Does not start with | `!(STARTS_WITH(doc.x, @val))` |
| `ew` | Ends with (**literal** suffix, no wildcards) | `RIGHT(doc.x, CHAR_LENGTH(@val)) == @val` |
| `new` | Does not end with | `!(RIGHT(doc.x, CHAR_LENGTH(@val)) == @val)` |
| `contains` | Contains the (literal) substring | `CONTAINS(doc.x, @val)` |
| `ncontains` | Does not contain | `!(CONTAINS(doc.x, @val))` |
| `regex` | Matches the regular expression | `REGEX_TEST(doc.x, @val)` |
| `nregex` | Does not match the regular expression | `!(REGEX_TEST(doc.x, @val))` |
| `in` | In the supplied list | `doc.x IN @val` |
| `nin` | Not in the list | `doc.x NOT IN @val` |
| `between` | Inclusive range (`min`/`max` keys instead of `val`) | `(doc.x >= @min && doc.x <= @max)` |
| `distance` | Geo radius (`geo` type; `val` = point, `min`/`max` = radius in meters) | `(DISTANCE(doc.geo.latitude, doc.geo.longitude, @lat, @lng) >= 0 && DISTANCE(…) <= @max)` |

> **Two ways of writing a comparison.** Most operators are written **between** the field and the value, as in maths: `doc.price > @val`. A few cannot be — AQL writes them as functions, the name in front and both operands inside: `STARTS_WITH(doc.name, @val)`. Those are `sw`, `ew`, `contains`, `regex` and their negations.
>
> **They match to the letter.** With `like`, the `%` character means "anything": `"AC%"` finds everything starting with `AC`. With `sw`, `%` is an ordinary percent sign. Nothing to escape, then — but nothing to wildcard either.
>
> **`ew` is built rather than native**, because AQL has no "ends with" function: it takes the last N characters of the field, N being the length of the value looked for, and compares them — `RIGHT(doc.x, CHAR_LENGTH(@val)) == @val`.
>
> **To ignore capitals**, apply `lower` to both sides at once through the `alt` *mirror*: `{"op":"sw","alt":{"key":"lower","val":true}}` → `STARTS_WITH(LOWER(doc.x), LOWER(@val))`. Works for `sw`, `ew` and `contains` — but **not** for `regex`, see just below.
>
> ⚠️ **An operator does not apply to every kind of field.** "Starts with" means nothing for a
> number: the function forms (`sw`, `nsw`, `ew`, `new`, `contains`, `ncontains`, `regex`,
> `nregex`) only apply to a `string` filter. `between` applies to `string`, `number` and
> `date`; `distance` to `geo`. **The twelve others** (`eq`, `ne`, `gt`, `ge`, `lt`, `le`,
> `in`, `nin`, `like`, `nlike`, `match`, `nmatch`) apply everywhere. Used off its own ground,
> an operator is **refused** — see [below](#what-a-caller-gets-wrong).

> `regex` tests an ICU **regular expression**. The value is **bound** (`@val`): no AQL injection is possible. For case-insensitivity, prefix the pattern with an *inline* `(?i)` flag (e.g. `"(?i)^eka.*on$"`) — do **not** use the `alt` mirror, which would also lowercase character classes (`[A-Z]`). ⚠️ A client-supplied pattern can be expensive (*ReDoS*): validate/bound it on the application side when the input is untrusted.
>
> **Negated forms**: each function-form operator has an `n`-prefixed negation that wraps the positive form in `!( … )`: `nsw` (not starts with), `new` (not ends with), `ncontains` (not contains), `nregex` (not matching). E.g. `{"op":"ncontains","val":"mele"}` → `!(CONTAINS(doc.x, @val))`.

Examples:

```
?filter={"key":"status","val":"closed","op":"ne"}
?filter={"key":"price","val":100,"op":"gt"}
?filter={"key":"name","val":"%john%","op":"like"}
?filter={"key":"name","val":"eka","op":"sw"}            // STARTS_WITH(doc.name, "eka")
?filter={"key":"name","val":"leon","op":"ew"}           // RIGHT(doc.name, CHAR_LENGTH("leon")) == "leon"
?filter={"key":"name","val":"mele","op":"contains"}     // CONTAINS(doc.name, "mele")
?filter={"key":"name","val":"(?i)^eka.*on$","op":"regex"} // REGEX_TEST(doc.name, "(?i)^eka.*on$")
?filter={"key":"role","val":["admin","owner"],"op":"in"}
```

### A missing value is under no maximum

ArangoDB ranks `null` below everything: `doc.width <= 1000` is true of a document without a width. A filter that only gives a **maximum** — `lt`, `le`, a `between` without `min` — therefore asks for a value too:

```jsonc
{"key":"width","op":"le","val":1000}
// FILTER (doc.width > null && doc.width <= @val)
```

| Document | `le 1000` | `not` of `le 1000` | `eq null` |
|---|---|---|---|
| `{ "width": 800 }` | ✓ | ✗ | ✗ |
| `{ "width": 4000 }` | ✗ | ✓ | ✗ |
| `{ "width": null }`, `{ }` | ✗ | ✓ | ✓ |

- **Wherever a comparison is written**: a number, a date, a text, a sub-document, a relation, a join, and the [facets](facets.md#op-operators).
- **In a list, element by element**: `any.lt`, `all.le`, `none.lt`, their `quant` form and the conditions of a `match` count an element without a value as one that is **not** under the maximum. So `all.le` leaves out a list that holds one, and `none.lt` keeps it.
- **A negation keeps the documents without a value**: the condition is false for them, its opposite is true. To leave them out as well, prefer `gt` or `ge`.
- **`{"op":"le","val":null}` answers nothing**: nothing is at most "nothing". The documents without a value are asked for with `{"key":"width","val":null}`.
- **`ne` and `nin` do not change**: a document without a value is indeed "different from 800".

**With an `alt`, the transformed value is the one that counts.** `["coalesce",0]` gives `0` to a document without a width: it answers `le 1000`, as asked. Beware, several AQL functions turn a missing value into one by themselves: `lower`, `upper` and `trim` make an empty text of it, `round`, `floor`, `abs` and `count` answer `0`. A document without a name therefore answers `{"key":"name","op":"lt","val":"m","alt":"lower"}`. To leave it out, add `{"key":"name","op":"ne","val":null}`.

The condition is written `> null` rather than `!= null`: an index reads it as the start of the range, and does not walk the documents without a value.

### The `between` operator (range)

`between` compares a field to an **inclusive range** via the **`min`** and **`max`** keys (no `val`). Available for the **number**, **string** and **date** types:

```jsonc
{"key":"price","op":"between","min":10,"max":50}
// FILTER (doc.price >= @min && doc.price <= @max)
```

**Bound omission — the semantics depend on the type:**
- **number / string**: an omitted bound is **dropped** → one-sided comparison.
  ```jsonc
  {"key":"price","op":"between","max":50}   // FILTER (doc.price > null && doc.price <= @max)
  {"key":"price","op":"between","min":10}   // FILTER doc.price >= @min
  ```
- **date**: an omitted bound resolves to **now** → the range stays two-sided.
  ```jsonc
  {"key":"created","op":"between","min":"2024-01-01"}
  // FILTER (doc.created >= @min && doc.created <= DATE_ISO8601(DATE_NOW()))
  ```

**Timezone (`tz`)**: for a date, the JSON `tz` applies to **both bounds**:
```jsonc
{"key":"created","op":"between","min":"2024-01-01","max":"2024-12-31","tz":"Europe/Paris"}
// FILTER (doc.created >= DATE_LOCALTOUTC(@min,@tz) && doc.created <= DATE_LOCALTOUTC(@max,@tz))
```

An unknown timezone answers `400`, with its name in the message ; an empty one (`null`, `""`) is no timezone.

**No bound — no constraint.** An unfilled range widget expresses nothing, so `between` emits **no clause** and the filter is simply dropped:

```jsonc
{"key":"price","op":"between"}                       // no clause
{"key":"price","op":"between","min":null,"max":null} // no clause — the same thing
```

> ⚠ **A bound is a VALUE, not a key.** Both spellings above mean the same: nothing filled in. `{"min":null}` is not a bound, and a null bound beside a real one does not add a second — `{"min":10,"max":null}` stays a one-sided comparison.
>
> On a **date**, the "until now" default only applies when **at least one** real bound is given: with none, there is nothing for it to complete.

The compared field stays `alt`-aware (e.g. `"alt":"abs"` → `(ABS(doc.price) >= @min && …)`).

### `distance` operator (geolocation)

Reserved for the [`FilterType::GEO`](#filter-types) type. It filters documents by their **distance** (in meters) to a reference point. The `val` value carries the **point** in Schema.org `GeoCoordinates` form (`{ latitude, longitude }`, short aliases `lat`/`lng`/`lon` accepted); the **radius** reuses the **`min`/`max`** keys — exactly like `between`:

```jsonc
// within a 5 km radius
{"key":"geo","op":"distance","val":{"latitude":48.8566,"longitude":2.3522},"max":5000}
// FILTER (DISTANCE(doc.geo.latitude, doc.geo.longitude, @lat, @lng) >= 0 && DISTANCE(…) <= @max)
```
```jsonc
// ring between 1 km and 5 km
{"key":"geo","op":"distance","val":{"latitude":48.8566,"longitude":2.3522},"min":1000,"max":5000}
// FILTER (DISTANCE(...) >= @min && DISTANCE(...) <= @max)
```

`op` may be omitted (the `geo` type implies `distance`). **A radius is required**: with neither `min` nor `max` — or with null bounds — the request answers `400`, as it does for another operator, an incomplete point, or a coordinate or a radius that is not a number (`"5000"` is a text). A document **without coordinates never answers**: its distance is `null`, which AQL ranks below every number, so the lower bound is `0` when the request gives none. The sub-attributes read are `<key>.latitude` / `<key>.longitude` (Schema.org); `DISTANCE` operates on two scalars, so the predicate is **index-accelerated** as soon as a two-field [`GeoIndex`](../clients/indexes.md) covers them. See the [geospatial functions](../aql/aql-functions-geo.md) catalog.

**At any depth.** A `geo` declared inside a sub-record is filtered with the dotted key, and compiles the same thing against the reference reached:

```jsonc
{"key":"address.geo","op":"distance","val":{"latitude":48.8566,"longitude":2.3522},"max":5000}
// FILTER (DISTANCE(doc.address.geo.latitude, doc.address.geo.longitude, @lat, @lng) >= 0 && DISTANCE(…) <= @max)
```

> **Filtering ≠ sorting.** `distance` keeps the documents within a radius, without ordering them. To rank them from nearest to farthest, see [Distance sorting](sort.md#distance-sorting-near).

## Filter types

Each filterable field is typed via `FilterType::*` in the model's `AQL::FILTERS` declaration. The type **determines** how the value is validated and which subset of `alt` is compatible.

| Type | Server-side validation | Useful operators | Compatible `alt` examples |
|---|---|---|---|
| `FilterType::STRING` | Non-empty string | `eq`, `ne`, `like`, `in`, `nin` | `lower`, `upper`, `trim`, `substring`, `length`, `md5` |
| `FilterType::NUMBER` | Integer or float | `eq`, `ne`, `gt`, `ge`, `lt`, `le`, `in`, `nin` | `abs`, `rnd`, `ceil`, `floor` |
| `FilterType::DATE` | ISO 8601 or Unix timestamp ms | `eq`, `ne`, `gt`, `ge`, `lt`, `le` | `dateYear`, `dateMonth`, `dateDayOfWeek`, `dateFormat` |
| `FilterType::BOOL` | `true` / `false` ; `null` = the documents without a value. Anything else, `"true"` and `1` included: `400` | `eq`, `ne` | None (booleans aren't transformable) |
| `FilterType::ARRAY` | JSON array | `eq`, `in`, `nin`; quantified operators | `count`, `length`, `first`, `last`, `sum`, `avg` |
| `FilterType::GEO` | `{ latitude, longitude }` object (Schema.org) | `distance` (`val` = point, `min`/`max` = radius m) | None (see [`distance` operator](#distance-operator-geolocation)) |
| `FilterType::VIRTUAL` | No AQL clause emitted | — | Special case: see [filter-internal.md](filter-internal.md) |

```php
// DI-side declaration
AQL::FILTERS =>
[
    Prop::ACTIVE     => FilterType::BOOL   ,
    Prop::CLIENT_ID  => FilterType::STRING ,
    Prop::CREATED    => FilterType::DATE   ,
    Prop::IDENTIFIER => FilterType::STRING ,
    Prop::PRICE      => FilterType::NUMBER ,
    Prop::VALUES     => FilterType::ARRAY  ,
]
```

## `alt` transformations

The `alt` key applies an AQL function to `doc.<key>` **before** comparison. It is the HTTP equivalent of the [PHP-side AQL functions](../aql/aql-functions-strings.md) — but exposed as a short string.

### Supported syntaxes

```jsonc
// Simple function without parameter
{"key":"name","val":"john","alt":"lower"}
// FILTER LOWER(doc.name) == "john"

// Function with parameters
{"key":"code","val":"ABC","alt":["substring", 0, 3]}
// FILTER SUBSTRING(doc.code, 0, 3) == "ABC"

// Function chain (left to right, inner to outer)
{"key":"email","val":"john","alt":["trim","lower"]}
// FILTER LOWER(TRIM(doc.email)) == "john"

// Mixed chain (parameterized + simple functions)
{"key":"code","val":"ABC","alt":["trim",["substring",0,3],"upper"]}
// FILTER UPPER(SUBSTRING(TRIM(doc.code), 0, 3)) == "ABC"
```

Evaluation order is **inner-to-outer**: the first array element is applied first, the last is applied last.

### ⚠ A parameter supplied by a request is a **value**

**The situation.** A transformation parameter went straight into the query text. A client could therefore close the call and write the rest themselves:

```
?filter={"key":"name","alt":["split","a) RETURN doc //"]}
```

As of **1.6.0**, a parameter supplied by a request is no longer written into the query: it is **bound**, as the compared value always has been.

| | What reaches the server |
|---|---|
| the text | `SPLIT(doc.name,@q_482913,0)` |
| the values | `{ "q_482913" : "a) RETURN doc //" }` |

The server reads the sentence first — the grammar is fixed at that point — and **then** fills the hole. What the hole holds can no longer be part of it.

**First consequence: no more quoting.**

```jsonc
// before — the parameter went through raw, you had to quote it yourself
{"key":"name","alt":["like","\"jean%\""]}

// now — a value is a value
{"key":"name","alt":["like","jean%"]}
```

**Second consequence: a parameter can no longer name a field.**

| Asked from a URL | Result |
|---|---|
| `alt:["like","doc.pattern"]` | looks for the **text** `doc.pattern`, not the field |

Comparing a field to another field is still possible — it is a model decision, not a request one. In code, sign the chain with `trustedAlt()`.

**The situation.** Each record holds a name and the pattern it must follow. Only the records whose name follows its pattern are wanted.

| `_key` | `name` | `pattern` |
|---|---|---|
| `p1` | `Alice` | `A%` |
| `p2` | `Bob` | `A%` |

```php
use function oihana\arango\db\helpers\trustedAlt;

$this->injectFilter( $init , 'name' , true , alt: trustedAlt( [ 'like' , 'doc.pattern' ] ) ) ;
// FILTER LIKE(doc.name,doc.pattern) == @value   → p1
```

`like` answers `true` or `false`: the value to compare is therefore `true`. With `false`, you get `p2`.

`alt` takes here every form of this page: `'lower'`, `[ 'left' , 3 ]`, a list of functions, or an object for both sides. Without a signature, their parameters are bound like those of a request.

- ⚠ **Never sign a chain received from a client.** Its parameters would be written as they are in the query.

A **list** and an **object** are bound like a text, whole: `["push",["a","b"]]` gives `PUSH(doc.tags,@q_482913)`.

**What is not bound, and why.** Two entries check their parameter, then write it themselves:

| Entry | What it accepts |
|---|---|
| `percentile` | a position, and one of two method names |
| `pluck` | an attribute name |

Numbers, booleans and `null` are not bound either: they cannot carry AQL.

**Where the rule applies.** Everywhere a request may supply a string: `?filter=` (both sides, plus the date filters and the `[*]` expansion), `?group={"alt":…}`, and the `{op,val,alt}` object of [`?facets=`](facets.md) — including when it **overrides** an `alt` declared on the facet. A chain declared in your own code (`Field::ALTERS`, `Facet::ALT`) keeps the interpolation.

### Applying `alt` to the value (symmetric comparison)

By default `alt` wraps only the **field** (left side): `LOWER(doc.email) == @v`. The value stays raw — which prevents, for instance, a case-insensitive equality. The **object form** applies the transformation to **both sides**:

```jsonc
// Object form: one chain per side
{"key":"email","val":"JEAN@X.COM","alt":{"key":"lower","val":"lower"}}
// FILTER LOWER(doc.email) == LOWER(@v)

// val:true → mirror: applies the field-side chain to the value side too
{"key":"email","val":"JEAN@X.COM","alt":{"key":"lower","val":true}}
// FILTER LOWER(doc.email) == LOWER(@v)

// the mirror also works on a function chain
{"key":"name","val":" John ","alt":{"key":["trim","lower"],"val":true}}
// FILTER LOWER(TRIM(doc.name)) == LOWER(TRIM(@v))

// each side is independent: here, only the value is transformed
{"key":"email","val":"JEAN@X.COM","alt":{"val":"lower"}}
// FILTER doc.email == LOWER(@v)
```

When the **value is an array** (e.g. `op:in`), the chain is applied to **each element** via an inline projection, without changing the *bind* (which still holds the whole array):

```jsonc
{"key":"category","op":"in","val":["TECH","NEWS"],"alt":{"key":"lower","val":true}}
// FILTER LOWER(doc.category) IN @v[* RETURN LOWER(CURRENT)]
```

> ⚠️ **Extractors vs normalizers.** For an **extractor** (`dateYear`, `count`, `length`…), the supplied value is *already* the target (`val:2024`): keep the string form `alt:"dateYear"` (field side only). For a **symmetric normalizer** (`lower`, `trim`, `abs`, `dateDay`…), use the object form or `val:true`. **You** decide via the form — there is no automatic classification.

100% backward compatible: the string and list forms (`"lower"`, `["trim","lower"]`) keep acting on the field only.

### On nested filters (array expansion `[*]` and `match`)

> 🚨 **A sub-field the list does not declare is refused**, in the direct form as in the `match`: `400`, `The filter key "zzz" is not filterable at "attachments[*]".` The direct form (`attachments[*].zzz`) used to compile `CURRENT.zzz == @v` unchecked and answer an empty page in `200`. **A list declared without sub-filters stays free**: there is nothing to check against, in either form.

`alt` also applies **inside** array expansions. For a key `field[*].subField`, it wraps the inline condition `CURRENT.<subField>` (and its value):

```
?filter={"key":"contactPoint[*].email","val":"ADMIN@ACME.COM","alt":{"key":"lower","val":true}}
// LENGTH(doc.contactPoint[* FILTER LOWER(CURRENT.email) == LOWER(@v)]) > 0
```

For a `match` condition (several sub-fields on the same element), `alt` applies **globally to every sub-field** (same rule as complex facets):

```
?filter={"key":"additionalProperty[*]","match":{"propertyID":"X","value":"Y"},"alt":{"key":"lower","val":true}}
// LENGTH(doc.additionalProperty[* FILTER LOWER(CURRENT.propertyID) == LOWER(@0) && LOWER(CURRENT.value) == LOWER(@1)]) > 0
```

The leaves of **edge / join / document** traversals (`seller.name`, …) already inherit `alt` through the underlying flat filter. The **structural join key** (`j.id == doc.x`) stays **raw**.

### Catalog by category

> For the signature and detailed semantics of each function, see [String functions](../aql/aql-functions-strings.md), [Date functions](../aql/aql-functions-dates.md), [Numeric functions](../aql/aql-functions-numerics.md), [Array functions](../aql/aql-functions-arrays.md). This page lists their URL-side exposed versions.

Most parameters are optional and fall back to a default. Four are not, and are marked
**(required)** in the tables below.

Three expect a second operand AQL cannot invent — there is no position of nothing, no similarity
with nothing and no distance to nothing. Omitted, `position`, `cosSimilarity` and `levenshtein`
**refuse** with a `ValidationException` naming the function and the operand:

```
?filter={"key":"name","alt":["levenshtein"],"op":"le","val":2}
→ The "levenshtein" function requires a comparison value.
```

The noise is deliberate. Staying silent would let the transformation vanish and the comparison
quietly change meaning: `LEVENSHTEIN_DISTANCE(doc.name,"Doe") <= 2` becomes `doc.name <= 2` —
a well-formed answer, in `200`, matching nothing.

The fourth, `pluck`, refuses with a `ValidationException` too, but through its attribute-name
guard — its parameter is a **field name**, not a value, and the empty string is not one:
`Invalid AQL attribute name: ""`.

#### A name the catalog does not carry is **refused**

A function name is a closed identifier: it appears in the tables below, or it does not exist. An
unknown name asked for nothing useful — it simply **vanished**, and the comparison ran on the raw
field.

The situation: the caller wants the appointments of ISO week 34, and mistypes the name
(`dateIsoWeek` is spelled in full).

```
?filter={"key":"startDate","val":34,"alt":"iw"}
```

| | Answer |
|---|---|
| Before | `doc.startDate == @v` — **no date is ever equal to `34`**: empty page, `200`, no hint |
| Now | `400` — `The alt function "iw" is not supported.` |

**Every link** of a chain is checked, not only the first:
`["trim",["substring",0,3],"lowr"]` is refused on `lowr`. Shapes that name no function at all are
refused too: `"alt":[]`, `"alt":""`, `"alt":42`.

Who wrote the chain decides which fault it is — and therefore which answer:

| Origin of the chain | Answer |
|---|---|
| A request (`?filter=`, `?group=`, `?facets=`) | `400` — the caller fixes their URL |
| A model declaration (`Field::ALTERS`, `Field::WHEN`, `Facet::ALT`, an `AQL::FILTERS` entry) | `500` — the code is what is wrong, and no URL will fix it |

> ⚠️ **One position escapes the check.** In `["trim","lowr","lower"]` the second element is read
> as a **parameter** of `trim` — exactly as it is in the legitimate `["trim","-"]`, which means
> "strip dashes". The two notations are strictly identical, so a name mistyped in that position
> stays silent: it becomes a parameter, and the tail of the chain is dropped. Write the chain
> with its links nested — `["trim",["substring",0,3],"lower"]` — and every link becomes
> checkable again.

An unknown **key** follows the same rule: `400`, the key named, and the path it was looked up
under when nested. It used to be ignored in silence, on the grounds that it returned "*more*
results, never a wrong one" — wrong as soon as a `limit` truncates: the page that comes back is
then the first of the file, not the one asked for.

#### Strings

| `alt` | Effect | Parameters |
|---|---|---|
| `lower` | Lowercase | — |
| `upper` | Uppercase | — |
| `trim` | Removes whitespace from both sides | `type` optional (0=both, 1=left, 2=right) |
| `ltrim` | Removes from the left | `chars` optional |
| `rtrim` | Removes from the right | `chars` optional |
| `substring` | Sub-string | `start`, `length` (optional) |
| `left` | N leftmost characters | `length` |
| `right` | N rightmost characters | `length` |
| `concat` | Concatenates | `...strings` |
| `concatSeparator` | Concatenates with separator | `separator`, `...strings` |
| `length` | String length | — |
| `charLength` | Character count (UTF-8) | — |
| `contains` | Contains substring | `search`, `caseInsensitive` |
| `startsWith` | Starts with | `prefix` |
| `findFirst` | First-occurrence position (`-1` when absent) | `search`, `start`, `end` — the whole text by default |
| `findLast` | Last-occurrence position (`-1` when absent) | `search`, `start`, `end` — the whole text by default |
| `split` | Split into array | `separator`, `limit` |
| `md5` / `sha1` / `sha256` / `sha512` | Hexadecimal *hash* | — |
| `fnv64` | Hexadecimal fingerprint | — |
| `toBase64` | Base64 encoding | — |
| `toHex` | Hex encoding | — |
| `encodeURIComponent` | URL encoding | — |
| `soundex` | English phonetic fingerprint | — |
| `levenshtein` | Levenshtein distance | `compare` **(required)** |

The `limit` of `split` is optional, and omitting it splits the whole value:
`["split", ","]` over `"a,b,c"` returns `["a","b","c"]`. An explicit limit is passed through as
written — `0` included, which AQL reads as "keep nothing": `["split", ",", 0]` returns `[]`.

#### Numeric

| `alt` | Effect | Parameters |
|---|---|---|
| `abs` | Absolute value | — |
| `ceil` | Upper rounding | — |
| `floor` | Lower rounding | — |
| `rnd` | Rounding | — |
| `sqrt` | Square root | — |
| `pow` | Power | `exponent` |
| `exp` / `exp2` | Exponential | — |
| `log` / `log10` / `log2` | Logarithms | — |
| `sin` / `cos` / `tan` | Trigonometry | — |
| `asin` / `acos` / `atan` | Inverse trigonometry | — |
| `atan2` | Two-argument arctangent | `x` |
| `cosSimilarity` | Cosine similarity between two arrays | `y` **(required)**, a list of numbers |
| `deg` | Converts radians → degrees | — |
| `rad` | Converts degrees → radians | — |

#### Arrays

| `alt` | Effect | Parameters |
|---|---|---|
| `count` / `length` | Element count | — |
| `countDistinct` | Distinct element count | — |
| `sum` | Sum | — |
| `avg` | Average | — |
| `min` / `max` | Min / Max | — |
| `median` | Median | — |
| `percentile` | Percentile | `position` (0-100, `50` by default), `method` (`rank` by default, or `interpolation`) |
| `product` | Product | — |
| `first` / `last` | First / last element | — |
| `nth` | Element at position N | `position` |
| `pluck` | Project an array of objects onto a single sub-field | `field` **(required)** |
| `position` | Position of a value | `search` **(required)**, `returnIndex` |
| `reverse` | Reverse order | — |
| `sorted` | Sort | — |
| `sortedUnique` | Sort and deduplicate | — |
| `unique` | Deduplicate without sorting | — |
| `slice` | Extract a portion | `start`, `length` |

##### `pluck` — aggregate one field of an array of objects

Aggregates (`avg`, `sum`, `min`, `max`, `count`…) operate on an array of **scalars**. But a property is often an array of **objects** (order lines, readings…). `pluck` projects that array of objects onto **a single sub-field** before the aggregate. It relies on AQL's native inline projection `array[* RETURN CURRENT.<field>]` — the read-only sibling of the inline filter `[* FILTER …]`.

Chained with an aggregate, it lets you filter on, say, the **average basket** of an order whose lines are `{price, quantity}` objects:

```jsonc
// "orders whose average line price is ≥ 100"
{"key":"items","op":"ge","val":100,"alt":[["pluck","price"],"avg"]}
// FILTER AVERAGE(doc.items[* RETURN CURRENT.price]) >= @v
```

A few variations, to show the flexibility (`pluck` composes with any aggregate):

```jsonc
{"key":"items","op":"gt","val":1000,"alt":[["pluck","price"],"sum"]}    // total order amount > 1000
{"key":"items","op":"le","val":5,"alt":[["pluck","quantity"],"max"]}    // no line with more than 5 units
{"key":"readings","op":"ge","val":18,"alt":[["pluck","temp"],"median"]} // median reading temperature ≥ 18
```

The sub-field may be a **nested object path** (dotted notation), e.g. when each line carries an `offer` sub-object:

```jsonc
{"key":"items","op":"ge","val":100,"alt":[["pluck","offer.price"],"avg"]}
// FILTER AVERAGE(doc.items[* RETURN CURRENT.offer.price]) >= @v
```

> 🔒 The sub-field name (`price`, `offer.price`…) comes from the URL: it is validated by [`assertAttributeName`](helpers.md#injection-guard--isattributename--assertattributename) before interpolation — a dangerous name fails the filter, nothing reaches the AQL. *(A sub-field that is itself an array — `offers[*].price` — is not handled yet.)*

#### Dates

| `alt` | Effect | Parameters |
|---|---|---|
| `dateYear` / `dateMonth` / `dateDay` | Date component | — |
| `dateHour` / `dateMinute` / `dateSecond` / `dateMillisecond` | Time component | — |
| `dateDayOfWeek` | Day of the week (0-6, Sunday=0) | — |
| `dateDayOfYear` | Day of the year (1-366) | — |
| `dateDaysInMonth` | Days in the month | — |
| `dateIsoWeek` | ISO week (1-53) | — |
| `dateIsoWeekYear` | ISO week year | — |
| `dateQuarter` | Quarter (1-4) | — |
| `dateLeapYear` | Leap year | — |
| `dateAdd` | Add a duration | `amount`, `unit` |
| `dateSubtract` | Subtract a duration | `amount`, `unit` |
| `dateDiff` | Difference between two dates | `date2`, `unit` |
| `dateTrunc` | Truncate to unit | `unit` |
| `dateFormat` | Format the date | `format`, `useUTC` |
| `dateISO8601` | ISO 8601 format | — |
| `dateTimeStamp` | Unix timestamp (ms) | — |
| `dateLocalToUTC` / `dateUTCToLocal` | Timezone conversion | `timezone` |
| `yesterday` / `tomorrow` | Relative date | — |

Units accepted by `dateAdd`, `dateSubtract`, `dateDiff`, `dateTrunc`: `year`, `month`, `week`, `day`, `hour`, `minute`, `second`, `millisecond` (match the `DateUnit` enum).

Called without a parameter, these three fall back to a default: `dateFormat` to ISO 8601 (`%z`),
`dateLocalToUTC` to `UTC`, `dateUTCToLocal` to `Europe/Paris`. A timezone **declared on the
model** is written between AQL double quotes (`'"Europe/Berlin"'`): without them ArangoDB reads a
collection name and rejects the query. A timezone **coming from a request** is bound, so there is
nothing to quote ; an unknown one answers `400`.

#### Conditional

| `alt` | Effect | Parameters |
|---|---|---|
| `coalesce` / `notNull` | First non-`null` value (= SQL `COALESCE`) | `...default values` |

`coalesce` (alias `notNull`) wraps the field in an AQL `NOT_NULL(...)` to **substitute a default value when the field is missing or `null`**, before the comparison:

```jsonc
// "discount == 0" treating a missing field as 0
{"key":"discount","op":"eq","val":0,"alt":[["coalesce",0]]}
// FILTER NOT_NULL(doc.discount, 0) == @v   →  documents with no `discount` match 0
```

You may pass **several** fallbacks (first non-`null` wins): `alt:[["coalesce", "doc.fallback", "N/A"]]`… but note:

> 🔒 The default values come from the URL: they are **always literal data** — a text, a list or an object is bound, a number, a boolean or `null` is written as it is. A default therefore **cannot** reference another field (`doc.other`) or a function: this is deliberate.

## Complex conditions

### Condition array (AND by default)

```jsonc
?filter=[
    {"key":"active","val":true},
    {"key":"role","val":"admin"},
    {"key":"created","val":"2026-01-01","op":"ge"}
]
// FILTER doc.active == @active && doc.role == @role && doc.created >= @created
```

All conditions in the array are joined by `&&`. This is the most common form.

### OR logic — an `["or", …]` group

To combine with `||`, write a **group**: a list whose first element is the operator.

```jsonc
?filter=[
    "or",
    {"key":"role","val":"admin"},
    {"key":"role","val":"owner"}
]
// FILTER (doc.role == @role_1 || doc.role == @role_2)
```

Accepted operators are those of the `FilterLogic` enum: `and` (the one of a list without operator), `or` and `not`. `not` takes **a single** condition — to negate several, negate a group: `["not", ["or", a, b]]`.

> ⚠️ **The `{"logic":"or","conditions":[…]}` form does not exist.** It used to be shown here, with the AQL it was meant to produce, but the library never compiled it: the filter was **dropped**, and the whole collection came back in `200`. It is now **refused** (`400`), with a sentence recalling the group form.

### Nesting

Groups nest recursively:

```jsonc
?filter=[
    {"key":"active","val":true},
    ["or", {"key":"role","val":"admin"}, {"key":"role","val":"owner"}]
]
// FILTER doc.active == @active && (doc.role == @role_1 || doc.role == @role_2)
```

### Several conditions in PHP

A group is written as in JSON: a list, whose first element may be the operator.

**The situation.** We want the users of Nantes, and those who came at least ten times.

```php
use oihana\arango\enums\Arango ;
use oihana\arango\models\enums\filters\FilterLogic ;

$users->list
([
    Arango::FILTER =>
    [
        FilterLogic::OR ,
        [ 'key' => 'city'   , 'val' => 'Nantes' ] ,
        [ 'key' => 'visits' , 'op' => 'ge' , 'val' => 10 ] ,
    ] ,
]) ; // Alice and Zoé
```

**The situation.** A form offers two criteria, and the user may leave either one empty. We add one condition for each criterion filled in:

```php
$filter = [] ;

if ( $city !== null )
{
    $filter[] = [ 'key' => 'city' , 'val' => $city ] ;
}

if ( $minimum !== null )
{
    $filter[] = [ 'key' => 'visits' , 'op' => 'ge' , 'val' => $minimum ] ;
}

$users->list( [ Arango::FILTER => $filter ] ) ;
```

| `$city` | `$minimum` | What I get |
|---|---|---|
| `'Lyon'` | `10` | Alice: both conditions are required |
| `'Lyon'` | `null` | Alice and Bob |
| `null` | `null` | all three: an empty list is not a filter |

**The pitfall.** A list that starts with `FilterLogic::OR` and holds no condition is refused (`400`). Add the operator only when there are conditions to join.

## DI declaration (`AQL::FILTERS`)

Each `Documents` model declares the filterable keys in `AQL::FILTERS`. A key absent from this list is **refused** URL-side (`400`, the key named) — this guarantees a client cannot filter on a field the developer hasn't explicitly exposed, and that it knows.

### What is refused, and what yields `null`

| The request says | Answer |
|---|---|
| a key the level does not declare — `{"key":"country"}`, `{"key":"address.country"}` | `400` — `The filter key "country" is not filterable at "address".` |
| a segment speaking the grammar without naming a key — `{"val":"x"}` | `400` — `A filter segment names no key.` |
| the `[*]` marker against the type — `employee.name` for an `EDGES`, `company[*].name` for a `JOIN` | `400` — `The filter key "employee" is a list : write it "employee[*]".` |
| a path that goes on under a **leaf** — `code.id` where `code` is a string | `400` — `The filter key "code" is not an object : write it "code".` |
| a sub-field a **list** does not declare — `attachments[*].zzz`, or `zzz` in its `match` | `400` — `The filter key "zzz" is not filterable at "attachments[*]".` (the `match` used to answer `500`) |
| a filter on a model declaring no `AQL::FILTERS` | `400` — the key named, or `No filter is accepted here : the model declares no filterable key.` |
| an unknown operator or `alt` function | `400` — see above |
| a filter speaking no grammar — `{"agee":1}`, `{"age":{"$gte":30}}`, `{"logic":"or","conditions":[…]}` | `400` — `The filter {"agee"} speaks no filter grammar : name the field with "key" — … — or write a group as a list — ["and"\|"or"\|"not", …].` |
| a filter or a group member that is neither an object nor a list — a JSON string, `42`, `null` | `400` — `A filter is a segment {"key":…} or a group ["and"\|"or"\|"not", …] : string given.` |
| a group without a condition — `["or"]`, `["not"]` | `400` — `The filter group "or" holds no condition.` |
| an unknown group operator — `["xor", …]` | `400` — `Unknown filter group operator "xor" — expected one of: and, not, or.` |
| a `not` of several conditions — `["not", a, b]` | `400` — `The filter group "not" takes a single condition : …` (it produced AQL the server refused) |
| a bound with neither `min` nor `max` | `null` — no constraint expressed, not a fault |
| the init of a list **without** a filter (`limit`, `offset`…), `?filter=[]`, `?filter={}` | `null` — it is not a filter |

A **declared** key under a form the library cannot compile — neither a `FilterType` constant, nor a callable, nor an array carrying `AQL::TYPE` — is the **model's** fault, not the caller's: `ValidationException`, `500`, the message names the declaration. Inside an `and` / `or`, a refused child refuses the whole group — whether it names an unknown key or speaks no grammar at all: it no longer vanishes and loosens the others.

```php
use oihana\arango\models\enums\filters\FilterType ;

AQL::FILTERS =>
[
    Prop::ACTIVE     => FilterType::BOOL   ,
    Prop::CLIENT_ID  => FilterType::STRING ,
    Prop::CREATED    => FilterType::DATE   ,
    Prop::IDENTIFIER => FilterType::STRING ,
    Prop::PRICE      => FilterType::NUMBER ,
    Prop::VALUES     => FilterType::ARRAY  ,
]
```

A function returns the whole condition. The library puts it between parentheses: an `||` escapes neither the other conditions of the list, nor a `not`. `null` sets no condition.

```php
'listed' => fn( array $init , ?array &$binds , string $docRef ) :string
    => "$docRef.open == true || $docRef.pinned == true"
```

Convention: `AQL::FILTERS` is a subset of `AQL::FIELDS` — only fields actually exposed get filtered. An asymmetry (`FIELDS` without `FILTERS`) is legal: a returned but non-filterable field.

## Filtering through relations (edges / joins / nested documents)

`?filter=` is not limited to scalar fields of the root document. A **hierarchical key** (segments separated by `.`) lets you descend into a **nested sub-document**, or **traverse a relation** — a graph `edge` or a key-based `join` — to keep only the root documents for which **at least one** linked document satisfies the condition.

> **Scope — read this first.** The filter applies to the **document at the far end of the relation** (the target *vertex* for an edge, the referenced document for a join), **never** to the **edge's own metadata**. You can filter on `employee[*].salary` (an attribute of the employee), but **not** on an attribute stored in the edge collection (`role`, `weight`, `since`…).

### The mental model

| Key shape | Declared type | Meaning | Generated AQL (simplified) |
|---|---|---|---|
| `address.city` | `Filter::DOCUMENT` | descends into a nested object | `doc.address.city == @v` |
| `company.name` | `Filter::JOIN` | follows a key reference | `LENGTH(FOR j IN companies FILTER j._key == doc.company && j.name == @v LIMIT 1 RETURN 1) > 0` |
| `employee[*].name` | `Filter::EDGES` | traverses a graph edge | `LENGTH(FOR v IN OUTBOUND doc employee_edges FILTER v.name == @v LIMIT 1 RETURN 1) > 0` |

An edge/join is an **existence check**: "keep `doc` if there is at least one linked document that matches" (`LIMIT 1 … RETURN 1 … > 0`). A nested document, on the other hand, stays a plain condition on `doc`.

### DI declaration

Instead of a plain `FilterType`, a filterable key can take a **nested configuration**: `AQL::TYPE` says how to traverse, `AQL::FILTERS` **declares and whitelists** the filterable sub-fields at the next level. The model's relation maps (`AQL::EDGES` / `AQL::JOINS`) supply the target model and the direction (edge) or key (join).

```php
use oihana\arango\db\enums\Traversal ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\enums\filters\FilterType ;
use org\schema\constants\Schema ;
```

#### Nested document — `Filter::DOCUMENT`

```php
AQL::FILTERS =>
[
    'name'    => FilterType::STRING ,
    'address' =>
    [
        AQL::TYPE    => Filter::DOCUMENT ,        // object nested in the same document
        AQL::FILTERS =>
        [
            'city'       => FilterType::STRING ,
            'postalCode' => FilterType::STRING ,
        ],
    ],
]
```

```jsonc
{"key":"address.city","val":"Paris"}
// FILTER doc.address.city == @v

// op and alt work normally on the leaf:
{"key":"address.city","op":"like","val":"Paris%"}
// FILTER doc.address.city LIKE @v
```

The descent is recursive — `company.headquarters.address.country` is valid as long as every level is declared as `Filter::DOCUMENT` with its `AQL::FILTERS`.

#### Join (key reference) — `Filter::JOIN` / `Filter::JOINS`

```php
// "customers" model (each customer carries doc.company = _key of a company)
AQL::FILTERS =>
[
    'company' =>
    [
        AQL::TYPE    => Filter::JOIN ,            // 1 reference  → no [*]
        AQL::FILTERS => [ 'name' => FilterType::STRING ] ,
    ],
],
AQL::JOINS =>
[
    'company' => [ AQL::MODEL => CompanyModel::class , AQL::KEY => Schema::_KEY ] ,
],
```

```jsonc
{"key":"company.name","val":"Acme"}
// LENGTH(FOR j IN companies FILTER j._key == doc.company && j.name == @v LIMIT 1 RETURN 1) > 0
```

- `AQL::KEY` (default `_key`) = the field compared **in the target collection**; `doc.company` (= the segment name, or `Arango::SOURCE` when declared, followed by `Arango::PROPERTY`) = the field holding the reference **on the root document** — see [The filter reads the relation as the projection reads it](#the-filter-reads-the-relation-as-the-projection-reads-it).
- `AQL::MODEL` is **required**: a missing model throws a `RuntimeException` (a configuration error, not a client input).
- **N references** variant: `Filter::JOINS` + the `[*]` notation (see cardinality below).

#### Edge (graph edge) — `Filter::EDGE` / `Filter::EDGES`

```php
// "companies" model linked to its employees through an edge collection
AQL::FILTERS =>
[
    'employee' =>
    [
        AQL::TYPE    => Filter::EDGES ,           // N linked → [*] notation
        AQL::FILTERS =>
        [
            'name'   => FilterType::STRING ,
            'salary' => FilterType::NUMBER ,
        ],
    ],
],
AQL::EDGES =>
[
    'employee' => [ AQL::MODEL => EmployeeEdge::class , AQL::DIRECTION => Traversal::OUTBOUND ] ,
],
```

```jsonc
{"key":"employee[*].salary","op":"ge","val":50000}
// LENGTH(FOR v IN OUTBOUND doc employee_edges FILTER v.salary >= @v LIMIT 1 RETURN 1) > 0
```

- `AQL::DIRECTION` (default `Traversal::OUTBOUND`) picks the direction; `Traversal::INBOUND` traverses toward the source vertex (`from`) instead of the target vertex (`to`).
- The condition applies to the traversed **vertex** (`v.salary`), not to the edge.

### The filter reads the relation as the projection reads it

🚨 **A filter through a relation reads that relation's definition again**, through the same functions as the
projection and the count. Otherwise it retains a document by a related one the answer does not show — or retains
nothing, without an error.

| Declared on the relation | What the filter does with it |
|---|---|
| `Filter::JOINS` (a list of keys) | the key of the related document is looked up **in** the list: `j._key IN doc.tracks` |
| `Arango::PROPERTY` | appended to the field, as in the projection; on a **list of objects**, `'[*]._key'` compares `doc.refs[*]._key` |
| `Arango::SOURCE` | anchors the key (join) or the start of the walk (edge): `doc.selector.trackId` |
| `Arango::CONDITIONS` (join) | joins the key match: a masked document does not retain its parent |
| `AQL::WHERE` / `AQL::PRUNE` (edge) | the projection's scope: a vertex out of the scope does not retain its parent, and the walk stops where the projection's stops |
| `AQL::EDGE_WHERE` (edge) | the projection's edges: a related document attached by an edge of another kind does not retain its parent |
| `AQL::MIN_DEPTH` / `AQL::MAX_DEPTH` (edge) | the filter goes as deep as the projection |

```jsonc
// tracks: Filter::JOINS, CONDITIONS kind == "audio"
{"key":"tracks[*].name","val":"Intro"}
// LENGTH(FOR j IN tracks FILTER j._key IN doc.tracks && j.kind == "audio" && j.name == @v LIMIT 1 RETURN 1) > 0

// employee: Filter::EDGES, MAX_DEPTH 3, WHERE active == true
{"key":"employee[*].name","val":"Leo"}
// LENGTH(FOR v IN 1..3 OUTBOUND doc employs OPTIONS {…} FILTER v.active == true && v.name == @v LIMIT 1 RETURN 1) > 0
```

- 🔑 **The scope stays positive under every quantifier.** `CONDITIONS` and `AQL::WHERE` say which related documents
  the relation **holds**; only the condition of the request is negated under `quant: all` ("every related document
  **in the scope** satisfies the condition").
- **Two ranged edges in one filter** keep their own depths: the second depth draws a bind name of its own
  (`@maxDepth_123456`).
- ⚠️ **The walk takes the projection's options** (`order: bfs`, `uniqueVertices: global`): a vertex reached by two
  edges is counted once, as the projection shows it once — which matters under `quant: atleast`. A relation that keeps
  the edges of one kind (`AQL::EDGE_WHERE`) walks with `uniqueVertices: path`, as its projection does: an edge of
  another kind to the same vertex does not hide it.
- **Out of the filter**: a polymorphic join (`Arango::MAP`) is not traversed by a filter.

### Cardinality & the `[*]` notation

| Type | Cardinality | Key notation |
|---|---|---|
| `Filter::DOCUMENT` | 1 (nested object) | `address.city` — **without** `[*]` |
| `Filter::JOIN` | 1 reference | `company.name` — **without** `[*]` |
| `Filter::JOINS` | N references | `companies[*].name` — **with** `[*]` |
| `Filter::EDGE` | 1 linked | `manager.name` — **without** `[*]` |
| `Filter::EDGES` | N linked | `employee[*].name` — **with** `[*]` |

> **Strict rule.** The presence of `[*]` must match the plural type (`EDGES`, `JOINS`, array expansion). A mismatch — `employee.name` for an `EDGES`, or `company[*].name` for a `JOIN` — is **refused** with a `400`, and the message gives the right spelling: `The filter key "employee" is a list : write it "employee[*]".` / `The filter key "company" is not a list : write it "company", without "[*]".` The key exists, the spelling is what is off, and the refusal says so.

### Naming an object last: testing whether it is there

**The situation.** A `tickets` record keeps its resolution in an optional sub-object: `resolution: { closedAt, by }`. Filtering **inside** it always worked — `resolution.closedAt` names a field. But "which tickets have **no** resolution yet?" named no field at all, and so had no writable form.

An object **named last**, with no sub-field behind it, now tests the presence of the location itself:

```jsonc
{"key":"resolution","val":null}              // tickets with no resolution
// doc.resolution == @value

{"key":"resolution","val":null,"op":"ne"}    // tickets that have one
// doc.resolution != @value
```

It is the same sentence relations already say with [`quant`](#quantifiers-on-edgesjoins--the-quant-key) — "is there anything at the other end?" — applied to a plain sub-document.

**What "present" means exactly.** AQL reads a missing attribute as `null`, so both shapes of absence answer together, and an **empty** object counts as present:

| Stored document | `resolution == null` | `resolution != null` |
|---|---|---|
| `{ resolution: { closedAt: … } }` | ✗ | ✓ |
| `{ }` — attribute absent | ✓ | ✗ |
| `{ resolution: null }` — explicit null | ✓ | ✗ |
| `{ resolution: {} }` — **empty object** | ✗ | ✓ |

> The last row is the one that matters: the test bears on the **location**, not on its contents. A `{}` is there, so it is present — even though it says nothing.

**What does not change.** Filtering inside the object goes on exactly as before: the fix touches the terminal case only. Both usages live on the same declaration.

```jsonc
{"key":"resolution.closedAt","op":"ge","val":"2026-01-01"}   // unchanged
{"key":"resolution.audit.by","val":"grace"}                  // unchanged, at any depth
```

**Operators.** The twelve infix comparators apply (`eq`, `ne`, `in`, `nin`, …). The function forms mean nothing on an object and are **refused with a `400`**, as everywhere else:

```jsonc
{"key":"resolution","val":null,"op":"ne"}   // ✅ accepted
{"key":"resolution","val":"x","op":"sw"}    // ⛔ 400 — "starts with" means nothing here
```

**`quant` is inert here.** An object has no elements to quantify; the key is ignored and the comparison stays the same — the behaviour it already has on a scalar key.

> The counterpart for a **list** of objects is just below.

### Naming a list last: counting its elements

**The situation.** A `tickets` record keeps its attachments in a list of objects: `attachments: [{name:"a.pdf"}, …]`. Filtering **the elements** always worked — `attachments[*].name` names a field inside each of them. But "which tickets have **no** attachment?" is about no element in particular: it is about their **number**.

A list **named last**, with no sub-field behind it, now answers that question — through [`quant`](#quantifiers-on-edgesjoins--the-quant-key), **the vocabulary relations already use**:

```jsonc
{"key":"attachments[*]"}                  // at least one  -> LENGTH(doc.attachments[*]) > 0
{"key":"attachments[*]","quant":"none"}   // none          -> LENGTH(doc.attachments[*]) == 0
{"key":"attachments[*]","quant":3}        // at least three-> LENGTH(doc.attachments[*]) >= 3
{"key":"attachments[*]","quant":"all"}    // ⛔ 400 — nothing to satisfy
```

No `val`, no `op`: a cardinality is not compared to a payload. It is exactly the form a relation named last already uses (`{"key":"members[*]","quant":"none"}`), on a list stored in the document instead of one reached across an edge.

**"None" means none, however it happens to be stored.** That is the point: the caller asks one question and never has to know which of the four shapes below the record holds.

| Stored document | `quant:"none"` | default |
|---|---|---|
| `attachments: [{…},{…}]` | ✗ | ✓ |
| `attachments: []` — **empty list** | ✓ | ✗ |
| attribute **absent** | ✓ | ✗ |
| `attachments: null` | ✓ | ✗ |
| `attachments: "oops"` — **not a list** | ✓ | ✗ |

> ⚠ **That last row is not a detail.** The count is taken on the **expansion**, `doc.attachments[*]`, never on the bare attribute. `LENGTH()` of a string is its **character** count: a record storing `"oops"` would answer `4` to `LENGTH(doc.attachments)` and be selected by "at least 3 elements". Through `[*]` a non-list is an empty list and counts `0` — the honest answer. Measured on a server, both ways.

**What does not change.** Filtering the elements goes on exactly as before, at any depth:

```jsonc
{"key":"attachments[*].name","val":"a.pdf"}                       // unchanged
{"key":"resolution.steps[*].dueAt","op":"lt","val":"2026-01-01"}  // unchanged
```

**⚠ Two spellings are deliberately left out.**

- **Without the `[*]`** — `{"key":"attachments"}` — the filter is **refused** with a `400`: `The filter key "attachments" is a list : write it "attachments[*]".` That is the [strict notation rule](#cardinality--the--notation) catching it, and it is what catches the caller who simply forgot the marker. Giving that spelling a meaning of its own would turn a caught typo into a plausible page answering something else.
- **With a `match`** — `{"key":"attachments[*]","match":{…}}` — this is not a question about number but a **multi-field test on the elements**; it keeps its behaviour and its per-sub-field permission gates. **At any depth**: `{"key":"resolution.steps[*]","match":{…}}` compiles the same thing, against the reference the object traversal reached.


### Multi-level

The **relation maps** of target models are resolved automatically: if the target model declares its own `AQL::EDGES` / `AQL::JOINS`, you can chain traversals (`employee[*].department.name`). You only need to declare the **`AQL::FILTERS` tree** at each traversed level — the deeper `AQL::EDGES`/`AQL::JOINS` maps are inherited from the target model and **need not be re-declared**.

### Combining with AND / OR

Hierarchical conditions combine like any others — an array (AND by default) or the `logic` key (OR):

```jsonc
// customers at "Acme" HAVING at least one employee paid ≥ 50000
[{"key":"company.name","val":"Acme"},{"key":"employee[*].salary","op":"ge","val":50000}]
```

### Quantifiers on edges/joins — the `quant` key

By default a relation filter is an **existence** check: "keep the document if there is **at least one** linked match (satisfying the leaf)" (`LENGTH(...) > 0`). The [`quant`](#array-quantifiers--the-quant-key) key — the **same vocabulary as on arrays** — extends this to the relation's **cardinality**:

| `quant` | Meaning | Generated AQL |
|---|---|---|
| *(absent)* / `any` | at least one linked | `LENGTH(FOR v IN … doc … [FILTER <leaf>] LIMIT 1 RETURN 1) > 0` |
| `none` | no linked | `… LIMIT 1 RETURN 1) == 0` |
| `n` (integer ≥ 1) | at least n linked | `LENGTH(FOR v IN … doc … [FILTER <leaf>] RETURN 1) >= n` |
| `all` | every linked satisfies | `LENGTH(FOR v IN … doc … FILTER !(<leaf>) LIMIT 1 RETURN 1) == 0` |

**Nothing extra to configure.** `quant` is a **pure URL** key: the relation is declared exactly as in [Edge](#edge-graph-edge--filteredge--filteredges) / [Join](#join-key-reference--filterjoin--filterjoins) above — `quant` does **not** touch the DI declaration. Reminder of the declaration used by the examples below:

```php
AQL::FILTERS =>
[
    'members' =>
    [
        AQL::TYPE    => Filter::EDGES ,
        AQL::FILTERS => [ 'active' => FilterType::BOOL ] ,
    ] ,
],
AQL::EDGES =>
[
    'members' => [ AQL::MODEL => MemberEdge::class , AQL::DIRECTION => Traversal::OUTBOUND ] ,
],
```

```jsonc
// organizations with NO member (pure absence — no leaf)
{"key":"members[*]","quant":"none"}
// LENGTH(FOR v IN OUTBOUND doc member_edges LIMIT 1 RETURN 1) == 0

// organizations with no active member
{"key":"members[*].active","val":true,"quant":"none"}
// LENGTH(FOR v IN OUTBOUND doc member_edges FILTER v.active == @v LIMIT 1 RETURN 1) == 0

// organizations with at least 3 active members
{"key":"members[*].active","val":true,"quant":3}
// LENGTH(FOR v IN OUTBOUND doc member_edges FILTER v.active == @v RETURN 1) >= 3

// organizations whose members are ALL active
{"key":"members[*].active","val":true,"quant":"all"}
// LENGTH(FOR v IN OUTBOUND doc member_edges FILTER !(v.active == @v) LIMIT 1 RETURN 1) == 0
```

> **`all` is vacuously true with no relation.** An organization with **no** member satisfies `all` (nothing contradicts "all active") — consistent with `[] ALL …` in AQL. For "all active **and** at least one member", combine `all` + `any`: `[{"key":"members[*].active","val":true,"quant":"all"},{"key":"members[*]"}]`.

**Semantics & guardrails:**

- `any` / `none` / `all` keep the `LIMIT 1` short-circuit; `n` **counts** the linked matches (no `LIMIT`).
- `n` means "**at least** n" and must be **≥ 1** — "at least 0" is always true; for "no linked match" use `none`. An `n < 1` is **rejected** (`ValidationException`).
- `all` requires a **leaf condition** (otherwise "all satisfy *what*?") — without one it is **rejected** (`ValidationException`).
- An unknown `quant` is **rejected**.
- On a **join**, the structural key condition (`j._key == doc.x`) always stays positive; only the leaf is negated for `all`.

> For **aggregate** comparisons over a relation ("average of linked ≥ …", UI counts), use [`?facets=`](facets.md), not `quant`.

### `alt` on leaves

[`alt`](#alt-transformations) transformations apply normally to the compared **leaf**; the **structural join key** (`j._key == doc.x`) stays **raw**.

```jsonc
{"key":"company.name","val":"acme","alt":{"key":"lower","val":true}}
// … FILTER j._key == doc.company && LOWER(j.name) == LOWER(@v) …
```

### Performance & leniency

- Each edge/join generates a **sub-query per evaluated root document**. Reserve it for indexed relations (`_key` for a join, the edge index for an edge) and combine it with selective scalar filters **upstream** to shrink the scanned set.
- Same safeguards as everywhere: a sub-field absent from the level's `AQL::FILTERS` is **refused** with a `400`, the path named (`The filter key "zzz" is not filterable at "company".`); only **values** are bound.
- Need **UI facets** on a relation (checkboxes "linked to X", aggregates "average of linked ≥ …")? That is the job of [`?facets=`](facets.md) — see [Search & filtering](search-and-filtering.md#when-to-use-which).

## Practical cases

### Case-insensitive search

```jsonc
{"key":"email","val":"john.doe@example.com","alt":["trim","lower"]}
// FILTER LOWER(TRIM(doc.email)) == @email
```

### Format validation

```jsonc
{"key":"postalCode","val":5,"alt":"length"}
// FILTER LENGTH(doc.postalCode) == 5

{"key":"sku","val":"PRD","alt":["substring",0,3]}
// FILTER SUBSTRING(doc.sku, 0, 3) == "PRD"
```

### Temporal filters

```jsonc
// Documents created in 2026
{"key":"created","val":2026,"alt":"dateYear"}

// Documents created on a Monday
{"key":"created","val":1,"alt":"dateDayOfWeek"}

// On April 17, 2026: documents created in the last 30 days
{"key":"created","val":"2026-04-17","op":"ge","alt":["dateAdd",30,"day"]}
```

### Array filters

```jsonc
// Documents with at least 3 tags
{"key":"tags","val":3,"op":"ge","alt":"count"}

// Documents whose first tag is "featured"
{"key":"tags","val":"featured","alt":"first"}

// Documents whose score sum exceeds 100
{"key":"scores","val":100,"op":"gt","alt":"sum"}

// Documents with NO tag at all
{"key":"tags","val":0,"op":"eq","alt":"count"}
```

**An `alt` chain on a key declared as a list reads that key as a list.** It compiles against a *list-or-nothing* form, not against the bare attribute:

```
{"key":"tags","val":3,"op":"ge","alt":"count"}
  ->  COUNT((IS_ARRAY(doc.tags) ? doc.tags : [])) >= @value
```

> ⚠ **This is not cosmetic.** `COUNT()` and `LENGTH()` are the only two catalogue functions also defined **on strings** — every other one (`first`, `sum`, `min`, `unique`…) answers `null` on a value that is not a list, which is the honest answer. Those two answer the **character count** instead: a record storing `"backend"` under `tags` reported **seven tags**. Through `[*]`, a non-list is an empty list and counts `0`.
>
> The case that matters is not "at least 3" but **"none"**: `{"val":0,"op":"eq","alt":"count"}` used to **leave out** the malformed records, which are exactly the ones the question is looking for.
>
> **Nothing moves for well-formed data**: a real list passes through the guard untouched, so every function answers exactly what it answered before.

**Two spellings are deliberately left out:**

- **The `at` index** — `{"key":"tags","at":0,"alt":"upper"}` still compiles `UPPER(doc.tags[0])`. It already carries a bracket, and it answers `null` on a string anyway.
- **The comparison itself** — only the key the chain wraps is guarded. `{"key":"tags","val":["a","b"]}` and the [quantifiers](#array-quantifiers--the-quant-key) still compare `doc.tags`.

**On a key declared as a string, `count` still counts characters** — which is what it means there:

```
{"key":"name","val":4,"op":"ge","alt":"count"}   ->  COUNT(doc.name) >= @value
```

### Array quantifiers — the `quant` key

On an array field, two **orthogonal** axes combine:

| Axis | Question | Where | Values |
|---|---|---|---|
| **Comparison** | how to compare one element? | `op` (+ `val`) or `match` | `eq`, `ge`, `in`… |
| **Quantifier** | how many elements must match? | `quant` | `any` *(default)*, `all`, `none`, `n` (≥ n) |

The comparator stays in `op`; `quant` says **how many elements** of the array must satisfy it. The same `quant` key covers **both families** of arrays:

- **scalar arrays** (numbers, strings) → `doc.scores[? ALL FILTER CURRENT >= @v]`;
- **object arrays** (`reviews[*].rating`, `contactPoint[*]` + `match`) → AQL **question-mark** operator (`doc.reviews[? ALL FILTER CURRENT.rating >= @v]`).

| `quant` | Meaning | Scalar (AQL) | Object (AQL) |
|---|---|---|---|
| `"any"` *(default)* | at least **1** | `…[? ANY FILTER CURRENT <cmp> @v]` | `…[? ANY FILTER …]` |
| `"all"` | **all** | `…[? ALL FILTER CURRENT <cmp> @v]` | `…[? ALL FILTER …]` |
| `"none"` | **none** | `…[? NONE FILTER CURRENT <cmp> @v]` | `…[? NONE FILTER …]` |
| `n` *(integer)* | **at least n** | `…[? AT LEAST (n) FILTER CURRENT <cmp> @v]` | `…[? AT LEAST (n) FILTER …]` |

> **One vocabulary, and now one operator.** Both families emit the **question-mark** operator; only the condition differs (`CURRENT` for a scalar, `CURRENT.<field>` for an object).
>
> ⚠ **Scalar arrays used to use the array comparison operator** (`doc.scores AT LEAST (2) >= @v`). It reads well and it counts wrong: ArangoDB answers `true` to `AT LEAST (n)` **whenever the array holds fewer than `n` elements**, whatever they are. So "at least 3 ratings >= 4" kept every product with **fewer than 3 ratings**. `any`, `all` and `none` were correct in either spelling — measured row for row — but all four were aligned rather than leaving two shapes behind one key.
>
> `any` with `eq` or `in` is written another way, to read an index: see [A simple list](#a-simple-list--the-same-spelling).

#### Complete example — products with their customer ratings (scalar array)

```jsonc
// "products" collection
{ "_key":"A", "name":"Headset",  "ratings":[5,4,4,2] }
{ "_key":"B", "name":"Keyboard", "ratings":[5,3,2]   }
{ "_key":"C", "name":"Mouse",    "ratings":[4,4]     }
```

Need: "products that have **at least 3 ratings of 4 stars or more**".

```jsonc
?filter={"key":"ratings","op":"ge","val":4,"quant":3}
// FILTER doc.ratings[? AT LEAST (3) FILTER CURRENT >= @value]   (@value = 4)
```

| Product | ratings | ratings ≥ 4 | kept? |
|---|---|---|---|
| **A** | `[5,4,4,2]` | 5, 4, 4 → **3** | ✅ |
| B | `[5,3,2]` | 5 → 1 | ❌ |
| C | `[4,4]` | 4, 4 → 2 | ❌ |

→ Result: **only A**.

The same filter with the other quantifiers shows why the numeric quantifier is useful:

| `quant` | Meaning | AQL | Result |
|---|---|---|---|
| `"any"` | at least **1** rating ≥ 4 | `doc.ratings[? ANY FILTER CURRENT >= 4]` | A, B, C |
| `"all"` | **all** ratings ≥ 4 | `doc.ratings[? ALL FILTER CURRENT >= 4]` | C |
| `3` | **at least 3** ratings ≥ 4 | `doc.ratings[? AT LEAST (3) FILTER CURRENT >= 4]` | **A** |

`ANY` is too broad, `ALL` too strict: `n` (at least n) expresses exactly "enough qualifying elements".

```jsonc
// at least 3 values among those supplied
{"key":"scores","op":"in","val":[1,2,3],"quant":3}
// FILTER doc.scores[? AT LEAST (3) FILTER CURRENT IN @value]
```

#### Object arrays — `quant` + the question-mark operator

When each element is an **object**, the condition targets a sub-field (`reviews[*].rating`) or a multi-sub-field `match` (`contactPoint[*]`). `quant` then wraps the question-mark operator — which is what makes `ALL`/`NONE`/`AT LEAST` finally expressible (impossible with `LENGTH(...) > 0` alone):

```jsonc
// at least 3 reviews rated ≥ 4
{"key":"reviews[*].rating","op":"ge","val":4,"quant":3}
// doc.reviews[? AT LEAST (3) FILTER CURRENT.rating >= @v]

// all contacts verified
{"key":"contactPoint[*]","match":{"verified":true},"quant":"all"}
// doc.contactPoint[? ALL FILTER CURRENT.verified == @v]

// no variant out of stock
{"key":"variants[*]","match":{"stock":0},"quant":"none"}
// doc.variants[? NONE FILTER CURRENT.stock == @v]
```

> Without `quant`, an object array keeps its historical **existential** behaviour — `LENGTH(doc.reviews[* FILTER CURRENT.rating >= @v]) > 0` (at least one). A plain equality answers the same under another spelling, which an index serves: see [just below](#equality-on-an-element--the-spelling-an-index-serves). Adding `quant` breaks nothing (backward compatible). `quant` applies only to **first-level** object arrays; on a nested array (`employee[*].contactPoint[*]`) it is **ignored** (the binding level would be ambiguous) and the existential behaviour is kept.

#### Equality on an element — the spelling an index serves

**The situation.** Each parcel names the orders it carries, `orders: [ { id: "B2" }, … ]`, and we look for the parcels of one order:

```jsonc
{"key":"orders[*].id","val":"B2"}
```

A plain equality on a sub-field is written as a **membership** of the list's projection:

```aql
@v IN doc.orders[*].id
```

It is the **only** spelling ArangoDB can look up in an index declared on the element. The existential form `LENGTH(doc.orders[* FILTER CURRENT.id == @v]) > 0` says the same thing, but leaves the index to its leading columns: every document they name is read, and the list is tested in each. A limit changes nothing, since the total of the page counts every match.

The index is declared by the application, with the element at its tail:

```php
new PersistentIndex( fields : [ 'kind' , 'orders[*].id' ] )
```

| Stored document | `orders[*].id == "B2"` |
|---|---|
| `orders: [ { id: "A1" } , { id: "B2" } ]` | ✓ |
| `orders: [ { id: "B2" } , { id: "B2" } ]` | ✓, once |
| `orders: []`, `orders: null`, attribute missing, `orders: "B2"` | ✗ |
| `orders: [ { ref: "B2" } ]` — element without `id` | ✗ |
| `orders: [ { id: 22 } ]` looked up with `"22"` | ✗ — the type counts, as for `==` |

The answer is the existential form's, on each of these cases: an integration test checks it against a real ArangoDB, together with the execution plan.

**Three other spellings ask the same question**, and reach the index as well:

```jsonc
// a list of values: one IN per value, joined by ||
{"key":"orders[*].id","op":"in","val":["B2","A1"]}
// (@a IN doc.orders[*].id || @b IN doc.orders[*].id)

// quant: "any" — « at least one element », the question of the equality
{"key":"orders[*].id","val":"B2","quant":"any"}
// @v IN doc.orders[*].id

// a match on one sub-field
{"key":"orders[*]","match":{"id":"B2"}}
// @v IN doc.orders[*].id
```

- **The list is written with `||`, never `ANY IN`.** `doc.orders[*].id ANY IN @list` says the same thing, but ArangoDB does not look it up in the index: measured, as for `INTERSECTION()`.
- **An empty list** names no document: it is written `false`.
- **Duplicates go strictly**: `"22"` and `22` are two values, as for `==`.
- **A list of more than 100 values** (`FilterLookup::MAX_VALUES`) keeps the existential form, which answers the same documents without the index. The bound is measured: on 20 000 documents, ArangoDB looked every value up in the index up to 250 values, dropped the index from 255, and refused the query towards 500 (« too much nesting or too many objects »). The margin allows for the other conditions of a real query.
- **The guards of the `match` play first**, as before: an undeclared sub-field is refused, and so is a value that is not a scalar.

**Every other question keeps the existential form**, each for its reason:

- **another operator** (`ne`, `nin`, `like`, `ge`…) asks something a membership does not;
- a **`null`** value, or a list holding a `null`, an object or a list, is not one value to look up;
- an **`alt`** transforms `CURRENT`, which the index does not hold transformed;
- a **`quant`** other than `any` (`all`, `none`, a number) counts the elements, where an `IN` finds one;
- a **`match` on several sub-fields** speaks of one element, which two `IN` do not say;
- a **nested list** (`employee[*].contactPoint[*].verified`) expands into a list of lists.

#### A simple list — the same spelling

A list of strings or numbers (`tags`) follows the same rule. "Does the list hold this value?" is written with one `IN` per value:

```jsonc
{"key":"tags","op":"any.eq","val":"organic"}
// @v IN doc.tags

{"key":"tags","op":"any.in","val":["organic","local"]}
// (@a IN doc.tags || @b IN doc.tags)

{"key":"tags","val":"organic","quant":"any"}
// @v IN doc.tags
```

The index is declared with `[*]`; an index on plain `tags` is not read:

```php
new PersistentIndex( fields : [ 'tags[*]' ] )
```

The other questions keep their operator, without the index: `all.…`, `none.…`, `any.ne`, `any.gt`…, an `alt`, a `null` value, a list of more than 100 values. The documents answered are the same. The [`Facet::IN`](facets.md) facet is written the same way.

#### Declaring a sub-field of an element — flat or as an object

**The situation.** Each offer holds a `seller` object, and we filter on `seller.id`, through either spelling:

```jsonc
{"key":"offers[*].seller.id","val":"org-42"}                 // direct
{"key":"offers[*]","match":{"seller.id":"org-42"}}           // match
```

The sub-field is declared in **two ways**, and each serves **both** spellings:

```php
// flat: the whole dotted path, at the level of the list
'offers' => [ AQL::TYPE => Filter::ARRAY_EXPANSION , AQL::FILTERS => [ 'seller.id' => FilterType::STRING ] ] ,

// as an object: each segment declared inside the object of the previous one
'offers' => [ AQL::TYPE => Filter::ARRAY_EXPANSION , AQL::FILTERS =>
[
    'seller' => [ AQL::TYPE => Filter::DOCUMENT , AQL::FILTERS => [ 'id' => FilterType::STRING ] ] ,
]] ,
```

> **Why this is written down.** Each spelling had its own guard, and they did not read the declaration the same way: the direct one walked the path segment by segment and read only the object form; the `match` looked the dotted key up as is and read only the flat form. **No declaration served both**, and one of the two spellings answered `400` to a key that was declared. They now share one rule (`isDeclaredFilterPath()`).

A path neither form declares is still **refused** (`400`, `The filter key "seller.name" is not filterable…`), in both spellings. An object declared with no sub-filters is free below it, as a list declared with none is.

#### A list inside a list — the elements flattened

**The situation.** Each parcel has its stops, and each stop its barcode scans: `stops: [ { scans: [ { code: "S1" } , … ] } , … ]`. We look for the parcels that went through a given scan.

```jsonc
{"key":"stops[*].scans[*].code","val":"S1"}                  // a sub-field
{"key":"stops[*].scans[*]","match":{"code":"S1"}}            // a match
{"key":"stops[*].scans[*]","quant":"none"}                   // no scan at all
```

`doc.stops[*].scans[* FILTER …]` yields **one list per stop**. Counted as is, its length is the number of stops: a parcel with one stop and no matching scan was selected, whatever the value asked for. The elements of the inner list are therefore **filtered where they are, then flattened**, and only then counted:

```aql
LENGTH(FLATTEN(doc.stops[*].scans[* FILTER CURRENT.code == @v],1)) > 0
LENGTH(FLATTEN(doc.stops[*].scans[*],1)) == 0                // quant: none
```

- **Filtering before flattening** keeps a stop without scans out of the count: its expansion is empty, where flattening first would slip a `null` into the list.
- **Three levels** (`routes[*].stops[*].scans[*]`) flatten two levels: `FLATTEN(…,2)`.
- **The `match` on the inner list** keeps its guards: an undeclared sub-field is refused (`400`), so is a value that is not a scalar, and a sub-field locked by a permission neutralises the filter.
- **The number of elements** speaks the vocabulary of a plain list: nothing or `any` for « at least one », `none` for « not one », an integer for « at least n »; `all` is refused.
- **`quant` on a sub-field or a `match`** of the inner list has no effect: the level it would count is ambiguous.
- **No index** serves these filters: ArangoDB refuses two `[*]` in an index field.

#### Compatibility & notations

- **Recommended form**: `quant` (uniform across scalar + object).
- **Legacy aliases** (still valid) on scalar arrays: `op:"all.ge"` / `"any.ge"` / `"none.ge"` and `op:["atLeast.ge", n]` (array form, element 0 the code, element 1 the threshold).
- **`lt` and `le` are always written with the question mark**, aliases included: `op:"any.lt"` gives `doc.scores[? ANY FILTER (CURRENT > null && CURRENT < @v)]`, to [leave out the elements without a value](#a-missing-value-is-under-no-maximum).
- `quant` **absent** = legacy behaviour unchanged (default `==` / existential `LENGTH(...) > 0`).
- `n` is cast to an **integer** (injection-safe); an unknown `quant` **rejects** the filter (`ValidationException`). The field stays `alt`-aware.

#### The two `match` forms — and the three rejected traps

> An undeclared sub-field in a `match` answers `400` with the sentence any unknown key gets, the list named — it used to raise a `RuntimeException` the API turned into a `500`.

A `match` on an object array is written in **two ways**. The form you pick changes what you are allowed to express.

**Simple form** — each key is a sub-field, each value is what it must **equal** (`==` implied, all `AND`ed). Scalars only:

```jsonc
{"key":"contactPoint[*]","match":{"verified":true,"type":"home"}}
// → CURRENT.verified == true  AND  CURRENT.type == "home"
```

**`all` / `any` / `none` form** — as soon as you need an **operator** (other than `==`), a **non-scalar value** (object, range), or `OR` / `NOT` logic:

```jsonc
{"key":"offers[*]","match":{"all":[{"key":"price","op":"gt","val":0}]}}
// → CURRENT.price > 0
```

> **Why this matters.** Three malformed spellings used to produce a **valid but always-false** AQL → `total: 0` **silently**. A `0` looks like a genuine business answer: you cannot tell "nothing matches" from "I mistyped the filter". These three forms now **throw a `ValidationException`** (consistent with the *fail-closed* turn of `sort` / `group` / facets). An **unknown key** is refused likewise, with a `400` — see [What is refused](#what-is-refused-and-what-yields-null).

**Trap 1 — nested object sub-field after `[*]`** *(now auto-corrected)*

**The situation.** Each `offer` holds a `seller` object, and we filter on `seller.id`.

```jsonc
{"key":"offers[*].seller.id","val":"org-42"}
```

The dotted path after `[*]` was not recognised and fell through to `doc.offers[*].seller.id == @v` — an **array projection** compared to a scalar, **never true**. It now builds a membership of that projection, the spelling an index serves ([Equality on an element](#equality-on-an-element--the-spelling-an-index-serves)):

```aql
@v IN doc.offers[*].seller.id
```

With another operator, the inline form `LENGTH(doc.offers[* FILTER CURRENT.seller.id != @v]) > 0`.

*(A **direct** sub-field — `offers[*].priceCurrency` — already worked; only the **dotted** sub-path was broken.)*

**Trap 2 — an operator slipped into the simple form** *(rejected)*

```jsonc
// ✗ what one writes by mistake
{"key":"offers[*]","match":{"price":{"op":"gt","val":0}}}
// the {op,val} object is taken as the "value to equal" → CURRENT.price == @{op,val} → never true

// ✓ the correct form
{"key":"offers[*]","match":{"all":[{"key":"price","op":"gt","val":0}]}}
```

In the simple form, **any non-scalar value** (object or array) is refused. Even an **object equality** (`{"geo":{"latitude":48.85,"longitude":2.35}}`) must go through the `all` form (`{"all":[{"key":"geo","op":"eq","val":{…}}]}`), where a non-scalar `val` is legitimate.

**Trap 3 — an operator not wired inside a `match` (e.g. `between`)** *(rejected)*

```jsonc
// ✗ what one writes by mistake
{"key":"offers[*]","match":{"all":[{"key":"price","op":"between","val":[10,100]}]}}
// `between` (and any unrecognised operator: contains, sw, regex, or a typo)
// fell through to `==` against the raw array → CURRENT.price == @[10,100] → never true

// ✓ the correct form — two conditions bounding the range
{"key":"offers[*]","match":{"all":[{"key":"price","op":"ge","val":10},{"key":"price","op":"le","val":100}]}}
```

Inside a `match`, only the **recognised inline operators** are accepted: `eq`, `ne`, `gt`, `ge`, `lt`, `le`, `in`, `nin`, `like`, `nlike`, `match`, `nmatch`. Anything else throws a `ValidationException` instead of silently degrading to `==`.

### Hash combinations

```jsonc
{"key":"password","val":"5f4dcc3b5aa765d61d8327deb882cf99","alt":"md5"}
// FILTER MD5(doc.password) == @password
```

## Permission (`REQUIRES`)

Whitelisting *what can be filtered* (`AQL::FILTERS`) says nothing about *what may be read*. A field **hidden from reading** by a permission (`Field::REQUIRES` on the projection) yet left filterable becomes an **oracle**: `?filter={"key":"salary","op":"gt","val":1000}` includes or excludes the document by a value you may not see — and a bindable predicate lets you recover it by binary search.

**The situation.** `salary` is gated in the projection yet still declared filterable.

```php
public array $fields  = [ 'name' => true , 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
public ?array $filters = [ 'name' => FilterType::STRING , 'salary' => FilterType::NUMBER ] ;
```

The filter **inherits** the permission of the attribute it reads, whatever name `$fields` serves it under ([the field read, under all its names](../projection.md#what-a-lock-closes--the-field-read-under-all-its-names)). When refused, the predicate is **neutralised to `false`** — never dropped (dropping an AND term would loosen the result, another leak). So it composes safely in `and`/`or`/`not`:

| Context | A refusal yields | Leak? |
|---|---|---|
| `a && false` | empty branch | no |
| `a \|\| false` | `a` | no |
| `NOT false` | `true` (excludes nothing) | no |

| User **with** `hr:read` | User **without** `hr:read` |
|---|---|
| `?filter=…salary…` → normal predicate | `?filter=…salary…` → **neutralised** (no result betrayed) |

**Relations.** A relation locked at its definition (`AQL::REQUIRES` on the edge/join) cannot be filtered through: the whole traversal is neutralised. Both gates compose (logical AND).

**A list shown in part.** When the projection shows only some elements of a list (`Field::WHERE`), a filter reads those alone — see [What a request reads](conditional-fields.md#what-a-request-reads).

**On the filter definition itself.** The gate above *inherits* the projection's permission. But sometimes the projection is guarded by **another mechanism** — or deliberately always displayed — and so carries no `Field::REQUIRES`: the filter would then stay open. You then declare the permission **directly on the filter definition**, exactly as a facet carries its own.

**The situation.** `items` is always projected (no `Field::REQUIRES` on the `$fields` side), yet we only want holders of `items:filter` to filter through it.

```php
public ?array $filters =
[
    'items' => [ AQL::TYPE => Filter::ARRAY_EXPANSION , Field::REQUIRES => 'items:filter' , AQL::FILTERS => [ 'ref' => FilterType::STRING ] ] ,
] ;
```

The `Field::REQUIRES` is declared **at the root of the definition**, including for nested shapes (`AQL::TYPE` / `AQL::FILTERS`). When refused, the predicate is **neutralised to `false`** like the inherited gate — never dropped. Both gates compose (logical AND): a filter applies only if the projection **and** its own definition allow it.

| User **with** `items:filter` | User **without** `items:filter` |
|---|---|
| `?filter=…items[*].ref…` → normal predicate | `?filter=…items[*].ref…` → **neutralised** |

> A **string** definition (`FilterType::STRING`, …) or a **callable** carries no `Field::REQUIRES`: this gate does not apply to it (nothing to read). This is the **symmetry** with facets, which already read the `REQUIRES` of their own definition in addition to the one inherited from the projection.

> **Fail-open.** No `Field::REQUIRES`, or no authorizer injected → the filter applies normally (the `fields` semantics). A field **not projected** (absent from `$fields`) stays freely filterable — the "filter on data you don't display" use case. See [Field projection](../projection.md) and [Sorting](sort.md#sort-permission).
>
> **Depth.** The gate descends to the **exact leaf field**, not only the root: a sub-field of a nested document (`address.city`), a leaf **across** an edge/join (`employee[*].salary` inherits the **target model's** `Field::REQUIRES`) and an object-array sub-field (`contactPoint[*].email`, including via `match`) are all gated. A refused leaf neutralises the **whole traversal** to `false` — even under the `all`/`none` quantifier (never turned into an existence oracle).

## Best practices

### Performance and indexes

`alt` transformations **prevent index use** on the transformed field. The ArangoDB engine cannot pre-compute `LOWER(doc.email)` without applying the function to every document.

```jsonc
// WILL NOT use the 'email' index
{"key":"email","val":"john@example.com","alt":"lower"}

// Will use the 'email' index (if the value is already normalized in DB)
{"key":"email","val":"john@example.com"}
```

Golden rule: **normalize at insert time** rather than at filtering time as soon as load justifies it. Otherwise, accept the cost (reasonable for moderate volume) and use `alt` freely.

### Server-side validation

The framework validates:

- that the `key` is in `AQL::FILTERS`;
- that the `val` is compatible with the declared `FilterType` (string for `STRING`, number for `NUMBER`, ISO 8601 or ms for `DATE`, etc.);
- that the `op` operator is known;
- that the `alt` function (and its parameters) are valid.

An invalid condition is **refused** with a `400`, the fault named: unknown key, segment without a key, `[*]` marker against the type, unknown operator or function. A filter that "does nothing" only remains for an empty bound, or for a list init that carries no filter.

### Order of functions in `alt`

Order changes the result. Always **reduce data before transforming it**:

```jsonc
// Good order: substring before lower
{"alt":[["substring",0,3],"lower"]}
// LOWER(SUBSTRING(doc.x, 0, 3))

// Bad order: transforms the whole string then extracts
{"alt":["lower",["substring",0,3]]}
// SUBSTRING(LOWER(doc.x), 0, 3)
```

### Limit `alt` chain length

The longer the chain, the more expensive the generated AQL function. In practice, 2-3 transformations cover 95 % of needs.

## What a caller gets wrong

A refusal answers **`400 Bad Request`** when the request is malformed, and the message says what to
fix:

```
?filter={"key":"tags","quant":"evry","val":"x"}
→ 400  Invalid filter quantifier 'evry'. Expected one of: any, all, none, or an integer (at least n).
```

Covered: an unknown `quant` or one below 1, an `all` with no leaf condition, an operator not
recognised inside a `match`, a `match` value that is not a scalar, an unsafe sub-field name coming
from the URL, an unknown `alt` or one missing its operand,
a boolean filter that is neither `true`, `false` nor `null`, an unknown timezone, a distance without a point
or a radius, [a facet that cannot be read](facets.md#a-facet-that-cannot-be-read), and an aggregate outside the whitelist under `AggregatablePolicy::STRICT`.

> ⚠ **A refusal coming from your own declaration answers `500`** — a mistyped `Field::PATH`, an
> invalid position key, an `alt` declared in a `Field::ALTERS` that does not exist. No URL will fix
> those: answering "bad request" would send the caller hunting through their URL for a fault that
> is in your code.

**An operator used off its own ground is refused the same way.** Until 1.6.0 it became an
**equality**, in silence:

```
?filter={"key":"price","op":"sw","val":12}      ← "prices starting with 12"
→ before: doc.price == 12                        ← "prices equal to 12"
→ now:    400  Unsupported filter operator "sw". Supported here: eq, ne, gt, …
```

A handful of plausible rows, in `200`, answering a question nobody asked. An operator that
does not exist (`GT`, `>`, `zzz`) fell into the same hole. An empty page gets noticed; a
wrong page does not.

> An **absent** `op` still means `eq`: that is the documented default, and the one case
> where falling back to equality is what the caller meant. An empty string (`"op":""`) is
> treated as an absence — an unfilled `<select>` submits one, and that is an absence
> expressed, not a typo.

Under the hood the former raise a `RequestValidationException` and the latter a
`ValidationException` — the first **extends** the second, so an existing `catch` still catches both.

## See also

- [Internal filtering `AQL::CONDITIONS` + `AQL::BINDS`](filter-internal.md) — server-only conditions, `FilterType::VIRTUAL`.
- [Declaring a model](../models/declaration.md) — all the keys of a model, by use.
- [AQL functions](../aql/aql-functions-strings.md) — PHP equivalents of the transformations exposed here.
- [Glossary — Alteration](../getting-started/glossary.md#alteration-alt) — `alt` definition.
