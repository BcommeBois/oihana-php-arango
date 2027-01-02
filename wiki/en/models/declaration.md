# Declaring a model — `Documents` and `Edges`

A model tells the library what it may do with a collection: which fields to return, which ones to filter, sort or search, and which other documents it leads to. You describe it once, in an array of `AQL::*` and `Arango::*` keys. The [reading](reading.md) and [writing](writing.md) methods then follow it.

This page builds a first model step by step, then gives the list of all the keys, and says what happens when one of them is missing or misspelt.

All the examples start from the same invented data. The `users` collection holds three users, Alice, Bob and Zoé:

| Key (`_key`) | `name` | `city` | `visits` |
|---|---|---|---|
| `alice` | Alice | Lyon | `12` |
| `bob` | Bob | Lyon | `3` |
| `zoe` | Zoé | Nantes | `0` |

Each document also holds two dates, `created` and `modified`. Zoé is the last one created. Another collection, `roles`, holds two roles, `admin` and `editor`. The links of `user_has_roles` say which user has which role: Alice has both, Bob is `admin`, Zoé has none.

## A first model, step by step

### 1. The collection and the database

**The situation.** We want to read the `users` collection, and nothing more.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Documents ;

$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::DATABASE   => 'arango' , // the name of the database in your container, or the ArangoDB object itself
]) ;
```

`$container` is your dependency injection container. The model looks there for what you name by an identifier, such as the database. Both keys are needed. The other pages of this folder do not write `AQL::DATABASE`, to keep the examples short.

At this point, `list()` returns the whole documents, with all their attributes. A client can neither filter, nor sort, nor search: nothing is declared.

⚠ **When the collection does not exist, it is created**, empty, as soon as the model is built. A typing mistake in `AQL::COLLECTION` therefore raises no error: it creates a second collection, and the list is empty. For a model that creates nothing, declare `AQL::LAZY => false`.

### 2. The fields to return

**The situation.** The application shows the name, the city and the creation date. The number of visits is none of the client's business.

```php
AQL::FIELDS =>
[
    '_key'    => Filter::DEFAULT ,  // the value as it is in the database
    'name'    => Filter::DEFAULT ,
    'city'    => Filter::DEFAULT ,
    'created' => Filter::DATETIME , // a formatted date
] ,
```

As soon as `AQL::FIELDS` exists, only its fields are returned: `visits` never reaches the client again.

Each field is written “name => treatment”. A plain list of names, `[ 'name' , 'city' ]`, gives a wrong query, which the server refuses. The possible treatments, the permissions and the skins are in [Field projection](../projection.md).

### 3. The class of the documents

**The situation.** Your code wants `User` objects, not objects without a type.

```php
AQL::SCHEMA => User::class ,
```

Without this key, each document is a `stdClass`. With it, each one is an object of your class.

⚠ **A property the class does not declare disappears from the response**, even when `AQL::FIELDS` asks for it.

### 4. The filters

**The situation.** A client asks for the users of Lyon.

```php
AQL::FILTERS => [ 'city' => FilterType::STRING ] ,
```

| What the client asks | Without `AQL::FILTERS` | With it |
|---|---|---|
| `?filter={"key":"city","val":"Lyon"}` | refused, error 400 | Alice and Bob |
| `?filter={"key":"visits","val":3}` | refused, error 400 | refused, error 400: `visits` is not declared |

### 5. The sort

**The situation.** A client chooses the order of the list. When it asks for nothing, the last ones created come first.

```php
AQL::SORTABLE      => [ 'name' , 'created' , '_key' ] ,
AQL::SORT_DEFAULT  => '-created' , // the “-” sign reverses the order
AQL::SORT_TIEBREAK => '_key' ,     // settles the order of equal documents
```

| What the client asks | What is sorted |
|---|---|
| nothing | by `created`, from the latest to the oldest, then by `_key` |
| `?sort=name` | by `name`, then by `_key` |
| `?sort=-visits` | `visits` is not declared: the request is ignored, the default order applies |

⚠ **The default sort must be in `AQL::SORTABLE` too**, and so must the tiebreak. Otherwise, it is ignored without an error, and the database chooses the order.

### 6. The search

**The situation.** A client types a few letters, and searches the name and the city.

```php
AQL::SEARCHABLE => [ 'name' , 'city' ] ,
```

`?search=zo` finds Zoé. ⚠ Without this key, `?search=` is ignored: the client receives **all** the documents, not an empty list.

### 7. The counts and the bounds

**The situation.** The screen offers a choice by city, with the number of users of each one, and a date selector.

```php
AQL::FACETS => [ 'city' => [ Facet::TYPE => Facet::FIELD ] ] ,
AQL::BOUNDS => [ 'created' ] ,
```

`facetCounts()` then counts two users in Lyon and one in Nantes. `bounds()` gives the first and the last creation date.

### The complete model

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterType ;

$users = new Documents( $container ,
[
    AQL::COLLECTION    => 'users' ,
    AQL::DATABASE      => 'arango' ,
    AQL::SCHEMA        => User::class ,
    AQL::FIELDS        =>
    [
        '_key'    => Filter::DEFAULT ,
        'name'    => Filter::DEFAULT ,
        'city'    => Filter::DEFAULT ,
        'created' => Filter::DATETIME ,
    ] ,
    AQL::FILTERS       => [ 'city' => FilterType::STRING ] ,
    AQL::SORTABLE      => [ 'name' , 'created' , '_key' ] ,
    AQL::SORT_DEFAULT  => '-created' ,
    AQL::SORT_TIEBREAK => '_key' ,
    AQL::SEARCHABLE    => [ 'name' , 'city' ] ,
    AQL::FACETS        => [ 'city' => [ Facet::TYPE => Facet::FIELD ] ] ,
    AQL::BOUNDS        => [ 'created' ] ,
]) ;
```

## Storing the model in the container

**The situation.** A controller, a command and another model need the users. The model is declared once, under an identifier, and each of them asks for it by this name.

```php
// definitions/models/users.php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Documents ;
use Psr\Container\ContainerInterface ;

return
[
    'users' => fn( ContainerInterface $container ) => new Documents( $container ,
    [
        AQL::COLLECTION => 'users' ,
        AQL::DATABASE   => 'arango' ,
        // …
    ]) ,
] ;
```

```php
$users = $container->get( 'users' ) ;
$list  = $users->list( [ Arango::LIMIT => 50 ] ) ;
```

The model is only built the first time it is asked for. Keep one file per model. A model names another one by its identifier, in `AQL::EDGES`, `AQL::JOINS`, `AQL::FROM` or `AQL::TO`.

## All the keys, by use

Only `AQL::COLLECTION` and `AQL::DATABASE` are needed. Every `AQL::*` key also exists under the name `Arango::*`: `AQL::FIELDS` and `Arango::FIELDS` are the same key. The reverse is not true, and the keys written `Arango::*` below only exist under that name.

### The collection

| Key | What it expects | What it is for |
|---|---|---|
| `AQL::COLLECTION` | a name | The collection to read and write. |
| `AQL::DATABASE` | an identifier of the container, or an [`ArangoDB`](../db/quickstart.md) object | The database of the collection. |
| `AQL::LAZY` | `true` or `false` | `true`, by default: creates the collection, its indexes and its View when they do not exist. A `lazy` entry in the container comes first, for all the models. |
| `AQL::INDEXES` | a list of indexes | The indexes to create **with** the collection: see [Indexes](../indexes.md#recommended-pattern--lazy-declaration-via-aqlindexes). |
| `AQL::OPTIONS` | an array | The creation options of the collection, such as `waitForSync` or `numberOfShards`. |
| `AQL::TYPE` | `2` or `3` | The type of the collection to create: documents or links. Each class already gives the right one: `Documents` creates a collection of documents, `Edges` a collection of links. |

⚠ `AQL::INDEXES` and `AQL::OPTIONS` only serve at creation. An index added later to a collection that exists is not created: the [`doctor`](../commands/arangodb.md#doctor--structure-health-check) command reports it, and `doctor --apply` creates it.

### What the reads return

| Key | What it expects | What it is for |
|---|---|---|
| `AQL::FIELDS` | name => treatment | The fields returned: see [Field projection](../projection.md). |
| `AQL::SKIN_FIELDS` | skin => fields | Other fields for some skins: see [Alternative projection per skin](../projection.md#alternative-projection-per-skin--aqlskin_fields). |
| `AQL::RAW_SKINS` | a list of skins | The skins served without class nor transformation, for very long lists: see [A skin served raw](../projection.md#a-skin-served-raw--aqlraw_skins). |
| `AQL::EDGES` | name => definition | The documents connected by links, to show in the response: see [Edges and joins projection](../edges-joins-projection.md). |
| `AQL::JOINS` | name => definition | The documents named by an attribute that holds their key: same page. |
| `AQL::SCHEMA` | a class, a function or a `SchemaResolver` | The class of each document: see [One class per type of document](#one-class-per-type-of-document--schemaresolver). |
| `AQL::HYDRATION` | `Hydration::CONSTRUCTOR` or `Hydration::REFLECTION` | The way the object is built: see [Objects down to the sub-documents](#objects-down-to-the-sub-documents--aqlhydration). |
| `AQL::ALTERS` | name => transformation | The values to transform in PHP after the read or the write: see [Transforming a value in PHP](#transforming-a-value-in-php--aqlalters). |

### What a request may ask

| Key | What it expects | What it is for |
|---|---|---|
| `AQL::FILTERS` | name => type | The fields `?filter=` accepts: see [Filters](../db/filter.md#di-declaration-aqlfilters). |
| `AQL::FACETS` | name => definition | The facets of `?facets=` and `?facetCounts=`: see [Facets](../db/facets.md#model-side-declaration). |
| `AQL::SORTABLE` | a list, or name => attribute | The fields `?sort=` accepts: see [Sort](../db/sort.md#declaring-sortable-fields--aqlsortable). |
| `AQL::SORT_DEFAULT` | a sort, such as `-created` | The order when the request asks for none. |
| `AQL::SORT_TIEBREAK` | a sort, such as `_key` | The order added at the end of all the others, to settle equal documents: see [Total order](../db/sort.md#total-order--aqlsort_tiebreak). |
| `Arango::DEFAULT_LANG` | a language code, such as `fr` | The fallback language of a sort on a translated field: see [The fallback locale](../db/sort.md#the-fallback-locale-and-who-declares-it). A code that does not exist raises an error as soon as the model is built. |
| `AQL::SEARCHABLE` | a list of fields | The fields `?search=` searches: see [Search](../db/search/README.md#model-side-declaration). |
| `Search::OPERATOR` | `Logic::AND` or `Logic::OR` | Requires all the searched words: see [Requiring every word](../db/search/README.md#requiring-every-word-of-a-term-searchoperator). |
| `Search::SEPARATORS` | a string or a list | The signs that separate two words, besides the space: same section. |
| `Search::ACROSS`, `Search::ACCENT` | `true` or `false` | Searches each word in any field, and ignores the accents: see [Searching without the accents](../db/search/README.md#finding-a-word-in-any-field-without-the-accents-searchacross-searchaccent). |
| `AQL::VIEW` | an array | An ArangoSearch View, to rank the results by relevance: see [View search](../db/search/overview.md#model-declaration). |
| `AQL::BOUNDS` | a list, or name => definition | The fields whose smallest and largest values `bounds()` gives: see [Bounds](../db/bounds.md#model-declaration). |
| `AQL::GROUPABLE` | a list, or name => attribute | The fields of `?groupBy=`: see [Grouping](../db/grouping.md#restricting-groupable-fields). |
| `AQL::AGGREGATABLE` | a list, or name => attribute | The fields a group may add up or compare: see [Aggregatable fields](../db/grouping.md#restricting-aggregatable-fields). |
| `AQL::AGGREGATABLE_POLICY` | a value of `AggregatablePolicy` | What happens to an undeclared field: accepted, left out (by default) or refused. Same section. |
| `Arango::ACTIVABLE` | `true` or `false` | Allows the `Arango::ACTIVE` option, which only keeps the active documents, or the inactive ones: see [The active documents](reading.md#the-active-documents--arangoactive). |

### What the server imposes

| Key | What it expects | What it is for |
|---|---|---|
| `AQL::CONDITIONS` | a list of AQL conditions | Conditions added to all the **reads** of the model: see [Internal filtering](../db/filter-internal.md#aqlconditions--aqlbinds--server-only-conditions). |
| `AQL::BINDS` | name => value | The values of these conditions. A value given to the call replaces it. |
| `AQL::INDEX_HINT` | the name of an index, or a list | The index suggested to the database for the list, the count, the facets and the bounds: see [Imposing an index](../indexes.md#imposing-an-index-on-the-lists-of-a-model--aqlindex_hint). |
| `AQL::FORCE_INDEX_HINT` | `true` or `false` | Makes this index mandatory, for the list only. |

⚠ **The writes do not read `AQL::CONDITIONS`.** A model limited to the users of Nantes also changes and deletes those of Lyon. For a write, give the condition to the call: see [Writing documents](writing.md).

### The writes and the caches

| Key | What it expects | What it is for |
|---|---|---|
| `AQL::ARRAYS` | name => mode | The lists stored in a document, and the way they accept a new element: see [Embedded array fields](../db/arrays.md#the-aqlarrays-declaration). |
| `Arango::INVALIDATES` | a list of identifiers of the container | The caches to empty after a write: see [Invalidating the caches](../lifecycle-signals-cascade.md#invalidating-dependent-caches-arangoinvalidates). |

### The log

| Key | What it expects | What it is for |
|---|---|---|
| `'logger'` | an identifier of the container | The log of the model. By default, the `Psr\Log\LoggerInterface` service of the container. |
| `Arango::DEBUG` | `true` or `false` | Writes the query of each read to the log, with its variables. |

### The keys that go inside another one

Two keys are declared **inside** a definition. At the root of the model, they do nothing:

| Key | Where to write it | What it is for |
|---|---|---|
| `AQL::REQUIRES` | in a definition of `AQL::EDGES` or `AQL::JOINS` | The permission needed to see these documents: see [Permission-gated edges and joins](../projection.md#permission-gated-edges-and-joins--aqlrequires). For a field, it is `Field::REQUIRES`, in `AQL::FIELDS`. |
| `AQL::RESOLVE` | in `AQL::EDGES` | The models of links to load before a deletion, without showing them in the response: see [Loading the model of the links before deleting](../lifecycle-signals-cascade.md#loading-the-model-of-the-links-before-deleting). |

## One class per type of document — `SchemaResolver`

**The situation.** The `works` collection holds books and movies. Each document says what it is, in its `additionalType` attribute.

A `SchemaResolver` (`oihana/php-schema`) reads this attribute and gives the class:

```php
AQL::SCHEMA => new SchemaResolver
(
    key     : 'additionalType' ,
    map     : [ Book::getSchemaType() => Book::class , Movie::getSchemaType() => Movie::class ] ,
    default : CreativeWork::class // for a document of another type
) ,
```

⚠ **The class is chosen from the document read.** A read that does not ask for `additionalType` receives the default class. This class must therefore declare all the properties these reads expect.

## Objects down to the sub-documents — `AQL::HYDRATION`

**The situation.** Alice has settings, stored in a sub-document: `settings : { language : "fr" , theme : "dark" }`. We want a `Settings` object, not an array.

```php
use oihana\reflect\attributes\HydrateWith ;
use org\schema\Thing ;

class User extends Thing
{
    public ?string $city = null ;

    #[HydrateWith( Settings::class )]
    public mixed $settings = null ;
}
```

The response depends on the class, then on the key:

| The class of the model | `AQL::HYDRATION` | `$alice->settings` |
|---|---|---|
| extends `Thing` (`oihana/php-schema`) | `Hydration::CONSTRUCTOR`, by default | an array: the class receives the document in its constructor, and stores each value as it is |
| extends `Thing` | `Hydration::REFLECTION` | a `Settings` object: the `#[HydrateWith]` and `#[HydrateAs]` attributes are followed, at every level |
| does not extend `Thing` | any | a `Settings` object: the key changes nothing |

⚠ With `Hydration::REFLECTION`, a sub-document loses the attributes its class does not declare. When `Settings` has no `theme` property, the theme of Alice disappears from the response. Any other value of the key, even a misspelt one, means `Hydration::CONSTRUCTOR`.

## Transforming a value in PHP — `AQL::ALTERS`

**The situation.** We want to return the name in capital letters, and a label that joins the name and the city.

```php
use oihana\models\enums\Alter ;

AQL::FIELDS =>
[
    'name'  => Filter::DEFAULT ,
    'city'  => Filter::DEFAULT ,
    'label' => Filter::DEFAULT , // no document holds it: the query returns null
] ,
AQL::ALTERS =>
[
    'label' => [ Alter::MAP , fn( $user ) => $user->name . ' (' . $user->city . ')' ] ,
    'name'  => [ Alter::CALL , 'strtoupper' ] ,
] ,
```

For Alice, the response is `{ name : "ALICE" , city : "Lyon" , label : "Alice (Lyon)" }`. The transformations follow each other in the order you write them: the label is made before the name turns to capital letters.

⚠ **A transformation does not create a field.** It only applies to a field present in the document read. This is why `label` is in `AQL::FIELDS` too.

The documents the writes return are transformed as well, but not what is written to the database. The list of the transformations is in the documentation of `oihana/php-models`, [Alters](https://github.com/BcommeBois/oihana-php-models/blob/main/wiki/en/alters.md). To transform the value in the query itself, see [`Field::ALTERS`](../projection.md#transforming-the-projected-value--fieldalters).

## The keys of an `Edges` model

An `Edges` model stores the links between two collections. It accepts all the keys above, and three more:

| Key | What it expects | What it is for |
|---|---|---|
| `AQL::FROM` | an identifier of the container, or a model | The model of the documents the links start from. |
| `AQL::TO` | an identifier of the container, or a model | The model of the documents the links arrive at. |
| `AQL::PURGE` | `Purge::OUTBOUND`, `Purge::INBOUND` or `Purge::BOTH` | Also deletes the documents at the other end: see [Directional purge](../lifecycle-signals-cascade.md#layer-2--directional-purge-of-linked-documents-purge). |

**The situation.** We declare the links between the users and their roles.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Edges ;

$userHasRoles = new Edges( $container ,
[
    AQL::COLLECTION => 'user_has_roles' ,
    AQL::DATABASE   => 'arango' ,
    AQL::FROM       => 'users' , // the identifier of the model in the container, not the name of the collection
    AQL::TO         => 'roles' ,
]) ;
```

`AQL::FROM` and `AQL::TO` are used for three things:

- to write `insertEdge( 'zoe' , 'editor' )` with plain keys, instead of `users/zoe` and `roles/editor`;
- to read the linked documents with the schema and the transformations of their model;
- to delete the links of a document when it is deleted.

⚠ **An identifier the container does not know raises no error.** The model acts as if the key did not exist: `insertEdge( 'zoe' , 'editor' )` is refused, and the links of a deleted user stay. In the same way, a misspelt value of `AQL::PURGE` deletes nothing. The [`doctor`](../commands/arangodb.md#the-notes) command reports both mistakes: run it after each change.

Each method is explained in [The links between documents](edges.md).

## Writing the links of a document along with it — `Arango::RELATIONS`

**The situation.** We create Paul with the `editor` role, in the same call.

The `users` model first names its links, in `AQL::EDGES`:

```php
AQL::EDGES => [ 'roles' => [ AQL::MODEL => 'user_has_roles' ] ] ,
```

The call then gives the other end of the link, under the same name:

```php
use oihana\arango\controllers\enums\AQLType ;
use oihana\arango\enums\Arango ;

$paul = $users->insert
([
    Arango::DOC       => [ '_key' => 'paul' , 'name' => 'Paul' ] ,
    Arango::RELATIONS =>
    [
        'roles' => [ Arango::TYPE => AQLType::EDGE , Arango::VALUE => 'editor' ] ,
    ] ,
]) ;
```

The document is written, then the link `users/paul` → `roles/editor`. The controllers use this option for the fields of type [`AQLType::EDGE`](../controllers/payloads.md#edge-type--relations-as-separate-output).

### What becomes of the link

By default, a document only has **one** link under this name: the new one replaces all the old ones. Alice has the roles `admin` and `editor`, Bob has the role `admin`:

| `update()` with… | The roles after the call |
|---|---|
| Alice, `Arango::VALUE => 'editor'` | `editor` only: `admin` is removed |
| Alice, `Arango::VALUE => null` or `''` | none |
| Alice, without `Arango::VALUE` | none |
| Alice, without `Arango::RELATIONS` | `admin` and `editor`: nothing changes |
| Bob, `Arango::VALUE => 'editor'` and `Arango::UNIQUE => false` | `admin` and `editor`: the link is added |

A link that already exists is kept as it is, with its attributes and its dates: the listeners of the model of the links are not told. In the first row, the link from Alice to `editor` is neither deleted nor created again.

### When a link cannot be replaced

**The situation.** Zoé has the role `editor`. The role `admin` must take its place, but a listener refuses this role:

```php
use oihana\arango\enums\Arango ;

$userHasRoles->beforeInsert->connect( fn() => throw new DomainException( 'This role is refused.' ) ) ;

$users->update
([
    Arango::VALUE     => 'zoe' ,
    Arango::DOC       => [ 'city' => 'Lyon' ] ,
    Arango::RELATIONS => [ 'roles' => [ Arango::VALUE => 'admin' ] ] ,
]) ; // DomainException: This role is refused.
```

**Zoé keeps the role `editor`.** The new link is created first, and the old one is only deleted next. The error always reaches you:

| What fails | The role of Zoé after the call |
|---|---|
| the creation of the link to `admin` is refused | `editor` |
| the deletion of the link to `editor` is refused | `editor`: the link to `admin` is removed |
| a listener of `afterInsert`, once the link to `admin` is created | `admin` |
| a listener of `afterDelete`, once the link to `editor` is deleted | `admin` |

The city is changed in every case: the document is written before its links.

**When a unique index only allows one link per document**, the base refuses the new link while the old one is there. The old one is then deleted first, and the new one is created next. If it fails again, the old one is put back, with its key, its attributes and its dates. Three things change in this case:

- the listeners of `beforeInsert` are told twice of the new link, once per attempt;
- an old link that is put back is a creation: the listeners of `afterDelete`, then those of `afterInsert`, are told;
- when a listener of `afterDelete` fails, Zoé keeps `editor`.

### The options of a relation

| Option | What it does |
|---|---|
| `Arango::TYPE` | `AQLType::EDGE`, which can be left out. Another type is allowed, but the model does nothing with it: see [A relation of another type](#a-relation-of-another-type). |
| `Arango::VALUE` | The key of the other document, or its full `_id`. |
| `Arango::UNIQUE` | `true` by default: replaces the existing links. `false`: adds one. |
| `Arango::DIRECTION` | `Traversal::OUTBOUND` by default: the link starts from the document written. `Traversal::INBOUND`: it arrives at it. |
| `Arango::EDGES` or `Arango::MODEL` | The model of the links, when `AQL::EDGES` does not give it. |
| `Arango::KEY` | The attribute of the document used as the end of the link, `_key` by default. |

### A relation of another type

**The situation.** Alice is changed, with a role and a photo. The role is a link: the model writes it. The photo is stored by your application, in its own way. Both are given in the same call:

```php
use oihana\arango\controllers\enums\AQLType ;
use oihana\arango\enums\Arango ;
use oihana\models\notices\AfterUpdate ;

// Your code takes care of the photo, once Alice is written.
$users->afterUpdate->connect( function( AfterUpdate $notice ) use ( $album )
{
    $photo = $notice->context[ Arango::RELATIONS ][ 'photo' ] ?? null ;

    if( $photo !== null )
    {
        $album->attach( $notice->data->_key , $photo[ Arango::VALUE ] ) ;
    }
}) ;

$users->update
([
    Arango::VALUE     => 'alice' ,
    Arango::DOC       => [ 'name' => 'Alice' ] ,
    Arango::RELATIONS =>
    [
        'roles' => [ Arango::TYPE => AQLType::EDGE , Arango::VALUE => 'editor' ] ,
        'photo' => [ Arango::TYPE => 'picture'     , Arango::VALUE => '42'     ] ,
    ] ,
]) ;
```

| The relation | What the model does | Who takes care of it |
|---|---|---|
| `roles`, of type `AQLType::EDGE` | It writes the link `users/alice` → `roles/editor`. | The model |
| `photo`, of type `'picture'` | **Nothing**: no link, no attribute in the document, no error. | Your code |

In a controller, `afterModelCall()` does as well: it receives the same options in `$init`.

- **This is intended, and safe for your data.** A library can carry its own relations along with the write, without the model knowing them.
- ⚠ **When nobody takes care of it, the relation is lost in silence.** This is also what happens to a misspelt type, such as `'egde'`. Use the constant `AQLType::EDGE`, or give no type.
- **The rule holds for every method**, `updateMany()` included: it only refuses the links. But it tells no listener.

### The pitfalls

- **`updateMany()` refuses the links of `Arango::RELATIONS`.** It raises an `InvalidArgumentException` before it writes anything. `insert()`, `update()`, `replace()`, `upsert()` and `repsert()` write the links.
- **The document is written before its links.** When a link fails, the call raises an error, but the document stays written. Its old links [are not lost](#when-a-link-cannot-be-replaced).
- **This is not a transaction.** If the server stops between two queries, the document may keep the old link and the new one. With a unique index that only allows one link, it may keep none.
- **A listener of `beforeDelete` that refuses every deletion leaves both links.** The new one is created, the old one cannot go, and the new one can no longer be removed.
- **One link per name and per call.** A list, such as `Arango::VALUE => [ 'admin' , 'editor' ]`, raises an error, and the existing links stay. For several links, call [`insertEdge()`](edges.md#insertedge--create-a-link) for each one.
- **Adding a link that already exists raises an error 409**, with `Arango::UNIQUE => false`.
- **From the other side, the replacement touches other documents.** Changing the `editor` role with `Traversal::INBOUND` and `Arango::VALUE => 'zoe'` takes this role away from Alice: `editor` has a single user left.
- **The other document is not checked.** A link to a role that does not exist is accepted.

## When a key is missing

What is not declared is closed, but the refusal does not always show:

| What is missing | What happens |
|---|---|
| `AQL::DATABASE`, or an unknown identifier | The model is built. The first query fails, and the message names the cause: [see below](#without-a-database-the-first-query-fails). |
| `AQL::COLLECTION` | The model is built. The first query is refused by the server, error 400. |
| `AQL::FIELDS` | The whole document is returned, **with all its attributes**. |
| `AQL::SCHEMA` | Each document is a `stdClass`. |
| `AQL::FILTERS`, `AQL::FACETS`, `AQL::GROUPABLE` | The request of the client is refused, error 400. |
| `AQL::SORTABLE` | The request is ignored: the ordinary list is returned. |
| `AQL::SEARCHABLE` | The search is ignored: **all** the documents are returned. |
| `AQL::BOUNDS` | `bounds()` returns an empty array, without querying the database. |
| `AQL::AGGREGATABLE` | The group is returned without the sum asked for. |
| the relation of a `Filter::EDGES` or `Filter::JOIN` field | The read fails: the server answers that the collection does not exist, error 404. |

⚠ **Without `AQL::FIELDS`, nothing is hidden.** An attribute added to the database later reaches the client at once. Always declare your fields when the model is served to the outside.

### Without a database, the first query fails

**The situation.** A letter is missing in the name of the database.

```php
$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::DATABASE   => 'arngo' , // instead of 'arango'
]) ;

$users->list() ;
// Error : The model of the collection "users" has no database : "arngo" is not in the container.
```

The end of the message says what is missing:

| What is written | The end of the message |
|---|---|
| nothing, or an empty text | `AQL::DATABASE is not declared.` |
| a name the container does not know | `"arngo" is not in the container.` |
| the name of another service | `"logger" is not an ArangoDB object in the container.` |
| another object | `AQL::DATABASE is neither an identifier nor an ArangoDB object.` |

- **The error is a PHP `Error`, not an `Exception`.** The declaration is at fault, not the request of the client: the controllers do not catch it and do not show this message.
- **With `AQL::INDEXES`, the error comes as soon as the model is built.** The model then tries to create the collection and its indexes. With `AQL::LAZY => false`, it creates nothing, and the error waits for the first query.
- **A few methods answer without an error.** `collectionExists()`, `collectionCreate()` and `truncate()` return `false`, and `diagnose()` reports `no database available`.

## When a key is misspelt

**The situation.** We write `'filterss'` instead of `AQL::FILTERS`, or `'requirs'` instead of `Field::REQUIRES`. A key nothing reads raises no error. ⚠ On a permission, the field is then served to everyone.

Two habits avoid it. Use the constants, not the strings: PHP refuses a constant that does not exist. Then run the [`doctor`](../commands/arangodb.md#doctor--structure-health-check) command, which reads your declarations:

```
note the model has the key "filterss", which nothing reads
note fields.city has the key "requirs", which nothing reads
note filters.city has the type "strin", which does not exist
```

Its [notes](../commands/arangodb.md#the-notes) also report a treatment that does not exist, a field the class does not declare, and a relation whose model is not found.

### A real key, in the wrong place

**The situation.** The `S` of `AQL::FILTERS` is forgotten. The constant `AQL::FILTER` exists: PHP says nothing. But it is the option of a call, and a model does not read it.

```php
$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::DATABASE   => 'arango' ,
    AQL::FILTER     => [ 'name' => FilterType::STRING ] , // it takes AQL::FILTERS
]) ;
```

No filter is declared then, and the request of a client is refused, error 400. `doctor` names the key:

```
note the model has the key "filter", which it does not read
```

| What is written on the model | What it takes |
|---|---|
| `AQL::FILTER` | `AQL::FILTERS` for the filters allowed, `AQL::CONDITIONS` for a condition that always applies |
| `AQL::SORT` | `AQL::SORT_DEFAULT` for the default sort, `AQL::SORTABLE` for the sorts allowed |
| `AQL::REQUIRES` | `Field::REQUIRES` on each field to protect, `AQL::REQUIRES` in the definition of a relation |

- ⚠ **`AQL::REQUIRES` given to the model protects nothing.** Every field is served to everyone.
- **Only the options of the model are checked this way.** A real key misplaced in a field, a relation or a facet is not reported, except [`Field::ALTERS` beside a treatment](../commands/arangodb.md#the-notes).
- **A class of yours is not checked.** A class that extends `Documents` or `Edges` may read its own options.

### The right key, with a value of the wrong shape

| What is written | What happens |
|---|---|
| `AQL::FIELDS => [ 'name' ]` | Wrong query, refused by the server: it takes “name => treatment”. |
| `AQL::FILTERS => [ 'city' ]` | `city` is not recognised, the filter is refused, error 400: it takes “name => type”. |
| `AQL::FACETS => [ 'city' ]` | The facet is not recognised, error 400: it takes “name => definition”. |
| `AQL::FILTERS => 'city'`, a string instead of an array | PHP error as soon as the model is built. The same goes for `AQL::SORTABLE` and `AQL::CONDITIONS`. |
| `AQL::SCHEMA` with a class that does not exist | Each document is a `stdClass`. `doctor` reports it, and fails. |

`AQL::SORTABLE`, `AQL::GROUPABLE`, `AQL::SEARCHABLE`, `AQL::BOUNDS` and `AQL::AGGREGATABLE`, on the other hand, accept a plain list of names.

## See also

- [`Documents` and `Edges` models](../models.md) — the entry page, and the list of the methods.
- [How a model is built](traits.md) — the traits that read these keys, and how to add a method.
- [Reading documents](reading.md) — what each read does with these declarations.
- [Writing documents](writing.md) — creating, changing and deleting documents.
- [The links between documents](edges.md) — each method of an `Edges` model.
- [Field projection](../projection.md) — the treatments, the skins and the permissions of a field.
- [Edges and joins projection](../edges-joins-projection.md) — showing the linked documents in a response.
- [Slim controllers](../controllers/README.md) — serving a model over HTTP.
