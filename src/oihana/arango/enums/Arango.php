<?php

namespace oihana\arango\enums;

use oihana\arango\db\enums\AQL;
use oihana\controllers\enums\traits\ControllerParamTrait;
use oihana\models\enums\traits\ModelParamTrait;

/**
 * Central enumeration of ArangoDB-related parameters used throughout aql, controllers, models, and pagination contexts.
 *
 * Provides typed constants for common parameters such as
 * 'doc', 'model', 'collection', 'queryFields', 'active', 'insert', 'update', etc.
 *
 * Traits used:
 *   - ControllerParamTrait : adds controller-related parameter utilities.
 *   - ModelParamTrait      : adds model-related parameter utilities.
 *   - PaginationTrait      : adds pagination-related constants.
 *   - ConstantsTrait       : adds helper methods for constants introspection.
 *
 * Example usage:
 * ```php
 * $param = Arango::DOC;
 * ```
 */
class Arango extends AQL
{
    use ControllerParamTrait ,
        ModelParamTrait;

    /**
     * The 'activable' parameter.
     */
    public const string ACTIVABLE = 'activable' ;

    /**
     * The 'afterWrite' parameter — set on the init of the read a controller runs
     * **after** a write, to hand back the document through the projection.
     *
     * That read is an ordinary `get`, and it says so through {@see Arango::OPERATION}:
     * a hook posing a scope on every read must scope this one too, so the reload
     * cannot become the one door that skips it. This flag is what a hook adds when it
     * wants to tell the two apart — an audit trail that must not log the reload twice,
     * a cache that must not be warmed from it.
     *
     * @see \oihana\arango\controllers\enums\ModelOperation
     */
    public const string AFTER_WRITE = 'afterWrite' ;

    /**
     * The 'alter' parameter.
     */
    public const string ALTER = 'alter' ;

    /**
     * The 'authorizer' parameter.
     *
     * Optional `Closure(string $subject): bool` injected through `$init` so
     * AQL projection helpers can gate fields on permission subjects via
     * `Field::REQUIRES` without introducing a hard dependency on a specific
     * authorization backend (Casbin, opa, custom, ...).
     */
    public const string AUTHORIZER = 'authorizer' ;

    /**
     * The 'binder' parameter — a `callable(mixed $value): string` that registers a
     * value in the query's bind map and returns its `@name` token.
     *
     * Carried through `$init` down to {@see \oihana\arango\models\enums\filters\FilterFunction::apply()},
     * where it turns the parameters of a **request-supplied** `alt` chain into bound
     * values instead of text pasted into the query. {@see \oihana\arango\db\helpers\alterExpression()}
     * only lets it through for a chain marked as request-supplied
     * ({@see \oihana\arango\db\helpers\AltChain}); a model declaration never sees it.
     */
    public const string BINDER = 'binder' ;

    /**
     * The 'cacheable' parameter.
     */
    public const string CACHEABLE = 'cacheable' ;

    /**
     * The 'collect' parameter — holds an AQL `COLLECT` (grouping/aggregation) spec
     * forwarded to {@see aqlCollect()}.
     */
    public const string COLLECT = 'collect' ;

    /**
     * The 'compress' parameter.
     */
    public const string COMPRESS = 'compress' ;

    /**
     * The 'counter' parameter.
     * Name of the sibling field holding the length of an embedded array, kept in
     * sync (`LENGTH(...)`) on every mutation by {@see DocumentsArrayTrait}.
     */
    public const string COUNTER = 'counter' ;

    /**
     * The 'cursorOptions' parameter — the cursor options a read sends to the server,
     * keyed by {@see CursorField} : `batchSize`, `ttl`, `memoryLimit`, `maxRuntime`
     * and `stream`, honoured the same way by `list()`, `get()`, `last()`, `count()`,
     * `exist()`, `stream()`, `bounds()` and `facetCounts()`. Anything else is refused, and so is a value of the wrong type —
     * the server would ignore either without a word.
     *
     * ⚠️ Not to be confused with {@see Arango::OPTIONS} — the server options of a
     * write (`keepNull`, …) in a model, the output options in a controller.
     *
     * Absent, every read sends what it always sent.
     */
    public const string CURSOR_OPTIONS = 'cursorOptions' ;

    /**
     * The 'dateField' parameter.
     */
    public const string DATE_FIELD = 'dateField' ;

    /**
     * The 'defaultLang' parameter — the fallback language of multilingual expressions.
     *
     * ⚠ Distinct from {@see Arango::LANG}, the language *requested* by the current call:
     * `LANG` is an instruction and wins over everything, `DEFAULT_LANG` is a default and
     * never overrides an explicit declaration.
     */
    public const string DEFAULT_LANG = 'defaultLang' ;

    /**
     * The 'documents' parameter.
     */
    public const string DOCUMENTS = 'documents' ;

    /**
     * The 'eraseNull' flag of an in-place element edit — when truthy, the nulls a patch carries
     * are read as **erasures** instead of values.
     *
     * AQL `MERGE()` keeps a null: `{ "reason": null }` writes the attribute back as
     * null rather than taking it away, so an element rebuilt in place could never
     * lose an attribute it once carried. Set on {@see DocumentsArrayTrait::arrayUpdate()},
     * this flag wraps the merged element in an `UNSET()` of those keys — top-level
     * attributes only, like `UNSET()` itself.
     *
     * ⚠️ Not to be confused with {@see Arango::KEEP_NULL}, nor with the `keepNull`
     * of {@see Arango::OPTIONS}. The first is a *payload* marker, saying whether a
     * null a client sent survives the compress pass; the second is an ArangoDB
     * *server* option, deciding what the document-level `UPDATE` does with a null
     * attribute. This one operates in between the two, on the elements of an
     * embedded array — a place neither of them reaches.
     *
     * Opt-in: absent, an element keeps every attribute it carries.
     */
    public const string ERASE_NULL = 'eraseNull' ;

    /**
     * The 'exist' parameter.
     */
    public const string EXIST = 'exist' ;

    /**
     * The 'extraQuery' parameter.
     */
    public const string EXTRA_QUERY = 'extraQuery' ;

    /**
     * The 'facetCounts' parameter — the list of facet keys (from `Arango::FACETS`)
     * for which per-value bucket counts are computed alongside the list, by
     * {@see FacetCountsQueryTrait::buildFacetCountsQuery()}.
     */
    public const string FACET_COUNTS = 'facetCounts' ;

    /**
     * The 'facetCountsLimit' parameter — the per-request number of buckets each
     * requested dimension keeps, overriding the `Facet::LIMIT` declared on the
     * facet (which is a **default**, not a ceiling).
     *
     * Three states, deliberately distinct:
     * - **absent** → the declaration decides (all the buckets when it declares nothing);
     * - a **positive integer** → keep that many, whether it raises or lowers the declared value;
     * - **`false`** → explicitly unlimited, cancelling a declared limit. This is what
     *   {@see \oihana\arango\controllers\traits\PrepareFacetCountsLimitTrait::prepareFacetCountsLimit()}
     *   translates the `?facetCountsLimit=all` keyword into.
     *
     * `0` is refused rather than read as "unlimited": it would say the opposite
     * of what it means — see {@see FacetCountsQueryTrait}.
     */
    public const string FACET_COUNTS_LIMIT = 'facetCountsLimit' ;

    /**
     * The 'facetsOnly' flag — when truthy (and `Arango::FACET_COUNTS` is
     * requested), the document-fetch query is skipped: the list returns an empty
     * result set while the per-value facet counts (and an exact `total` computed
     * by {@see DocumentsCountTrait::count()})
     * are still returned. Useful for a faceted-search sidebar that only needs the
     * counts, not the documents.
     */
    public const string FACETS_ONLY = 'facetsOnly' ;

    /**
     * The 'init' parameter.
     */
    public const string INIT = 'init' ;

    /**
     * The 'itemKey' parameter — the attribute carried by each element of an embedded
     * array field, used to target a single element by identity instead of by value.
     *
     * Declared per field in the `AQL::ARRAYS` option
     * (`'tracks' => [ ArrayMode::LIST , Arango::ITEM_KEY => 'id' ]`), it switches the
     * element-level operations of {@see \oihana\arango\models\traits\DocumentsArrayTrait}
     * from structural equality (`REMOVE_VALUE(doc.tracks, @value)`) to a key match
     * (`doc.tracks[* FILTER CURRENT.id != @value]`), and enables `arrayUpdate()`.
     *
     * When absent, every array operation keeps its by-value behaviour.
     *
     * Unlike {@see Arango::KEY} — which identifies the *document* — this identifies an
     * *element inside* one of its array fields.
     */
    public const string ITEM_KEY = 'itemKey' ;

    /**
     * Container ids of the {@see \oihana\interfaces\Invalidable} services whose
     * cached state this collection feeds. They are invalidated on every write.
     */
    public const string INVALIDATES = 'invalidates' ;

    /**
     * The 'keepNull' payload marker. When a payload field definition carries
     * `Arango::KEEP_NULL => true`, an explicit null the client sent for that
     * field survives the compress pass (see PayloadsTrait::preparePayload),
     * so a PATCH can clear a value with `{ "field": null }`.
     */
    public const string KEEP_NULL = 'keepNull' ;

    /**
     * The 'keyList' parameter.
     */
    public const string KEY_LIST = 'keyList' ;

    /**
     * The 'match' parameter.
     */
    public const string MATCH = 'match' ;

    /**
     * The 'metaOnly' flag — when truthy, the document-fetch query is skipped: the
     * list returns an empty result set while the response *metadata* (an exact
     * `total` from {@see DocumentsCountTrait::count()},
     * plus the requested facet counts and numeric bounds) is still computed.
     * The generic "give me the sidebar, not the documents" mode, spanning facet
     * counts and bounds alike. Supersedes the counts-only {@see Arango::FACETS_ONLY}.
     */
    public const string META_ONLY = 'metaOnly' ;

    /**
     * The 'mode' parameter.
     * Optional per-call override of an embedded array field's {@see ArrayMode}.
     */
    public const string MODE = 'mode' ;

    /**
     * The 'modelID' parameter.
     */
    public const string MODEL_ID = 'modelID' ;

    /**
     * The 'near' parameter — a geospatial anchor for distance sorting.
     *
     * Holds a `{ key, latitude, longitude }` object: the document attribute to
     * measure from (`key`) plus the reference point. It exposes the synthetic
     * `distance` sort key consumed by {@see SortTrait::prepareSort()}.
     *
     * In PHP, it is an array. A JSON text, and a point without a key or a
     * coordinate, are refused with a `400`.
     */
    public const string NEAR = 'near' ;

    /**
     * The 'num' parameter.
     */
    public const string NUM = 'num' ;

    /**
     * The 'omitWhen' parameter — the predicates deciding which **attributes of the
     * payload are dropped before a write**, consumed by
     * {@see \oihana\arango\models\traits\aql\PrepareDocumentTrait::prepareDocumentClause()}
     * on `insert`, `update`, `replace` and `upsert`.
     *
     * Each entry is a `callable( mixed $value , string $key = ) : bool` answering
     * "do I drop this attribute?". Omitting the key entirely applies the default —
     * `fn( $value ) => is_null( $value )`, which is what keeps a `PATCH` carrying
     * only some fields from overwriting the others with null. Passing `[]`
     * disables the compression, so every attribute is written as submitted.
     *
     * ```php
     * $model->update
     * ([
     *     Arango::VALUE     => 'k1' ,
     *     Arango::DOC       => [ 'name' => 'Marc' , 'nickname' => null ] ,
     *     Arango::OMIT_WHEN => [ fn( $value ) => $value === null || $value === '' ] ,
     * ]) ;
     * ```
     *
     * **It replaces {@see Arango::CONDITIONS} on the write path.** That key now means
     * one thing everywhere — AQL predicate strings appended to the query's `FILTER`,
     * on the reads, on `delete()`, and on `update()` / `replace()` too. Carrying two
     * meanings under one name meant a cross-cutting hook posing a scope on every
     * model call answered `All conditions in the array must be callable` on the
     * writes; posing one now scopes them.
     *
     * `CONDITIONS` is still honoured here when it carries callables, with a
     * deprecation logged, until the next release removes that fallback. A mixed
     * array is split rather than refused: the callables compress the payload, the
     * strings go to the `FILTER`.
     */
    public const string OMIT_WHEN = 'omitWhen' ;

    /**
     * The 'operation' parameter — what the controller is about to ask the model,
     * named after the model call rather than after the HTTP verb.
     *
     * The two lifecycle hooks ({@see \oihana\controllers\traits\ModelCallTrait::beforeModelCall()}
     * and {@see \oihana\controllers\traits\ModelCallTrait::afterModelCall()}) are
     * shared by every verb, and one HTTP request runs several model calls through
     * them: a `PATCH` reaches `beforeModelCall()` **three times** — the existence
     * probe, the write, then the read that hands the document back. `getMethod()`
     * answers `PATCH` to all three, and two of the three carry the same init keys, so
     * nothing in the signature told the hook which one it was serving. Consumers were
     * left sniffing the shape of `$init` — an undocumented convention that goes wrong
     * in silence the day a call site composes its init differently.
     *
     * Posed **at the construction of the init**, so both hooks see it: the array is
     * built once, handed to the first hook by reference, to the model, then to the
     * second.
     *
     * ⚠ It names the operation the caller asked for, not each round trip to the
     * database: `list()` and `delete()` deliberately run their probe or their counts
     * under the same init, and therefore under a single announcement.
     *
     * ⚠ Not to be confused with {@see Arango::EXIST}, an init **key** stating that
     * existence was already checked, where `exist` here is a **value**.
     *
     * @see \oihana\arango\controllers\enums\ModelOperation The vocabulary of its values.
     * @see Arango::AFTER_WRITE Which read follows a write.
     */
    public const string OPERATION = 'operation' ;

    /**
     * The 'patch' parameter — the partial object merged into the array element
     * targeted by {@see Arango::ITEM_KEY}, consumed by {@see DocumentsArrayTrait::arrayUpdate()}.
     *
     * The merge is shallow (`MERGE(CURRENT, @patch)`): the attributes it carries are
     * overwritten, the others are left untouched.
     */
    public const string PATCH = 'patch' ;

    /**
     * The 'position' parameter.
     */
    public const string POSITION = 'position' ;

    /**
     * The 'positionKey' parameter — the attribute of each element of an embedded array
     * field that carries its **rank**, kept in sync with the element order.
     *
     * Declared per field in the `AQL::ARRAYS` option
     * (`'lines' => [ ArrayMode::LIST , Arango::ITEM_KEY => 'id' , Arango::POSITION_KEY => 'position' ]`),
     * it makes every write of {@see DocumentsArrayTrait}
     * renumber the whole array from its indices — so an element moved by drag and drop
     * never leaves a stale rank behind.
     *
     * The numbering is **zero-based**, and the attribute must be a flat name (a nested
     * path could not be written back). When absent, no element is ever renumbered.
     *
     * Unlike {@see Arango::POSITION} — the target index of a single move — this names an
     * attribute of the elements themselves.
     */
    public const string POSITION_KEY = 'positionKey' ;

    /**
     * The 'profile' parameter — when truthy, `list()` / `get()` / `last()` / `count()` /
     * `exist()` / `stream()` / `bounds()` / `facetCounts()` run the query in profiled mode
     * (`true` → profile level 2) and the measurements are exposed through {@see ArangoTrait::getProfile()}.
     */
    public const string PROFILE = 'profile' ;

    /**
     * The 'projections' parameter of a filter written against the documents of another model — the vertices of a
     * traversal : their projections, whose locks are added to those of the model that compiles the filter.
     * See {@see \oihana\arango\models\helpers\permissions\edgeProjections()}.
     */
    public const string PROJECTIONS = 'projections' ;

    /**
     * The 'relations' parameter : the edges to write along with a document, by name.
     *
     * A relation whose {@see Arango::TYPE} is not {@see \oihana\arango\controllers\enums\AQLType::EDGE} is neither written
     * nor refused : it is left to the code that gave it.
     * See {@see \oihana\arango\models\helpers\relations\edgeRelations()}.
     */
    public const string RELATIONS = 'relations' ;

    /**
     * Internal — the definitions of the relations being projected, one inside the other : the key by which a relation
     * that leads back to itself is refused. See {@see \oihana\arango\models\helpers\enterRelation()}.
     */
    public const string RELATION_TRAIL = 'relationTrail' ;

    /**
     * The 'removeKeys' parameter.
     */
    public const string REMOVE_KEYS = 'removeKeys' ;

    /**
     * The 'route' parameter.
     */
    public const string ROUTE = 'route' ;

    /**
     * How many words of a search are enough : an `int`, for one request. Without it, every word is required.
     *
     * It is read with a search in a View that declares {@see \oihana\arango\models\enums\Search::ACROSS} and the operator `AND`, for
     * each term of several words. More than the term has requires them all, less than one requires one. The controllers never take
     * it from a request : who calls the model decides.
     *
     * ```php
     * $model->list( [ Arango::SEARCH => 'parquet chêne huilé' , Arango::SEARCH_WORDS => 2 ] ) ; // two of the three, or the three
     * ```
     *
     * @since 1.12.0
     */
    public const string SEARCH_WORDS = 'searchWords' ;

    /**
     * The 'side' parameter.
     */
    public const string SIDE = 'side' ;

    /**
     * The 'skip' parameter.
     */
    public const string SKIP = 'skip' ;

    /**
     * The 'touch' parameter — whether a write refreshes the housekeeping dates.
     *
     * Defaults to `true` : every write stamps `modified` with the moment of the
     * write, and an insert stamps `created` with it too. Passing `false` makes the
     * write carry **its own** dates — nothing is stamped, and the document is
     * stored exactly as submitted. That is what a replication or an import needs :
     * a record copied from another system is not *modified* by being copied, and
     * its dates belong to the source.
     *
     * ```php
     * $model->repsert
     * ([
     *     Arango::FILTER  => $filter ,
     *     Arango::INSERT  => [ ...$document , 'created' => '2024-05-12' , 'modified' => '2025-11-03' ] ,
     *     Arango::REPLACE => [ ...$document , 'created' => '2024-05-12' , 'modified' => '2025-11-03' ] ,
     *     Arango::TOUCH   => false ,
     * ]) ;
     * ```
     *
     * Honoured by the upsert family (`upsert()` / `repsert()`, via
     * {@see \oihana\arango\models\traits\queries\UpsertQueryTrait}), by the
     * array verbs ({@see \oihana\arango\models\traits\DocumentsArrayTrait}), by
     * `insert()` and `insertEdge()`, by `update()` and `replace()` — a field moved
     * by a maintenance task, which is not a change of the document, leaves `modified`
     * as it was. An `EDGE` relation does not read it : the write of
     * the document, which carries the relation, already dates the document.
     */
    public const string TOUCH = 'touch' ;

    /**
     * The 'variables' parameter.
     */
    public const string VARIABLES = 'variables' ;

    /**
     * The 'varName' parameter.
     */
    public const string VAR_NAME = 'varName' ;
}


