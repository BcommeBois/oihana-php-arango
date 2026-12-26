# AQL helpers `db/helpers/`

The [`src/oihana/arango/db/helpers/`](../../../src/oihana/arango/db/helpers/) folder gathers the standalone functions that compose **AQL text fragments**: value encoding, inline document construction, expression serialization, sub-expressions of modification operations, and *field builders* for `RETURN { ... }`.

> Not to be confused with two other namesake folders:
>
> - [`db/operations/`](../../../src/oihana/arango/db/operations/) — full AQL operations (`aqlFor`, `aqlFilter`, `aqlReturn`, ...), documented in [Building an AQL query step by step](../aql/aql-building-queries.md).
> - [`db/functions/`](../../../src/oihana/arango/db/functions/) — AQL functions on the value side (`CONCAT`, `LOWER`, `DATE_NOW`, ...), documented in the [String functions](../aql/aql-functions-strings.md) and following pages.
>
> The helpers on this page work on **AQL text**: they produce strings ready to be injected into a query.

## Categories

The folder counts 32 functions, organized in five categories:

| Category | Functions | Role |
|---|---|---|
| Value encoding | `aqlValue`, `aqlString`, `aqlExpression`, `aqlDocument`, `aqlArray`, `aqlSafeArray` | Turn a PHP value into an AQL fragment. |
| Fragment composition | `aqlAssignments`, `aqlSerialize` | Serialize *key/value* pairs. |
| CUD sub-expressions | `aqlInsertExpression`, `aqlUpdateExpression`, `aqlReplaceExpression`, `aqlUpsertExpression` | Build the body of `INSERT` / `UPDATE` / `REPLACE` / `UPSERT` operations. |
| *Field builders* (`fields/`) | `aqlFields` + 12 typed `aqlField*` | Build `RETURN { key: doc.value, ... }`. |
| Searched text | `escapeLike`, `accentPattern` | Search a text as it is written, or without its accents. |
| Introspection and projection | `isAQLExpression`, `isAQLFunction`, `isAQLId`, `isAQLString`, `isAttributeName`, `assertAttributeName`, `matchesSkin`, `resolveSkinFields`, `unknownOptions` | Detect, validate and route. |

## Value encoding

### `aqlValue()` — the foundation

```php
function aqlValue( mixed $value , array $rawValues = [] ) : string
```

Turns a PHP value into an AQL expression. This is the most used function of the folder — every other directly or indirectly depends on it.

For strings, the function first attempts automatic detection: if the string looks like an **AQL expression** (function call like `CONCAT(...)`, document reference `doc.field`, *bind variable* `@var`, *document handle* `users/123`), it is returned as-is. Otherwise, it is escaped and wrapped in single *quotes*.

```php
use function oihana\arango\db\helpers\aqlValue ;

aqlValue( 'hello'       ) ;        // "'hello'"
aqlValue( 42            ) ;        // '42'
aqlValue( true          ) ;        // 'true'
aqlValue( null          ) ;        // 'null'
aqlValue( [1, 2, 3]     ) ;        // '[1,2,3]'

// Automatic detection
aqlValue( 'CONCAT("a","b")' ) ;    // 'CONCAT("a","b")' (raw)
aqlValue( 'doc.name'        ) ;    // 'doc.name'        (raw)
aqlValue( '@userId'         ) ;    // '@userId'         (raw)
aqlValue( 'users/123'       ) ;    // 'users/123'       (raw)
```

The second `$rawValues` parameter allows forcing *raw* treatment for strings that would otherwise be escaped. It lists **values** (exact strings), not keys:

```php
aqlValue( 'my_variable' )                       ; // "'my_variable'" (quoted)
aqlValue( 'my_variable' , [ 'my_variable' ] )   ; // 'my_variable'   (raw, forced)
```

> **Never for a value that comes from outside.** `ref/12` or `www.example` look like a reference, and `LENGTH(x)` like a call: they are read as code. A value received from a request, a form or a file goes through `aqlBind()`.

A float is written with all its digits (`1234567890.1234567`). An infinite number, or `NAN`, has no form in AQL: `UnsupportedOperationException`.

#### What the detection does not recognize

**The situation.** A value holds a subquery, or a computation: `(FOR x IN things RETURN x)`, `i + 1`. The detection recognizes **atoms** only — a call that starts with a known function, `doc.field`, `@bind`, `collection/key`. A compound expression or a parenthesized subquery is not one of them: it comes back **quoted**, as text.

```php
aqlValue( '(FOR x IN things RETURN x)' ) ;   // "'(FOR x IN things RETURN x)'"  (quoted)
aqlValue( 'i + 1' ) ;                        // "'i + 1'"                       (quoted)
```

This is deliberate. Recognizing `(FOR …` would turn ordinary text into code — AQL keywords are case-insensitive, so `(for sale)` would qualify — and a well-formed subquery coming from **data** would run. Declare the expression instead: `$rawValues` here, `AQL::RAW_KEYS` in `aqlDocument()` (below).

#### What the detection takes for a number

**The situation.** A value is a zero-padded code, `'01000'`, or a phone number, `'0612345678'`. PHP calls both numeric; AQL does not — the server refuses a leading zero before a digit, and a trailing dot (`'5.'`), with a syntax error that fails the **whole query**. So a numeric string is emitted raw only when it follows the AQL number grammar; any other is quoted.

```php
aqlValue( '01000' ) ;   // "'01000'"  ✓ a string          (written 01000 before : syntax error)
aqlValue( '5.'    ) ;   // "'5.'"     ✓ a string
aqlValue( '123'   ) ;   // '123'      raw : an AQL number
aqlValue( '+5'    ) ;   // '+5'       raw
aqlValue( '1e3'   ) ;   // '1e3'      raw
```

The line is the server's, checked against it on every numeric string a small grammar generates (signs, leading zeros, dots, exponents, spaces).

A string that **is** an AQL number is read as a number — the trap that stays, with no error:

| String | Written | The server reads… |
|---|---|---|
| `'123'` | `123` | a number : `FILTER doc.code == 123` misses a stored `'123'`, and `{_key:123}` is refused |
| `'12.50'` | `12.50` | `12.5` |
| `'true'` / `'false'` | `true` | a boolean |
| `'12345678901234567890'` | same | `1.2345678901234567e+19` (past 64-bit integers, rounded) |

To keep such a value a string, declare it with `aqlString()`:

```php
aqlDocument( [ '_key' => '123' ] ) ;                // "{_key:123}"    ✗ a number, refused as a key
aqlDocument( [ '_key' => aqlString( '123' ) ] ) ;   // "{_key:'123'}"  ✓ a string
```

Associative arrays are delegated to `aqlDocument()`, objects to `aqlDocument(get_object_vars(...))`, indexed arrays are serialized as `[v1,v2,v3]`. Any unsupported type throws `oihana\exceptions\UnsupportedOperationException`.

### `aqlString()` — a text, always

```php
function aqlString( string $value ) : string
```

Writes a text between apostrophes, and escapes its own ones along with its backslashes. Unlike `aqlValue()`, nothing is read as code. A text already written in AQL (`isAQLString()`) comes back as it is.

```php
aqlString( "it's"     ) ;   // 'it\'s'
aqlString( 'C:\new'   ) ;   // 'C:\\new'
aqlString( 'doc.name' ) ;   // 'doc.name'
aqlString( "'hello'"  ) ;   // 'hello'
```

### `aqlExpression()` — simplified entry point

```php
function aqlExpression( object|string|array|null $value ) : ?string
```

Lighter variant of `aqlValue()` that handles three cases: `null` returns `null`, a string is returned as-is (never quoted), and an *array* or *object* is delegated to `aqlDocument()`. To be used when you know the value is either an already-formed AQL textual expression or a document to serialize — not a scalar to escape.

```php
use function oihana\arango\db\helpers\aqlExpression ;

aqlExpression( 'FOR u IN users RETURN u'   ) ;     // 'FOR u IN users RETURN u'
aqlExpression( [ 'name' => 'John' ]        ) ;     // "{name:'John'}"
aqlExpression( null                        ) ;     // null
```

### `aqlDocument()` — build an AQL document

```php
function aqlDocument
(
    object|array|string|null $keyValues = []   ,
    array                    $options   = []
) : string
```

Builds an inline document expression `{key:value,...}`. Accepts an associative *array*, an indexed *array* of `[key, value]` pairs, an object, a string (placed as-is between braces), or `null` (returns `'{}'`).

Three options:

- `AQL::USE_SPACE` *(bool)* — adds spaces around braces and after commas (readability of long queries).
- `AQL::RAW_KEYS` *(array)* — list of **keys** whose value stays raw (no escape, no *quotes*). The key itself is still escaped when it is not an identifier. Top level only.
- `AQL::RAW_VALUES` *(array)* — list of **values** (exact strings) that stay raw wherever they appear, nested documents included. It never matches a key.

```php
use function oihana\arango\db\helpers\aqlDocument ;
use oihana\arango\db\enums\AQL ;

aqlDocument( [ '_from' => 'u._id' , '_to' => 'p._id' ] ) ;
// "{_from:u._id,_to:p._id}"

aqlDocument
(
    [ '_key' => 'CONCAT("u_", i)' , 'name' => 'test' ] ,
    [ AQL::USE_SPACE => true ]
) ;
// "{ _key:CONCAT(\"u_\", i), name:'test' }"  (a known function call : detected, no option needed)

aqlDocument( [ 'user' => [ 'name' => 'Eka' , 'age' => 47 ] , 'active' => true ] ) ;
// "{user:{name:'Eka',age:47},active:true}"
```

Keys are validated: only those matching `/^[a-zA-Z_]\w*$/` are left as-is, others are quoted and escaped.

#### `RAW_KEYS` or `RAW_VALUES`

**The situation.** A document holds a subquery under `items`: the detection does not recognize it (see [`aqlValue()`](#what-the-detection-does-not-recognize)), so it must be declared. `RAW_KEYS` names the **key**; `RAW_VALUES` names the **value** itself — a key listed in `RAW_VALUES` has no effect.

```php
$doc = [ 'items' => '(FOR x IN things RETURN x)' ] ;

aqlDocument( $doc ) ;                                           // "{items:'(FOR x IN things RETURN x)'}"  ✗ quoted, a string
aqlDocument( $doc , [ AQL::RAW_KEYS   => [ 'items' ] ] ) ;      // "{items:(FOR x IN things RETURN x)}"    ✓ the subquery
aqlDocument( $doc , [ AQL::RAW_VALUES => [ 'items' ] ] ) ;      // "{items:'(FOR x IN things RETURN x)'}"  ✗ 'items' is a key, not a value
aqlDocument( $doc , [ AQL::RAW_VALUES => [ '(FOR x IN things RETURN x)' ] ] ) ; // "{items:(FOR x IN things RETURN x)}" ✓
```

Prefer `RAW_KEYS`: it says *where* the code is. `RAW_VALUES` says *what* the code is, and also reaches nested documents — any occurrence of that exact string is emitted raw.

> **Write operations.** `aqlInsert()`, `aqlUpdate()` and `aqlReplace()` write `AQL::DOC` / `AQL::WITH` verbatim and read none of these options: build the document with `aqlDocument()` first.

### `aqlArray()` and `aqlSafeArray()`

```php
function aqlArray    ( mixed  $value = null                         ) : string
function aqlSafeArray( string $path , ?string $default = '[]'      ) : string
```

`aqlArray()` produces an AQL array expression from a PHP value: an *array* is JSON-encoded, a string is returned as-is (assumed to be an AQL reference like `doc.items`), an object is *cast* to *array*, any other type returns `[]`.

`aqlSafeArray()` produces a defensive expression that guarantees access to an array field returns at least the `$default` (`[]` by default) if the field is not an array server-side. Useful for projections on optional fields.

```php
use function oihana\arango\db\helpers\aqlArray ;
use function oihana\arango\db\helpers\aqlSafeArray ;

aqlArray( [ 1 , 2 , 3 ]  ) ;        // '[1,2,3]'
aqlArray( 'doc.items'    ) ;        // 'doc.items'
aqlArray( null           ) ;        // '[]'

aqlSafeArray( 'doc.offers' ) ;      // defensive expression on doc.offers
```

## Fragment composition

### `aqlAssignments()`

```php
function aqlAssignments
(
    ?array $assignments = []   ,
    string $separator   = ', '
) : string
```

Serializes an associative array into a list of `key = value` assignments joined by the separator. Used by `aqlCollect()` and `aqlWindow()`, for the grouping variables and the aggregates. Each key is a variable name, written in the query as it is: it goes through [`assertVariableName()`](#variable-name-guard--isvariablename--assertvariablename).

### `aqlSerialize()`

```php
function aqlSerialize( mixed $value , bool $topLevel = true ) : string
```

Generic recursive serializer. Converts an arbitrary value (scalar, *array*, object) into an AQL fragment by delegating to specialized helpers based on the type encountered. The `$topLevel` parameter controls whether the root value should be wrapped (useful for internal recursion).

## CUD operation sub-expressions

Four functions build the **body** of an AQL modification operation. They all consume a `$init` array of `AQL::*` keys (collection, document, options, etc.) and return the corresponding textual sub-expression.

| Function | Signature | Produces |
|---|---|---|
| `aqlInsertExpression` | `(array $init = []) : string` | `INSERT { ... } INTO collection [OPTIONS { ... }]` |
| `aqlUpdateExpression` | `(array $init = []) : string` | `UPDATE key WITH { ... } IN collection [OPTIONS { ... }]` |
| `aqlReplaceExpression` | `(array $init = []) : string` | `REPLACE key WITH { ... } IN collection [OPTIONS { ... }]` |
| `aqlUpsertExpression` | `(array $init = []) : string` | `UPSERT { ... } INSERT { ... } UPDATE { ... } IN collection [OPTIONS { ... }]` |

These functions are consumed by the CRUD *traits* of models (`DocumentsInsertTrait`, `DocumentsUpdateTrait`, ...) — in direct use within a custom query, they are rarely called.

## *Field builders* — `fields/` sub-folder

The [`fields/`](../../../src/oihana/arango/db/helpers/fields/) sub-folder contains 12 *builders* that produce typed `key: doc.value` sub-expressions of a `RETURN { ... }`. Each handles a field type and applies the appropriate projection (cast, access, transformation).

### Entry point — `aqlFields()`

```php
function aqlFields
(
    ?array              $fields    = null      ,
    string              $docRef    = AQL::DOC  ,
    ?ContainerInterface $container = null
) : string
```

Composes a complete `RETURN { ... }` expression from an array of field definitions. Each definition is routed to the appropriate *field builder* based on its `Field::FILTER`. `$docRef` is the document alias in the query (default `doc`). `$container` is used by some *builders* that need to resolve a dependency (e.g. `aqlFieldUrl` for the *base URL*).

### Catalog of the 12 *field builders*

| *Builder* | Associated filter | Role |
|---|---|---|
| `aqlFieldDefault` | `Filter::DEFAULT` | Simple reference `key: doc.keyName`. Also backs `Filter::ID`, whose default source is `_key` — the document key projected under a public name, **as stored**: it is a string, never converted. |
| `aqlFieldBool` | `Filter::BOOL` | Boolean cast `key: TO_BOOL(doc.x)`, with an optional `Field::NULLABLE` guard so a missing attribute yields `null` instead of `false`. |
| `aqlFieldNumber` | `Filter::NUMBER` | Numeric cast `key: TO_NUMBER(doc.x)`, with an optional `Field::NULLABLE` guard so a missing attribute yields `null` instead of `0`. |
| `aqlFieldDateTime` | `Filter::DATETIME` | ISO 8601 date cast. |
| `aqlFieldArray` | `Filter::ARRAY` | Defensive array field. |
| `aqlFieldArrayCount` | `Filter::ARRAY_COUNT` | Number of elements in the array. |
| `aqlFieldArrayFirst` | `Filter::ARRAY_FIRST` | First element of the array. |
| `aqlFieldDocument` | `Filter::DOCUMENT` | Nested document (with sub-projection). |
| `aqlFieldObject` | `Filter::EDGE`, `Filter::JOIN` | Object or first element of an array. |
| — | `Filter::DISTANCE` | Writes `key: distance`, the variable `distance` of the query. A hand-written query has to declare it (`LET distance = DISTANCE( … )`): no read of a model does, and its query would fail. |
| `aqlFieldMap` | `Filter::MAP` | Mapping of an array to structured documents. |
| `aqlFieldTranslate` | `Filter::TRANSLATE` | Translated field (current *locale* selection), guarded by `IS_OBJECT()` — see below. |
| `aqlFieldUrl` | `Filter::URL` | Document URL with dynamic *placeholders* (and optional per-type routing). |

Minimal example of the simplest *builder*:

```php
use function oihana\arango\db\helpers\fields\aqlFieldDefault ;

aqlFieldDefault( 'name'   , 'doc'          ) ;    // "name: doc.name"
aqlFieldDefault( 'userId' , 'doc' , 'id' ) ;      // "userId: doc.id"
```

In normal use, these *builders* are not called directly: you declare a `Documents` model with typed `Field::FILTER`s and `aqlFields()` routes automatically.

### Per-field options

Besides `Field::FILTER`, each field definition accepts options:

| Option | Effect | Output example |
|---|---|---|
| `Field::NAME` | Alias: the output key differs from the source attribute | `slug:doc.title` |
| `Field::ALTERS` | `alt` transformation chain applied to the projected value | `name:LOWER(TRIM(doc.name))` |
| `Field::QUOTED` | Double-quoted output label (keys with special characters) | `` "my-key":doc.`my-key` `` |
| `Field::UNIQUE` | Names the `LET` variable a **relation** is bound to. Declared, it is honoured and **stable**; absent, a random one is generated (`author_e1626906831`) and nothing else in the query can refer to it. Two fields may not share a name — the duplicate is refused. | `LET authorRef = ( … )` |
| `Field::REQUIRES` | Permission subject(s): the field is dropped if authorization is denied | — |
| `Field::SCOPE` | Projection source inside an edge sub-query: `Scope::VERTEX` (default) or `Scope::EDGE` (the relationship metadata) | `since:DATE_ISO8601(e.created)` |
| `Field::WHEN` / `Field::ELSE` | Conditional value: project the field only when a condition holds, else fall back. See [Conditional fields](conditional-fields.md). | `price:doc.visibility == 'public' ? doc.price : null` |
| `Field::NULLABLE` | On a `Filter::DOCUMENT`: yield `null` when the source is missing, instead of an object rebuilt out of nothing. See [Guarding a sub-document](conditional-fields.md#guarding-a-sub-document--fieldnullable). | `thing:IS_OBJECT(doc.thing) ? { … } : null` |

> `Field::QUOTED` quotes **only the output label** and reaches the attribute with **backticks** (`` doc.`my-key` ``) — the valid AQL form for a special-character attribute (`doc."my-key"` is invalid and rejected by ArangoDB). A `Field::NAME` then supplies the source: only the label is quoted (`"slug":doc.title`).

Worked examples:

```php
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use function oihana\arango\db\helpers\aqlFields ;

// Default projection
aqlFields([ 'name' => [] ]);
// name:doc.name

// Several typed fields (joined by ', ')
aqlFields([
    'name'   => [] ,
    'price'  => [ Field::FILTER => Filter::NUMBER ] ,
    'active' => [ Field::FILTER => Filter::BOOL ] ,
]);
// name:doc.name, price:TO_NUMBER(doc.price), active:TO_BOOL(doc.active)

// Custom document reference (edge/join sub-query)
aqlFields([ 'tags' => [ Field::FILTER => Filter::ARRAY ] ], 'edge');
// tags:IS_ARRAY(edge.tags) ? edge.tags : []

// Key alias (Field::NAME)
aqlFields([ 'slug' => [ Field::NAME => 'title' ] ]);
// slug:doc.title

// Output-side transformation (Field::ALTERS)
aqlFields([ 'name' => [ Field::ALTERS => [ 'trim' , 'lower' ] ] ]);
// name:LOWER(TRIM(doc.name))

// Special-character key (quoted label, backtick attribute)
aqlFields([ 'my-key' => [ Field::QUOTED => true ] ]);
// "my-key":doc.`my-key`
```

### Translated fields — `Filter::TRANSLATE`

A `Filter::TRANSLATE` field reads a **document of translations** (`{ fr: …, en: … }`) and
returns the one matching the request language, taken from `Arango::LANG`. With no language
declared it falls back to the plain field.

```php
aqlFields([ 'title' => [ Field::FILTER => Filter::TRANSLATE ] ], 'doc', null, [ Arango::LANG => 'fr' ]);
// title:IS_OBJECT(doc.title) ? TRANSLATE("fr",doc.title,"") : null

aqlFields([ 'title' => [ Field::FILTER => Filter::TRANSLATE ] ], 'doc');   // no language
// title:doc.title
```

**Why the `IS_OBJECT()` guard.** `TRANSLATE()` looks the language up *in a document*, so it
needs its second argument to be one. Handed anything else — an absent attribute, or a plain
string left over from a record written before i18n — it returns `null` **and raises an AQL
warning** (`1542`), once per row concerned. That warning is not cosmetic: a query run with
the `failOnWarning` cursor option **fails outright**, so a single un-translated document
could break a whole listing. The guard asks the question first and yields the very same
`null`, so **no projected value changes** — measured against a real server:

| Stored | Projected | Warning (before the guard) |
|---|---|---|
| `{ "fr": "Bonjour", "en": "Hello" }` | `"Bonjour"` | — |
| `{ "en": "Hi" }` — no French | `""` | — |
| no attribute at all | `null` | ⚠ raised |
| `"plain"` — not a document | `null` | ⚠ raised |

> ⚠ **Two shapes of « no text », two values.** Read the second row again: a document that
> *has* the attribute but not the requested language yields the **empty string**, not `null`
> — that is the `""` third argument of `TRANSLATE()`. The guard does not change it. A
> consumer testing for emptiness must accept both (`!value` covers them; `value === null`
> does not).

### URL fields — `Filter::URL`

A `Filter::URL` field builds a full URL `CONCAT(<path>, '/', doc._key)`. The path
(`Field::PATH`) is resolved **at build time** in PHP: `{param}` placeholders are
replaced from `Arango::ARGS` and the *base URL* (resolved from the container) is
prefixed, so the same path applies to every document.

```php
aqlFields([ 'url' => [ Field::FILTER => Filter::URL , Field::PATH => '/places' ] ], 'doc', $container);
// url:CONCAT('https://base.url/places','/',doc._key)
```

**Per-type routing — `Field::PATHS`.** When the route depends on the document's type,
declare a `Field::PATHS` map `'<discriminant value>' => '<route>'`. The path is then
chosen **at query time** with AQL `TRANSLATE()` on a discriminant attribute — by default
`Schema::ADDITIONAL_TYPE`, overridable with `Field::PROPERTY`. `Field::PATH` becomes the
**mandatory** fallback route for documents whose type is not in the map (it is emitted as
the third `TRANSLATE()` argument, so an unmatched type never leaks the raw discriminant
into the URL).

```php
aqlFields([ 'url' =>
[
    Field::FILTER   => Filter::URL ,
    Field::PATH     => '/thing' ,                              // fallback (mandatory with PATHS)
    Field::PATHS    => [ 'Place' => '/places' , 'Person' => '/people' ] ,
    Field::PROPERTY => Schema::ADDITIONAL_TYPE ,               // optional, this is the default
]], 'doc');
// url:CONCAT(TRANSLATE(doc.additionalType,{Place:'/places',Person:'/people'},'/thing'),'/',doc._key)
```

> Placeholders and the *base URL* are applied to **each** branch and to the fallback alike.
> Declaring `Field::PATHS` **without** a `Field::PATH` fallback (or with an empty / non-associative
> map) throws an `UnsupportedOperationException` at build time; the discriminant attribute is
> validated by `assertAttributeName` (injection guard).

**An end after the key — `Field::SUFFIX`.** The address ends with the document key.
`Field::SUFFIX` writes a fixed end after it — the address of a sub-resource of the
document —, on the plain route as on the routed one:

```php
aqlFields([ 'contentUrl' => [ Field::FILTER => Filter::URL , Field::PATH => '/medias' , Field::SUFFIX => '/content' ] ], 'doc');
// contentUrl:CONCAT('/medias','/',doc._key,'/content')
```

> The end starts with `/`, as the end of a path does: that is also what keeps it a quoted
> string in the AQL (`files/raw` has the shape of a document handle and would be written
> raw). An end that is not a string, or does not start with `/`, throws an
> `UnsupportedOperationException` at build time. Empty or absent, nothing is written after
> the key.

**Abstaining — `Field::WHEN`.** AQL drops the null arguments of a `CONCAT()`, so a document
with no key does not yield a `null` url — it yields a truncated address
(`https://base.url/places/`). An opt-in condition guards the whole expression, on the plain
route as on the routed one:

```php
aqlFields([ 'url' => [ Field::FILTER => Filter::URL , Field::PATH => '/places' , Field::WHEN => [ '_key' ] ] ], 'doc');
// url:TO_BOOL(doc._key) ? CONCAT('/places','/',doc._key) : null
```

See [The link, only when there is a key](conditional-fields.md#the-link-only-when-there-is-a-key--fieldwhen-on-a-filterurl).

## AQL introspection

Four predicates classify a string:

| Function | Signature | True if... |
|---|---|---|
| `isAQLExpression` | `(mixed $value) : bool` | The string looks like an AQL expression (function, doc reference, bind, *handle*). Atoms only: a compound expression or a subquery is never recognized ([why](#what-the-detection-does-not-recognize)). |
| `isAQLFunction` | `(string $expression) : bool` | The string is a valid and known AQL function call (`COUNT(doc)`, `DATE_NOW()`, ...). |
| `isAQLId` | `(mixed $value) : bool` | The string matches the *document handle* format `collection/key`. |
| `isAttributeName` | `(mixed $value) : bool` | The string is a safe attribute name — one or more identifier segments joined by dots (`value`, `_key`, `breeding.alternateName`). |

The first three predicates are consumed internally by `aqlValue()` to decide whether to escape a string. They are public for cases where you need the same heuristic on the validation side.

### Searched text — `escapeLike` and `accentPattern`

`escapeLike( string $text ) : string` precedes `%`, `_` and `\` with a `\`, so that `LIKE` searches a text as it is written. The text is meant to be bound.

```php
use function oihana\arango\db\helpers\escapeLike;

$bind = '%' . escapeLike( 'plan_a' ) . '%' ; // %plan\_a%
```

`accentPattern( string $text ) : string` writes the pattern that finds a text without looking at its accents, for a `REGEX_TEST` that ignores the capitals. Each letter becomes the list of its variants, and the other signs are searched as they are written. The pattern is meant to be bound.

```php
use function oihana\arango\db\functions\strings\regexTest;
use function oihana\arango\db\helpers\accentPattern;

$binds[ 'word' ] = accentPattern( 'chene' ) ;

regexTest( 'doc.name' , '@word' , caseInsensitive: true ) ; // REGEX_TEST(doc.name,@word,true): finds « Chêne »
```

### Injection guard — `isAttributeName` / `assertAttributeName`

An untrusted **value** always goes behind a *bind* (see [Bind variables](binds.md)), so it can never be injected. But an **attribute name** (a key) coming from user input and concatenated into a `doc.<name>` accessor **cannot** be a bind — it is an identifier, not a value. That is what this pair guards (the attribute counterpart of `isBindVariable` / `assertBindVariable`):

| Function | Signature | Role |
|---|---|---|
| `isAttributeName` | `(mixed $value) : bool` | Predicate: `true` when the string is a safe attribute name (or dotted path). |
| `assertAttributeName` | `(mixed $value, bool $fromRequest = false) : void` | Throws `ValidationException` when the name is unsafe — a `RequestValidationException` (`400`) when the name came from the request. |

The accepted pattern is `^[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*)*$`: any character able to break out of an attribute path (space, `(`, `||`, `"`, `;`, `-`, ...) is rejected.

```php
use function oihana\arango\db\helpers\assertAttributeName;

assertAttributeName( 'breeding.alternateName' ); // ok (nested path)
assertAttributeName( 'a || 1==1' );              // throws ValidationException
```

Used by the complex facets (`Facet::ARRAY_COMPLEX`, `Facet::EDGE_COMPLEX`, `Facet::JOIN_COMPLEX`) to validate the **sub-field names** they declare in `AQL::FIELDS` before interpolating them into the query; any other name of `?facets=` is refused before that. See [Facets](facets.md).

### Variable-name guard — `isVariableName` / `assertVariableName`

The **variable** counterpart of the pair above, and not interchangeable with it.
An attribute name may be a *path* (`address.city`); a variable name may not —
`LET address.city = …` is a syntax error. Anything interpolated as a `LET`,
`COLLECT` or `WINDOW` identifier (a projected relation's `Field::UNIQUE`, the
names of `?group=`) goes through this one instead.

| Function | Signature | Role |
|---|---|---|
| `isVariableName` | `(mixed $value) : bool` | Predicate: `true` when the string is a single, well-formed identifier. |
| `assertVariableName` | `(mixed $value, bool $fromRequest = false) : void` | Throws `ValidationException` naming what was written and what is expected — a `RequestValidationException` (`400`) when the name came from the request. |

The accepted pattern is `^[a-zA-Z_][a-zA-Z0-9_]*$` — the attribute pattern
**without** the dotted continuation.

```php
use function oihana\arango\db\helpers\assertVariableName;

assertVariableName( 'authorRef'    ) ; // ok
assertVariableName( 'address.city' ) ; // throws — a path, not an identifier
```

> ⚠ **Two failures this guard cannot see**, because they are not about shape: an
> **AQL keyword** (`LET`, `RETURN`, …) and a name **already bound** in the query
> (`doc` above all) are both well-formed identifiers. ArangoDB refuses them
> loudly at the first query — `syntax error … expecting identifier`, and
> `variable 'doc' is assigned multiple times` — so they surface at once instead
> of corrupting a result. Enumerating the server's keyword list here would only
> be a copy to keep in sync.

## *Skin* projection helpers

Two functions tied to the *skin* projection system (covered in detail in [Field projection](../projection.md)):

| Function | Signature | Role |
|---|---|---|
| `matchesSkin` | `(mixed $skins, ?string $currentSkin) : bool` | Evaluates a `Field::SKINS` marker against the request *skin*. |
| `resolveSkinFields` | `(array $definition, ?string $skin) : mixed` | Selects which projection an *edge* or *join* definition should use, depending on the current *skin* (`AQL::SKIN_FIELDS` first, `AQL::FIELDS` next). |

These two functions are almost never called directly by application code — they are consumed internally by `FieldsTrait::filterFieldsBySkin` and `buildVariables`. Documented here for catalog consistency.

## See also

- [Bind variables `db/binds/`](binds.md) — place actual values produced by `aqlValue()` behind safe *placeholders*.
- [Building an AQL query step by step](../aql/aql-building-queries.md) — assemble these helpers with the AQL operations.
- [Field projection](../projection.md) — `matchesSkin` and `resolveSkinFields` in context.
- [Official AQL documentation — fundamentals](https://docs.arangodb.com/stable/aql/fundamentals/).
