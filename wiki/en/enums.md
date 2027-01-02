# Enums reference

An *enum*, in this documentation, is a class that holds nothing but constants. `Traversal`, for instance, holds the three directions of a link. The library has more than a hundred of them. This page says what each one is for, and where to find the full explanation.

**In short:**

- to declare a model and use it, the first sections are enough;
- the short lists, from which you choose a value, are given in full;
- of the long ones, this page names the most useful constants. The name of the class leads to the complete list, in the code.

| What I want to do | The section |
|---|---|
| Say what a model holds and what it returns | [Declaring a model](#declaring-a-model) |
| Filter, count, group | [Reading and filtering](#reading-and-filtering) |
| Create, change, store in a list | [Writing](#writing) |
| Follow the links between documents | [Linking](#linking) |
| Look for a word in a text | [Searching](#searching) |
| Serve a model over HTTP | [Exposing through a controller](#exposing-through-a-controller) |
| Connect, create an index, run a command | [Administering the database](#administering-the-database) |
| Compose a query yourself | [Writing an AQL query](#writing-an-aql-query) |

## Why a constant rather than a text

**The situation.** You declare the fields a client may sort by, and a letter is missing.

| What I write | What happens |
|---|---|
| `'sortble' => [ 'name' ]` | No error. The key is ignored, and so is `?sort=name`. Only the [`doctor`](commands/arangodb.md#the-notes) command reports it. |
| The same mistake in the constant: `SORTBLE` | PHP stops: `Undefined constant oihana\arango\db\enums\AQL::SORTBLE`. |

A constant is nothing more than its text: `AQL::SORTABLE` is `'sortable'`. Both spellings are therefore accepted everywhere, but only the constant reports a typing mistake, and your editor completes it for you.

## Listing the constants of a class

**The situation.** An administration screen offers a menu with the possible directions of a link. Rather than copying them, ask the class:

```php
use oihana\arango\db\enums\Traversal ;

Traversal::getConstantKeys()     ; // [ 'ANY' , 'INBOUND' , 'OUTBOUND' ]
Traversal::includes( 'INBOUND' ) ; // true
Traversal::includes( 'SIDE' )    ; // false
```

| The method | What it returns |
|---|---|
| `getAll()` | The constants, as name => value. |
| `getConstantKeys()` | The names. |
| `getConstantValues()` | The values, in the order of the class. |
| `enums()` | The values, sorted and without duplicates. |
| `includes( $value )` | `true` if the value exists. |
| `get( $value , $default )` | The value if it exists, otherwise `$default`. |
| `validate( $value )` | Nothing. If the value does not exist, a `ConstantException`: `Invalid constant : "SIDE"`. |

### The pitfalls

- **`includes()` compares the value, not the name.** `Filter::DATETIME` is `'dateTime'`: `Filter::includes( 'dateTime' )` answers `true`, and `Filter::includes( 'DATETIME' )` answers `false`.
- **Case matters.** `Traversal::includes( 'inbound' )` answers `false`.
- **A few classes also hold an array**, like `Filter::PROJECTED` or `Facet::TYPES`. `getAll()` returns it with the rest: do not put its result as it is in a menu.

These methods come from `ConstantsTrait`, in the [`oihana/php-reflect`](getting-started/dependencies.md#oihanaphp-reflect) library. Your own classes of constants may use it too.

## Declaring a model

### `AQL`

This is the common vocabulary of the library: the keys of a model, of a relation or of a query. `Arango` holds **all** the keys of `AQL`, and adds those of the calls and of the controllers. `Arango::FIELDS` and `AQL::FIELDS` are the same key: importing `Arango` alone is enough.

| Enum | What it is for | The most useful |
|---|---|---|
| [`AQL`](../../src/oihana/arango/db/enums/AQL.php) | The keys of a declaration: see [all the keys, by use](models/declaration.md#all-the-keys-by-use) | `AQL::COLLECTION`, `AQL::DATABASE`, `AQL::FIELDS`, `AQL::FILTERS`, `AQL::FACETS`, `AQL::SORTABLE`, `AQL::EDGES`, `AQL::JOINS`, `AQL::SCHEMA` |
| [`Arango`](../../src/oihana/arango/enums/Arango.php) | The same, and the options of a call: see [the common settings](models/reading.md#the-common-settings) | `Arango::KEY`, `Arango::VALUE`, `Arango::CONDITIONS`, `Arango::BINDS`, `Arango::LIMIT`, `Arango::OFFSET`, `Arango::SORT`, `Arango::SKIN`, `Arango::ACTIVE` |

### The fields, and what can be asked of them

Four names look alike. Here they are in one declaration:

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterType ;

[
    AQL::FIELDS  => [ 'created' => [ Field::FILTER => Filter::DATETIME ] ] , // how the field is returned
    AQL::FILTERS => [ 'created' => FilterType::DATE ] ,                      // what ?filter= compares in it
    AQL::FACETS  => [ 'city' => [ Facet::TYPE => Facet::FIELD ] ] ,          // what ?facets= does with it
]
```

| Enum | What it is for | The most useful |
|---|---|---|
| [`Field`](../../src/oihana/arango/enums/Field.php) | The options of a field: see [the projection](projection.md) and [the conditional fields](db/conditional-fields.md) | `Field::FILTER`, `Field::NAME`, `Field::FIELDS`, `Field::SKINS`, `Field::REQUIRES`, `Field::WHEN`, `Field::ELSE`, `Field::NULLABLE` |
| [`Filter`](../../src/oihana/arango/enums/Filter.php) | The way a field is returned: see [each treatment](db/helpers.md) | the next table |
| [`FilterType`](../../src/oihana/arango/models/enums/filters/FilterType.php) | The type of a field `?filter=` accepts: see [the filter types](db/filter.md#filter-types) | `FilterType::STRING`, `FilterType::NUMBER`, `FilterType::DATE`, `FilterType::BOOL`, `FilterType::ARRAY`, `FilterType::GEO`, `FilterType::VIRTUAL`: this is the whole list |
| [`Facet`](../../src/oihana/arango/models/enums/Facet.php) | The type and the options of a facet: see [the facet catalogue](db/facets.md#facet-type-catalogue) | `Facet::TYPE`, `Facet::FIELD`, `Facet::IN`, `Facet::EDGE`, `Facet::JOIN`, `Facet::OP`, `Facet::PROPERTY` |
| [`Bound`](../../src/oihana/arango/models/enums/Bound.php) | The options of a bound: see [declaring the bounds](db/bounds.md#model-declaration) | `Bound::PROPERTY`, `Bound::MIN`, `Bound::MAX`, `Bound::IGNORE`, `Bound::POSITIVE`, `Bound::REQUIRES`, `Bound::VALUE`: this is the whole list |

The treatments of `Filter` declared the most:

| Constant | What the field returns |
|---|---|
| `Filter::DEFAULT` | the value, as it is stored |
| `Filter::BOOL`, `Filter::NUMBER` | the value, converted to a boolean or to a number |
| `Filter::DATETIME` | a date in the ISO 8601 format |
| `Filter::TRANSLATE` | the text in the requested language |
| `Filter::URL` | the address of the document |
| `Filter::ID` | the key of the document |
| `Filter::ARRAY`, `Filter::ARRAY_COUNT` | a list, or the number of its elements |
| `Filter::DOCUMENT` | a sub-document, with its own fields |
| `Filter::MAP` | a list of sub-documents, with their own fields |
| `Filter::EDGE`, `Filter::EDGES`, `Filter::EDGES_COUNT` | one linked document, all the linked documents, or their number |
| `Filter::JOIN`, `Filter::JOINS`, `Filter::JOINS_COUNT` | a document named by its key, all those of a list of keys, or the number of these keys |
| `Filter::WRAP` | the linked document, stored under a key: see [wrapping the reference](edges-joins-projection.md#wrapping-the-reference-under-a-key--filterwrap) |

### The lists from which you choose a value

| Enum | Where to put it | The values |
|---|---|---|
| [`Hydration`](../../src/oihana/arango/db/enums/Hydration.php) | `AQL::HYDRATION` | `Hydration::CONSTRUCTOR`, by default: the sub-documents stay arrays.<br>`Hydration::REFLECTION`: they become objects. See [the two ways](models/declaration.md#objects-down-to-the-sub-documents--aqlhydration). |
| [`AggregatablePolicy`](../../src/oihana/arango/models/enums/AggregatablePolicy.php) | `AQL::AGGREGATABLE_POLICY` | For a sum or a maximum over an undeclared field.<br>`AggregatablePolicy::DROP`, by default: left out.<br>`AggregatablePolicy::STRICT`: refused, with an error.<br>`AggregatablePolicy::OPEN`: accepted. See [the aggregatable fields](db/grouping.md#restricting-aggregatable-fields). |

## Reading and filtering

| Enum | What it is for | The most useful |
|---|---|---|
| [`FilterParam`](../../src/oihana/arango/models/enums/filters/FilterParam.php) | The keys of a filter: see [the filters](db/filter.md#in-php) | `FilterParam::KEY`, `FilterParam::OP`, `FilterParam::VAL`, `FilterParam::ALT`, `FilterParam::MIN`, `FilterParam::MAX`, `FilterParam::QUANT`, `FilterParam::MATCH` |
| [`FilterComparator`](../../src/oihana/arango/models/enums/filters/FilterComparator.php) | The operator of a filter or of a facet: see [the operators](db/filter.md#operators) | `FilterComparator::EQ`, `FilterComparator::NE`, `FilterComparator::GT`, `FilterComparator::GE`, `FilterComparator::LT`, `FilterComparator::LE`, `FilterComparator::IN`, `FilterComparator::BETWEEN`, `FilterComparator::LIKE`, `FilterComparator::CONTAINS`, `FilterComparator::SW` |
| [`FilterArrayComparator`](../../src/oihana/arango/models/enums/filters/FilterArrayComparator.php) | The same operator, over the elements of a list: see [the array filters](db/filter.md#array-filters) | `FilterArrayComparator::ANY_EQ`, `FilterArrayComparator::ALL_GE`, `FilterArrayComparator::NONE_IN` |
| [`FilterFunction`](../../src/oihana/arango/models/enums/filters/FilterFunction.php) | The transformations of `alt`: see [the catalogue](db/filter.md#catalog-by-category) | `FilterFunction::LOWER`, `FilterFunction::TRIM`, `FilterFunction::LENGTH`, `FilterFunction::DATE_YEAR`, `FilterFunction::ROUND` |
| [`Group`](../../src/oihana/arango/models/enums/Group.php) | The keys of a grouping: see [grouping](db/grouping.md#model-side) | `Group::BY`, `Group::COUNT`, `Group::AGG`, `Group::ALT`, `Group::SORT` |
| [`CursorField`](../../src/oihana/arango/clients/cursor/enums/CursorField.php) | The options to read a long result: see [the cursor options](models/reading.md#cursor-options--arangocursor_options) | `CursorField::BATCH_SIZE`, `CursorField::TTL`, `CursorField::MEMORY_LIMIT`, `CursorField::MAX_RUNTIME`, `CursorField::STREAM` |

### The lists from which you choose a value

| Enum | Where to put it | The values |
|---|---|---|
| [`FilterLogic`](../../src/oihana/arango/models/enums/filters/FilterLogic.php) | At the start of a group of conditions | `FilterLogic::AND`: all of them.<br>`FilterLogic::OR`: at least one.<br>`FilterLogic::NOT`: the opposite of a condition, one at a time. See [the complex conditions](db/filter.md#complex-conditions). |
| [`FilterQuantifier`](../../src/oihana/arango/models/enums/filters/FilterQuantifier.php) | `FilterParam::QUANT` | `FilterQuantifier::ANY`, by default: at least one element.<br>`FilterQuantifier::ALL`: all of them.<br>`FilterQuantifier::NONE`: none.<br>For "at least three", write the number: `3`. See [the `quant` key](db/filter.md#array-quantifiers--the-quant-key). |
| [`FilterMatch`](../../src/oihana/arango/models/enums/filters/FilterMatch.php) | In `FilterParam::MATCH`, to combine the conditions of one element | `FilterMatch::ALL`: all of them.<br>`FilterMatch::ANY`: at least one.<br>`FilterMatch::NONE`: none. |
| [`FilterDate`](../../src/oihana/arango/models/enums/filters/FilterDate.php) | `FilterParam::VAL`, on a `FilterType::DATE` field | `FilterDate::NOW`: now.<br>`FilterDate::YESTERDAY`: yesterday.<br>`FilterDate::TOMORROW`: tomorrow.<br>`FilterDate::CURRENT_TIMESTAMP`: now, in milliseconds.<br>The other constants of the class are not filter values. |
| [`GeoFilterParam`](../../src/oihana/arango/models/enums/filters/GeoFilterParam.php) | In the point of a `distance` filter | `GeoFilterParam::LAT`, `GeoFilterParam::LNG`, `GeoFilterParam::LON`: the short names of `latitude` and `longitude`. See [the `distance` operator](db/filter.md#distance-operator-geolocation). |
| [`FacetAggregator`](../../src/oihana/arango/models/enums/facets/FacetAggregator.php) | `Facet::AGG`, `Group::FUNC` | `FacetAggregator::COUNT`, `FacetAggregator::SUM`, `FacetAggregator::AVG`, `FacetAggregator::MIN`, `FacetAggregator::MAX`. See [the aggregate over linked documents](db/facets.md#facetedge_aggregate--facetjoin_aggregate--aggregate-over-linked-documents). |
| [`ArrayComparator`](../../src/oihana/arango/db/enums/ArrayComparator.php) | `Arango::MATCH`, with `exist()` | `ArrayComparator::ALL`: all the given keys exist.<br>`ArrayComparator::ANY`: at least one.<br>`ArrayComparator::NONE`: none. See [`exist()`](models/reading.md#exist--know-whether-a-document-exists). |

## Writing

| Enum | Where to put it | The values |
|---|---|---|
| [`Clause`](../../src/oihana/arango/db/enums/Clause.php) | `Arango::RETURN` | `Clause::NEW`, by default: the document after the write.<br>`Clause::OLD`: the document before it.<br>`Clause::WITH_STATUS`: the document, and what happened to it. See [`upsert()`](models/writing.md#upsert--create-or-change).<br>`Clause::CURRENT` and `Clause::OPTIONS` are for writing a query. |
| [`UpsertType`](../../src/oihana/arango/db/enums/UpsertType.php) | It is read in the answer of `Clause::WITH_STATUS` | `UpsertType::INSERT`: created.<br>`UpsertType::UPDATE`: changed.<br>`UpsertType::REPLACE`: replaced. |
| [`OverwriteMode`](../../src/oihana/arango/db/enums/OverwriteMode.php) | `overwriteMode`, in the options of a creation, when the key already exists | `OverwriteMode::CONFLICT`, by default: an error.<br>`OverwriteMode::IGNORE`: the document is kept as it is.<br>`OverwriteMode::UPDATE`: it is completed.<br>`OverwriteMode::REPLACE`: it is replaced. See [`insert()`](models/writing.md#insert--create-a-document). |
| [`ArrayMode`](../../src/oihana/arango/models/enums/ArrayMode.php) | `AQL::ARRAYS`, `Arango::MODE` | `ArrayMode::LIST`, by default: duplicates are allowed.<br>`ArrayMode::SET`: each value only once.<br>`ArrayMode::SORTED_SET`: only once, and in the order of the values. See [the modes](db/arrays.md#ordering-modes-arraymode). |
| [`Side`](../../src/oihana/arango/models/enums/Side.php) | `Arango::SIDE`, with `arrayInsert()` | `Side::RIGHT`, by default: at the end of the list.<br>`Side::LEFT`: at the start. See [`arrayInsert`](db/arrays.md#arrayinsert). |

## Linking

| Enum | Where to put it | The values |
|---|---|---|
| [`Traversal`](../../src/oihana/arango/db/enums/Traversal.php) | `AQL::DIRECTION`, and the methods of an `Edges` model | `Traversal::OUTBOUND`: from the start to the end.<br>`Traversal::INBOUND`: from the end to the start.<br>`Traversal::ANY`: both. See [choosing the direction](models/edges.md#choosing-the-direction). |
| [`Purge`](../../src/oihana/arango/models/enums/Purge.php) | `AQL::PURGE` | `Purge::OUTBOUND`: deleting the start of a link deletes its end too.<br>`Purge::INBOUND`: deleting the end deletes the start too.<br>`Purge::BOTH`: both. See [the directional purge](lifecycle-signals-cascade.md#layer-2--directional-purge-of-linked-documents-purge). |
| [`Scope`](../../src/oihana/arango/enums/Scope.php) | `Field::SCOPE`, on a field of a relation | `Scope::VERTEX`, by default: the field is read on the linked document.<br>`Scope::EDGE`: it is read on the link itself. See [the properties of the link](edges-joins-projection.md#projecting-edge-properties--fieldscope). |

⚠ **`Purge` and `Traversal` share values, not effects.** `Purge::OUTBOUND` deletes documents; `Traversal::OUTBOUND` only chooses a direction.

## Searching

| Enum | What it is for | The most useful |
|---|---|---|
| [`Search`](../../src/oihana/arango/models/enums/Search.php) | The options of a search, on the model or on a field: see [the per-field options](db/search/per-field-options.md) | `Search::NAME`, `Search::FIELDS`, `Search::ANALYZER`, `Search::BOOST`, `Search::FUZZY`, `Search::EXACT`, `Search::PHRASE`, `Search::OPERATOR`, `Search::ACROSS`, `Search::ACCENT` |
| [`BuiltinAnalyzer`](../../src/oihana/arango/clients/analyzer/enums/BuiltinAnalyzer.php) | The analyzers ArangoDB provides: see [the built-in analyzers](db/analyzers.md#built-in-analyzers) | `BuiltinAnalyzer::IDENTITY`, `BuiltinAnalyzer::TEXT_FR`, `BuiltinAnalyzer::TEXT_EN` |
| [`FederatedSearchParam`](../../src/oihana/arango/search/enums/FederatedSearchParam.php) | The keys of a search in several collections: see [the configuration](db/search/federated.md#configuration) | `FederatedSearchParam::VIEW`, `FederatedSearchParam::MODELS`, `FederatedSearchParam::SEARCHABLE`, `FederatedSearchParam::REQUIRES`, `FederatedSearchParam::SKIN` |

### The lists from which you choose a value

| Enum | Where to put it | The values |
|---|---|---|
| [`Logic`](../../src/oihana/arango/db/enums/Logic.php) | `Search::OPERATOR` | `Logic::AND`: every word must be found.<br>`Logic::OR`, by default: with a View, one word is enough; without a View, the text is searched as a block. See [requiring every word](db/search/README.md#requiring-every-word-of-a-term-searchoperator).<br>`Logic::NOT` is for writing a query. |
| [`AnalyzerFeature`](../../src/oihana/arango/clients/analyzer/enums/AnalyzerFeature.php) | The options of an analyzer you create | `AnalyzerFeature::FREQUENCY` and `AnalyzerFeature::NORM`: rank by relevance.<br>`AnalyzerFeature::POSITION`: search an exact phrase.<br>`AnalyzerFeature::OFFSET`: find the place of a word in the text. See [what they unlock](db/analyzers.md#features--what-they-unlock). |
| [`CaseFolding`](../../src/oihana/arango/clients/analyzer/enums/CaseFolding.php) | The case of an analyzer | `CaseFolding::LOWER`, by default: lower case.<br>`CaseFolding::UPPER`: upper case.<br>`CaseFolding::NONE`: unchanged. |
| [`StreamType`](../../src/oihana/arango/clients/analyzer/enums/StreamType.php) | The way an `ngram` analyzer cuts a word | `StreamType::BINARY`, by default: by byte.<br>`StreamType::UTF8`: by character, which an accented text needs. |
| [`ViewType`](../../src/oihana/arango/clients/view/enums/ViewType.php) | It is read on a View | `ViewType::ARANGOSEARCH`: an ordinary View.<br>`ViewType::SEARCH_ALIAS`: a View that gathers indexes of several collections. |
| [`StoreValues`](../../src/oihana/arango/clients/view/enums/StoreValues.php) | `storeValues`, on a View | `StoreValues::NONE`, by default.<br>`StoreValues::ID`: the View keeps the identifier of the document. See [the parameters](clients/arangosearch.md#arangosearchlink-parameters). |
| [`Compression`](../../src/oihana/arango/clients/view/enums/Compression.php) | The compression of the values a View keeps | `Compression::LZ4`, by default.<br>`Compression::NONE`: none. |
| [`ConsolidationPolicyType`](../../src/oihana/arango/clients/view/enums/ConsolidationPolicyType.php) | The way a View gathers its files | `ConsolidationPolicyType::TIER`, by default: by groups of similar size.<br>`ConsolidationPolicyType::BYTES_ACCUM`: by their total size. |

## Exposing through a controller

`Arango` also gives the keys of a controller: `Arango::PAYLOAD`, `Arango::RULES`, `Arango::CUSTOM_RULES`, `Arango::SKINS`, `Arango::SKIN_DEFAULT`, `Arango::ARGS`, `Arango::AUTHORIZER`… See [the controllers](controllers/README.md).

| Enum | What it is for | The most useful |
|---|---|---|
| [`AQLType`](../../src/oihana/arango/controllers/enums/AQLType.php) | The type of a field received over HTTP: see [the catalogue](controllers/payloads.md#aqltype-catalog) | `AQLType::STRING`, `AQLType::INT`, `AQLType::FLOAT`, `AQLType::BOOL`, `AQLType::DATE`, `AQLType::ARRAY`, `AQLType::I18N`, `AQLType::EDGE`, `AQLType::PAYLOAD` |
| [`ModelOperation`](../../src/oihana/arango/controllers/enums/ModelOperation.php) | The call a controller prepares, to read in `Arango::OPERATION`: see [knowing which call you are serving](controllers/README.md#knowing-which-call-you-are-serving-arangooperation) | `ModelOperation::LIST`, `ModelOperation::GET`, `ModelOperation::INSERT`, `ModelOperation::UPDATE`, `ModelOperation::REPLACE`, `ModelOperation::DELETE`, `ModelOperation::COUNT`, `ModelOperation::EXIST`, `ModelOperation::LAST`, `ModelOperation::TRAVERSE`, `ModelOperation::TRAVERSE_FIRST`: this is the whole list |

Two others come from the libraries this one depends on: `Skin` (`oihana\controllers\enums`), for [the skins](controllers/skins.md#canonical-skin-catalog), and `HttpMethod` (`oihana\enums\http`), for [the rules per method](controllers/rules.md).

## Administering the database

### The connection

| Enum | Where to put it | The values |
|---|---|---|
| [`ArangoConfig`](../../src/oihana/arango/db/enums/ArangoConfig.php) | The configuration of `ArangoDB`: see [the keys](db/quickstart.md#configuration--arangoconfig-keys) | `ArangoConfig::ENDPOINT`, `ArangoConfig::DATABASE`, `ArangoConfig::USER`, `ArangoConfig::PASSWORD`, `ArangoConfig::TYPE`, `ArangoConfig::CONNECTION`, `ArangoConfig::TIMEOUT`, `ArangoConfig::BATCH_SIZE`, `ArangoConfig::MAX_RUNTIME`, `ArangoConfig::ENCRYPT`, `ArangoConfig::LAZY` |
| [`AuthType`](../../src/oihana/arango/clients/enums/AuthType.php) | `ArangoConfig::TYPE` | `AuthType::BASIC`, by default: a name and a password.<br>`AuthType::JWT`: a token. See [authentication](clients/resilience.md#authentication). |
| [`ConnectionMode`](../../src/oihana/arango/clients/enums/ConnectionMode.php) | `ArangoConfig::CONNECTION` | `ConnectionMode::KEEP_ALIVE`, by default: the connection is kept from one request to the next.<br>`ConnectionMode::CLOSE`: it is closed each time. See [the connection mode](clients/resilience.md#connection-mode-and-keep-alive). |
| [`ServerMode`](../../src/oihana/arango/clients/enums/ServerMode.php) | It is read in the answer of `availability()` | `ServerMode::DEFAULT`: the server reads and writes.<br>`ServerMode::READONLY`: it refuses the writes. |
| [`ErrorCode`](../../src/oihana/arango/clients/exceptions/enums/ErrorCode.php) | The number of a server error: see [error handling](clients/documents.md#error-handling) | For instance `ErrorCode::ARANGO_DOCUMENT_NOT_FOUND` (1202), `ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED` (1210) or `ErrorCode::ARANGO_CONFLICT` (1200). |

### The collections and the indexes

| Enum | Where to put it | The values |
|---|---|---|
| [`CollectionType`](../../src/oihana/arango/clients/collection/enums/CollectionType.php) | `AQL::TYPE` | `CollectionType::DOCUMENT`: documents.<br>`CollectionType::EDGE`: links. `Documents` and `Edges` already give the right one. |
| [`OnDuplicate`](../../src/oihana/arango/clients/collection/enums/OnDuplicate.php) | `onDuplicate`, for an import | `OnDuplicate::ERROR`, by default: the row is refused.<br>`OnDuplicate::IGNORE`: it is skipped.<br>`OnDuplicate::UPDATE`: it completes the document.<br>`OnDuplicate::REPLACE`: it replaces it. See [the bulk import](clients/documents.md#bulk-import-json-lines). |
| [`TransactionStatus`](../../src/oihana/arango/clients/transaction/enums/TransactionStatus.php) | It is read on a transaction | `TransactionStatus::RUNNING`: in progress.<br>`TransactionStatus::COMMITTED`: committed.<br>`TransactionStatus::ABORTED`: cancelled. See [inspecting a transaction](clients/transactions.md#inspecting-and-recovering-transactions). |
| [`IndexType`](../../src/oihana/arango/db/enums/IndexType.php) | The type of an index: see [choosing an index type](indexes.md#choose-an-index-type) | `IndexType::PERSISTENT`, `IndexType::TTL`, `IndexType::GEO`, `IndexType::INVERTED`, `IndexType::MDI`, `IndexType::MDI_PREFIXED`, `IndexType::VECTOR` |
| [`FaithParam`](../../src/oihana/arango/db/enums/FaithParam.php) | The parameters of a vector index | `FaithParam::DIMENSION`, `FaithParam::METRIC`, `FaithParam::N_LISTS`, `FaithParam::DEFAULT_N_PROBE`, `FaithParam::FACTORY`, `FaithParam::TRAINING_ITERATIONS`. See [the similarity search](indexes.md#similarity-search--vector). |
| [`VectorMetric`](../../src/oihana/arango/db/enums/VectorMetric.php) | `FaithParam::METRIC` | `VectorMetric::COSINE`: the angle between two vectors.<br>`VectorMetric::L2`: their distance.<br>`VectorMetric::INNER_PRODUCT`: the angle and the length. |

There is a second `IndexType`, in `oihana\arango\clients\collection\indexes\enums`. It is the one of the [client](clients/indexes.md#the-indextype-enum): it also knows the indexes the server creates on its own (`PRIMARY`, `EDGE`) and the old `FULLTEXT`. The values they share are identical.

The keys of an index (`IndexOptions::FIELDS`, `IndexOptions::UNIQUE`…) are constants of the option class itself: see [the index options](options.md#index-options--optionsindexes).

### The commands

| Enum | What it is for | The most useful |
|---|---|---|
| [`ArangoAction`](../../src/oihana/arango/commands/enums/ArangoAction.php) | The actions of the `arangodb` command: see [the actions](commands/arangodb.md#available-actions) | `ArangoAction::DUMP`, `ArangoAction::RESTORE`, `ArangoAction::DOCTOR`, `ArangoAction::MIGRATE`, `ArangoAction::VIEWS`, `ArangoAction::ANALYZERS`, `ArangoAction::COLLECTIONS` |
| [`ArangoCommandParam`](../../src/oihana/arango/commands/enums/ArangoCommandParam.php) | The keys of its declaration: see [the wiring](commands/arangodb.md#di-wiring) | `ArangoCommandParam::DIRECTORY`, `ArangoCommandParam::MODELS`, `ArangoCommandParam::ANALYZERS`, `ArangoCommandParam::MIGRATIONS_PATH`, `ArangoCommandParam::RETENTION` |
| [`DocumentsCommandAction`](../../src/oihana/arango/commands/enums/DocumentsCommandAction.php) | The actions of the command of a collection: see [`DocumentsCommand`](commands.md#documentscommand) | `DocumentsCommandAction::LIST`, `DocumentsCommandAction::GET`, `DocumentsCommandAction::INSERT`, `DocumentsCommandAction::DELETE`, `DocumentsCommandAction::HARVEST` |
| [`DocumentsCommandParam`](../../src/oihana/arango/commands/enums/DocumentsCommandParam.php) | The keys of its declaration | `DocumentsCommandParam::DOCUMENTS`, `DocumentsCommandParam::ACTIONS`, `DocumentsCommandParam::SKIN` |
| [`DocumentsCommandOption`](../../src/oihana/arango/commands/enums/DocumentsCommandOption.php) | Its own option | `DocumentsCommandOption::OPTIMIZED`: `--optimized`, for `count`. |

### What the checks say

| Enum | Where to read it | The values |
|---|---|---|
| [`DiffStatus`](../../src/oihana/arango/db/enums/DiffStatus.php) | The report of `doctor`, `views` and `analyzers`: see [the statuses](commands/arangodb.md#report-statuses) | `DiffStatus::IN_SYNC`: matches the declaration.<br>`DiffStatus::MISSING`: absent from the server.<br>`DiffStatus::DRIFTED`: different.<br>`DiffStatus::INVALID`: cannot be compared.<br>`DiffStatus::UNREACHABLE`: the server does not answer. |
| [`DiffKind`](../../src/oihana/arango/db/enums/DiffKind.php) | The same report | `DiffKind::COLLECTION`, `DiffKind::INDEXES`, `DiffKind::VIEW`, `DiffKind::ANALYZER`, `DiffKind::SCHEMA`: what is compared. |
| [`MigrationStatus`](../../src/oihana/arango/migrations/enums/MigrationStatus.php) | The tracking of the migrations: see [the database tracking](commands/arangodb.md#the-database-tracking) | `MigrationStatus::ACTIVE`: started, not finished.<br>`MigrationStatus::COMPLETED`: succeeded.<br>`MigrationStatus::FAILED`: failed. |
| [`MigrationKind`](../../src/oihana/arango/migrations/enums/MigrationKind.php) | The same tracking | `MigrationKind::MIGRATE`: a migration.<br>`MigrationKind::DOCTOR`: a repair made by `doctor`. |
| [`Statistic`](../../src/oihana/arango/db/enums/Statistic.php) | The measures of a query, for instance `Statistic::EXECUTION_TIME` or `Statistic::SCANNED_FULL` | See [profiling a query](db/explain-and-profiling.md#the-executionstats-object). |
| [`Extra`](../../src/oihana/arango/db/enums/Extra.php) | What the server adds to a result: see [the metadata](db/quickstart.md#cursor-metadata) | `Extra::STATS`, `Extra::PROFILE`, `Extra::PLAN`, `Extra::WARNINGS` |
| [`Node`](../../src/oihana/arango/db/enums/Node.php) | The measures of one step of the query | `Node::ID`, `Node::CALLS`, `Node::ITEMS`, `Node::RUNTIME` |

## Writing an AQL query

The models write their queries themselves. These enums are for when you [compose one](aql/aql-building-queries.md) with the functions of the library.

| Enum | What it is for | The most useful |
|---|---|---|
| [`Operation`](../../src/oihana/arango/db/enums/Operation.php) | The operations of AQL: see [the operations](aql/aql-operations.md) | `Operation::FOR`, `Operation::FILTER`, `Operation::SORT`, `Operation::LIMIT`, `Operation::RETURN` |
| [`Comparator`](../../src/oihana/arango/db/enums/Comparator.php) | The comparisons: see [the operators](aql/aql-operators.md#simple-comparison) | `Comparator::EQUAL`, `Comparator::NOT_EQUAL`, `Comparator::GREATER_THAN`, `Comparator::LESS_THAN`, `Comparator::IN`, `Comparator::LIKE`, `Comparator::MATCH` |
| [`Operator`](../../src/oihana/arango/db/enums/Operator.php) | The other words of a query | `Operator::DISTINCT`, `Operator::INTO`, `Operator::KEEP`, `Operator::WITH_COUNT`, `Operator::AT_LEAST`, `Operator::RANGE` |
| [`DateUnit`](../../src/oihana/arango/db/enums/DateUnit.php) | The unit of a date computation: see [date arithmetic](aql/aql-functions-dates.md#arithmetic) | `DateUnit::YEAR`, `DateUnit::MONTH`, `DateUnit::DAY`, `DateUnit::HOUR`, `DateUnit::MINUTE`, `DateUnit::SECOND`, `DateUnit::MILLISECOND` |
| [`DateFormat`](../../src/oihana/arango/db/enums/DateFormat.php) | The pieces of a date format | `DateFormat::YEAR_PADDED` (`%yyyy`), `DateFormat::MONTH_PADDED` (`%mm`), `DateFormat::DAY_PADDED` (`%dd`), `DateFormat::HOUR_PADDED` (`%hh`), `DateFormat::MINUTE_PADDED` (`%ii`), `DateFormat::SECOND_PADDED` (`%ss`) |
| [`WeekDay`](../../src/oihana/arango/db/enums/WeekDay.php) | The number of a day, as AQL gives it | From `WeekDay::SUNDAY` (0) to `WeekDay::SATURDAY` (6) |

### The lists from which you choose a value

| Enum | Where to put it | The values |
|---|---|---|
| [`CollectionOption`](../../src/oihana/arango/db/enums/options/CollectionOption.php) | `method`, in `CollectOptions` | The way to group: `CollectionOption::HASH` or `CollectionOption::SORTED`. Despite its name, it does not set up a collection. |
| [`TraversalOption`](../../src/oihana/arango/db/enums/options/TraversalOption.php) | The keys of [`TraversalOptions`](options.md#options-per-operation) | `TraversalOption::ORDER`, `TraversalOption::UNIQUE_VERTICES`, `TraversalOption::UNIQUE_EDGES`, `TraversalOption::PARALLELISM`… |
| [`TraversalOrder`](../../src/oihana/arango/db/enums/options/TraversalOrder.php) | `TraversalOption::ORDER` | `TraversalOrder::DFS`, by default: a whole branch, then the next one.<br>`TraversalOrder::BFS`: the neighbours first, then theirs.<br>`TraversalOrder::WEIGHTED`: by the weight of the links. |
| [`TraversalUniqueVertices`](../../src/oihana/arango/db/enums/options/TraversalUniqueVertices.php) | `TraversalOption::UNIQUE_VERTICES` | `TraversalUniqueVertices::NONE`: a document may come back.<br>`TraversalUniqueVertices::PATH`: only once per path.<br>`TraversalUniqueVertices::GLOBAL`: only once in all. |
| [`TraversalUniqueEdges`](../../src/oihana/arango/db/enums/options/TraversalUniqueEdges.php) | `TraversalOption::UNIQUE_EDGES` | `TraversalUniqueEdges::PATH`: a link is followed only once per path.<br>`TraversalUniqueEdges::NONE`: it may be followed several times. |
| [`PercentileMethod`](../../src/oihana/arango/db/enums/PercentileMethod.php) | [`percentile()`](aql/aql-functions-numerics.md#array-aggregation) | `PercentileMethod::RANK`, by default: a value of the list.<br>`PercentileMethod::INTERPOLATION`: a value computed between two. |
| [`SearchScorer`](../../src/oihana/arango/db/enums/SearchScorer.php) | [`aqlScoredSearch()`](aql/aql-operations.md#aqlscoredsearch--relevance-ranked-search-over-a-view) | `SearchScorer::BM25` or `SearchScorer::TFIDF`: the two computations of relevance. |
| [`ConditionOptimization`](../../src/oihana/arango/db/enums/ConditionOptimization.php) | The options of [`aqlSearch()`](aql/aql-operations.md#aqlsearch) | `ConditionOptimization::AUTO`, by default: the server simplifies the conditions.<br>`ConditionOptimization::NONE`: it takes them as they are. |
| [`CountApproximate`](../../src/oihana/arango/db/enums/CountApproximate.php) | The same options | `CountApproximate::EXACT`, by default: the exact total.<br>`CountApproximate::COST`: an estimate, faster. |
| [`VectorSearchOption`](../../src/oihana/arango/db/enums/VectorSearchOption.php) | A similarity search | `VectorSearchOption::N_PROBE`: the number of groups to search in. |

## The internal lists

The library uses them for itself. You do not have to use them: they are here so that you recognise them when you read the code.

| Enum | What it holds |
|---|---|
| [`ArangoRoute`](../../src/oihana/arango/clients/enums/ArangoRoute.php), [`CollectionRoute`](../../src/oihana/arango/clients/collection/enums/CollectionRoute.php) | The addresses of the ArangoDB API. |
| [`AnalyzerField`](../../src/oihana/arango/clients/analyzer/enums/AnalyzerField.php), [`AnalyzerType`](../../src/oihana/arango/clients/analyzer/enums/AnalyzerType.php), [`CollectionField`](../../src/oihana/arango/clients/collection/enums/CollectionField.php), [`DocumentField`](../../src/oihana/arango/clients/document/enums/DocumentField.php), [`ErrorField`](../../src/oihana/arango/clients/exceptions/enums/ErrorField.php), [`ExplainField`](../../src/oihana/arango/db/enums/ExplainField.php), [`ImportField`](../../src/oihana/arango/clients/collection/enums/ImportField.php), [`IndexField`](../../src/oihana/arango/clients/collection/indexes/enums/IndexField.php), [`ViewField`](../../src/oihana/arango/clients/view/enums/ViewField.php) | The names of the fields exchanged with the server. |
| [`ArrayFunction`](../../src/oihana/arango/db/enums/functions/ArrayFunction.php), [`BitFunction`](../../src/oihana/arango/db/enums/functions/BitFunction.php), [`CastingFunction`](../../src/oihana/arango/db/enums/functions/CastingFunction.php), [`CheckFunction`](../../src/oihana/arango/db/enums/functions/CheckFunction.php), [`DateFunction`](../../src/oihana/arango/db/enums/functions/DateFunction.php), [`DocumentFunction`](../../src/oihana/arango/db/enums/functions/DocumentFunction.php), [`GeoFunction`](../../src/oihana/arango/db/enums/functions/GeoFunction.php), [`MiscFunction`](../../src/oihana/arango/db/enums/functions/MiscFunction.php), [`NumericFunction`](../../src/oihana/arango/db/enums/functions/NumericFunction.php), [`SearchFunction`](../../src/oihana/arango/db/enums/functions/SearchFunction.php), [`StringFunction`](../../src/oihana/arango/db/enums/functions/StringFunction.php) | The names of the AQL functions. Use the PHP functions that write them instead, like [`dateAdd()`](aql/aql-functions-dates.md#arithmetic). |
| [`RelationalFunction`](../../src/oihana/arango/db/enums/functions/RelationalFunction.php) | The names of the PHP comparison functions. |
| [`Edge`](../../src/oihana/arango/enums/Edge.php) | The names of the two ends of a link. |
| [`EmptyObject`](../../src/oihana/arango/db/enums/EmptyObject.php) | The empty object, as it is written in AQL. |
| [`FacetParam`](../../src/oihana/arango/controllers/enums/FacetParam.php), [`GroupParam`](../../src/oihana/arango/controllers/enums/GroupParam.php) | The words a client writes in the URL. In PHP, use `Facet` and `Group`. |
| [`FilterLookup`](../../src/oihana/arango/models/enums/filters/FilterLookup.php) | The length from which a list of values is searched another way. |
| [`ReadAccess`](../../src/oihana/arango/models/enums/ReadAccess.php) | The answer of the permission check on a field. |
| [`ArchivePattern`](../../src/oihana/arango/commands/enums/ArchivePattern.php), [`CompiledMasking`](../../src/oihana/arango/commands/enums/CompiledMasking.php), [`PreservedCollection`](../../src/oihana/arango/commands/enums/PreservedCollection.php) | The name of an archive, the shape of the masking rules, the name of the collections set aside. |
| [`ArangoConfigTrait`](../../src/oihana/arango/db/enums/traits/ArangoConfigTrait.php), [`IndexOptionsTrait`](../../src/oihana/arango/db/enums/traits/IndexOptionsTrait.php), [`QueryOptionsTrait`](../../src/oihana/arango/db/enums/traits/QueryOptionsTrait.php), [`DocumentsCommandParamTrait`](../../src/oihana/arango/commands/enums/traits/DocumentsCommandParamTrait.php) | Constants shared by several classes. |

## See also

- [Declaring a model](models/declaration.md) — the keys of `AQL`, one by one, with what they expect.
- [AQL options reference](options.md) — the options of each operation, and those of the indexes.
- [Building an AQL query step by step](aql/aql-building-queries.md) — `Operation`, `Comparator` and `Traversal` in a real query.
