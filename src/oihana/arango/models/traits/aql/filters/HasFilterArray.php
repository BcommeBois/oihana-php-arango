<?php

namespace oihana\arango\models\traits\aql\filters;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\ArrayComparator;
use oihana\arango\db\enums\Comparator;
use oihana\arango\db\enums\functions\CheckFunction;
use oihana\arango\db\enums\Clause;
use oihana\arango\db\enums\Operator;
use oihana\arango\exceptions\RequestValidationException;
use oihana\enums\Char;
use oihana\arango\models\enums\filters\FilterArrayComparator;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\arango\models\enums\filters\FilterQuantifier;
use oihana\exceptions\BindException;

use oihana\exceptions\UnsupportedOperationException;
use oihana\exceptions\ValidationException;
use function oihana\arango\db\binds\aqlBind;
use function oihana\arango\db\functions\arrays\arrayContains;
use function oihana\arango\db\functions\arrays\arrayFilter;
use function oihana\arango\db\functions\arrays\flatten;
use function oihana\arango\db\functions\arrays\length;
use function oihana\arango\db\helpers\assertAttributeName;
use function oihana\arango\db\helpers\buildCombinedInlineFilter;
use function oihana\arango\db\helpers\buildInlineFilterCondition;
use function oihana\arango\db\helpers\requestAlt;
use function oihana\arango\db\helpers\resolveAltSides;
use function oihana\arango\db\helpers\resolveQuantifier;
use function oihana\arango\db\operators\ternary;
use function oihana\arango\models\helpers\buildComparison;
use function oihana\arango\models\helpers\distinctLookupValues;
use function oihana\arango\models\helpers\listLookup;
use function oihana\core\date\formatDates;
use function oihana\core\strings\betweenBrackets;
use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\func;
use function oihana\core\strings\key;
use function oihana\core\strings\predicate;

/**
 * This trait defines the array filter helpers.
 *
 * ### Config
 * Defines the 'filters' property in the model (Documents) definition.
 * ```
 * Models::PLACES => fn( ContainerInterface $container ) => new Documents
 * (
 *     $container ,
 *     Collections::PLACES ,
 *     [
 *         ...
 *         AQL::FILTERS =>
 *         [
 *              Prop::EVENTS => FilterType::ARRAY ,
 *              ...
 *         ]
 *         ...
 * ```
 * @example
 * ```
 * ?filter={ "key":"events" , "at"=>"0" , "op":"eq" , "val":100 }
 * ?filter={ "key":"events" , "op":"ge" , "alt"=>"count" , "val":100  }
 * ```
 *
 * **Comparators**
 *
 * *ALL operator*
 * ```
 * ?filter={ "key":"values" , "op":"all.eq" , "val":4 } -> FILTER doc.values ALL == 4
 * ?filter={ "key":"values" , "op":"all.ne" , "val":4 } -> FILTER doc.values ALL != 4
 * ?filter={ "key":"values" , "op":"all.gt" , "val":4 } -> FILTER doc.values ALL >  4
 * ?filter={ "key":"values" , "op":"all.ge" , "val":4 } -> FILTER doc.values ALL >= 4
 * ?filter={ "key":"values" , "op":"all.lt" , "val":4 } -> FILTER doc.values[? ALL FILTER (CURRENT > null && CURRENT < 4)]
 * ?filter={ "key":"values" , "op":"all.le" , "val":4 } -> FILTER doc.values[? ALL FILTER (CURRENT > null && CURRENT <= 4)]
 * ?filter={ "key":"values" , "op":"all.in" , "val":[2,3,4] } -> FILTER doc.values ALL IN [2,3,4]
 * ?filter={ "key":"values" , "op":"all.nin" , "val":[2,3,4] } -> FILTER doc.values ALL NOT IN [2,3,4]
 * ```
 *
 * *ANY operator*
 * ```
 * ?filter={ "key":"values" , "op":"any.eq" , "val":4 } -> FILTER 4 IN doc.values
 * ?filter={ "key":"values" , "op":"any.ne" , "val":4 } -> FILTER doc.values ANY != 4
 * ?filter={ "key":"values" , "op":"any.gt" , "val":4 } -> FILTER doc.values ANY >  4
 * ?filter={ "key":"values" , "op":"any.ge" , "val":4 } -> FILTER doc.values ANY >= 4
 * ?filter={ "key":"values" , "op":"any.lt" , "val":4 } -> FILTER doc.values[? ANY FILTER (CURRENT > null && CURRENT < 4)]
 * ?filter={ "key":"values" , "op":"any.le" , "val":4 } -> FILTER doc.values[? ANY FILTER (CURRENT > null && CURRENT <= 4)]
 * ?filter={ "key":"values" , "op":"any.in" , "val":[2,3,4] } -> FILTER (2 IN doc.values || 3 IN doc.values || 4 IN doc.values)
 * ?filter={ "key":"values" , "op":"any.nin" , "val":[2,3,4] } -> FILTER doc.values ANY NOT IN [2,3,4]
 * ```
 *
 * *NONE operator*
 * ```
 * ?filter={ "key":"values" , "op":"none.eq" , "val":4 } -> FILTER doc.values NONE == 4
 * ?filter={ "key":"values" , "op":"none.ne" , "val":4 } -> FILTER doc.values NONE != 4
 * ?filter={ "key":"values" , "op":"none.gt" , "val":4 } -> FILTER doc.values NONE >  4
 * ?filter={ "key":"values" , "op":"none.ge" , "val":4 } -> FILTER doc.values NONE >= 4
 * ?filter={ "key":"values" , "op":"none.lt" , "val":4 } -> FILTER doc.values[? NONE FILTER (CURRENT > null && CURRENT < 4)]
 * ?filter={ "key":"values" , "op":"none.le" , "val":4 } -> FILTER doc.values[? NONE FILTER (CURRENT > null && CURRENT <= 4)]
 * ?filter={ "key":"values" , "op":"none.in" , "val":[2,3,4] } -> FILTER doc.values NONE IN [2,3,4]
 * ?filter={ "key":"values" , "op":"none.nin" , "val":[2,3,4] } -> FILTER doc.values NONE NOT IN [2,3,4]
 * ```
 *
 * **Functions**
 * ```
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"avg"    } -> FILTER AVERAGE(doc.values) >= 10
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"count"  } -> FILTER LENGTH(doc.values) >= 10
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"first"  } -> FILTER FIRST(doc.values) >= 10
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"last"   } -> FILTER LAST(doc.values) >= 10
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"max"    } -> FILTER MAX(doc.values) >= 10
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"median" } -> FILTER MEDIAN(doc.values) >= 10
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"min"    } -> FILTER MIN(doc.values) >= 10
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"sum"    } -> FILTER SUM(doc.values) >= 10
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"nth" , "pos":2 } -> FILTER NTH(doc.values,2) >= 10
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"percentile" , "pos":20 , "method":"interpolation" } -> FILTER PERCENTILE(doc.values,20,"interpolation") >= 10
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"product" } -> FILTER PRODUCT(doc.values) >= 10
 * ```
 */
trait HasFilterArray
{
    /**
     * The operators that give each element of a simple list a maximum.
     */
    private const array ELEMENT_MAXIMUMS =
    [
        FilterArrayComparator::ALL_LE ,
        FilterArrayComparator::ALL_LT ,
        FilterArrayComparator::ANY_LE ,
        FilterArrayComparator::ANY_LT ,
        FilterArrayComparator::NONE_LE ,
        FilterArrayComparator::NONE_LT ,
    ] ;

    /**
     * Prepares the filter clause with a string attribute.
     *
     * @param array $init
     * @param array|null $binds
     * @param string $docRef
     * @param string|null $stored The key as the document stores it, when the key of the filter reads only a part of the list ({@see visibleKey()}).
     *
     * @return string
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function prepareFilterArray
    (
         array $init   = [] ,
        ?array &$binds = null ,
        string $docRef = AQL::DOC ,
       ?string $stored = null
    )
    :string
    {
        $init     = formatDates( $init ) ;
        $operator = $init[ FilterParam::OP    ] ?? FilterComparator::EQ ;
        $value    = $init[ FilterParam::VAL   ] ?? null ;
        $match    = $init[ FilterParam::MATCH ] ?? null ;
        $alt      = requestAlt( $init[ FilterParam::ALT   ] ?? null ) ; // request slot: presumed from the wire
        $quant    = $init[ FilterParam::QUANT ] ?? null ;

        // Legacy AT LEAST (n) — notation ["atLeast.ge", 2] → doc.x AT LEAST (2) >= @v.
        // Kept as a BC alias of the unified `quant` key on scalar arrays.
        if ( is_array( $operator ) && is_string( $operator[ 0 ] ?? null ) && str_starts_with( $operator[ 0 ] , FilterArrayComparator::AT_LEAST . '.' ) )
        {
            return $this->prepareFilterAtLeast( $init , $binds , $docRef ) ;
        }

        // Detect array expansion on the RAW key: an `alt` here is applied inside
        // the inline condition (CURRENT.<field>), not around the whole expansion —
        // wrapping the key first would break the `[*]` parsing below.
        $key = key( $init[ FilterParam::KEY ] ?? null , $docRef ) ;

        // Check if this is an array expansion filter (contains [*])
        if ( str_contains( $key , Operator::ARRAY_EXPANSION ) )
        {
            // Extract base array from key
            if ( preg_match( '/^(.+)\[\*]$/' , $key , $matches ) )
            {
                $baseKey = $matches[1] ;

                // Handle combined match conditions
                if ( $match !== null )
                {
                    // Extract clean base key (remove docRef prefix)
                    // "doc.additionalProperty" → "additionalProperty"
                    // "v1.contactPoint" → "contactPoint"
                    $cleanBaseKey = preg_replace('/^[a-z0-9_]+\./', '', $baseKey);

                    $filterConfig  = $this->filters[ $cleanBaseKey ] ?? null;
                    $allowedFields = [];

                    if ( is_array( $filterConfig ) && isset( $filterConfig[ AQL::FILTERS ] ) )
                    {
                        $allowedFields = $filterConfig[ AQL::FILTERS ] ;
                    }

                    return $this->buildMatchCondition( $match , $binds , $baseKey , $allowedFields , $alt , $quant , $cleanBaseKey . Operator::ARRAY_EXPANSION ) ;
                }
            }

            // Extract the field from the key. The sub-field part now accepts a DOTTED
            // path so a nested object leaf (`offers[*].seller.id`, where `seller` is
            // an object) builds the correct inline `CURRENT.seller.id` — instead of
            // falling through to `doc.offers[*].seller.id == @v`, an array projection
            // compared to a scalar that never matches (a silent `0`). The base stays
            // greedy, so a multi-level array (`employee[*].contactPoint[*].verified`)
            // keeps its existing existential `LENGTH(…[* FILTER CURRENT.<leaf>])` form
            // (the greedy base absorbs the inner `[*]`, the field is the final leaf).
            // `assertAttributeName()` (in the inline builder) still guards the dotted
            // name against injection.
            if ( preg_match( '/^(.+)\[\*]\.([\w.]+)$/' , $key , $matches ) )
            {
                $baseKey = $matches[1] ; // "doc.contactPoint" or "doc.offers"
                $field   = $matches[2] ; // "email" or "seller.id"

                // 🚨 An equality on an element is written `@v IN doc.offers[*].seller.id`,
                // because it is the one spelling ArangoDB looks up in an index declared
                // on `offers[*].seller.id`. The existential spelling below says the same
                // thing and leaves the index to its leading columns : every document they
                // name is read, and the list is tested in each — a limit bounds nothing,
                // since the total of the page counts every match.
                $values = $this->isElementLookup( $baseKey , $alt , $quant ) ? $this->lookupValues( $operator , $value ) : null ;

                if ( $values !== null )
                {
                    // The sub-field is written into the path : the guard the inline
                    // builder applies to it is applied here too.
                    assertAttributeName( $field , fromRequest: true ) ;

                    return $this->elementLookup( $baseKey . Operator::ARRAY_EXPANSION . Char::DOT . $field , $values , $binds , $stored ) ;
                }

                // Determine the inline filter condition
                $inlineCondition = buildInlineFilterCondition
                (
                    field    : $field    ,
                    operator : $operator ,
                    value    : $value    ,
                    binds  : $binds ,
                    alt    : $alt   ,
                ) ;

                // `quant` present → question-mark operator (ANY/ALL/NONE/AT LEAST n).
                if ( $quant !== null )
                {
                    return arrayContains( $baseKey , $inlineCondition , resolveQuantifier( $quant ) ) ;
                }

                return $this->elementsExist( $baseKey , $inlineCondition ) ;
            }
        }

        // « Does the list hold this value ? » is written as the lookup of the value, for the
        // reason given above : the array comparison operators read no index.
        $values = $this->isElementLookup( $key , $alt , $quant ) ? $this->lookupValues( $this->elementComparator( $operator , $quant ) , $value ) : null ;

        if ( $values !== null )
        {
            return $this->elementLookup( $this->prepareFilterArrayKey( $init , $docRef , $binds ) , $values , $binds , $stored ) ;
        }

        // Scalar array with the unified `quant` key → array comparison operator
        // (`doc.scores ALL >= @v`, BC alias of op:"all.ge" / op:["atLeast.ge", n]).
        if ( $quant !== null )
        {
            return $this->prepareFilterQuantified( $init , $binds , $docRef ) ;
        }

        // `any.le` asks about each element, and a missing one is not under a maximum : the infix `ANY <=` has no place to
        // say it. The question-mark operator answers the same documents, and has one.
        if ( in_array( $operator , self::ELEMENT_MAXIMUMS , true ) )
        {
            [ $quantifier , $comparator ] = explode( Char::DOT , $operator ) ;

            return $this->prepareFilterQuantified
            (
                [ ...$init , FilterParam::OP => $comparator , FilterParam::QUANT => $quantifier ] ,
                $binds ,
                $docRef
            ) ;
        }

        return buildComparison
        (
            $this->prepareFilterArrayKey( $init , $docRef , $binds ) ,
            $this->prepareFilterArrayComparator( $init ) ,
            $this->prepareFilterValue( $init , $binds ) ,
        ) ;
    }

    /**
     * Prepares the filter clause with a specific operator.
     * @param array $init
     * @return string
     * @throws RequestValidationException
     */
    protected function prepareFilterArrayComparator( array $init = [] ):string
    {
        $op = $init[ FilterParam::OP ] ?? null ;

        // A non-string operator reached `__ALIAS__[ $op ]` and raised a TypeError — a PHP
        // fatal nobody declares or catches, for what is only a malformed request. The
        // shapes that mean something (`[ 'atLeast.ge' , 3 ]`) are routed upstream; anything
        // else falls through to the plain comparator, which refuses it by name.
        $alias = is_string( $op ) ? FilterArrayComparator::getAlias( $op ) : null ;

        return $alias ?? $this->prepareFilterComparator( $init ) ;
    }

    /**
     * Prepares the filter clause of a string attribute with a specific key and document.
     *
     * @param string|array|null $init
     * @param string $docRef
     * @param array|null $binds
     *
     * @return string
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function prepareFilterArrayKey
    (
        string|array|null $init   = [] ,
        string            $docRef = AQL::DOC ,
        ?array            &$binds = null
    )
    :string
    {
        $keyStr = key( $init[ FilterParam::KEY ] ?? null , $docRef ) ;

        $at = $init[ FilterParam::AT ] ?? null ;

        if ( is_int( $at ) )
        {
            $keyStr .= betweenBrackets( (string) $at ) ;
        }
        else
        {
            // A key declared as a list is read as a list.
            //
            // `LENGTH()` and `COUNT()` are the only two catalogue functions defined on
            // strings as well as arrays, so they are the only two that *answer* when a
            // document stores something that is not a list under a list-declared key —
            // every other one already says `null`. They answer with the character
            // count: `"backend"` reports 7 tags, and `alt:"count"` with `== 0` — "which
            // records have no tags" — leaves out exactly the malformed records the
            // question is looking for.
            //
            // Handing the chain the list-or-nothing form settles it without a list of
            // function names to keep in step: a non-array becomes the empty list, so the
            // count is 0. And it changes nothing anywhere else, because a real array
            // passes through untouched — measured, function by function.
            //
            // ⚠ The obvious spelling, `doc.tags[*]`, does NOT work, and the reason is
            // worth keeping: a bracket expression after `[*]` binds to every ELEMENT
            // rather than to the list. `pluck` compiles to an inline projection, so
            // `AVERAGE(doc.items[*][* RETURN CURRENT.price])` reads "the price of each
            // field of each item" and answers `null` where the plain form answers 100.
            // The ternary carries no bracket, so anything may be wrapped around it.
            //
            // ⚠ Two frontiers, both measured rather than assumed:
            //
            // - **the `at` index stays out** (the branch above). It carries a bracket of
            //   its own and would meet the same fate, and it needs no help anyway —
            //   `doc.tags[0]` already answers `null` on a string.
            // - **the comparison stays out**. Only the key the chain wraps is guarded.
            //   Widening it would turn `doc.tags == []` from "the stored list is empty"
            //   into "there is no list here either", and carry `ALL` and `AT LEAST` with
            //   it — another change entirely, and not this one.
            [ $keyChain ] = resolveAltSides( requestAlt( $init[ FilterParam::ALT ] ?? null ) ) ;

            if ( $keyChain !== null )
            {
                $keyStr = betweenParentheses( ternary
                (
                    func( CheckFunction::IS_ARRAY , [ $keyStr ] ) ,
                    $keyStr ,
                    Char::LEFT_BRACKET . Char::RIGHT_BRACKET
                ) ) ;
            }
        }

        return $this->alterFilterKey( $keyStr , $init , $binds ) ;
    }

    /**
     * Builds an `AT LEAST (n)` array quantifier filter: at least `n` elements of
     * the array satisfy the comparison.
     *
     * The operator is the array form `["atLeast.<cmp>", n]` (element 0 is the
     * `atLeast.<cmp>` code, element 1 the threshold, defaulting to 1). The `<cmp>`
     * suffix reuses {@see FilterComparator} (`eq`, `ne`, `gt`, `ge`, `lt`, `le`,
     * `in`, `nin`). The threshold is cast to an int and inlined (injection-safe);
     * the value is bound. The compared key stays alt-aware.
     *
     * ```aql
     * doc.scores AT LEAST (2) >= @value
     * ```
     *
     * @param array $init The filter init (`op` = `["atLeast.<cmp>", n]`).
     * @param array|null $binds The bind variables, populated by reference.
     * @param string $docRef The document reference.
     *
     * @return string
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function prepareFilterAtLeast( array $init , ?array &$binds = null , string $docRef = AQL::DOC ) :string
    {
        $op    = $init[ FilterParam::OP ] ;
        $count = (int) ( $op[ 1 ] ?? 1 ) ;
        $code  = substr( (string) $op[ 0 ] , strlen( FilterArrayComparator::AT_LEAST ) + 1 ) ; // "ge"

        // Same guard as the plain comparator: `at_least.zzz` used to become `at_least (n) ==`.
        $comparator = $this->resolveFilterComparator( $code ) ;

        return $this->quantifiedArrayCondition( $init , $binds , $docRef , resolveQuantifier( $count ) , $comparator ) ;
    }

    /**
     * Builds a quantified comparison on a scalar array via the `quant` key: how
     * many elements satisfy the comparison.
     *
     * The comparator stays in `op` (a plain {@see FilterComparator} code such as
     * `ge`); the element-axis quantifier comes from `quant` and is resolved by
     * {@see resolveQuantifier} into `ANY` / `ALL` /
     * `NONE` / `AT LEAST (n)`. This is the unified, recommended form; the legacy
     * `op:"all.ge"` and `op:["atLeast.ge", n]` notations remain valid aliases.
     *
     * ```aql
     * doc.scores ALL >= @value
     * doc.scores AT LEAST (2) >= @value
     * ```
     *
     * @param array $init The filter init (`op` = comparator code, `quant` = quantifier).
     * @param array|null $binds The bind variables, populated by reference.
     * @param string $docRef The document reference.
     *
     * @return string
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function prepareFilterQuantified( array $init , ?array &$binds = null , string $docRef = AQL::DOC ) :string
    {
        $quantifier = resolveQuantifier( $init[ FilterParam::QUANT ] ) ;
        $comparator = $this->prepareFilterComparator( $init ) ;

        return $this->quantifiedArrayCondition( $init , $binds , $docRef , $quantifier , $comparator ) ;
    }

    /**
     * Builds a `match` condition over an array of objects — a multi-field test on the
     * ELEMENTS, not a question about how many there are.
     *
     * 🔑 **Shared by both depths on purpose.** The flat lookup reaches it for a key
     * written at the root (`attachments[*]`), the hierarchical walk for one written
     * behind an object (`resolution.steps[*]`). They used to build it separately, and
     * only one of them built it at all: the walk answered a bare cardinality instead,
     * silently replacing the caller's question with another one. One builder is the
     * point of this method — the two callers now differ only in what they hand it.
     *
     * @param array      $match         The match payload (sub-field => value, …).
     * @param array|null &$binds        The bind variables, populated by reference.
     * @param string     $baseKey       The fully qualified AQL key of the array
     *                                  (`doc.attachments`, `doc.resolution.steps`).
     * @param string     $at            The list as the request spelled it (`attachments[*]`), named by the refusal of an undeclared sub-field.
     * @param array      $allowedFields The declared sub-fields. **Empty means no
     *                                  validation**, so a caller that cannot resolve
     *                                  them must say so rather than pass `[]`.
     * @param mixed      $alt           The resolved `alt` chain, applied inside the
     *                                  inline condition.
     * @param mixed      $quant         The element-axis quantifier, or null for the
     *                                  existential form.
     * @param string|null $stored       The key of the array as the document stores it, when
     *                                  `$baseKey` reads only a part of it.
     *
     * @return string
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function buildMatchCondition
    (
        array   $match         ,
        ?array  &$binds        ,
        string  $baseKey       ,
        array   $allowedFields ,
        mixed   $alt           ,
        mixed   $quant         ,
        string  $at     = Char::EMPTY ,
        ?string $stored = null
    )
    :string
    {
        $match = formatDates( $match ) ;

        // 🚨 A `match` on one sub-field asks the question of `attachments[*].label == @v`,
        // and is written as its lookup for the same reason : the index on the element
        // serves no other spelling.
        $single = $this->isElementLookup( $baseKey , $alt , $quant ) ? $this->singleMatch( $match ) : null ;

        if ( $single !== null )
        {
            // The guards of the `match` play first — an undeclared sub-field, a value that
            // is not a scalar, a name that is not one — on a copy of the binds : the
            // condition they build is not the one written, and a variable bound and never
            // used is refused by the server.
            $guarded = $binds ?? [] ;
            buildCombinedInlineFilter( $match , $guarded , $allowedFields , $alt , $at ) ;

            $field = Operator::ARRAY_EXPANSION . Char::DOT . $single[ 0 ] ;

            return $this->elementLookup( $baseKey . $field , [ $single[ 1 ] ] , $binds , $stored === null ? null : $stored . $field ) ;
        }

        $inlineCondition = buildCombinedInlineFilter( $match , $binds , $allowedFields , $alt , $at ) ;

        // `quant` present → question-mark operator (ANY/ALL/NONE/AT LEAST n).
        if ( $quant !== null )
        {
            return arrayContains( $baseKey , $inlineCondition , resolveQuantifier( $quant ) ) ;
        }

        return $this->elementsExist( $baseKey , $inlineCondition ) ;
    }

    /**
     * The comparator a filter applies to each element of a simple list, or `null` when it asks
     * about the list itself (`eq` without `quant`) or about more than one element (`all.eq`).
     *
     * @param mixed $operator The operator of the filter (`any.eq`, or `eq` beside a `quant`).
     * @param mixed $quant    The element-axis quantifier, or null.
     *
     * @return string|null
     */
    private function elementComparator( mixed $operator , mixed $quant ) :?string
    {
        if ( $quant !== null )
        {
            return is_string( $operator ) ? $operator : null ;
        }

        return match ( $operator )
        {
            FilterArrayComparator::ANY_EQ => FilterComparator::EQ ,
            FilterArrayComparator::ANY_IN => FilterComparator::IN ,
            default                       => null ,
        } ;
    }

    /**
     * Writes the lookup of an element of a list : `@v IN doc.offers[*].seller.id`, one per
     * value ({@see listLookup()}).
     *
     * @param string                           $list   The list : a simple one (`doc.tags`), or the sub-field of its elements (`doc.offers[*].seller.id`), already checked as a name.
     * @param array<int,int|float|string|bool> $values The values to look up, distinct ; none names no document.
     * @param array|null                       &$binds The bind variables, populated by reference.
     * @param string|null                      $stored The list as the document stores it, when `$list` is only a part of it.
     *
     * @return string
     *
     * @throws BindException
     */
    private function elementLookup( string $list , array $values , ?array &$binds , ?string $stored = null ) :string
    {
        $terms = [] ;

        foreach ( $values as $value )
        {
            $terms[] = aqlBind( $value , $binds ) ;
        }

        return listLookup( $terms , $list , $stored ) ;
    }

    /**
     * Whether at least one element of a list satisfies a condition :
     * `LENGTH( doc.offers[* FILTER <condition>] ) > 0`.
     *
     * 🚨 **A list held inside another list is flattened before it is counted.**
     * `doc.stops[*].scans[* FILTER …]` yields one list PER STOP, and its length is the
     * number of stops : counted as is, a parcel with one stop and no matching scan was
     * selected, whatever the value asked for. The elements are filtered where they are,
     * then flattened by as many levels as the base key crosses lists
     * (`FLATTEN( doc.stops[*].scans[* FILTER …] , 1 )`), and only then counted.
     * Filtering before flattening keeps a stop without scans out of the count : its
     * expansion is empty, where flattening first would lift a `null` into the list.
     *
     * ⚠️ **A `quant` never reaches such a list** : the hierarchical walk forwards it
     * on a list of the first level only, the level it would count being ambiguous
     * below, and the existential form is kept, as documented.
     *
     * @param string $baseKey   The fully qualified key of the list (`doc.offers`, `doc.stops[*].scans`).
     * @param string $condition The inline condition on an element (`CURRENT.…`).
     *
     * @return string
     */
    private function elementsExist( string $baseKey , string $condition ) :string
    {
        $depth    = substr_count( $baseKey , Operator::ARRAY_EXPANSION ) ;
        $elements = arrayFilter( $baseKey , $condition ) ;

        return predicate
        (
            leftOperand  : length( $depth === 0 ? $elements : flatten( $elements , $depth ) ) ,
            operator     : Comparator::GREATER_THAN ,
            rightOperand : '0' ,
        ) ;
    }

    /**
     * Whether a filter on an element of a list (`tags`, `offers[*].seller.id`) may be written as
     * the lookup of that element — the conditions the list, the `alt` and the `quant`
     * set, whatever the value asked for.
     *
     * 🔑 **Every other filter keeps the existential spelling**, each for its reason :
     * - an `alt` transforms `CURRENT`, which an index does not hold transformed ;
     * - a `quant` other than `any` counts the elements, an `IN` only finds one ;
     * - a nested list (`employee[*].contactPoint[*].verified`) expands into a list of
     *   lists, in which an `IN` would look for the value among lists.
     *
     * The value is the other half of the question : {@see self::lookupValues()} and
     * {@see self::singleMatch()}.
     *
     * @param string $baseKey The fully qualified key of the list (`doc.tags`, `doc.offers`).
     * @param mixed  $alt     The resolved `alt` chain, or null.
     * @param mixed  $quant   The element-axis quantifier, or null.
     *
     * @return bool
     */
    private function isElementLookup( string $baseKey , mixed $alt , mixed $quant ) :bool
    {
        return $alt === null
            && ( $quant === null || ( is_string( $quant ) && FilterQuantifier::getAlias( $quant ) === ArrayComparator::ANY ) )
            && !str_contains( $baseKey , Operator::ARRAY_EXPANSION ) ;
    }

    /**
     * The values an element is looked up for, or `null` when the filter asks another
     * question than « does the list hold one of these values ? ».
     *
     * - an equality (`eq`, or no operator) on a scalar : that value ;
     * - `in` on a list of scalars, as {@see distinctLookupValues()} accepts it : those
     *   values, the empty list included.
     *
     * Anything else — another comparator, a `null`, a list holding a `null`, an object
     * or a list, a list longer than the bound — answers `null`, and the filter keeps the
     * existential spelling, which answers the same documents without the index.
     *
     * @param mixed $operator The comparator of the filter.
     * @param mixed $value    The value of the filter.
     *
     * @return array<int,int|float|string|bool>|null
     */
    private function lookupValues( mixed $operator , mixed $value ) :?array
    {
        $comparator = is_string( $operator ) ? FilterComparator::getAlias( $operator , null ) : null ;

        if ( $comparator === Comparator::EQUAL )
        {
            return is_scalar( $value ) ? [ $value ] : null ;
        }

        return $comparator === Comparator::IN && is_array( $value ) ? distinctLookupValues( $value ) : null ;
    }

    /**
     * Builds a quantified condition over a scalar array, in the one shape that counts
     * correctly: `array[? <quantifier> FILTER CURRENT <cmp> @value]`.
     *
     * 🚨 **Not the infix array comparison operator.** `doc.tags AT LEAST (3) == @v`
     * reads naturally and is wrong: ArangoDB answers `true` whenever the array holds
     * **fewer than n elements**, whatever they are — `[] AT LEAST (99) == "x"` is
     * `true`. So "records with at least three matching tags" answered "records with
     * fewer than three tags", the opposite of the question, in `200`.
     *
     * The question-mark operator counts the elements that actually match, and it is
     * what the object-array branch of this same filter has always used. `ANY`, `ALL`
     * and `NONE` were correct in either spelling — measured, row for row — so all four
     * go through here rather than leaving two shapes in one method depending on what
     * `quant` happens to hold.
     *
     * @param array       $init       The filter init.
     * @param array|null  &$binds     The bind variables, populated by reference.
     * @param string      $docRef     The document reference.
     * @param string      $quantifier The resolved AQL quantifier (`ANY`, `ALL`, `NONE`, `AT LEAST (n)`).
     * @param string      $comparator The resolved AQL comparator applied to each element.
     *
     * @return string
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    private function quantifiedArrayCondition
    (
        array   $init       ,
        ?array  &$binds     ,
        string  $docRef     ,
        string  $quantifier ,
        string  $comparator
    )
    :string
    {
        // The key is resolved first: an `alt` chain on it binds its own parameters, and
        // they must reach the map before the compared value takes the next name.
        $key   = $this->prepareFilterArrayKey( $init , $docRef , $binds ) ;
        $value = $this->prepareFilterValue( $init , $binds ) ;

        // A bracket written after a projection (`doc.items[* RETURN CURRENT.price]`, the `pluck` of an `alt`) bears on each
        // of its elements : the parentheses give the list back to the question.
        if ( str_ends_with( $key , Char::RIGHT_BRACKET ) )
        {
            $key = betweenParentheses( $key ) ;
        }

        return arrayContains( $key , buildComparison( Clause::CURRENT , $comparator , $value ) , $quantifier ) ;
    }

    /**
     * The sub-field and the value of a `match` written in its simple form on **one**
     * sub-field with a scalar value (`{"label":"x"}`), or `null` for any other `match` :
     * several sub-fields ask about one element at once, which two lookups would not say,
     * and the `all` / `any` / `none` forms carry their own operators.
     *
     * @param array<array-key,mixed> $match The `match` payload.
     *
     * @return array{0:string,1:int|float|string|bool}|null
     */
    private function singleMatch( array $match ) :?array
    {
        if ( count( $match ) !== 1 )
        {
            return null ;
        }

        $field = array_key_first( $match ) ;
        $value = $match[ $field ] ;

        return is_string( $field ) && is_scalar( $value ) ? [ $field , $value ] : null ;
    }
}
