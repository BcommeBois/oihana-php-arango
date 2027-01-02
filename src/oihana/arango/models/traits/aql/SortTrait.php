<?php

namespace oihana\arango\models\traits\aql;

use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Field;
use oihana\arango\enums\Filter;
use oihana\arango\exceptions\RequestValidationException;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\arango\models\enums\Search;
use oihana\controllers\traits\DefaultLangTrait;

use oihana\enums\Char;
use oihana\enums\Order;

use oihana\exceptions\BindException;
use oihana\exceptions\ValidationException;

use oihana\traits\SortDefaultTrait;

use org\schema\constants\Schema;

use function oihana\arango\db\functions\arrays\first;
use function oihana\arango\db\functions\arrays\position;
use function oihana\arango\db\functions\geo\distance;
use function oihana\arango\db\functions\isNull;
use function oihana\arango\db\functions\search\bm25;
use function oihana\arango\db\functions\notNull;
use function oihana\arango\db\helpers\assertAttributeName;
use function oihana\arango\db\helpers\assertLanguageCode;
use function oihana\arango\db\helpers\resolveGeoPoint;
use function oihana\arango\db\operators\lessThan;
use function oihana\arango\models\helpers\isAuthorized;
use function oihana\arango\models\helpers\normalizeSortable;
use function oihana\arango\models\helpers\permissions\isReadAuthorized;
use function oihana\arango\models\helpers\permissions\modelProjections;
use function oihana\arango\models\helpers\permissions\visibleKey;
use function oihana\core\strings\betweenDoubleQuotes;
use function oihana\core\strings\compile;
use function oihana\core\strings\key;

/**
 * Turns the textual `?sort=` grammar into an AQL `SORT` expression, and powers
 * distance ordering via the `?near=` anchor.
 *
 * ### `?sort=` grammar
 * A comma-separated list of keys; a leading `-` flips a key to descending. Each
 * key is resolved through the model's {@see AQL::SORTABLE} whitelist (URL key →
 * AQL field path); a key outside the whitelist is silently dropped. The gate is
 * **fail-closed**: when a model declares no whitelist (`$sortable === null`),
 * nothing sorts — a client key never reaches `doc.<key>`. When no `?sort=` is
 * given, the model's `SORT_DEFAULT` applies, and it too must name whitelisted
 * keys (it flows through the same gate). The synthetic `distance` / `score`
 * keys are the exception — they are driven by `?near=` / a View search and are
 * resolved upstream of the whitelist, so they sort even without a `SORTABLE`.
 * ```
 * ?sort=name,-created   // SORT doc.name ASC, doc.created DESC
 * ```
 *
 * ### Total order (`SORT_TIEBREAK`)
 * A pagination only means something under a **total** order: `LIMIT`/`OFFSET` say
 * « the first fifty », and *first* exists only when no two documents are left
 * level. `SORT_DEFAULT` answers for the case where nothing is asked for;
 * `SORT_TIEBREAK` answers for the case where something is — it is appended to
 * every resolved sort, last, so it speaks only on ties:
 * ```php
 * AQL::SORTABLE      => [ Prop::ID , Prop::NAME ] ,
 * AQL::SORT_TIEBREAK => Prop::ID ,
 * // ?sort=name  → SORT doc.name ASC, doc.id ASC
 * // ?sort=id    → SORT doc.id ASC          (already total, nothing appended)
 * ```
 * It closes the order as a whole, so there is **one per model**, never one per
 * sortable key — and it must be declared in `AQL::SORTABLE`, since it travels the
 * same gates as any criterion. `null` (the default) keeps the historical
 * behaviour: a named sort orders exactly what it names, ties included.
 *
 * ### Permission gate
 * A whitelisted key can still be **permission-gated**, so a field hidden from the
 * projection stays untriable (no sort oracle). The gate is resolved by
 * {@see authorizeSortKey()} — inherited from the projection at the **resolved
 * field path** (`address.salary`, gated at its exact sub-field via
 * {@see isPathAuthorized()}, like groupBy/bounds), or declared explicitly on the
 * `$sortable` entry:
 * ```php
 * // Inherited: `salary` is gated in $fields → its sort inherits the same subject.
 * AQL::SORTABLE => [ Prop::NAME , Prop::SALARY ]
 *
 * // Explicit: a sortable-only field (absent from the projection) carries its own gate.
 * AQL::SORTABLE => [ Prop::NAME , 'rank' => [ Field::PATH => 'internal.rank' , Field::REQUIRES => 'staff:read' ] ]
 * ```
 * A denied key drops its criterion; no subject (or no authorizer injected) sorts freely.
 *
 * ### The documents without a value, last (`Field::NULLS_LAST`)
 * AQL ranks `null` below every other value, so an ascending sort serves the documents
 * missing the field **first**. An explicit entry may send them to the end, in both
 * directions :
 * ```php
 * AQL::SORTABLE => [ 'due' => [ Field::PATH => 'dueDate' , Field::NULLS_LAST => true ] ] ,
 * // ?sort=due  → SORT IS_NULL(doc.dueDate) ASC, doc.dueDate ASC
 * // ?sort=-due → SORT IS_NULL(doc.dueDate) ASC, doc.dueDate DESC
 * ```
 * ⚠ A sort on an expression is served in memory, never by an index.
 *
 * ### The values that have an order of their own (`Field::ORDER`)
 * A status or a priority does not sort by its text. The entry gives its values, in their order ; a value out of the
 * list, and a document without one, come last in both directions :
 * ```php
 * AQL::SORTABLE => [ 'priority' => [ Field::ORDER => [ 'high' , 'normal' , 'low' ] ] ] ,
 * // ?sort=priority  → SORT POSITION(@list,doc.priority,true) < 0 ASC, POSITION(@list,doc.priority,true) ASC
 * // ?sort=-priority → SORT POSITION(@list,doc.priority,true) < 0 ASC, POSITION(@list,doc.priority,true) DESC
 * ```
 *
 * ### The keys a key brings with it (`Field::THEN`)
 * ```php
 * AQL::SORTABLE => [ 'name' , 'due' , 'priority' => [ Field::ORDER => [ … ] , Field::THEN => 'due,name' ] ] ,
 * // ?sort=-priority       → SORT <priority> DESC, doc.due ASC, doc.name ASC
 * // ?sort=priority,-name  → SORT <priority> ASC, doc.due ASC, doc.name DESC
 * ```
 * See {@see sortFollowers()}.
 *
 * ### `AQL::SORTABLE` notations
 * The whitelist is normalised by {@see normalizeSortable()} into the canonical
 * `urlKey => fieldPath` map; three forms are accepted and may be mixed:
 * ```php
 * // Indexed shorthand — token equals field (the common case, no redundant map):
 * AQL::SORTABLE => [ Prop::_FROM , Prop::_TO , Prop::CREATED , Prop::MODIFIED ]
 *
 * // Indexed alias — public token differs from the AQL field (?sort=name → givenName):
 * AQL::SORTABLE => [ [ Prop::NAME => Prop::GIVEN_NAME ] , Prop::CREATED ]
 *
 * // Associative (legacy) — still supported, returned untouched:
 * AQL::SORTABLE => [ Prop::CREATED => Prop::CREATED , Prop::NAME => Prop::GIVEN_NAME ]
 * ```
 *
 * ### Multilingual ordering
 * An entry may aim at one **locale** of a translations object and fall back:
 * ```php
 * AQL::FIELDS   => [ 'alternateName' => Filter::TRANSLATE , 'name' => [] ] ,
 * AQL::SORTABLE => [ 'label' => [ Field::PATH => 'alternateName' , Field::ELSE => 'name' ] ] ,
 * // ?sort=label&lang=en →
 * // NOT_NULL(doc.alternateName["en"], doc.alternateName["fr"], doc.name) ASC
 * ```
 * The chain is the requested locale (`Arango::LANG`), then the fallback one, then
 * `Field::ELSE`; equal links are emitted once, and a chain left empty degrades to
 * the stored path. The fallback is resolved by {@see resolveSortFallbackLang()},
 * the expression built by {@see translatedSortExpression()}.
 *
 * ### Distance ordering (`?near=`)
 * `?near={ "key":"geo", "latitude":48.85, "longitude":2.35 }` provides a
 * reference point and exposes the synthetic sort key **`distance`**
 * ({@see Schema::DISTANCE}). It is **sort-only** — it orders, it does not filter
 * (pair it with a `geo` `?filter=` to bound a radius). `?sort=` stays the single
 * ordering authority:
 * - `?near=…` alone (no `?sort=`) gives `SORT <distance> ASC`, before the default sort of the model.
 * - `?near=…&sort=-distance` orders farthest first.
 * - `?near=…&sort=distance,name` orders by distance then name (you pick the priority).
 * - `?near=…&sort=name` keeps `name` only — distance is **not** auto-appended.
 * - `?sort=distance` without `?near=` is dropped (no anchor).
 *
 * The `key` names the geo field, so it is a **sort dimension** and passes the same
 * fail-closed gate as any sort key: it must be declared in `AQL::SORTABLE` (which
 * resolves the field path and, via `Field::REQUIRES`, gates it — a geo field hidden
 * from the projection stays untriable). A missing, unwhitelisted or refused key, or
 * an incomplete point, simply drops the distance sort : the default one then applies.
 *
 * The reference point is bound (`@lat` / `@lng`) and the predicate uses
 * `DISTANCE(doc.<field>.latitude, doc.<field>.longitude, @lat, @lng)`, so it is
 * index-accelerated by a two-field `GeoIndex`. Coordinates are bound **only**
 * when a `distance` criterion is actually emitted, so the query never declares
 * an unused bind variable.
 *
 * @package oihana\arango\models\traits\aql
 * @author  Marc Alcaraz
 * @since   1.0.0
 */
trait SortTrait
{
    use BindTrait ,
        DefaultLangTrait ,
        SortDefaultTrait ;

    /**
     * The collection (map) of all the sortable fields.
     */
    public ?array $sortable = null ;

    /**
     * The criterion that closes this model's order, in the `?sort=` grammar.
     *
     * `null` — the default — keeps the historical behaviour : a named sort orders
     * exactly what it names, ties included.
     */
    public ?string $sortTiebreak = null ;

    /**
     * Initialize the sortable array definition.
     *
     * The raw definition (from the `AQL::SORTABLE` init key, or the property default)
     * is normalised through {@see normalizeSortable()} into the canonical
     * `urlKey => fieldPath` map. Three interchangeable notations are accepted and may
     * be mixed: the legacy associative `urlKey => fieldPath`, the indexed shorthand
     * `fieldName` (token equals field), and the indexed alias `[ urlKey => fieldPath ]`.
     * `null` is preserved and means **fail-closed** (no whitelist → nothing client
     * sorts). The normalisation is idempotent.
     *
     * @param array $init
     * @return $this
     */
    public function initializeSortable( array $init = [] ):static
    {
        $this->sortable = normalizeSortable( $init[ AQL::SORTABLE ] ?? $this->sortable ) ;
        return $this ;
    }

    /**
     * Initialize the criterion that closes the model's order.
     *
     * A string in the `?sort=` grammar, so it may name several keys
     * (`'id,additionalType'`) and a direction (`'-id'`). `null` disables the
     * mechanism entirely — a model that declares nothing behaves exactly as before.
     *
     * @param array $init
     * @return $this
     */
    public function initializeSortTiebreak( array $init = [] ):static
    {
        $this->sortTiebreak = $init[ AQL::SORT_TIEBREAK ] ?? $this->sortTiebreak ;
        return $this ;
    }

    /**
     * Prepare the AQL `SORT` expression from the `?sort=` grammar and, optionally, the `?near=` anchor.
     *
     * Each comma-separated criterion in `Arango::SORT` is resolved against `$sortable`
     * (URL key → AQL field path); a leading `-` makes it descending. The synthetic
     * `distance` key ({@see Schema::DISTANCE}) is resolved from `Arango::NEAR` and only
     * honored when `$binds` is provided (so the reference point can be bound).
     *
     * 🔑 **A criterion list that resolved to nothing is treated as no sort at all.** The
     * gates below drop what they refuse — an unlisted key, a key whose field the caller
     * may not read — and a request whose every criterion was dropped used to leave the
     * query with **no `SORT`**, because `$sortDefault` is only read when `Arango::SORT`
     * is absent. The answer then came back in whatever order the store had at hand, and
     * a `LIMIT`/`OFFSET` walk over it could serve one document twice and another never.
     * Falling back on the model's own default restores a deterministic order — **without
     * ever honoring the refused key**, since the default travels through the very same
     * gates. A model declaring no default still answers unordered : there is nothing to
     * fall back on.
     *
     * 🔑 **The model's tiebreaker closes whatever the caller asked for.** A named sort
     * replaces the default outright — and with it the criterion the default carried to
     * break its ties. `AQL::SORT_TIEBREAK` is therefore appended to the resolved
     * criteria, last and only there, unless the order already names it. It is added
     * **after** the fallback below, so that a sort which resolved to nothing still
     * gets the default rather than the tiebreaker alone. A model declaring none keeps
     * the historical behaviour — see {@see sortTiebreakOrders()}.
     *
     * 🔑 **An empty `?sort=` counts as nothing asked for.** `''` is not `null`, so it
     * used to reach the grammar, resolve to no criterion, and cost the model its default
     * order — while the score and the distance branches already read it as « no sort
     * given ». All three now agree.
     *
     * 🔑 **A point given without a sort outranks the default sort**, as an active search does : a caller who
     * gives a position asks for the nearest first. A point that cannot be used leaves the default in place.
     *
     * 🔑 **A `Facet::LIST_FIELD_SORTED` facet ranks before the default sort.** The documents follow the order of the
     * values asked for, and the default sort settles the equal ranks. A sort that was asked for, an active search
     * and a usable point win over it.
     *
     * @param array $init Per-call parameters. Reads `Arango::SORT` (grammar), `Arango::NEAR` (geo anchor), `Arango::FACETS` and
     *                    `AQL::SORT_DEFAULT`, the default sort of this call, read before the one of the model.
     * @param array|null $sortable URL-key → field-path whitelist. Defaults to `$this->sortable`.
     * @param string $docRef The document variable the fields hang off (default `doc`).
     * @param array|null $binds Bind variables, populated by reference. Required to enable `distance`/`?near=` sorting, and by a key that declares `Field::ORDER`.
     *
     * @return string|null The `SORT` body (without the `SORT` keyword), or an empty string when nothing sorts.
     *
     * @throws BindException When a bound coordinate cannot be registered.
     * @throws RequestValidationException When the point is not an array, has no key, or misses a coordinate.
     * @throws ValidationException
     *
     * @example Plain field sort
     * ```php
     * $model->prepareSort( [ Arango::SORT => 'name,-created' ] ) ;
     * // "doc.name ASC, doc.created DESC"
     * ```
     *
     * @example A named sort closed by the model's tiebreaker
     * ```php
     * $model->sortTiebreak = 'id' ;
     * $model->prepareSort( [ Arango::SORT => 'name' ] ) ;
     * // "doc.name ASC, doc.id ASC"
     * ```
     *
     * @example Distance sort (nearest first) via `?near=`
     * ```php
     * $binds = [] ;
     * $model->prepareSort
     * (
     *     [ Arango::NEAR => [ FilterParam::KEY => 'geo' , 'latitude' => 48.85 , 'longitude' => 2.35 ] ] ,
     *     binds : $binds
     * ) ;
     * // "DISTANCE(doc.geo.latitude, doc.geo.longitude, @lat, @lng) ASC"
     * ```
     *
     * @example Distance then name
     * ```php
     * $model->prepareSort
     * (
     *     [ Arango::SORT => 'distance,name' , Arango::NEAR => [ ... ] ] ,
     *     binds : $binds
     * ) ;
     * // "DISTANCE(...) ASC, doc.name ASC"
     * ```
     */
    public function prepareSort
    (
        array  $init     = [] ,
        ?array $sortable = null ,
        string $docRef   = AQL::DOC ,
        ?array &$binds   = null
    )
    :?string
    {
        $default    = $init[ AQL::SORT_DEFAULT ] ?? $this->sortDefault ;
        $sort       = $init[ Arango::SORT ] ?? $default ;
        $sortable ??= $this->sortable ;
        $orders     = is_array( $sort ) ? $sort : [] ;

        $near       = $this->requestedPoint( $init ) ;
        $nearActive = $binds !== null && $near !== null ;

        // Synthetic relevance key, driven by an active View search (AQL::VIEW
        // declaration + ?search term) — the score counterpart of ?near=/distance.
        $scoreActive = $binds !== null
                    && is_callable( [ $this , 'hasViewSearch' ] )
                    && $this->hasViewSearch( $init ) ;

        $explicit = $init[ Arango::SORT ] ?? null ;

        $nearExpression = null ;
        $nearResolved   = false ;

        // An active search alone (no ?sort=) defaults to a most-relevant-first
        // score sort (descending) — relevance outranks the model's sortDefault.
        if( $scoreActive && ( $explicit === null || $explicit === Char::EMPTY ) )
        {
            $sort = Char::HYPHEN . Search::SCORE ;
        }
        // ?near= alone (no ?sort=) defaults to a nearest-first distance sort, which
        // outranks the default one too. The point is resolved first : one that cannot be
        // used (undeclared or refused key) leaves the default in place.
        elseif( $nearActive && ( $explicit === null || $explicit === Char::EMPTY ) )
        {
            $nearResolved   = true ;
            $nearExpression = $this->prepareNear( $near , $binds , $docRef , $init ) ;
            $sort           = $nearExpression !== null ? Schema::DISTANCE : $default ;
        }

        // The keys the order already carries, which the tiebreaker reads to know
        // whether it has anything left to close.
        $named = [] ;

        if( is_string( $sort ) )
        {
            $criteria = explode( Char::COMMA , $sort ) ;

            // The keys the sort names, before any of them is read : a key brings no follower the sort names itself.
            $asked = array_fill_keys( array_map( static fn( string $token ) :string => ltrim( $token , Char::HYPHEN ) , $criteria ) , true ) ;

            foreach( $criteria as $key )
            {
                if( empty( $key ) )
                {
                    continue ;
                }

                [ $key , $order ] = $this->splitSortToken( $key ) ;

                // Synthetic relevance key, driven by the active View search:
                // resolves to the BM25 score of the document (descending = most
                // relevant first). Dropped when no View search is active.
                if( $key === Search::SCORE )
                {
                    if( $scoreActive )
                    {
                        $orders[] = bm25( $docRef ) . Char::SPACE . $order ;
                    }
                    continue ;
                }

                // Synthetic distance key, driven by ?near= (bound lazily, only when emitted).
                if( $key === Schema::DISTANCE )
                {
                    if( $nearActive )
                    {
                        if( !$nearResolved )
                        {
                            $nearResolved   = true ;
                            $nearExpression = $this->prepareNear( $near , $binds , $docRef , $init ) ;
                        }

                        if( $nearExpression !== null )
                        {
                            $orders[] = $nearExpression . Char::SPACE . $order ;
                        }
                    }
                    continue ;
                }

                $criterion = $this->sortCriterion( $key , $order , $sortable , $init , $docRef , $binds ) ;

                if( $criterion !== null )
                {
                    $orders[]      = $criterion ;
                    $named[ $key ] = true ;

                    foreach( $this->sortFollowers( $key , $asked + $named , $sortable , $init , $docRef , $binds ) as $follower => $then )
                    {
                        $orders[]           = $then ;
                        $named[ $follower ] = true ;
                    }
                }
            }
        }

        // 🚨 A sort WAS named and nothing survived it : the query would leave without a
        // `SORT` of any kind, because the model's default is only read when
        // `Arango::SORT` is **absent** — and `''` is not absent, no more than a key the
        // whitelist refuses. Re-entering as though nothing had been named gives the
        // default its turn — and gives a search or a `?near=` theirs, which is what an
        // unresolved sort is worth. The refused key never comes back : it is not in the
        // whitelist, or its field is not readable, and the second pass runs the same
        // gates.
        //
        // 🔑 `''` is deliberately inside : an empty `?sort=` is what a front-end sends
        // when its sort selector is blank, and nothing expressed is nothing asked for —
        // the same reading the empty range bounds already follow. The two branches above
        // treat it that way for the score and the distance ; this closes the gap for the
        // model's own default.
        //
        // One re-entry at most for each : the second pass carries no explicit sort, so this
        // very condition is false there. The default of the call steps back the same way,
        // in favour of the one of the model.
        if( $orders === [] && $explicit !== null )
        {
            return $this->prepareSort( [ ...$init , Arango::SORT => null ] , $sortable , $docRef , $binds ) ;
        }

        if( $orders === [] && isset( $init[ AQL::SORT_DEFAULT ] ) )
        {
            return $this->prepareSort( [ ...$init , AQL::SORT_DEFAULT => null ] , $sortable , $docRef , $binds ) ;
        }

        // The order a facet asks for comes before the default sort, which settles the equal ranks. A sort that was
        // asked for, a search and a point order the list on their own : the rank leaves them alone.
        $ranks = $binds !== null
              && $explicit === null
              && !$scoreActive
              && $nearExpression === null
              && is_callable( [ $this , 'prepareFacetRank' ] )
               ? $this->prepareFacetRank( $init , $binds , $docRef )
               : [] ;

        // 🚨 The tiebreaker comes last, and it comes after the re-entry above : a sort
        // that resolved to nothing must still fall back on the model's default, and a
        // tiebreaker appended before that test would make `$orders` non-empty and cost
        // the default its turn.
        return compile( [ ...$ranks , ...$orders , ...$this->sortTiebreakOrders( $named , $sortable , $init , $docRef , $binds ) ] , Char::COMMA . Char::SPACE ) ;
    }

    /**
     * Resolves a sortable entry that orders on a field of a **related** document,
     * reached through a relation this model already projects.
     *
     * The projection of a `Filter::EDGE` field emits a `LET`, and the compiled
     * query places every `LET` **before** the `SORT` — so ordering on the related
     * document is a matter of naming that variable, not of traversing again:
     *
     * ```aql
     * LET authorRef = ( FOR v IN OUTBOUND doc articles_authors RETURN … )
     * SORT FIRST( authorRef ).name ASC
     * ```
     *
     * Which is why the entry names the **projected field** (`AQL::EDGE => 'author'`,
     * a key of `$this->fields`) rather than an edge collection: the sort reuses
     * the traversal the projection already performs. One traversal serves both.
     *
     * Three declarations cannot be honoured, and each is refused rather than
     * dropped — a dropped criterion looks like a client typo, while these are
     * faults in the model that only its author can fix:
     *
     * - the named field is **not projected**, so there is no `LET` to name;
     * - it is not a **singular** relation — ordering on a plural one asks which
     *   of the related documents decides, a question the declaration does not
     *   answer;
     * - it carries no declared `Field::UNIQUE`, so its variable is the generated
     *   random name and cannot be designated.
     *
     * **Permission** follows the projected field: an explicit `Field::REQUIRES`
     * on the sortable entry wins, otherwise the subject of the relation field is
     * reused. What you cannot read, you cannot order by — otherwise the order
     * betrays it.
     *
     * @param array $entry The sortable definition (`AQL::EDGE`, `Field::PATH`, `Field::REQUIRES`).
     * @param array $init  The request-level init. Reads `Arango::AUTHORIZER`.
     *
     * @return string|null The `FIRST( <variable> ).<path>` expression, or null when refused by permission.
     *
     * @throws ValidationException When the declaration cannot be honoured.
     */
    private function authorizeRelationSortKey( array $entry , array $init ) : ?string
    {
        $field  = $entry[ AQL::EDGE ] ;
        $fields = property_exists( $this , AQL::FIELDS ) ? $this->fields : null ;

        $definition = is_array( $fields ) ? ( $fields[ $field ] ?? null ) : null ;

        if ( !is_array( $definition ) )
        {
            throw new ValidationException( sprintf
            (
                'Cannot sort through "%s": no such field is projected. A relational sort orders on the LET the projection emits, so the relation must be declared in the model fields.' ,
                is_scalar( $field ) ? $field : get_debug_type( $field ) ,
            )) ;
        }

        if ( ( $definition[ Field::FILTER ] ?? null ) !== Filter::EDGE )
        {
            throw new ValidationException( sprintf
            (
                'Cannot sort through "%s": only a singular Filter::EDGE relation can order a list. A plural relation leaves open which of the related documents decides the order.' ,
                $field ,
            )) ;
        }

        $variable = $definition[ Field::UNIQUE ] ?? null ;

        if ( $variable === null )
        {
            throw new ValidationException( sprintf
            (
                'Cannot sort through "%s": the relation declares no Field::UNIQUE, so its LET variable is generated at random and cannot be named. Declare one to make it designatable.' ,
                $field ,
            )) ;
        }

        $path = $entry[ Field::PATH ] ?? null ;

        if ( $path === null )
        {
            throw new ValidationException( sprintf
            (
                'Cannot sort through "%s": no Field::PATH declares which field of the related document orders the list.' ,
                $field ,
            )) ;
        }

        assertAttributeName( compile( $path , Char::DOT ) ) ; // a path INSIDE the related document.

        // Explicit subject first, then the one carried by the projected relation:
        // the same two steps the stored-path branch follows.
        $requires = $entry[ Field::REQUIRES ] ?? $definition[ Field::REQUIRES ] ?? null ;

        if ( $requires !== null && !isAuthorized( [ Field::REQUIRES => $requires ] , $init ) )
        {
            return null ;
        }

        // A relation locked on its definition (AQL::REQUIRES) is not served, and leaves no LET to order on.
        $edges    = property_exists( $this , AQL::EDGES ) ? $this->edges : null ;
        $relation = is_array( $edges ) ? ( $edges[ $field ] ?? null ) : null ;
        $relation = is_string( $relation ) ? ( $edges[ $relation ] ?? null ) : $relation ;

        if ( is_array( $relation ) && !isAuthorized( $relation , $init ) )
        {
            return null ;
        }

        return key( compile( $path , Char::DOT ) , first( $variable ) ) ;
    }

    /**
     * Resolve a whitelisted sort entry to its AQL field expression, gated by permission.
     *
     * The entry (the `$sortable[$key]` value) is either a plain field path — a string
     * or an array path (`[ 'address', 'city' ]`) — or an **explicit definition** (an
     * associative array carrying `Field::PATH` and/or `Field::REQUIRES`). The permission
     * subject is resolved in two steps, aligned on the projection's `Field::REQUIRES`:
     * - **explicit** — a `Field::REQUIRES` declared on the entry itself takes priority;
     * - **inherited** — otherwise the subject of the homonymous field declared in
     *   `$this->fields` is reused, so « what you cannot read, you cannot sort on ».
     *
     * When a subject is resolved and {@see isAuthorized()} denies it, the key is refused
     * (`null`) and the caller drops the criterion — a field hidden from the projection
     * stays untriable (no sort oracle). No subject, or no authorizer injected, sorts
     * freely (fail-open — exactly the field-level semantics).
     *
     * @param string $key The public URL key (already resolved against the whitelist).
     * @param mixed $entry The `$sortable[$key]` value (path or explicit definition).
     * @param array $init The request-level init. Reads `Arango::AUTHORIZER`.
     * @param string $docRef The document variable the field hangs off.
     *
     * @return string|null The `doc.<field>` expression, or `null` when the sort is refused.
     *
     * @throws ValidationException
     */
    private function authorizeSortKey( string $key , mixed $entry , array $init , string $docRef ) : ?string
    {
        // A sortable entry naming a relation (`AQL::EDGE`) orders on a field of the RELATED document,
        // not of this one — a different expression, and a different permission to inherit.
        // Handled apart; everything else is the stored path this trait has always compiled.
        if ( is_array( $entry ) && !array_is_list( $entry ) && isset( $entry[ AQL::EDGE ] ) )
        {
            return $this->authorizeRelationSortKey( $entry , $init ) ;
        }

        [ $path , $requires ] = $this->resolveSortEntry( $key , $entry ) ;

        if( !$this->isSortAuthorized( $path , $requires , $init ) )
        {
            return null ;
        }

        $path = compile( $path , Char::DOT ) ;

        // A multilingual entry does not order on the stored path itself — that path
        // holds the translations object — but on one of its locales, with a fallback.
        if ( $this->isTranslatedSortEntry( $entry , $path ) )
        {
            return $this->translatedSortExpression( $entry , $path , $init , $docRef ) ;
        }

        // A list keeps only the elements the response shows (Field::WHERE).
        return visibleKey( $path , $docRef , modelProjections( $this ) , $init ) ;
    }

    /**
     * Decides whether a sortable entry orders on a **multilingual** field — one whose
     * stored value is a translations object (`{ fr: "…", en: "…" }`) rather than the
     * text to compare.
     *
     * Two declarations say so, and they follow the two steps `Field::REQUIRES` already
     * follows — inherited first, explicit second:
     * - **inherited** — the resolved path names a field declared `Filter::TRANSLATE` in
     *   `$this->fields`, the very declaration that makes the projection translate it;
     * - **explicit** — the entry carries `Field::FILTER => Filter::TRANSLATE` itself,
     *   for a field that is sortable but **not** projected (nothing to inherit from).
     *
     * ⚠ The inherited form reads a **root** field (a path of a single segment). A
     * translated field nested inside a structural one is not walked into: declare
     * `Field::FILTER` on the entry instead. A miss is not a hole — the entry then
     * behaves as the stored path it has always been.
     *
     * @param mixed  $entry The `$sortable[$key]` value (path or explicit definition).
     * @param string $path  The resolved (dotted) field path.
     *
     * @return bool `true` when the entry orders on a translations object.
     */
    private function isTranslatedSortEntry( mixed $entry , string $path ) : bool
    {
        // Explicit (on the entry itself).
        if ( is_array( $entry ) && !array_is_list( $entry ) && ( $entry[ Field::FILTER ] ?? null ) === Filter::TRANSLATE )
        {
            return true ;
        }

        // Inherited (from the projection of the same field).
        $fields = property_exists( $this , AQL::FIELDS ) ? $this->fields : null ;

        if ( !is_array( $fields ) || str_contains( $path , Char::DOT ) )
        {
            return false ;
        }

        $definition = $fields[ $path ] ?? null ;

        if ( is_array( $definition ) )
        {
            return ( $definition[ Field::FILTER ] ?? null ) === Filter::TRANSLATE ;
        }

        return $definition === Filter::TRANSLATE ;
    }

    /**
     * Resolve the **fallback** language of a multilingual sort entry — the locale used
     * when the requested one is absent from a document, or when the call requests none.
     *
     * Three declaration sites, from the most local to the most general; the first that
     * answers wins:
     * 1. the sortable entry (`Field::DEFAULT_LANG`),
     * 2. the model (`$this->defaultLang`, see {@see DefaultLangTrait}),
     * 3. the host, pushed per call (`$init[ Arango::DEFAULT_LANG ]`).
     *
     * ⚠ **The model outranks the host on purpose.** What the host pushes is a *default*,
     * and a default must never override an explicit declaration — otherwise a model would
     * change behaviour depending on which site loads it, without a line of it moving.
     * `Arango::LANG` (the *requested* language) is the opposite case: an instruction, and
     * it wins over all three.
     *
     * @param mixed $entry The `$sortable[$key]` value.
     * @param array $init  The request-level init. Reads `Arango::DEFAULT_LANG`.
     *
     * @return string|null The lowercased fallback tag, or `null` when none is declared.
     *
     * @throws ValidationException When a declared tag is not a valid language code.
     */
    private function resolveSortFallbackLang( mixed $entry , array $init ) : ?string
    {
        $declared = is_array( $entry ) && !array_is_list( $entry ) ? ( $entry[ Field::DEFAULT_LANG ] ?? null ) : null ;

        $lang = $declared ?? $this->defaultLang ?? $init[ Arango::DEFAULT_LANG ] ?? null ;

        if ( $lang === null )
        {
            return null ;
        }

        if ( is_string( $lang ) )
        {
            $lang = strtolower( $lang ) ;
        }

        assertLanguageCode( $lang ) ; // declared in code — nothing a request can fix.

        return $lang ;
    }

    /**
     * Build the ordering expression of a multilingual entry: the requested locale, then
     * the fallback one, then the field named by `Field::ELSE`.
     *
     * ```aql
     * SORT NOT_NULL(doc.alternateName["en"], doc.alternateName["fr"], doc.name) ASC
     * ```
     *
     * The locale is a **bracket** accessor rather than a dotted one, uniformly: a tag
     * carrying a dash reads as a subtraction in dot notation (`doc.alternateName.pt-BR`),
     * and one shape for every tag beats a shape that depends on the tag. The tag is
     * written verbatim — an attribute name can never be bound — hence the guards.
     *
     * Links are dropped rather than duplicated: a requested locale equal to the fallback
     * yields two terms, not three. `Field::ELSE` is optional; without it a document that
     * has no translation at all orders on `null`, which is where it ordered before.
     *
     * ⚠ `Field::ELSE` names another field, so it passes the same permission gate as any
     * sort key — an unreadable one is dropped from the chain instead of leaking its
     * values through the order.
     *
     * ⚠ When nothing answers — no requested locale, no fallback, no `Field::ELSE` — the
     * expression is the stored path itself, exactly what an ordinary entry would emit.
     * An incomplete declaration degrades to today's behaviour; it never drops the
     * criterion in silence.
     *
     * @param mixed  $entry  The `$sortable[$key]` value.
     * @param string $path   The resolved (dotted) path of the translations object.
     * @param array  $init   The request-level init. Reads `Arango::LANG` and `Arango::DEFAULT_LANG`.
     * @param string $docRef The document variable the fields hang off.
     *
     * @return string|null The ordering expression, or `null` when the value holds a restricted list (`Field::WHERE`).
     *
     * @throws ValidationException When a language tag or the `Field::ELSE` path is invalid.
     */
    private function translatedSortExpression( mixed $entry , string $path , array $init , string $docRef ) : ?string
    {
        $projections = modelProjections( $this ) ;
        $source      = visibleKey( $path , $docRef , $projections , $init ) ;

        if ( $source === null )
        {
            return null ;
        }

        $languages = [] ;

        $requested = $init[ Arango::LANG ] ?? null ;

        if ( $requested !== null )
        {
            if ( is_string( $requested ) )
            {
                $requested = strtolower( $requested ) ;
            }

            assertLanguageCode( $requested , fromRequest: true ) ; // came from the wire.

            $languages[] = $requested ;
        }

        $fallback = $this->resolveSortFallbackLang( $entry , $init ) ;

        if ( $fallback !== null && !in_array( $fallback , $languages , true ) )
        {
            $languages[] = $fallback ;
        }

        $sources = [] ;

        foreach ( $languages as $language )
        {
            $sources[] = $source . Char::LEFT_BRACKET . betweenDoubleQuotes( $language ) . Char::RIGHT_BRACKET ;
        }

        $else = is_array( $entry ) && !array_is_list( $entry ) ? ( $entry[ Field::ELSE ] ?? null ) : null ;

        if ( $else !== null )
        {
            $else = compile( $else , Char::DOT ) ;

            assertAttributeName( $else ) ;

            $other = $this->isSortAuthorized( $else , null , $init ) ? visibleKey( $else , $docRef , $projections , $init ) : null ;

            if ( $other !== null )
            {
                $sources[] = $other ;
            }
        }

        return match( count( $sources ) )
        {
            0       => $source ,
            1       => $sources[ 0 ] ,
            default => notNull( ...$sources ) ,
        } ;
    }

    /**
     * Resolve a whitelisted sort entry to its `[ fieldPath, requires ]` pair.
     *
     * The entry (the `$sortable[$key]` value) is either a plain field path — a string
     * or an array path (`[ 'address', 'city' ]`) — or an **explicit definition** (an
     * associative array carrying `Field::PATH` and/or `Field::REQUIRES`). Only the
     * **explicit** `Field::REQUIRES` (Façon A) is returned here; the **inherited**
     * permission (Façon B) is decided by {@see isSortAuthorized()} against the
     * resolved `$path` — never against the URL key — so a dotted/aliased path
     * (`salary` → `address.salary`) is gated at its exact (sub-)field, symmetric
     * with groupBy/bounds and free of the "wrong homonym" pitfall.
     *
     * Shared by the textual `?sort=` grammar and the `?near=` distance anchor, so both
     * resolve a geo/scalar field the same way.
     *
     * @param string $key   The public URL key (already resolved against the whitelist).
     * @param mixed  $entry The `$sortable[$key]` value (path or explicit definition).
     *
     * @return array{0:string,1:mixed} The `[ fieldPath, requires ]` pair (an array path is dotted ; `requires` is the
     *                                explicit subject, or `null` when the entry declares none).
     */
    private function resolveSortEntry( string $key , mixed $entry ) : array
    {
        // Explicit definition (Façon A): an associative array carries its own path
        // and/or permission. A pure list is an array path, not a definition.
        $isDefinition = is_array( $entry ) && !array_is_list( $entry ) ;

        $path     = $isDefinition ? ( $entry[ Field::PATH     ] ?? $key ) : $entry ;
        $requires = $isDefinition ? ( $entry[ Field::REQUIRES ] ?? null ) : null ;

        return [ compile( $path , Char::DOT ) , $requires ] ;
    }

    /**
     * Decide whether a sort/near field is granted for the request.
     *
     * Two paths, mirroring the projection's own gating:
     * - **explicit (Façon A)** — an entry that declared its own `Field::REQUIRES`
     *   is run through {@see isAuthorized()};
     * - **inherited (Façon B)** — otherwise the `Field::REQUIRES` is inherited from
     *   the projections that read the **resolved `$path`** via {@see isReadAuthorized()},
     *   whatever the name or the skin they serve it under — never from the homonym of
     *   the URL key.
     *
     * Both fail open: no explicit subject with a projection that carries no
     * `Field::REQUIRES` on the path (or no authorizer injected) sorts freely —
     * exactly the field-level semantics, symmetric with `?filter=`.
     *
     * @param string $path     The resolved field path (`address.salary`, `location.point`, …).
     * @param mixed  $requires The explicit `Field::REQUIRES` subject(s) declared on the entry, or `null`.
     * @param array  $init     The request-level init. Reads `Arango::AUTHORIZER`.
     *
     * @return bool `true` when the field may be sorted on, `false` when refused.
     */
    private function isSortAuthorized( string $path , mixed $requires , array $init ) : bool
    {
        if( $requires !== null )
        {
            return isAuthorized( [ Field::REQUIRES => $requires ] , $init ) ;
        }

        return isReadAuthorized( $path , modelProjections( $this ) , $init ) ;
    }

    /**
     * Resolves one sort criterion through the two gates every key travels.
     *
     * **Whitelist gate (fail-closed)** : a key is honoured only when the model
     * declares it in `$sortable`. No whitelist (`null`) means nothing sorts — the
     * key never reaches `doc.<key>`.
     *
     * **Permission gate** : a field hidden from the projection stays untriable, so
     * the order cannot become an oracle on what the projection withholds. A refused
     * key drops its criterion.
     *
     * Shared by the client's own criteria and by the tiebreaker, so that neither can
     * reach a field the other could not.
     *
     * @param string     $key      The URL key, already stripped of its direction.
     * @param string     $order    `ASC` or `DESC`.
     * @param array|null $sortable The whitelist in force for this call.
     * @param array      $init     The request-level init. Reads `Arango::AUTHORIZER`.
     * @param string     $docRef   The document variable the fields hang off.
     *
     * 🔑 **The documents without a value may be sent to the end.** An entry declaring
     * `Field::NULLS_LAST => true` is preceded by `IS_NULL(<field>) ASC` : `false` ranks
     * below `true`, so the valued documents come first whatever the direction, and the
     * criterion orders them. A refused key yields neither.
     *
     * 🔑 **The values may have an order of their own.** Under `Field::ORDER` the criterion is the place of the value in
     * the declared list, preceded by `<place> < 0 ASC` : `POSITION()` answers `-1` for a value out of the list and for
     * `null`, which an ascending sort would otherwise serve first. The list is bound once the key is granted, so that a
     * refused one leaves no bind variable the query does not read.
     *
     * @param array|null $binds Bind variables, populated by reference with the list of `Field::ORDER`.
     *
     * @return string|null The `<field> <order>` criterion — `IS_NULL(<field>) ASC, <field> <order>`
     *                     under `Field::NULLS_LAST` —, or `null` when either gate refuses it.
     *
     * @throws BindException       When the list of `Field::ORDER` cannot be bound.
     * @throws ValidationException
     */
    private function sortCriterion( string $key , string $order , ?array $sortable , array $init , string $docRef , ?array &$binds = null ) :?string
    {
        if( !is_array( $sortable ) || !array_key_exists( $key , $sortable ) )
        {
            return null ;
        }

        $entry = $sortable[ $key ] ?? null ;
        $field = $this->authorizeSortKey( $key , $entry , $init , $docRef ) ;

        if( $field === null )
        {
            return null ;
        }

        $ranks     = $this->sortRanks( $key , $entry ) ;
        $criterion = $ranks === null
                   ? $field . Char::SPACE . $order
                   : $this->rankCriterion( $key , $field , $order , $ranks , $binds ) ;

        return $this->sortsNullsLast( $entry )
             ? isNull( $field ) . Char::SPACE . Order::ASC . Char::COMMA . Char::SPACE . $criterion
             : $criterion ;
    }

    /**
     * Builds the criterion of a key whose values have an order of their own ({@see Field::ORDER}).
     *
     * @param string           $key   The URL key, for the message of an error.
     * @param string           $field The `doc.<field>` expression.
     * @param string           $order `ASC` or `DESC`.
     * @param list<int|string> $ranks The values, in their order.
     * @param array|null       $binds Bind variables, populated by reference.
     *
     * @return string `<place> < 0 ASC, <place> <order>`, where the place is `POSITION(@list,<field>,true)`.
     *
     * @throws BindException       When the list cannot be bound.
     * @throws ValidationException When the caller hands no bind variables : dropping the key would hide it.
     */
    private function rankCriterion( string $key , string $field , string $order , array $ranks , ?array &$binds ) :string
    {
        if( $binds === null )
        {
            throw new ValidationException( sprintf( 'Cannot sort on "%s": its Field::ORDER is bound, and prepareSort() was called without the bind variables of the query.' , $key ) ) ;
        }

        $place = position( $this->bind( $ranks , $binds ) , $field , true ) ;

        return lessThan( $place , 0 ) . Char::SPACE . Order::ASC . Char::COMMA . Char::SPACE . $place . Char::SPACE . $order ;
    }

    /**
     * The criteria a key brings with it ({@see Field::THEN}), placed right after its own.
     *
     * They order the documents the key leaves level, which is what makes a key with few values useful : files by type,
     * then by name. Each keeps the direction its declaration gives, whatever the direction asked for the key. A key the
     * sort names itself is left out — the place and the direction are then those the caller chose.
     *
     * A follower is a criterion like any other ({@see sortCriterion()}) : it passes the whitelist and the permission
     * gate, and it may declare its own `Field::ORDER`. It brings no follower of its own. A follower the whitelist does
     * not carry is dropped, as the tiebreaker is : declare it in `AQL::SORTABLE`.
     *
     * @param string             $key      The key, granted.
     * @param array<string,bool> $named    The keys the sort names, and those the order already carries.
     * @param array|null         $sortable The whitelist in force for this call.
     * @param array              $init     The request-level init.
     * @param string             $docRef   The document variable the fields hang off.
     * @param array|null         $binds    Bind variables, populated by reference.
     *
     * @return array<string,string> The criteria, by key.
     *
     * @throws BindException       When the list of a `Field::ORDER` cannot be bound.
     * @throws ValidationException When `Field::THEN` is not a text.
     */
    private function sortFollowers( string $key , array $named , ?array $sortable , array $init , string $docRef , ?array &$binds ) :array
    {
        $entry = $sortable[ $key ] ?? null ;
        $then  = is_array( $entry ) && !array_is_list( $entry ) ? ( $entry[ Field::THEN ] ?? null ) : null ;

        if( $then === null )
        {
            return [] ;
        }

        if( !is_string( $then ) )
        {
            throw new ValidationException( sprintf( 'Cannot sort on "%s": its Field::THEN must be a text in the ?sort= grammar, %s given.' , $key , get_debug_type( $then ) ) ) ;
        }

        $orders = [] ;

        foreach( explode( Char::COMMA , $then ) as $token )
        {
            if( $token === Char::EMPTY )
            {
                continue ;
            }

            [ $follower , $order ] = $this->splitSortToken( $token ) ;

            if( isset( $named[ $follower ] ) || isset( $orders[ $follower ] ) )
            {
                continue ;
            }

            $criterion = $this->sortCriterion( $follower , $order , $sortable , $init , $docRef , $binds ) ;

            if( $criterion !== null )
            {
                $orders[ $follower ] = $criterion ;
            }
        }

        return $orders ;
    }

    /**
     * Reads the values of a sortable entry, in the order they rank ({@see Field::ORDER}).
     *
     * @param string $key   The URL key, for the message of an error.
     * @param mixed  $entry The `$sortable[$key]` value (path or explicit definition).
     *
     * @return list<int|string>|null The values, or null when the entry declares none.
     *
     * @throws ValidationException When the declaration is not a non-empty list of texts or integers.
     */
    private function sortRanks( string $key , mixed $entry ) :?array
    {
        $ranks = is_array( $entry ) && !array_is_list( $entry ) ? ( $entry[ Field::ORDER ] ?? null ) : null ;

        if( $ranks === null )
        {
            return null ;
        }

        if( !is_array( $ranks ) || $ranks === [] || !array_is_list( $ranks ) || !array_all( $ranks , static fn( mixed $rank ) :bool => is_string( $rank ) || is_int( $rank ) ) )
        {
            throw new ValidationException( sprintf( 'Cannot sort on "%s": its Field::ORDER must be a non-empty list of texts or integers.' , $key ) ) ;
        }

        return $ranks ;
    }

    /**
     * Decides whether a sortable entry sends the documents without a value to the end.
     *
     * Only an **explicit definition** carries the option — an associative entry with
     * `Field::NULLS_LAST => true`. A plain path, a list path or any other value keeps
     * the order AQL gives : `null` first when ascending, last when descending.
     *
     * @param mixed $entry The `$sortable[$key]` value (path or explicit definition).
     *
     * @return bool `true` when the documents without a value come last.
     */
    private function sortsNullsLast( mixed $entry ) :bool
    {
        return is_array( $entry ) && !array_is_list( $entry ) && ( $entry[ Field::NULLS_LAST ] ?? false ) === true ;
    }

    /**
     * The criteria that close the order, appended after everything the caller asked for.
     *
     * 🚨 **A pagination only means something under a total order.** `LIMIT` and
     * `OFFSET` say « the first fifty », then « the next fifty », and *first* exists
     * only when no two documents are left level. A sort on a non-unique key orders
     * the groups and leaves their inside free : the store is at liberty there, two
     * pages may serve one document twice and another never, and it happens in `200`
     * with nothing in the log. The model's `SORT_DEFAULT` closes that hole when
     * nothing is asked for ; this closes it when something is.
     *
     * 🔑 **It closes the order as a whole, so there is one per model** — never one
     * per sortable key. And it is appended to **every** sort the model serves,
     * including the synthetic `distance` and `score`, where ties are the rule rather
     * than the exception : two addresses equally far from a point, two documents
     * holding a term equally often.
     *
     * 🔑 **Except when the order is already total**, which is a property of the
     * criteria *list*, not of any one key : an order that already names the
     * tiebreaker cannot be refined by naming it twice. A key unique on one
     * collection is not unique on the next — `id` closes a collection of one type
     * and leaves an overlapping one open — which is why the model declares what
     * closes its own order and no universal rule can.
     *
     * The tiebreaker travels the same two gates as any criterion
     * ({@see sortCriterion()}), so a model naming a key its whitelist does not carry
     * closes nothing at all — in silence, which reads as settled. Declare the
     * tiebreaker in `AQL::SORTABLE`.
     *
     * @param array<string,bool> $named    The keys the order already carries.
     * @param array|null         $sortable The whitelist in force for this call.
     * @param array              $init     The request-level init.
     * @param string             $docRef   The document variable the fields hang off.
     * @param array|null         $binds    Bind variables, populated by reference.
     *
     * @return array<int,string> The criteria to append, empty when there is nothing to close.
     *
     * @throws BindException       When the list of a `Field::ORDER` cannot be bound.
     * @throws ValidationException
     */
    private function sortTiebreakOrders( array $named , ?array $sortable , array $init , string $docRef , ?array &$binds = null ) :array
    {
        if( $this->sortTiebreak === null || $this->sortTiebreak === Char::EMPTY )
        {
            return [] ;
        }

        $orders = [] ;

        foreach( explode( Char::COMMA , $this->sortTiebreak ) as $token )
        {
            if( empty( $token ) )
            {
                continue ;
            }

            [ $key , $order ] = $this->splitSortToken( $token ) ;

            if( isset( $named[ $key ] ) )
            {
                continue ;
            }

            $criterion = $this->sortCriterion( $key , $order , $sortable , $init , $docRef , $binds ) ;

            if( $criterion !== null )
            {
                $orders[] = $criterion ;
            }
        }

        return $orders ;
    }

    /**
     * Splits a sort token into the key it names and the direction it asks for.
     *
     * A leading `-` flips the criterion to descending and is stripped ; anything
     * else ascends. Shared so that the client's grammar and the model's own
     * declarations are read the same way.
     *
     * @param string $token A non-empty sort token (`'name'`, `'-created'`).
     *
     * @return array{0:string,1:string} The `[ key , order ]` pair.
     */
    private function splitSortToken( string $token ) :array
    {
        return $token[ 0 ] === Char::HYPHEN
             ? [ ltrim( $token , Char::HYPHEN ) , Order::DESC ]
             : [ $token , Order::ASC ] ;
    }

    /**
     * Build the `DISTANCE(...)` expression for a `?near=` anchor and bind its coordinates.
     *
     * The `key` of the payload names the geo field to order by distance from, so it is a
     * **sort dimension** and travels through the same fail-closed gate as any sort key: it
     * must be declared in `$this->sortable` (URL key → geo field path) and it inherits (or
     * declares) a `Field::REQUIRES` permission — a geo field hidden from the projection
     * stays untriable (no distance oracle). Returns `null` when the key is not whitelisted or
     * is refused by permission.
     *
     * @param array      $near   The point (`{ key, latitude, longitude }`), as {@see requestedPoint()} reads it.
     * @param array|null $binds  Bind variables, populated by reference.
     * @param string     $docRef The document variable the fields hang off.
     * @param array      $init   The request-level init. Reads `Arango::AUTHORIZER`.
     *
     * @return string|null `DISTANCE(doc.<field>.latitude, doc.<field>.longitude, @lat, @lng)` or `null`.
     *
     * @throws BindException When a bound coordinate cannot be registered.
     */
    protected function prepareNear( array $near , ?array &$binds , string $docRef = AQL::DOC , array $init = [] ): ?string
    {
        $key = $near[ FilterParam::KEY ] ;

        // Fail-closed whitelist: the geo key must be a declared sortable dimension.
        if( !is_array( $this->sortable ) || !array_key_exists( $key , $this->sortable ) )
        {
            return null ;
        }

        [ $field , $requires ] = $this->resolveSortEntry( $key , $this->sortable[ $key ] ) ;

        if( !$this->isSortAuthorized( $field , $requires , $init ) )
        {
            return null ;
        }

        [ $latitude , $longitude ] = resolveGeoPoint( $near ) ;

        $projections = modelProjections( $this ) ;
        $storedLat   = visibleKey( $field . Char::DOT . Schema::LATITUDE  , $docRef , $projections , $init ) ;
        $storedLng   = visibleKey( $field . Char::DOT . Schema::LONGITUDE , $docRef , $projections , $init ) ;

        if( $storedLat === null || $storedLng === null )
        {
            return null ;
        }

        return distance
        (
            $storedLat ,
            $storedLng ,
            $this->bind( $latitude  , $binds ) ,
            $this->bind( $longitude , $binds )
        ) ;
    }

    /**
     * Reads the point of a request, the one its list is ordered from.
     *
     * Nothing, or an empty array, asks for no point. Anything else that is not a whole point is refused, a JSON text or an object
     * included : dropped, the list would come back in its usual order as if it were the nearest first. The refusal says nothing of
     * the key itself : one that is not sortable, or that a permission refuses, is left out like any sort key.
     *
     * @param array $init The init of the request : `Arango::NEAR`.
     *
     * @return array|null The point, or null when none is asked for.
     *
     * @throws RequestValidationException When the point is not an array, has no key, or misses a coordinate.
     */
    private function requestedPoint( array $init ) :?array
    {
        $near = $init[ Arango::NEAR ] ?? [] ;

        if( $near === [] )
        {
            return null ;
        }

        if( !is_array( $near ) )
        {
            throw new RequestValidationException( sprintf( 'The near point is given as {"key":…,"latitude":…,"longitude":…}, %s given.' , get_debug_type( $near ) ) ) ;
        }

        $key = $near[ FilterParam::KEY ] ?? null ;

        if( !is_string( $key ) || $key === Char::EMPTY )
        {
            throw new RequestValidationException( 'The near point needs a "key" : the field the distance is measured from.' ) ;
        }

        foreach( resolveGeoPoint( $near ) as $coordinate )
        {
            if( !is_int( $coordinate ) && !is_float( $coordinate ) )
            {
                throw new RequestValidationException( 'The near point needs a "latitude" and a "longitude", two numbers.' ) ;
            }
        }

        return $near ;
    }
}
