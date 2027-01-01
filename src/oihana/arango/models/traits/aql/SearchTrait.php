<?php

namespace oihana\arango\models\traits\aql;

use oihana\arango\clients\analyzer\enums\AnalyzerType;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\clients\view\ArangoSearchLink;
use oihana\arango\clients\view\enums\ViewField;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Comparator;
use oihana\arango\db\enums\functions\SearchFunction;
use oihana\arango\db\enums\Logic;
use oihana\arango\db\enums\DiffStatus;
use oihana\arango\db\results\DiffReport;
use oihana\arango\enums\Arango;
use oihana\arango\models\enums\Search;
use oihana\enums\Boolean;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\ValidationException;
use oihana\traits\LazyTrait;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use function oihana\arango\models\helpers\isAuthorized;
use function oihana\arango\models\helpers\searchTerms;

use function oihana\arango\db\helpers\accentPattern;
use function oihana\arango\db\helpers\assertAttributeName;
use function oihana\arango\db\helpers\escapeLike;
use function oihana\arango\db\helpers\stripArrayExpansion;

use function oihana\arango\db\functions\arrays\first;
use function oihana\arango\db\functions\arrays\length;
use function oihana\arango\db\functions\notNull;
use function oihana\arango\db\functions\search\analyzer;
use function oihana\arango\db\functions\search\boost;
use function oihana\arango\db\functions\search\minMatch;
use function oihana\arango\db\functions\strings\concatSeparator;
use function oihana\arango\db\functions\strings\like;
use function oihana\arango\db\functions\strings\regexTest;
use function oihana\arango\db\functions\strings\tokens;
use function oihana\arango\models\helpers\permissions\isReadAuthorized;
use function oihana\arango\models\helpers\permissions\modelProjections;
use function oihana\arango\models\helpers\permissions\readsRestrictedList;
use function oihana\arango\models\helpers\permissions\visibleKey;
use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\compile;
use function oihana\core\strings\func;
use function oihana\core\strings\key;
use function oihana\core\strings\predicate;

/**
 * This class is the generic Model class.
 */
trait SearchTrait
{
    use BindTrait ,
        LazyTrait ;

    /**
     * The searchable fields swept by the classic `?search=` `LIKE` (see
     * {@see prepareSearch()}). A list of field names; an entry may instead be an
     * array carrying its name under {@see Search::KEY} plus options such as
     * {@see Search::REQUIRES} to gate the field by permission:
     *
     * ```php
     * AQL::SEARCHABLE =>
     * [
     *     'name' ,                                                       // public
     *     [ Search::KEY => 'salary' , Search::REQUIRES => 'hr:salary' ], // gated
     * ]
     * ```
     */
    public ?array $searchable = [] ;

    /**
     * Whether the accents matter in the classic sweep ({@see prepareSearch()}) : `true` by default. With `false`,
     * « chene » finds « chêne », and the reverse. Set once per model through the `Search::ACCENT` init key, see
     * {@see Search::ACCENT}.
     */
    public bool $searchAccent = true ;

    /**
     * Whether the words of a term may be found in different fields in the classic sweep ({@see prepareSearch()}) :
     * `false` by default. Only with the `AND` operator. Set once per model through the `Search::ACROSS` init key. The
     * View search reads its own key inside the `AQL::VIEW` block, see {@see Search::ACROSS}.
     */
    public bool $searchAcross = false ;

    /**
     * The default operator combining the words of a `?search=` term **within a
     * field** during the classic `LIKE` sweep ({@see prepareSearch()}):
     * {@see \oihana\arango\db\enums\Logic::AND} (every word must be found in the
     * field, order-independent) or {@see \oihana\arango\db\enums\Logic::OR} (the
     * whole term matched as one substring — the default, backward-compatible).
     * Set once per model through the `Search::OPERATOR` init key. The View search
     * carries its own operator inside the `AQL::VIEW` block (per field), see
     * {@see Search::OPERATOR}.
     */
    public string $searchOperator = Logic::OR ;

    /**
     * The extra characters (beyond whitespace) that split a `?search=` term into
     * words for the `AND` operator of the classic `LIKE` sweep ({@see prepareSearch()}).
     * A string of characters; set once per model through the `Search::SEPARATORS`
     * init key (a list of characters is normalized to a string at init). The
     * default is the hyphen (`-`) so « Jean-Marc » splits like « Jean Marc »; an
     * empty string keeps hyphenated codes whole. Only used in `AND` mode. See
     * {@see Search::SEPARATORS}.
     */
    public string $searchSeparators = Char::HYPHEN ;

    /**
     * The model-level ArangoSearch declaration (`AQL::VIEW` block, see {@see Search}).
     * When present (with a {@see Search::NAME}), the `?search=` parameter switches
     * from the simple `LIKE` sweep to an index-accelerated, relevance-ranked
     * `SEARCH` against the declared View.
     */
    public ?array $view = null ;

    /**
     * The 'searchable' parameter key.
     */
    public const string SEARCHABLE = 'searchable' ;

    /**
     * Returns the desired per-collection link map of the declared View —
     * the model's collection linked with {@see buildViewLink()} — or an
     * empty map when the model has no collection.
     *
     * @return array<string, ArangoSearchLink>
     * @throws ValidationException
     */
    public function getViewLinks() :array
    {
        return empty( $this->collection ) ? [] : [ $this->collection => $this->buildViewLink() ] ;
    }

    /**
     * Returns the name of the declared View ({@see Search::NAME} of the
     * `AQL::VIEW` block), or `null` when the model declares none.
     *
     * @return ?string
     */
    public function getViewName() :?string
    {
        $name = is_array( $this->view ) ? ( $this->view[ Search::NAME ] ?? null ) : null ;
        return is_string( $name ) && $name !== Char::EMPTY ? $name : null ;
    }

    /**
     * Indicates whether the View search is active: the model declares a named
     * View (`AQL::VIEW` block) with at least one searched field, **and** the
     * request carries a search term. Spaces and commas alone are an empty box, not
     * a term : the list then reads the collection, never the View, which leaves out
     * the documents that hold none of the searched fields.
     *
     * @param array|string|null $search The `$init` array (reads `Arango::SEARCH`) or the search term itself.
     *
     * @return bool
     *
     * @throws ValidationException
     */
    public function hasViewSearch( array|string|null $search = [] ) :bool
    {
        if( is_array( $search ) )
        {
            $search = $search[ Arango::SEARCH ] ?? null ;
        }

        if( !is_string( $search ) || $this->isBlankSearch( $search ) )
        {
            return false ;
        }

        return $this->getViewName() !== null && count( $this->getViewSearchFields() ) > 0 ;
    }

    /**
     * Initialize the 'searchable' property.
     *
     * @param array $init
     *
     * @return static
     */
    public function initializeSearchable( array $init = [] ) :static
    {
        $this->searchable = $init[ self::SEARCHABLE ] ?? $this->searchable ;
        return $this ;
    }

    /**
     * Initialize the accents of the classic sweep ({@see $searchAccent}) from the `Search::ACCENT` init key. Only
     * `false` drops them ; an absent key keeps the default.
     *
     * @param array $init
     *
     * @return static
     */
    public function initializeSearchAccent( array $init = [] ) :static
    {
        if( isset( $init[ Search::ACCENT ] ) )
        {
            $this->searchAccent = $init[ Search::ACCENT ] !== false ;
        }
        return $this ;
    }

    /**
     * Initialize the search across the fields of the classic sweep ({@see $searchAcross}) from the `Search::ACROSS`
     * init key. Only `true` asks for it ; an absent key keeps the default.
     *
     * @param array $init
     *
     * @return static
     */
    public function initializeSearchAcross( array $init = [] ) :static
    {
        if( isset( $init[ Search::ACROSS ] ) )
        {
            $this->searchAcross = $init[ Search::ACROSS ] === true ;
        }
        return $this ;
    }

    /**
     * Initialize the `LIKE` sweep operator ({@see $searchOperator}) from the
     * `Search::OPERATOR` init key. An explicit value is normalized to
     * {@see Logic::AND} / {@see Logic::OR}; an absent key keeps the default
     * ({@see Logic::OR}, backward-compatible).
     *
     * @param array $init
     *
     * @return static
     */
    public function initializeSearchOperator( array $init = [] ) :static
    {
        if( isset( $init[ Search::OPERATOR ] ) )
        {
            $this->searchOperator = Logic::normalize( (string) $init[ Search::OPERATOR ] ) ;
        }
        return $this ;
    }

    /**
     * Initialize the `LIKE` sweep word separators ({@see $searchSeparators}) from
     * the `Search::SEPARATORS` init key. Accepts a string of characters or a list
     * of characters (joined to a string); an absent key keeps the default (the
     * hyphen). Only meaningful with the `AND` operator. See {@see Search::SEPARATORS}.
     *
     * @param array $init
     *
     * @return static
     */
    public function initializeSearchSeparators( array $init = [] ) :static
    {
        if( array_key_exists( Search::SEPARATORS , $init ) )
        {
            $separators = $init[ Search::SEPARATORS ] ;
            $this->searchSeparators = is_array( $separators ) ? implode( Char::EMPTY , $separators ) : (string) $separators ;
        }
        return $this ;
    }

    /**
     * Initialize the model-level ArangoSearch declaration (`AQL::VIEW` block)
     * and lazily provision the View, mirroring the collection provisioning of
     * `initializeCollection()`: when the model is lazy and the declared View
     * does not exist, it is created from the declaration — the searched fields
     * (dotted paths supported) are linked on the model's collection with the
     * declared {@see Search::ANALYZER}. An existing View is never altered —
     * inspect and resynchronize explicitly with {@see viewDiff()} /
     * {@see viewSync()} (or the `views` action of the `arangodb` command).
     *
     * @param array $init
     *
     * @return static
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ValidationException
     */
    public function initializeView( array $init = [] ) :static
    {
        $this->view = $init[ AQL::VIEW ] ?? $this->view ;

        $name = is_array( $this->view ) ? ( $this->view[ Search::NAME ] ?? null ) : null ;
        $lazy = $this->initializeLazy( $init )->isLazy() ;

        if( $lazy && is_string( $name ) && $name !== Char::EMPTY && !empty( $this->collection ) && $this->isMissing( $name , $this->viewExists( ... ) ) )
        {
            $this->viewCreate( $name , [ $this->collection => $this->buildViewLink() ] ) ;
        }

        return $this ;
    }

    /**
     * Prepare the searchable AQL conditions — the classic `?search=` `LIKE`
     * sweep, a parenthesized `OR` of case-insensitive `LIKE()` predicates over
     * every (permitted) searchable field, used when no View search is active.
     *
     * The comma-separated terms and the fields are always `OR`-ed, and a term that
     * holds an apostrophe is searched with both of its signs ({@see searchTerms()}).
     * How the words of a single term combine within a field follows the model's
     * {@see $searchOperator} ({@see Search::OPERATOR} init key):
     *
     * - {@see Logic::OR} (default) matches the whole term as one substring
     *   (`LIKE(doc.name, "%marc fourcade%")`), so it needs the words adjacent and
     *   in order — the historical, byte-for-byte grammar;
     * - {@see Logic::AND} splits the term on whitespace and requires every word in
     *   the same field (`( LIKE(doc.name, "%marc%") && LIKE(doc.name, "%fourcade%") )`),
     *   order-independent.
     *
     * With `AND`, {@see $searchAcross} ({@see Search::ACROSS}) lets each word be in a different field : the fields are
     * read as one text, and every word is required in it. {@see $searchAccent} ({@see Search::ACCENT}) set to `false`
     * replaces each `LIKE` by a `REGEX_TEST` that does not look at the accents ({@see accentPattern()}).
     *
     * The words are searched as they are written : the spaces around a term are dropped, `%`, `_` and `\` are ordinary
     * characters ({@see escapeLike()}). An empty term asks nothing. A text made of spaces and commas is no search
     * ({@see isBlankSearch()}) ; one made of separators only finds nothing.
     *
     * @param array|string|null $search
     * @param ?array $binds
     * @param ?array $searchable
     * @param  string $docRef
     *
     * @return ?string
     *
     * @throws BindException
     *
     * @example
     * ```
     * ?search=Marc,Marco
     * ```
     */
    public function prepareSearch
    (
        array|string|null $search     = [] ,
        ?array            &$binds     = null ,
        ?array            $searchable = null ,
        string            $docRef     = AQL::DOC
    )
    :?string
    {
        $init = is_array( $search ) ? $search : [] ;

        if( is_array( $search ) )
        {
            $search = $search[ Arango::SEARCH ] ?? null ;
        }

        if( is_string( $search ) && !$this->isBlankSearch( $search ) )
        {
            $specs = $this->getSearchableSpecs( $searchable ) ;

            if( count( $specs ) === 0 )
            {
                return null ; // no searchable field declared → search inactive
            }

            // Permission gating : a searchable field is kept only when BOTH gates
            // grant it — its own Search::REQUIRES (isAuthorized) AND the
            // Field::REQUIRES of the projections that read the exact (sub-)field
            // (isReadAuthorized, shared with filter/facet/sort/bounds/groupBy).
            // A field carrying no Field::REQUIRES, or absent from the projection,
            // stays ungated (fail-open, same as filter). Denying every field yields
            // `false` (zero rows) — it must NEVER drop the search silently (that
            // would return everything).
            $projections = modelProjections( $this ) ;
            $paths       = [] ;

            foreach( $specs as $field => $spec )
            {
                // A list keeps only the elements the response shows (Field::WHERE).
                $path = isAuthorized( $spec , $init ) && isReadAuthorized( (string) $field , $projections , $init )
                      ? visibleKey( (string) $field , $docRef , $projections , $init )
                      : null ;

                if( $path !== null )
                {
                    $paths[] = $path ;
                }
            }

            if( $paths === [] )
            {
                return Boolean::FALSE ; // every searchable field denied → match nothing
            }

            // Model-level operator (Search::OPERATOR init key). AND splits each
            // term into words and requires every one in the same field (a
            // per-field conjunction of substring LIKEs, order-independent); OR (the
            // default) keeps the historical whole-term substring match, byte for
            // byte. Fields and comma-terms stay OR-ed either way.
            $likes     = [] ;
            $termIndex = 0 ;

            foreach( searchTerms( $search ) as $term )
            {
                if( $this->searchOperator === Logic::AND )
                {
                    $words = $this->splitSearchTermWords( $term , $this->searchSeparators ) ;

                    if( $words === [] )
                    {
                        $termIndex++ ;
                        continue ; // a whitespace-only term contributes nothing
                    }

                    $wordBinds = [] ;
                    foreach( $words as $wordIndex => $word )
                    {
                        $wordBinds[] = $this->bind( $this->containedPattern( $word ) , $binds , AQL::SEARCH . Char::UNDERLINE . $termIndex . Char::UNDERLINE . $wordIndex ) ;
                    }

                    // One text holding every field : a word never spans two of them, as it has no line break. 🚨 Never
                    // one `OR` per word : the server expands a conjunction of alternatives into every combination.
                    $texts = $this->searchAcross && count( $words ) > 1 && count( $paths ) > 1
                           ? [ concatSeparator( "'\\n'" , compile( $paths , Char::COMMA ) ) ]
                           : $paths ;

                    foreach( $texts as $text )
                    {
                        $perWord = [] ;
                        foreach( $wordBinds as $wordBind )
                        {
                            $perWord[] = $this->contained( $text , $wordBind ) ;
                        }

                        $likes[] = count( $perWord ) > 1
                                 ? betweenParentheses( $perWord , true , Char::SPACE . Logic::AND . Char::SPACE , false )
                                 : $perWord[ 0 ] ;
                    }
                }
                else
                {
                    $term = trim( $term ) ;

                    if( $term === Char::EMPTY )
                    {
                        $termIndex++ ;
                        continue ; // an empty term would match every text
                    }

                    $word = $this->bind( $this->containedPattern( $term ) , $binds , AQL::SEARCH . Char::UNDERLINE . $termIndex ) ;

                    foreach( $paths as $path )
                    {
                        $likes[] = $this->contained( $path , $word ) ;
                    }
                }

                $termIndex++ ;
            }

            if( $likes === [] )
            {
                return Boolean::FALSE ; // separators only (`...`, `-`) : asked for, and no document holds it
            }

            return betweenParentheses
            (
                expression : compile( $likes , Char::SPACE . Logic::OR . Char::SPACE ) ,
                trim       : false
            ) ;
        }
        return null ;
    }

    /**
     * Prepare the relevance-ranked `SEARCH` expression of an active View search,
     * or `null` when the View search is inactive (no `AQL::VIEW` declaration,
     * no searched fields, or no search term) — the caller then falls back to
     * the classic `LIKE` sweep of {@see prepareSearch()}.
     *
     * The grammar keeps the `?search=` contract (comma-separated terms, `OR`
     * everywhere, both signs of the apostrophe — see {@see searchTerms()} —, values
     * bound — never inlined). Per term and per field:
     *
     * - the base match `doc.<field> IN TOKENS(@search_N, "<analyzer>")`
     *   (both sides analyzed), weighted by `BOOST(…, <boost>)` when the field
     *   boost differs from `1`; a field reaching into an array of objects has
     *   its `[*]` expansion marker stripped here (`doc.contactPoints.email IN …`,
     *   not `doc.contactPoints[*].email`): the `SEARCH` grammar rejects array
     *   expansion, and the flat path already matches any element of the indexed
     *   array — see {@see buildViewLink()};
     * - with a per-field or View-level {@see Search::PHRASE}, an exact-phrase
     *   bonus `BOOST(PHRASE(doc.<field>, @search_N), <boost × 2>)`; a field may
     *   override the View-level flag (an explicit `false` opts that field out);
     * - with a per-field or View-level {@see Search::FUZZY} `> 0`, a
     *   typo-tolerant branch, see {@see fuzzyMatch()};
     *   a field may override the View-level tolerance — an explicit `0`
     *   opts that field out while the rest stays fuzzy. {@see Search::FUZZY_MIN}
     *   keeps the short words and the numbers exact, {@see Search::FUZZY_ANALYZER}
     *   compares the whole words instead of the stems ;
     * - with a per-field {@see Search::EXACT}, a bonus for the word as it was
     *   typed, see {@see exactBonus()} : it ranks, and never widens the search ;
     * - with a View-level {@see Search::ACROSS}, a branch that finds the words of
     *   a term in different fields, see {@see buildAcrossFieldsMatches()} ;
     *   {@see Arango::SEARCH_WORDS} makes a part of the words enough.
     *
     * Field expressions are grouped by their resolved Analyzer (a field may
     * override the View-level {@see Search::ANALYZER}) and each group is wrapped
     * in its own `ANALYZER(…, "<analyzer>")`, the groups being `OR`-ed together.
     * With a single Analyzer the output is a single `ANALYZER(…)` wrap, byte for
     * byte the classic form.
     *
     * {@see Search::REQUIRES} gates the search by the request authorizer
     * (`Arango::AUTHORIZER`, see {@see isAuthorized()}) at two levels: on the
     * `AQL::VIEW` block it gates the whole search, inside a field entry it gates
     * that field; the two combine with `AND` (fail-open without an authorizer).
     * If the View-level gate is denied, or permissions remove every field, the
     * expression is `false` — the search matches nothing and never falls back
     * to searching everything.
     *
     * When the request carries an active language (`Arango::LANG`, the `?lang=`
     * parameter), localized fields (those declaring {@see Search::LANG}) join
     * the `SEARCH` only when their locale matches; locale-agnostic fields always
     * do. An active language matching no field is ignored — the `SEARCH` is
     * never emptied (within the permitted set).
     *
     * @param array|string|null $search The `$init` array (reads `Arango::SEARCH`) or the search term itself.
     * @param ?array $binds Bind variables, populated by reference.
     * @param string $docRef The document variable the fields hang off.
     *
     * @return ?string The `SEARCH` expression, or `null` when the View search is inactive.
     *
     * @throws BindException
     * @throws ValidationException
     */
    public function prepareViewSearch
    (
        array|string|null $search  = [] ,
        ?array            &$binds  = null ,
        string            $docRef  = AQL::DOC
    )
    :?string
    {
        if( !$this->hasViewSearch( $search ) )
        {
            return null ;
        }

        $init = is_array( $search ) ? $search : [] ;
        $lang = $init[ Arango::LANG ] ?? null ;

        if( is_array( $search ) )
        {
            $search = $search[ Arango::SEARCH ] ?? null ;
        }

        // View-level permission gate : a Search::REQUIRES on the AQL::VIEW block
        // gates the whole search. Denied → the SEARCH matches nothing, whatever
        // the per-field declarations. AND with the per-field gate below.
        if( isset( $this->view[ Search::REQUIRES ] )
            && !isAuthorized( [ Search::REQUIRES => $this->view[ Search::REQUIRES ] ] , $init ) )
        {
            return Boolean::FALSE ; // SEARCH false → zero rows (whole search denied)
        }

        $modelAnalyzer = $this->view[ Search::ANALYZER ] ?? AnalyzerType::IDENTITY ;
        $fields        = $this->getViewFieldSpecs() ;
        $globalPhrase  = ( $this->view[ Search::PHRASE ] ?? false ) === true ;
        $globalFuzzy   = (int) ( $this->view[ Search::FUZZY ] ?? 0 ) ;

        // View-level default for how a term's words combine within a field. Absent
        // means Logic::OR (the whole term matched in one shot — the historical
        // grammar); a field may override it (Search::OPERATOR).
        $globalOperator = isset( $this->view[ Search::OPERATOR ] )
                        ? Logic::normalize( (string) $this->view[ Search::OPERATOR ] )
                        : Logic::OR ;

        // The extra word-separator characters for the AND split (Search::SEPARATORS),
        // beyond whitespace. Absent → null → the hyphen default (splitSearchTermWords()).
        $separators = $this->view[ Search::SEPARATORS ] ?? null ;

        // Per-field permission gating : a field joins the SEARCH only when BOTH
        // gates grant it — its own Search::REQUIRES (isAuthorized) AND the
        // Field::REQUIRES of the projections that read the exact (sub-)field
        // (isReadAuthorized, which strips the `[*]` marker and descends, so
        // `contactPoints[*].email` is gated in depth). This ANDs with the
        // View-level gate above. A field with no Field::REQUIRES, or absent from
        // the projection, stays ungated (fail-open, same as filter). Denying every
        // field yields a SEARCH that matches nothing — it must NEVER fall back to
        // searching everything (that would bypass the gate).
        //
        // A field that reads a list shown in part (Field::WHERE) is left out too : the
        // index of the View holds every element, and cannot tell the hidden ones apart.
        $projections = modelProjections( $this ) ;
        $fields      = array_filter
        (
            $fields ,
            static fn( array $spec , $field ) => isAuthorized( $spec , $init )
                                              && isReadAuthorized( (string) $field , $projections , $init )
                                              && !readsRestrictedList( (string) $field , $projections , $init ) ,
            ARRAY_FILTER_USE_BOTH
        ) ;

        if( $fields === [] )
        {
            return Boolean::FALSE ; // SEARCH false → zero rows (denied everything)
        }

        if( $lang !== null )
        {
            // Localized fields join the SEARCH only when their locale matches the
            // active language; locale-agnostic fields always do. Filtering out
            // every field (unknown locale) is ignored so the SEARCH is never empty.
            $localized = array_filter
            (
                $fields ,
                static fn( array $spec ) => !isset( $spec[ Search::LANG ] ) || $spec[ Search::LANG ] === $lang
            ) ;

            if( $localized !== [] )
            {
                $fields = $localized ;
            }
        }

        // Defensive: the field paths are developer-declared and interpolated as
        // `doc.<path>` accessors below, so guard each one against AQL injection.
        // Validate the stripped form (the plain dotted path), which is what is
        // emitted. This runs even when the View already exists (buildViewLink()
        // may never have validated it).
        foreach( array_keys( $fields ) as $field )
        {
            assertAttributeName( stripArrayExpansion( (string) $field ) ) ;
        }

        // A field combines the words of a term with AND (all words must match the
        // same field) or OR (any word — the default). When no field opts into AND
        // the historical OR grammar is emitted byte-for-byte; otherwise the
        // operator-aware builder handles the (possibly mixed) fields.
        $anyAnd = false ;
        foreach( $fields as $spec )
        {
            if( ( $spec[ Search::OPERATOR ] ?? $globalOperator ) === Logic::AND )
            {
                $anyAnd = true ;
                break ;
            }
        }

        $groups = $anyAnd
                ? $this->buildViewSearchGroupsWithOperator( $search , $binds , $docRef , $fields , $modelAnalyzer , $globalPhrase , $globalFuzzy , $globalOperator , $separators )
                : $this->buildViewSearchGroups( $search , $binds , $docRef , $fields , $modelAnalyzer , $globalPhrase , $globalFuzzy ) ;

        $wrapped = [] ;

        foreach( $groups as $name => $expressions )
        {
            $wrapped[] = analyzer( compile( $expressions , Char::SPACE . Logic::OR . Char::SPACE ) , $name ) ;
        }

        if( $anyAnd && ( $this->view[ Search::ACROSS ] ?? false ) === true && count( $fields ) > 1 )
        {
            $wrapped = [ ...$wrapped , ...$this->buildAcrossFieldsMatches( $search , $binds , $docRef , $fields , $modelAnalyzer , $globalFuzzy , $separators , $init[ Arango::SEARCH_WORDS ] ?? null ) ] ;
        }

        if( $wrapped === [] )
        {
            return Boolean::FALSE ; // separators only (`...`, `-`) : asked for, and no document holds it
        }

        return compile( $wrapped , Char::SPACE . Logic::OR . Char::SPACE ) ;
    }

    /**
     * Compares the model's View declaration with the server state and
     * reports the differences, without touching anything.
     *
     * On top of the field/analyzer drift detected by
     * {@see \oihana\arango\db\traits\ViewManagementTrait::viewDiff()}, the
     * model-level report validates the coherence of the declaration itself:
     * a missing {@see Search::NAME}, no searched field, no collection, an
     * analyzer or a collection unknown to the server all resolve to
     * {@see DiffStatus::INVALID} — such a View is never created nor
     * synchronized automatically.
     *
     * @return DiffReport
     * @throws ValidationException
     */
    public function viewDiff() :DiffReport
    {
        $name   = $this->getViewName() ;
        $errors = [] ;

        if( $name === null )
        {
            $errors[] = 'declaration : no View name (Search::NAME)' ;
        }
        if( count( $this->getViewSearchFields() ) === 0 )
        {
            $errors[] = 'declaration : no searched field (Search::FIELDS or searchable)' ;
        }
        if( empty( $this->collection ) )
        {
            $errors[] = 'declaration : no collection' ;
        }

        if( $errors !== [] )
        {
            return new DiffReport( $name ?? Char::EMPTY , DiffStatus::INVALID , $errors ) ;
        }

        $report = $this->arangodb?->viewDiff( $name , $this->getViewLinks() )
               ?? new DiffReport( $name , DiffStatus::UNREACHABLE , [ 'no database available' ] ) ;

        if( $report->status === DiffStatus::UNREACHABLE )
        {
            return $report ;
        }

        $analyzers = [ $this->view[ Search::ANALYZER ] ?? AnalyzerType::IDENTITY ] ;
        foreach( $this->getViewFieldSpecs() as $spec )
        {
            if( isset( $spec[ Search::ANALYZER ] ) )
            {
                // A field may declare a single Analyzer or a list — flatten both.
                $declared = $spec[ Search::ANALYZER ] ;
                foreach( is_array( $declared ) ? $declared : [ $declared ] as $analyzer )
                {
                    $analyzers[] = $analyzer ;
                }
            }

            $analyzers = [ ...$analyzers , ...$this->optionAnalyzers( $spec ) ] ;
        }

        try
        {
            foreach( array_unique( $analyzers ) as $analyzer )
            {
                if( !$this->analyzerExists( $analyzer ) )
                {
                    $errors[] = sprintf( "analyzer '%s' not found on the server" , $analyzer ) ;
                }
            }
            if( !$this->collectionExists( $this->collection ) )
            {
                $errors[] = sprintf( "collection '%s' not found on the server" , $this->collection ) ;
            }
        }
        catch( ArangoException $exception )
        {
            return new DiffReport( $name , DiffStatus::UNREACHABLE , [ $exception->getMessage() ] ) ;
        }

        if( $errors !== [] )
        {
            return new DiffReport( $name , DiffStatus::INVALID , [ ...$errors , ...$report->changes ] ) ;
        }

        return $report ;
    }

    /**
     * Reconciles the model's View with its declaration: creates it when
     * missing, repairs a drift with `updateProperties()` (the View stays
     * available while the inverted index rebuilds in the background), and
     * leaves {@see DiffStatus::IN_SYNC}, {@see DiffStatus::INVALID}
     * or {@see DiffStatus::UNREACHABLE} reports untouched.
     *
     * @return DiffReport The {@see viewDiff()} report, with `$applied` set when the View has been created or updated.
     * @throws ValidationException
     */
    public function viewSync() :DiffReport
    {
        $report = $this->viewDiff() ;

        if( $report->status !== DiffStatus::MISSING && $report->status !== DiffStatus::DRIFTED )
        {
            return $report ;
        }

        return $this->arangodb?->viewSync( $this->getViewName() , $this->getViewLinks() ) ?? $report ;
    }

    /**
     * Builds the {@see Search::ACROSS} branch of each term of several words : every word is required, in any field,
     * unless fewer are enough.
     *
     * ```aql
     * MIN_MATCH(
     *     ANALYZER(doc.name IN TOKENS(@search_0_0,"text_fr") || doc.city IN TOKENS(@search_0_0,"text_fr"),"text_fr") ,
     *     ANALYZER(doc.name IN TOKENS(@search_0_1,"text_fr") || doc.city IN TOKENS(@search_0_1,"text_fr"),"text_fr") ,
     *     2
     * )
     * ```
     *
     * 🚨 Never `(…) && (…)` : the server expands a conjunction of alternatives into every combination, whose number
     * grows exponentially with the words. `MIN_MATCH`, asked for as many matches as there are words, says the same
     * and is not expanded.
     *
     * The words reuse the bind variables of {@see buildViewSearchGroupsWithOperator()}. A term of one word gives
     * nothing : the rule of the fields already finds it.
     *
     * @param string            $search        The raw `?search=` term string (comma-separated).
     * @param ?array            $binds         Bind variables, populated by reference.
     * @param string            $docRef        The document variable the fields hang off.
     * @param array             $fields        The resolved, gated per-field specs.
     * @param string            $modelAnalyzer The View-level Analyzer (a per-field override is respected).
     * @param int               $globalFuzzy   The View-level Levenshtein tolerance default.
     * @param string|array|null $separators    The extra word separators ({@see Search::SEPARATORS}).
     * @param int|null          $least         How many words are enough ({@see Arango::SEARCH_WORDS}) ; `null` for all of them.
     *
     * @return string[] One expression per term of several words.
     *
     * @throws BindException
     */
    protected function buildAcrossFieldsMatches
    (
        string             $search ,
        ?array            &$binds ,
        string             $docRef ,
        array              $fields ,
        string             $modelAnalyzer ,
        int                $globalFuzzy ,
        string|array|null  $separators = null ,
        ?int               $least      = null
    )
    :array
    {
        $matches = [] ;

        foreach( searchTerms( $search ) as $termIndex => $rawTerm )
        {
            $words = $this->splitSearchTermWords( $rawTerm , $separators ) ;

            if( count( $words ) < 2 )
            {
                continue ;
            }

            $perWord = [] ;

            foreach( $words as $wordIndex => $word )
            {
                $term   = $this->bind( $word , $binds , AQL::SEARCH . Char::UNDERLINE . $termIndex . Char::UNDERLINE . $wordIndex ) ;
                $groups = [] ; // analyzer name => list of expressions, in first-seen order

                foreach( $fields as $field => $spec )
                {
                    [ $analyzers , $weight , $fuzzy , , $path ] = $this->resolveFieldSearchSpec( $spec , $field , $modelAnalyzer , false , $globalFuzzy , $docRef ) ;

                    foreach( $analyzers as $name )
                    {
                        $match = $this->wordMatch( $path , $term , $name , $this->wordTolerance( $word , $spec , $fuzzy ) , $this->fuzzyAnalyzer( $spec ) ) ;

                        $groups[ $name ][] = $weight == 1 ? $match : boost( $match , $weight ) ;

                        if( isset( $spec[ Search::EXACT ] ) )
                        {
                            $groups[ $name ][] = $this->exactBonus( $spec , $path , $term , $match , $weight ) ;
                        }
                    }

                    if( isset( $spec[ Search::NGRAM ] ) )
                    {
                        $match = $this->ngramMatch( $spec , $path , $term ) ;

                        $groups[ $spec[ Search::NGRAM ][ Search::ANALYZER ] ][] = $weight == 1 ? $match : boost( $match , $weight ) ;
                    }
                }

                $perWord[] = compile
                (
                    array_map
                    (
                        static fn( array $expressions , string $name ) :string => analyzer( compile( $expressions , Char::SPACE . Logic::OR . Char::SPACE ) , $name ) ,
                        $groups ,
                        array_keys( $groups )
                    ) ,
                    Char::SPACE . Logic::OR . Char::SPACE
                ) ;
            }

            $matches[] = minMatch( $perWord , max( 1 , min( $least ?? count( $perWord ) , count( $perWord ) ) ) ) ;
        }

        return $matches ;
    }

    /**
     * Builds the View link of the model's collection from the `AQL::VIEW`
     * declaration: every searched field (dotted paths become nested fields)
     * is indexed with its resolved Analyzer — the per-field
     * {@see Search::ANALYZER} when declared, otherwise the View-level one.
     *
     * A field may reach a sub-field of an array of objects with the `[*]`
     * expansion marker (e.g. `contactPoints[*].email`). The marker is stripped
     * here ({@see stripArrayExpansion()}) so the link declares the flat nested
     * path (`contactPoints` → `email`): ArangoSearch (Community) descends into
     * the array on its own — no Enterprise `nested` flag is needed for this
     * (non-correlated) search. The matching query strips the marker too — the
     * `SEARCH` grammar rejects array expansion, see {@see prepareViewSearch()}.
     * The stripped path is validated ({@see assertAttributeName()}) to reject a
     * malformed declaration early.
     *
     * A field whose resolved Analyzer equals the link-level default is emitted
     * as an empty node (no `analyzers` key) rather than spelling the default
     * out: the server normalizes a field whose analyzers equal the link default
     * to `{}` (the redundant mention is dropped), so spelling it out would make
     * the declared form differ forever from the stored one and {@see viewDiff()}
     * would report a permanent false drift. The link carries no link-level
     * analyzers, so its default is the server default (`identity`) — computed
     * here rather than hard-coded so the elimination stays correct if a
     * link-level analyzer is introduced later.
     *
     * @return ArangoSearchLink
     * @throws ValidationException
     */
    protected function buildViewLink() :ArangoSearchLink
    {
        $analyzer = $this->view[ Search::ANALYZER ] ?? AnalyzerType::IDENTITY ;

        // The link is built with no link-level analyzers, so the server applies
        // its own default. A field matching this default is stored as `{}`.
        $linkDefault = [ AnalyzerType::IDENTITY ] ;

        $fields = [] ;

        foreach( $this->getViewFieldSpecs() as $path => $spec )
        {
            // A field may declare one Analyzer (string) or several (list). The
            // link stores the list of Analyzers indexing the field — a single
            // one yields a one-element list, byte-for-byte the previous output.
            $declared  = $spec[ Search::ANALYZER ] ?? $analyzer ;
            $analyzers = is_array( $declared ) ? array_values( $declared ) : [ $declared ] ;

            // The Analyzers of the options must be indexed on the field too — merge
            // them into the link's analyzers list (deduplicated).
            $analyzers = array_values( array_unique( [ ...$analyzers , ...$this->optionAnalyzers( $spec ) ] ) ) ;

            $node = $analyzers === $linkDefault ? [] : [ ViewField::ANALYZERS => $analyzers ] ;

            // An array-of-objects sub-field is declared with the `[*]` expansion
            // marker (e.g. `contactPoints[*].email`) — a developer-facing notation
            // (shared with the `?filter=` grammar) that is stripped internally on
            // both surfaces : here for the link, and in prepareViewSearch() for
            // the query. ArangoSearch descends into the array on its own, so the
            // link declares the flat path (`contactPoints.email`), which is also
            // the form compared by viewDiff() : the stored and the declared
            // shapes match, so no permanent false drift is reported.
            $cleanPath = stripArrayExpansion( (string) $path ) ;

            // The path is developer-declared, but a malformed one (a typo, a
            // hyphen, a doubled dot) would silently build a broken link that
            // indexes nothing : turn that into a clear failure at build time.
            assertAttributeName( $cleanPath ) ;

            $segments = explode( Char::DOT , $cleanPath ) ;
            while( count( $segments ) > 1 )
            {
                $segment = array_pop( $segments ) ;
                $node    = [ ViewField::FIELDS => [ $segment => $node ] ] ;
            }

            $fields = array_replace_recursive( $fields , [ $segments[0] => $node ] ) ;
        }

        return new ArangoSearchLink( fields : $fields ) ;
    }

    /**
     * Builds the per-Analyzer expression groups of the View search under the
     * historical `OR` grammar : each comma-separated term is bound whole and
     * matched in one shot per field (`doc.<field> IN TOKENS(@search_N, …)`, whose
     * `IN` semantics already `OR` the term's tokens), plus the optional phrase and
     * fuzzy branches. This is the exact grammar emitted when no field opts into
     * {@see Search::OPERATOR} `AND` — see {@see prepareViewSearch()}.
     *
     * @param string $search The raw `?search=` term string (comma-separated).
     * @param ?array $binds Bind variables, populated by reference.
     * @param string $docRef The document variable the fields hang off.
     * @param array $fields The resolved, gated per-field specs.
     * @param string $modelAnalyzer The View-level Analyzer (a per-field override is respected).
     * @param bool $globalPhrase The View-level phrase-bonus default.
     * @param int $globalFuzzy The View-level Levenshtein tolerance default.
     *
     * @return array<string,string[]> Analyzer name => list of expressions, in first-seen order.
     *
     * @throws BindException
     */
    protected function buildViewSearchGroups
    (
        string  $search ,
        ?array &$binds ,
        string  $docRef ,
        array   $fields ,
        string  $modelAnalyzer ,
        bool    $globalPhrase ,
        int     $globalFuzzy
    )
    :array
    {
        $groups = [] ; // analyzer name => list of expressions, in first-seen order
        $index  = 0 ;

        foreach( searchTerms( $search ) as $word )
        {
            $term = $this->bind( $word , $binds , AQL::SEARCH . Char::UNDERLINE . $index++ ) ;

            foreach( $fields as $field => $spec )
            {
                [ $analyzers , $weight , $fuzzy , $phrase , $path ] = $this->resolveFieldSearchSpec( $spec , $field , $modelAnalyzer , $globalPhrase , $globalFuzzy , $docRef ) ;

                $this->pushWholeTermField( $groups , $spec , $path , $term , $analyzers , $weight , $phrase , $this->wordTolerance( $word , $spec , $fuzzy ) ) ;
            }
        }

        return $groups ;
    }

    /**
     * Builds the per-Analyzer expression groups when at least one field opts into
     * {@see Search::OPERATOR} `AND`. Each comma-separated term is split into words
     * (whitespace) ; a field then combines those words with its resolved operator :
     *
     * - `OR` (default) reproduces the whole-term match
     *   ({@see pushWholeTermField()}), so a mixed View keeps its loose fields loose ;
     * - `AND` requires every word in the same field
     *   (`( doc.<field> IN TOKENS(@w0, …) && doc.<field> IN TOKENS(@w1, …) )`), the
     *   fuzzy branch (when enabled) widening each word
     *   (`( … IN TOKENS(@w, …) || <{@see fuzzyMatch()}> )`), and the phrase
     *   bonus (when enabled) kept on the whole term as a ranking boost `OR`-ed on
     *   top — an adjacency match implies the words, so the matched set is unchanged.
     *
     * The whole-term bind is materialized only when a field needs it (an `OR`
     * field, or an `AND` field carrying the phrase or the exact bonus), never
     * left dangling.
     * Groups are `OR`-ed between fields and between terms by {@see prepareViewSearch()}.
     *
     * @param string $search The raw `?search=` term string (comma-separated).
     * @param ?array $binds Bind variables, populated by reference.
     * @param string $docRef The document variable the fields hang off.
     * @param array $fields The resolved, gated per-field specs.
     * @param string $modelAnalyzer The View-level Analyzer (a per-field override is respected).
     * @param bool $globalPhrase The View-level phrase-bonus default.
     * @param int $globalFuzzy The View-level Levenshtein tolerance default.
     * @param string $globalOperator The View-level operator default ({@see Logic::AND} / {@see Logic::OR}).
     * @param string|array|null $separators The extra AND word separators ({@see Search::SEPARATORS}); null = the hyphen default.
     *
     * @return array<string,string[]> Analyzer name => list of expressions, in first-seen order.
     *
     * @throws BindException
     */
    protected function buildViewSearchGroupsWithOperator
    (
        string             $search ,
        ?array            &$binds ,
        string             $docRef ,
        array              $fields ,
        string             $modelAnalyzer ,
        bool               $globalPhrase ,
        int                $globalFuzzy ,
        string             $globalOperator ,
        string|array|null  $separators = null
    )
    :array
    {
        // The whole-term bind is shared by every OR field and by the phrase and
        // exact bonuses of an AND field. Detect once whether any field references
        // it, so an AND-only View with no bonus never binds (and leaves dangling)
        // a term.
        $needWholeTerm = false ;
        foreach( $fields as $spec )
        {
            $operator = $spec[ Search::OPERATOR ] ?? $globalOperator ;
            $phrase   = array_key_exists( Search::PHRASE , $spec ) ? $spec[ Search::PHRASE ] : $globalPhrase ;

            if( $operator === Logic::OR || $phrase || isset( $spec[ Search::EXACT ] ) )
            {
                $needWholeTerm = true ;
                break ;
            }
        }

        $groups    = [] ; // analyzer name => list of expressions, in first-seen order
        $termIndex = 0 ;

        foreach( searchTerms( $search ) as $rawTerm )
        {
            $words = $this->splitSearchTermWords( $rawTerm , $separators ) ;

            if( $words === [] )
            {
                $termIndex++ ;
                continue ; // a whitespace-only term contributes nothing
            }

            // The whole comma-term (words rejoined by a single space), bound once
            // and only when a field actually references it.
            $wholeTerm = $needWholeTerm
                       ? $this->bind( implode( Char::SPACE , $words ) , $binds , AQL::SEARCH . Char::UNDERLINE . $termIndex )
                       : null ;

            // One bind per word, consumed by every AND field of this term.
            $wordTerms = [] ;
            foreach( $words as $wordIndex => $word )
            {
                $wordTerms[] = $this->bind( $word , $binds , AQL::SEARCH . Char::UNDERLINE . $termIndex . Char::UNDERLINE . $wordIndex ) ;
            }

            foreach( $fields as $field => $spec )
            {
                $operator = $spec[ Search::OPERATOR ] ?? $globalOperator ;

                [ $analyzers , $weight , $fuzzy , $phrase , $path ] = $this->resolveFieldSearchSpec( $spec , $field , $modelAnalyzer , $globalPhrase , $globalFuzzy , $docRef ) ;

                if( $operator === Logic::OR )
                {
                    $this->pushWholeTermField( $groups , $spec , $path , $wholeTerm , $analyzers , $weight , $phrase , $this->wordTolerance( $rawTerm , $spec , $fuzzy ) ) ;
                    continue ;
                }

                // Logic::AND — every word must match this field (per Analyzer).
                foreach( $analyzers as $name )
                {
                    $groups[ $name ] ??= [] ;

                    $perWord = [] ;
                    foreach( $wordTerms as $wordIndex => $wordTerm )
                    {
                        $perWord[] = $this->wordMatch( $path , $wordTerm , $name , $this->wordTolerance( $words[ $wordIndex ] , $spec , $fuzzy ) , $this->fuzzyAnalyzer( $spec ) ) ;
                    }

                    $andExpr = count( $perWord ) > 1
                             ? betweenParentheses( $perWord , true , Char::SPACE . Logic::AND . Char::SPACE , false )
                             : $perWord[ 0 ] ;

                    $groups[ $name ][] = $weight == 1 ? $andExpr : boost( $andExpr , $weight ) ;

                    if( $phrase )
                    {
                        // Whole-term adjacency bonus, OR-ed on top as a ranking boost.
                        $groups[ $name ][] = boost( func( SearchFunction::PHRASE , [ $path , $wholeTerm ] ) , $weight * 2 ) ;
                    }

                    if( isset( $spec[ Search::EXACT ] ) )
                    {
                        $groups[ $name ][] = $this->exactBonus( $spec , $path , $wholeTerm , $andExpr , $weight ) ;
                    }
                }

                // The ngram (autocomplete) branch, AND-ed per word like the tokens.
                if( isset( $spec[ Search::NGRAM ] ) )
                {
                    $ngramName = $spec[ Search::NGRAM ][ Search::ANALYZER ] ;
                    $groups[ $ngramName ] ??= [] ;

                    $perWord = [] ;
                    foreach( $wordTerms as $wordTerm )
                    {
                        $perWord[] = $this->ngramMatch( $spec , $path , $wordTerm ) ;
                    }

                    $andNgram = count( $perWord ) > 1
                              ? betweenParentheses( $perWord , true , Char::SPACE . Logic::AND . Char::SPACE , false )
                              : $perWord[ 0 ] ;

                    $groups[ $ngramName ][] = $weight == 1 ? $andNgram : boost( $andNgram , $weight ) ;
                }
            }

            $termIndex++ ;
        }

        return $groups ;
    }

    /**
     * Builds the test of the classic sweep : the text holds what was typed, whatever the capitals — and the accents, when
     * {@see $searchAccent} is `false`.
     *
     * @param string $text The text to search in, a field or several joined ones.
     * @param string $term The bound pattern, see {@see containedPattern()}.
     *
     * @return string
     */
    protected function contained( string $text , string $term ) :string
    {
        return $this->searchAccent ? like( $text , $term , caseInsensitive: true ) : regexTest( $text , $term , caseInsensitive: true ) ;
    }

    /**
     * Writes the pattern {@see contained()} compares, to be bound : what was typed, searched as it is written.
     *
     * @param string $text A word, or a whole term.
     *
     * @return string
     */
    protected function containedPattern( string $text ) :string
    {
        return $this->searchAccent ? Char::MODULUS . escapeLike( $text ) . Char::MODULUS : accentPattern( $text ) ;
    }

    /**
     * Builds the {@see Search::EXACT} bonus of a field :
     *
     * ```aql
     * (<match> && ANALYZER(BOOST(doc.name IN TOKENS(@w,"words"),12),"words"))
     * ```
     *
     * Without a weight of its own, it counts four times the field : the {@see Search::PHRASE} bonus
     * counts twice, and goes to the documents that only share the stems as well.
     *
     * 🚨 The bonus repeats the match of the field, and does not stand alone : an exact Analyzer that
     * keeps a word the one of the field drops (a stop word) would otherwise bring documents.
     *
     * @param array  $spec   The field spec (must carry a {@see Search::EXACT} entry).
     * @param string $path   The `doc.<field>` accessor.
     * @param string $term   The bound whole term (`@search_N`).
     * @param string $match  The match of the field, without its boost.
     * @param float  $weight The field boost.
     *
     * @return string
     */
    protected function exactBonus( array $spec , string $path , string $term , string $match , float $weight ) :string
    {
        $name  = $spec[ Search::EXACT ][ Search::ANALYZER ] ;
        $exact = $path . Char::SPACE . Comparator::IN . Char::SPACE . tokens( $term , json_encode( $name ) ) ;

        return betweenParentheses
        (
            [
                $match ,
                analyzer( boost( $exact , $spec[ Search::EXACT ][ Search::BOOST ] ?? $weight * 4 ) , $name ) ,
            ] ,
            true ,
            Char::SPACE . Logic::AND . Char::SPACE ,
            false
        ) ;
    }

    /**
     * The Analyzer the mistyped words of a field are compared with ({@see Search::FUZZY_ANALYZER}) : the one of the
     * field, else the one of the View.
     *
     * @param array $spec The resolved field spec.
     *
     * @return ?string `null` when none is declared, or when the field tolerates no typo.
     *
     * @throws ValidationException When its name is empty, or is not a text.
     */
    protected function fuzzyAnalyzer( array $spec ) :?string
    {
        $name = $spec[ Search::FUZZY_ANALYZER ] ?? $this->view[ Search::FUZZY_ANALYZER ] ?? null ;

        if( $name === null )
        {
            return null ;
        }

        if( !is_string( $name ) || $name === Char::EMPTY )
        {
            throw new ValidationException( 'Search::FUZZY_ANALYZER must name an Analyzer' ) ;
        }

        return ( $spec[ Search::FUZZY ] ?? (int) ( $this->view[ Search::FUZZY ] ?? 0 ) ) > 0 ? $name : null ;
    }

    /**
     * Builds the typo-tolerant branch of a word :
     *
     * ```aql
     * (LENGTH(TOKENS(@w,"text_fr")) == 1 && LEVENSHTEIN_MATCH(doc.name,NOT_NULL(FIRST(TOKENS(@w,"text_fr")),""),1))
     * ```
     *
     * The index holds analyzed words, and `LEVENSHTEIN_MATCH` analyzes nothing : compared as it
     * is typed, « Boix » is two edits away from `bois`, its capital being one. The word is
     * therefore analyzed as the field is.
     *
     * ⚠️ With a stemming Analyzer (`text_fr`), an edit in the ending may leave another stem :
     * `atelier` is indexed `ateli`, and `ateleir` stays `ateleir`, three edits away. `$whole`, the
     * {@see Search::FUZZY_ANALYZER}, compares the words instead, in an `ANALYZER(…)` of its own.
     *
     * 🚨 **Only a word that gives one piece.** An acronym cut in letters (`s.a.r.l`) would match
     * every word of one or two letters, and a word that gives nothing (`!!!`) a `null` target,
     * which fails the whole query — hence the `NOT_NULL`, evaluated even when the guard is false.
     *
     * @param string  $path      The `doc.<field>` accessor.
     * @param string  $term      The bound word (`@search_N` or `@search_N_M`).
     * @param string  $analyzer  The Analyzer of the field.
     * @param int     $tolerance The maximum edit distance.
     * @param ?string $whole     The Analyzer the words are compared with instead ; `null` for the one of the field.
     *
     * @return string
     */
    protected function fuzzyMatch( string $path , string $term , string $analyzer , int $tolerance , ?string $whole = null ) :string
    {
        if( $whole !== null && $whole !== $analyzer )
        {
            return analyzer( $this->fuzzyMatch( $path , $term , $whole , $tolerance ) , $whole ) ;
        }

        $tokens = tokens( $term , json_encode( $analyzer ) ) ;
        $target = notNull( first( $tokens ) , json_encode( Char::EMPTY ) ) ;

        return betweenParentheses
        (
            [
                predicate( length( $tokens ) , Comparator::EQUAL , 1 ) ,
                func( SearchFunction::LEVENSHTEIN_MATCH , [ $path , $target , $tolerance ] ) ,
            ] ,
            true ,
            Char::SPACE . Logic::AND . Char::SPACE ,
            false
        ) ;
    }

    /**
     * Normalizes the model's `AQL::SEARCHABLE` list into a per-field
     * specification map `field => [ (Search::REQUIRES => …)? ]`, the single
     * source consumed by {@see prepareSearch()} (the `LIKE` sweep) and by the
     * `searchable` fallback of {@see getViewFieldSpecs()}.
     *
     * Each entry of the list is either:
     * - a plain field name (string) → a public field, no options;
     * - an array carrying the field name under {@see Search::KEY} plus its
     *   options (e.g. {@see Search::REQUIRES}) → keeps the list homogeneous
     *   (no mixed numeric/string keys). The map form `field => [ … ]` is also
     *   tolerated (the field falls back to the entry key).
     *
     * @param ?array $searchable An explicit list overriding the model's `searchable` property.
     *
     * @return array<string, array<string, mixed>>
     */
    protected function getSearchableSpecs( ?array $searchable = null ) :array
    {
        $searchable = $searchable ?? $this->searchable ;

        if( !is_array( $searchable ) )
        {
            return [] ;
        }

        $specs = [] ;

        foreach( $searchable as $key => $value )
        {
            if( is_string( $value ) )
            {
                $specs[ $value ] = [] ;
            }
            elseif( is_array( $value ) )
            {
                $field = (string) ( $value[ Search::KEY ] ?? $key ) ;
                $spec  = [] ;

                if( array_key_exists( Search::REQUIRES , $value ) )
                {
                    $spec[ Search::REQUIRES ] = $value[ Search::REQUIRES ] ;
                }

                $specs[ $field ] = $spec ;
            }
        }

        return $specs ;
    }

    /**
     * Normalizes the searched fields of the `AQL::VIEW` declaration into a
     * per-field specification map `field => [ Search::BOOST => float, … ]` —
     * the single source of truth from which {@see getViewSearchFields()}
     * derives the boost map and {@see prepareViewSearch()} resolves the
     * per-field options.
     *
     * {@see Search::FIELDS} entries accept a numeric boost shorthand or an
     * array carrying {@see Search::BOOST}, {@see Search::FUZZY}, {@see Search::FUZZY_ANALYZER},
     * {@see Search::FUZZY_MIN}, {@see Search::ANALYZER}, {@see Search::EXACT}, {@see Search::LANG},
     * {@see Search::NGRAM}, {@see Search::OPERATOR}, {@see Search::PHRASE} and {@see Search::REQUIRES};
     * when the declaration has no fields, the model's `searchable` list is used with a
     * neutral boost. A per-field option is kept in the spec only when it is
     * explicitly declared — an absent key means "inherit the View-level
     * default", which {@see prepareViewSearch()} resolves so that an explicit
     * value (`0` included) overrides the global tolerance.
     *
     * @return array<string, array<string, mixed>>
     *
     * @throws ValidationException
     */
    protected function getViewFieldSpecs() :array
    {
        $fields = is_array( $this->view ) ? ( $this->view[ Search::FIELDS ] ?? null ) : null ;

        if( !is_array( $fields ) || count( $fields ) === 0 )
        {
            $fields = $this->getSearchableSpecs() ; // field => [ (Search::REQUIRES => …)? ]
        }

        return array_map(

            static function( mixed $options ) : array
            {
                if( is_numeric( $options ) )
                {
                    return [ Search::BOOST => (float) $options ] ;
                }

                if( is_array( $options ) )
                {
                    $spec = [ Search::BOOST => (float) ( $options[ Search::BOOST ] ?? 1 ) ] ;

                    if( array_key_exists( Search::FUZZY , $options ) )
                    {
                        $spec[ Search::FUZZY ] = (int) $options[ Search::FUZZY ] ;
                    }

                    if( array_key_exists( Search::FUZZY_ANALYZER , $options ) )
                    {
                        $spec[ Search::FUZZY_ANALYZER ] = $options[ Search::FUZZY_ANALYZER ] ; // checked by fuzzyAnalyzer()
                    }

                    if( array_key_exists( Search::FUZZY_MIN , $options ) )
                    {
                        $spec[ Search::FUZZY_MIN ] = (int) $options[ Search::FUZZY_MIN ] ;
                    }

                    if( array_key_exists( Search::ANALYZER , $options ) )
                    {
                        // A field may declare a single Analyzer (string) or a
                        // list of Analyzers (indexing the same field through
                        // several recipes, e.g. `text` + `ngram` for whole-word
                        // search plus autocomplete). The list shape is preserved.
                        $analyzer = $options[ Search::ANALYZER ] ;
                        $spec[ Search::ANALYZER ] = is_array( $analyzer )
                            ? array_values( array_map( 'strval' , $analyzer ) )
                            : (string) $analyzer ;
                    }

                    if( array_key_exists( Search::EXACT , $options ) )
                    {
                        // The name of the Analyzer alone (the default weight), or
                        // a map with the Analyzer and an explicit weight.
                        $exact  = $options[ Search::EXACT ] ;
                        $name   = is_array( $exact ) ? ( $exact[ Search::ANALYZER ] ?? null ) : $exact ;
                        $weight = is_array( $exact ) ? ( $exact[ Search::BOOST    ] ?? null ) : null   ;

                        if( !is_string( $name ) || $name === Char::EMPTY )
                        {
                            throw new ValidationException( 'Search::EXACT must name an Analyzer' ) ;
                        }

                        if( $weight !== null && ( !is_numeric( $weight ) || $weight <= 0 ) )
                        {
                            throw new ValidationException( 'The Search::BOOST of Search::EXACT must be a positive number' ) ;
                        }

                        $spec[ Search::EXACT ] = [ Search::ANALYZER => $name , Search::BOOST => $weight === null ? null : (float) $weight ] ;
                    }

                    if( array_key_exists( Search::LANG , $options ) )
                    {
                        $spec[ Search::LANG ] = (string) $options[ Search::LANG ] ;
                    }

                    if( array_key_exists( Search::OPERATOR , $options ) )
                    {
                        // How the words of a term combine within this field:
                        // Logic::AND (all words) or Logic::OR (any word). An
                        // explicit value is normalized to one of the two; an
                        // absent key means "inherit the View-level default"
                        // resolved by prepareViewSearch().
                        $spec[ Search::OPERATOR ] = Logic::normalize( (string) $options[ Search::OPERATOR ] ) ;
                    }

                    if( array_key_exists( Search::PHRASE , $options ) )
                    {
                        $spec[ Search::PHRASE ] = (bool) $options[ Search::PHRASE ] ;
                    }

                    if( array_key_exists( Search::REQUIRES , $options ) )
                    {
                        $spec[ Search::REQUIRES ] = $options[ Search::REQUIRES ] ;
                    }

                    if( array_key_exists( Search::NGRAM , $options ) )
                    {
                        // An `ngram` Analyzer queried via NGRAM_MATCH (a similarity
                        // threshold), distinct from the IN TOKENS analyzers. Two
                        // forms: the analyzer name alone (default threshold), or a
                        // map carrying the analyzer and an explicit threshold.
                        $ngram = $options[ Search::NGRAM ] ;

                        if( is_array( $ngram ) )
                        {
                            $ngramAnalyzer = (string) ( $ngram[ Search::ANALYZER ] ?? Char::EMPTY ) ;
                            $threshold     = array_key_exists( Search::THRESHOLD , $ngram ) ? (float) $ngram[ Search::THRESHOLD ] : null ;
                        }
                        else
                        {
                            $ngramAnalyzer = (string) $ngram ;
                            $threshold     = null ;
                        }

                        if( $threshold !== null && ( $threshold < 0.0 || $threshold > 1.0 ) )
                        {
                            throw new ValidationException( sprintf( 'Search::THRESHOLD must be between 0.0 and 1.0, got %s' , $threshold ) ) ;
                        }

                        $spec[ Search::NGRAM ] = [ Search::ANALYZER => $ngramAnalyzer , Search::THRESHOLD => $threshold ] ;
                    }

                    return $spec ;
                }

                return [ Search::BOOST => 1.0 ] ;

            },
            $fields
        ) ;
    }

    /**
     * Normalizes the searched fields into a `field => boost` map — a
     * boost-only façade over {@see getViewFieldSpecs()}, used by
     * {@see buildViewLink()} and {@see viewDiff()} which only care about the
     * field paths and their weights.
     *
     * @return array<string, float>
     *
     * @throws ValidationException
     */
    protected function getViewSearchFields() :array
    {
        return array_map
        (
            static fn( array $spec ) : float => $spec[ Search::BOOST ] ,
            $this->getViewFieldSpecs()
        ) ;
    }

    /**
     * Indicates whether a search asks nothing : an empty text, or spaces and commas only — the empty box of a form.
     *
     * A text made of separators ({@see Search::SEPARATORS}), such as `-` or `...`, does ask for something : it finds
     * nothing, and never the whole list. A text that is not valid UTF-8 is not blank either.
     *
     * @param string $search The text of the search.
     *
     * @return bool
     */
    protected function isBlankSearch( string $search ) :bool
    {
        return preg_match( '/[^\s,]/u' , $search ) === 0 ;
    }

    /**
     * Builds the `NGRAM_MATCH(doc.<field>, @term [, threshold], "<analyzer>")`
     * core of a {@see Search::NGRAM} branch (without the surrounding boost). The
     * threshold is inlined only when the field declares one, else the server
     * default applies. Shared by the whole-term and the per-word emissions.
     *
     * @param array $spec The field spec (must carry a {@see Search::NGRAM} entry).
     * @param string $path The `doc.<field>` accessor.
     * @param string $term The bound term (`@search_N` or `@search_N_M`).
     *
     * @return string The `NGRAM_MATCH(…)` expression.
     */
    protected function ngramMatch( array $spec , string $path , string $term ) :string
    {
        $ngramName = $spec[ Search::NGRAM ][ Search::ANALYZER ] ;
        $threshold = $spec[ Search::NGRAM ][ Search::THRESHOLD ] ;

        $args = [ $path , $term ] ;
        if( $threshold !== null )
        {
            $args[] = $threshold ;
        }
        $args[] = json_encode( $ngramName ) ;

        return func( SearchFunction::NGRAM_MATCH , $args ) ;
    }

    /**
     * The Analyzers a field is indexed with besides its own : those of {@see Search::NGRAM}, {@see Search::EXACT} and
     * {@see Search::FUZZY_ANALYZER}.
     *
     * @param array $spec The resolved field spec.
     *
     * @return string[]
     *
     * @throws ValidationException
     */
    protected function optionAnalyzers( array $spec ) :array
    {
        return array_values( array_filter
        (
            [
                $spec[ Search::NGRAM ][ Search::ANALYZER ] ?? null ,
                $spec[ Search::EXACT ][ Search::ANALYZER ] ?? null ,
                $this->fuzzyAnalyzer( $spec ) ,
            ] ,
            is_string( ... )
        )) ;
    }

    /**
     * Pushes the whole-term match of one field onto the Analyzer groups — the
     * base `doc.<field> IN TOKENS(@term, …)` (boosted when the field weight is not
     * `1`), the optional exact-phrase bonus, the optional fuzzy branch and the
     * optional {@see Search::EXACT} bonus, plus the {@see Search::NGRAM} branch
     * when declared. This is the `OR`-grammar
     * emission, shared by {@see buildViewSearchGroups()} (every field) and by the
     * `OR` fields of {@see buildViewSearchGroupsWithOperator()}.
     *
     * @param array  &$groups    Analyzer name => list of expressions, mutated by reference.
     * @param array  $spec       The resolved field spec.
     * @param string $path       The `doc.<field>` accessor.
     * @param string $term       The bound whole term (`@search_N`).
     * @param array  $analyzers  The Analyzers indexing the field (`IN TOKENS` side).
     * @param float  $weight     The field boost.
     * @param bool   $phrase     Whether to add the exact-phrase bonus.
     * @param int    $fuzzy      The Levenshtein tolerance (`0` disables the branch).
     *
     * @return void
     */
    protected function pushWholeTermField( array &$groups , array $spec , string $path , string $term , array $analyzers , float $weight , bool $phrase , int $fuzzy ) :void
    {
        foreach( $analyzers as $name )
        {
            $groups[ $name ] ??= [] ;

            $match = $path . Char::SPACE . Comparator::IN . Char::SPACE . tokens( $term , json_encode( $name ) ) ;

            $groups[ $name ][] = $weight == 1 ? $match : boost( $match , $weight ) ;

            if( $phrase )
            {
                $groups[ $name ][] = boost( func( SearchFunction::PHRASE , [ $path , $term ] ) , $weight * 2 ) ;
            }

            if( $fuzzy > 0 )
            {
                $groups[ $name ][] = $this->fuzzyMatch( $path , $term , $name , $fuzzy , $this->fuzzyAnalyzer( $spec ) ) ;
            }

            if( isset( $spec[ Search::EXACT ] ) )
            {
                $groups[ $name ][] = $this->exactBonus( $spec , $path , $term , $match , $weight ) ;
            }
        }

        if( isset( $spec[ Search::NGRAM ] ) )
        {
            $ngramName = $spec[ Search::NGRAM ][ Search::ANALYZER ] ;

            $groups[ $ngramName ] ??= [] ;

            $ngramMatch = $this->ngramMatch( $spec , $path , $term ) ;

            $groups[ $ngramName ][] = $weight == 1 ? $ngramMatch : boost( $ngramMatch , $weight ) ;
        }
    }

    /**
     * Resolves the per-field search facets shared by both group builders : the
     * Analyzers indexing the field (a per-field {@see Search::ANALYZER} overrides
     * the View-level one, a single Analyzer normalized to a one-element list), the
     * boost, the fuzzy tolerance and phrase bonus (a per-field value overrides the
     * View-level default), and the `doc.<field>` accessor (with the `[*]` array
     * marker stripped — the flat path already matches any element of the indexed
     * array, and the `SEARCH` grammar rejects the expansion form).
     *
     * @param array      $spec          The resolved field spec.
     * @param int|string $field         The field key (the dotted path, `[*]` allowed).
     * @param string     $modelAnalyzer The View-level Analyzer.
     * @param bool       $globalPhrase  The View-level phrase-bonus default.
     * @param int        $globalFuzzy   The View-level Levenshtein tolerance default.
     * @param string     $docRef        The document variable the field hangs off.
     *
     * @return array{0:string[],1:float,2:int,3:bool,4:string} `[ analyzers, weight, fuzzy, phrase, path ]`.
     */
    protected function resolveFieldSearchSpec( array $spec , int|string $field , string $modelAnalyzer , bool $globalPhrase , int $globalFuzzy , string $docRef ) :array
    {
        // A field may be queried through one Analyzer or several (e.g. `text` +
        // `ngram` for whole-word search plus autocomplete).
        $declared  = $spec[ Search::ANALYZER ] ?? $modelAnalyzer ;
        $analyzers = is_array( $declared ) ? array_values( $declared ) : [ $declared ] ;

        return
        [
            $analyzers ,
            $spec[ Search::BOOST ] ,
            array_key_exists( Search::FUZZY  , $spec ) ? $spec[ Search::FUZZY  ] : $globalFuzzy ,
            array_key_exists( Search::PHRASE , $spec ) ? $spec[ Search::PHRASE ] : $globalPhrase ,
            key( stripArrayExpansion( (string) $field ) , $docRef ) ,
        ] ;
    }

    /**
     * Splits an `AND`-operator search term into its words, on whitespace plus the
     * given extra separator characters ({@see Search::SEPARATORS}). Whitespace
     * always splits; `$separators` adds literal characters (a string, or a list
     * of characters joined to one), `null` falls back to the hyphen default, and
     * an empty value splits on whitespace only. The extra characters are
     * regex-escaped, so any punctuation is safe. Empty words are dropped.
     *
     * @param string             $term       The raw comma-term (may hold several words).
     * @param string|array|null  $separators The extra separator characters (string / list / null=default hyphen).
     *
     * @return string[] The non-empty words, in order.
     */
    protected function splitSearchTermWords( string $term , string|array|null $separators = null ) :array
    {
        if( is_array( $separators ) )
        {
            $separators = implode( Char::EMPTY , $separators ) ;
        }

        $separators ??= Char::HYPHEN ; // default : split compound words like "Jean-Marc"

        $extra   = $separators === Char::EMPTY ? Char::EMPTY : preg_quote( $separators , '/' ) ;
        $pattern = '/[\s' . $extra . ']+/u' ;

        return preg_split( $pattern , trim( $term ) , -1 , PREG_SPLIT_NO_EMPTY ) ;
    }

    /**
     * Builds the match of one word in one field, under one Analyzer, widened with {@see fuzzyMatch()} when the word
     * is granted a tolerance ({@see wordTolerance()}).
     *
     * @param string  $path      The `doc.<field>` accessor.
     * @param string  $term      The bound word (`@search_N_M`).
     * @param string  $analyzer  The Analyzer of the field.
     * @param int     $tolerance The maximum edit distance (`0` : the word as it is).
     * @param ?string $whole     The Analyzer a mistyped word is compared with instead, see {@see fuzzyMatch()}.
     *
     * @return string
     */
    protected function wordMatch( string $path , string $term , string $analyzer , int $tolerance , ?string $whole = null ) :string
    {
        $match = $path . Char::SPACE . Comparator::IN . Char::SPACE . tokens( $term , json_encode( $analyzer ) ) ;

        if( $tolerance <= 0 )
        {
            return $match ;
        }

        return betweenParentheses( [ $match , $this->fuzzyMatch( $path , $term , $analyzer , $tolerance , $whole ) ] , true , Char::SPACE . Logic::OR . Char::SPACE , false ) ;
    }

    /**
     * The edit distance a word is granted in a field : the tolerance of the field, or `0` when
     * {@see Search::FUZZY_MIN} is declared and the word has fewer letters, or a digit.
     *
     * @param string $word  The word, as it was typed.
     * @param array  $spec  The resolved field spec.
     * @param int    $fuzzy The tolerance of the field ({@see Search::FUZZY}).
     *
     * @return int
     */
    protected function wordTolerance( string $word , array $spec , int $fuzzy ) :int
    {
        $minimum = $spec[ Search::FUZZY_MIN ] ?? (int) ( $this->view[ Search::FUZZY_MIN ] ?? 0 ) ;

        if( $fuzzy <= 0 || $minimum <= 0 )
        {
            return $fuzzy ;
        }

        $letters = (int) preg_match_all( '/\p{L}/u' , $word ) ;

        return $letters < $minimum || preg_match( '/\p{N}/u' , $word ) === 1 ? 0 : $fuzzy ;
    }
}
