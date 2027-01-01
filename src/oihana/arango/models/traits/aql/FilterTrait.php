<?php

namespace oihana\arango\models\traits\aql;

use DI\DependencyException;
use DI\NotFoundException;
use ReflectionException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\Clause;
use oihana\arango\db\enums\Operator;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Filter;
use oihana\arango\models\enums\filters\FilterComparator;
use oihana\arango\models\enums\filters\FilterMatch;
use oihana\arango\models\enums\filters\FilterParam;
use oihana\arango\models\enums\filters\FilterType;
use oihana\arango\models\traits\aql\filters\HasFilterArray;
use oihana\arango\models\traits\aql\filters\HasFilterBoolean;
use oihana\arango\models\traits\aql\filters\HasFilterConditions;
use oihana\arango\models\traits\aql\filters\HasFilterDate;
use oihana\arango\models\traits\aql\filters\HasFilterGeo;
use oihana\arango\models\traits\aql\filters\HasFilterDocumentation;
use oihana\arango\models\traits\aql\filters\HasFilterNumber;
use oihana\arango\models\traits\aql\filters\HasFilterString;
use oihana\arango\models\traits\aql\filters\HasHierarchicalFilter;
use oihana\arango\db\enums\Comparator;
use oihana\arango\exceptions\RequestValidationException;
use oihana\enums\Boolean;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\arango\db\helpers\AltChain;
use oihana\exceptions\ValidationException;
use oihana\reflect\exceptions\ConstantException;

use function oihana\arango\db\functions\arrays\arrayMap;
use function oihana\arango\db\helpers\alterExpression;
use function oihana\arango\db\helpers\requestAlt;
use function oihana\arango\db\helpers\buildBetweenClauses;
use function oihana\arango\db\helpers\resolveAltSides;
use function oihana\arango\models\helpers\isAuthorized;
use function oihana\arango\models\helpers\isFilterSegment;
use function oihana\arango\models\helpers\permissions\alteredRead;
use function oihana\arango\models\helpers\permissions\filterRead;
use function oihana\arango\models\helpers\permissions\isReadAuthorized;
use function oihana\arango\models\helpers\permissions\modelProjections;
use function oihana\arango\models\helpers\permissions\visibleKey;
use function oihana\arango\models\helpers\unknownFilterKey;
use function oihana\arango\models\helpers\unreadableFilter;
use function oihana\arango\models\helpers\writeCustomFilter;
use function oihana\core\arrays\isAssociative;
use function oihana\core\callables\resolveCallable;
use function oihana\core\strings\key;

/**
 * Defines the 'filtering' strategy property in the models (AQL Documents) definition.
 *
 * ```
 * Models::APIS => fn( ContainerInterface $container ) => new Documents
 * (
 *     $container ,
 *     [
 *         AQL::COLLECTION => Collections::APIS ,
 *         ...
 *         AQL::FILTERS =>
 *         [
 *              Prop::ACTIVE     => FilterType::BOOL ,
 *              Prop::CREATED    => FilterType::DATE ,
 *              Prop::IDENTIFIER => FilterType::STRING ,
 *              Prop::NAME       => FilterType::STRING ,
 *         ]
 *         ...
 * ```
 *
 * ### Usage in the routes parameters
 * ```
 * ?filter={ "key":"key", "val":"value" , "op":"operator" , "alt":"func" , ...options }
 * ```
 *
 * ### Conditions filters (group)
 * ```
 * ?filter=[ condition1 , condition2 ]
 * -> FILTER (condition1 && condition2)
 *
 * ?filter=[ "and" , condition1 , condition2 ]
 * -> FILTER (condition1 && condition2)
 *
 * ?filter=[ "or"  , condition1 , condition2 ]
 * -> FILTER (condition1 || condition2)
 *
 * ?filter=[ "and" , ["or",condition1,condition2],["or",condition3,condition4]]
 * -> FILTER ( (condition1 || condition2) && (condition3 || condition4) )
 *
 * ?filter=[ "not" , condition]
 * -> FILTER !(condition)
 * ```
 * Example :
 * ```
 * ?filter=["or",{"key":"name","val":"marc"},{"key":"identifier","val":"xyz"}]
 * -> FILTER (doc.name=="marc" || doc.identifier=="xyz")
 * ```
 *
 * ### Basic operators
 *
 * **equals**
 * ```
 * ?filter={ "key":"name" , "op":"eq" , "val":"xyz" }
 * -> FILTER doc.name == "xyz"
 * ```
 *
 * **not equals**
 * ```
 * ?filter={ "key":"name" , "op":"ne" , "val":"xyz" }
 * -> FILTER doc.name != "xyz"
 * ```
 *
 * **greater than**
 * ```
 * ?filter={ "key":"name" , "op":"gt" , "val":"xyz" }
 * -> FILTER doc.name > "xyz"
 * ```
 *
 * **greater than or equals**
 * ```
 * ?filter={ "key":"name" , "op":"ge" , "val":"xyz" }
 * -> FILTER doc.name >= "xyz"
 * ```
 *
 * **less than**
 * ```
 * ?filter={ "key":"name" , "op":"lt" , "val":"xyz" }
 * -> FILTER doc.name < "xyz"
 * ```
 *
 * **less than or equals**
 * ```
 * ?filter={ "key":"name" , "op":"le" , "val":"xyz" }
 * -> FILTER doc.name <= "xyz"
 * ```
 *
 * **like**
 * ```
 * ?filter={ "key":"name" , "op":"like" , "val":"xyz%" }
 * -> FILTER doc.name LIKE "xyz%"
 * ```
 *
 * **not like**
 * ```
 * ?filter={ "key":"name" , "op":"nlike" , "val":"%xyz" }
 * -> FILTER doc.name NOT LIKE "%xyz"
 * ```
 *
 * **in**
 * ```
 * ?filter={ "key":"category" , "op":"in" , "val":["xyz","abc"] }
 * -> FILTER doc.category IN ["xyz","abc"]
 * ```
 *
 * **not in**
 * ```
 * ?filter={ "key":"name" , "op":"nin" , "val":["xyz","abc"] }
 * -> FILTER doc.name NOT IN ["xyz","abc"]
 * ```
 *
 * **match (regex)**
 * ```
 * ?filter={ "key":"name" , "op":"match" , "val":"^f[o].$" }
 * -> FILTER doc.name =~ "^f[o].$"
 * ```
 *
 * **not match (regex)**
 * ```
 * ?filter={ "key":"name" , "op":"nmatch" , "val":"[a-z]+bar$" }
 * -> FILTER doc.name !~ "[a-z]+bar$"
 * ```
 *
 * ### Boolean filters
 * ```
 * ?filter={ "key":"active" , "val":true  }
 * -> FILTER doc.active == true
 *
 * ?filter={ "key":"active" , "val":false }
 * -> FILTER doc.active == false
 * ```
 *
 * ### Number filters
 * ```
 * ?filter={ "key":"price" , "val":25 }
 * -> FILTER doc.price == 25
 *
 * ?filter={ "key":"price" , "val":25 , "op":"ge" }
 * -> FILTER doc.price >= 25
 *
 * ?filter={ "key":"price" , "val":25 , "op":"ge" , "alt":"abs" }
 * -> FILTER ABS(doc.price) >= 25
 * ```
 *
 * ### String filters
 * ```
 * ?filter={ "key":"name" , "val":"ekameleon" }
 * -> FILTER doc.name == "ekameleon"
 *
 * ?filter={ "key":"name" , "val":9 , "alt":"length" }
 * -> FILTER LENGTH(doc.name) == 9
 *
 * ?filter={ "key":"name" , "val":"ekameleon" , "alt":"lower" }
 * -> FILTER LOWER(doc.name) == "ekameleon"
 *
 * ?filter={ "key":"name" , "val":"ekameleon" , "alt":"trim" , "type":0 }
 * -> FILTER TRIM(doc.name, 0) == "ekameleon"
 *
 * ?filter={ "key":"name" , "val":"EKAMELEON" , "alt":"upper" }
 * -> FILTER UPPER(doc.name) == "EKAMELEON"
 * ```
 *
 * ### Date filters
 * ```
 * ?filter={ "key":"created" , "val":"2024-01-01" , "op":"ge" }
 * -> FILTER doc.created >= "2024-01-01"
 *
 * ?filter={ "key":"created" , "val":"2024-01-01" , "op":"between" , "max":"2024-12-31" }
 * -> FILTER doc.created >= "2024-01-01" && doc.created <= "2024-12-31"
 * ```
 *
 * ### Array filters with functions
 * ```
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"avg" }
 * -> FILTER AVERAGE(doc.values) >= 10
 *
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"count" }
 * -> FILTER LENGTH(doc.values) >= 10
 *
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"max" }
 * -> FILTER MAX(doc.values) >= 10
 *
 * ?filter={ "key":"values" , "op":"ge" , "val":10 , "alt":"sum" }
 * -> FILTER SUM(doc.values) >= 10
 * ```
 *
 * ### Array filters with comparators (ALL, ANY, NONE)
 * ```
 * ?filter={ "key":"values" , "op":"all.eq" , "val":4 }
 * -> FILTER doc.values ALL == 4
 *
 * ?filter={ "key":"values" , "op":"any.gt" , "val":100 }
 * -> FILTER doc.values ANY > 100
 *
 * ?filter={ "key":"values" , "op":"none.in" , "val":[1,2,3] }
 * -> FILTER doc.values NONE IN [1,2,3]
 * ```
 *
 * ### Hierarchical filters - Nested documents
 * ```
 * ?filter={ "key":"address.email" , "val":"john@doe.com" }
 * -> FILTER doc.address.email == "john@doe.com"
 *
 * ?filter={ "key":"address.postalCode" , "val":"75001" }
 * -> FILTER doc.address.postalCode == "75001"
 * ```
 *
 * ### Hierarchical filters - Array expansion
 * ```
 * ?filter={ "key":"contactPoint[*].email" , "op":"ne" , "val":null }
 * -> FILTER LENGTH(doc.contactPoint[* FILTER CURRENT.email != null]) > 0
 *
 * ?filter={ "key":"contactPoint[*].email" , "val":"admin@acme.com" }
 * -> FILTER LENGTH(doc.contactPoint[* FILTER CURRENT.email == "admin@acme.com"]) > 0
 *
 * ?filter={ "key":"contactPoint[*].telephone" , "op":"like" , "val":"06%" }
 * -> FILTER LENGTH(doc.contactPoint[* FILTER CURRENT.telephone LIKE "06%"]) > 0
 * ```
 *
 * ### Hierarchical filters - Array expansion with combined conditions (match)
 *
 * **Simple syntax (all fields use "eq" operator, combined with AND logic):**
 * ```
 * ?filter={ "key":"additionalProperty[*]" , "match":{ "propertyID":"generateReceipt" , "value":true } }
 * -> FILTER LENGTH(doc.additionalProperty[* FILTER CURRENT.propertyID == "generateReceipt" && CURRENT.value == true]) > 0
 * ```
 *
 * **Explicit syntax with ALL logic (AND - all conditions must be true):**
 * ```
 * ?filter={
 *   "key":"additionalProperty[*]",
 *   "match":{
 *     "all":[
 *       {"key":"propertyID","op":"eq","val":"generateReceipt"},
 *       {"key":"value","op":"eq","val":false}
 *     ]
 *   }
 * }
 * -> FILTER LENGTH(doc.additionalProperty[* FILTER CURRENT.propertyID == "generateReceipt" && CURRENT.value == false]) > 0
 * ```
 *
 * **ANY logic (OR - at least one condition must be true):**
 * ```
 * ?filter={
 *   "key":"contactPoint[*]",
 *   "match":{
 *     "any":[
 *       {"key":"email","op":"ne","val":null},
 *       {"key":"telephone","op":"ne","val":null}
 *     ]
 *   }
 * }
 * -> FILTER LENGTH(doc.contactPoint[* FILTER CURRENT.email != null || CURRENT.telephone != null]) > 0
 * ```
 *
 * **NONE logic (NOT - no condition must be true):**
 * ```
 * ?filter={
 *   "key":"additionalProperty[*]",
 *   "match":{
 *     "none":[
 *       {"key":"propertyID","op":"eq","val":"archived"},
 *       {"key":"propertyID","op":"eq","val":"deleted"}
 *     ]
 *   }
 * }
 * -> FILTER LENGTH(doc.additionalProperty[* FILTER !(CURRENT.propertyID == "archived" || CURRENT.propertyID == "deleted")]) > 0
 * ```
 *
 * ### Hierarchical filters - Edges (single level)
 * ```
 * ?filter={ "key":"employee[*].givenName" , "val":"John" }
 * -> FILTER LENGTH(FOR v IN OUTBOUND doc edge FILTER v.givenName == "John" LIMIT 1 RETURN 1) > 0
 *
 * ?filter={ "key":"employee[*].familyName" , "op":"like" , "val":"Do%" }
 * -> FILTER LENGTH(FOR v IN OUTBOUND doc edge FILTER v.familyName LIKE "Do%" LIMIT 1 RETURN 1) > 0
 * ```
 *
 * ### Hierarchical filters - Edges (nested multi-level)
 * ```
 * ?filter={ "key":"employee[*].workLocation.address.email" , "val":"office@acme.com" }
 * -> FILTER LENGTH(FOR v1 IN OUTBOUND doc edge1
 *      FILTER LENGTH(FOR v2 IN OUTBOUND v1 edge2
 *        FILTER v2.address.email == "office@acme.com"
 *        LIMIT 1 RETURN 1) > 0
 *      LIMIT 1 RETURN 1) > 0
 *
 * ?filter={ "key":"employee[*].workLocation.name" , "op":"like" , "val":"%Paris%" }
 * -> FILTER LENGTH(FOR v1 IN OUTBOUND doc edge1
 *      FILTER LENGTH(FOR v2 IN OUTBOUND v1 edge2
 *        FILTER v2.name LIKE "%Paris%"
 *        LIMIT 1 RETURN 1) > 0
 *      LIMIT 1 RETURN 1) > 0
 * ```
 *
 * ### Hierarchical filters - Array expansion within edges
 * ```
 * ?filter={ "key":"employee[*].contactPoint[*].email" , "op":"ne" , "val":null }
 * -> FILTER LENGTH(FOR v IN OUTBOUND doc edge
 *      FILTER LENGTH(v.contactPoint[* FILTER CURRENT.email != null]) > 0
 *      LIMIT 1 RETURN 1) > 0
 *
 * ?filter={ "key":"employee[*].contactPoint[*].email" , "op":"like" , "val":"%@gmail.com" }
 * -> FILTER LENGTH(FOR v IN OUTBOUND doc edge
 *      FILTER LENGTH(v.contactPoint[* FILTER CURRENT.email LIKE "%@gmail.com"]) > 0
 *      LIMIT 1 RETURN 1) > 0
 * ```
 *
 * ### Hierarchical filters - Joins
 * ```
 * ?filter={ "key":"assignedSeller.name" , "val":"John Doe" }
 * -> FILTER LENGTH(FOR j IN collection FILTER j.id == doc.assignedSeller && j.name == "John Doe" LIMIT 1 RETURN 1) > 0
 *
 * ?filter={ "key":"assignedSeller.id" , "val":"300" }
 * -> FILTER LENGTH(FOR j IN collection FILTER j.id == doc.assignedSeller && j.id == "300" LIMIT 1 RETURN 1) > 0
 * ```
 *
 * ### Complex hierarchical examples
 * ```
 * // Multiple conditions on different arrays (separate elements can satisfy each condition)
 * ?filter=[
 *   {"key":"additionalProperty[*].propertyID","val":"generateReceipt"},
 *   {"key":"additionalProperty[*].value","val":true}
 * ]
 * -> FILTER LENGTH(doc.additionalProperty[* FILTER CURRENT.propertyID == "generateReceipt"]) > 0
 *    AND LENGTH(doc.additionalProperty[* FILTER CURRENT.value == true]) > 0
 *
 * // Same element must satisfy all conditions (use match)
 * ?filter={
 *   "key":"additionalProperty[*]",
 *   "match":{
 *     "propertyID":"generateReceipt",
 *     "value":true
 *   }
 * }
 * -> FILTER LENGTH(doc.additionalProperty[* FILTER CURRENT.propertyID == "generateReceipt" && CURRENT.value == true]) > 0
 *
 * // Complex nested traversal with multiple levels
 * ?filter={ "key":"location[*].address.email" , "val":"site@acme.com" }
 * -> FILTER LENGTH(FOR v IN OUTBOUND doc edge FILTER v.address.email == "site@acme.com" LIMIT 1 RETURN 1) > 0
 * ```
 */
trait FilterTrait
{
    use BindTrait               ,
        HasFilterArray          ,
        HasFilterBoolean        ,
        HasFilterConditions     ,
        HasFilterDate           ,
        HasFilterGeo            ,
        HasFilterNumber         ,
        HasFilterString         ,
        HasFilterDocumentation  ,
        HasHierarchicalFilter   ;

    /**
     * Defines all valid filtering conditions for queries used in the list() and count() methods.
     */
    public ?array $filters = [] ;

    /**
     * The 'filters' parameter constant.
     */
    public const string FILTERS = 'filters' ;

    /**
     * Initialize the 'filters' property.
     *
     * @param array $init
     *
     * @return static
     */
    public function initializeFilters( array $init = [] ):static
    {
        $this->filters = $init[ self::FILTERS ] ?? $this->filters ;
        return $this ;
    }

    /**
     * Prepare the AQL query filtering with specific definitions.
     *
     * Takes either a whole model init — where `Arango::FILTER` carries the filter, or
     * is absent for an unfiltered list — or the filter payload itself : a segment
     * (`{ key , op , val , … }`) or a logical group (`[ 'and' , … ]`). The payload is
     * compiled by {@see compileFilter()}, which refuses every shape it cannot read.
     *
     * What the request gets wrong is REFUSED, never dropped : a key the model does not
     * declare at that level, a segment that speaks the grammar but names no key, the
     * `[*]` marker spelled against its type, an unknown operator or `alt` function —
     * all answer a {@see RequestValidationException} (`400`) naming the fault. Dropped,
     * such a segment used to leave the query without it, and the whole collection came
     * back in `200`. What the MODEL gets wrong — a declared key under a form nothing
     * here compiles — answers a plain {@see ValidationException} instead, so the two
     * families of fault are told apart by their exception.
     *
     * `null` means « no condition » and nothing else : an init that carries no filter
     * (`Arango::FILTER` absent, `null` or `[]`), or a bound that expresses neither `min`
     * nor `max`.
     *
     * @param array|null $init   The model init, or the filter payload.
     * @param ?array     $binds  The bind variables, populated by reference.
     * @param string     $docRef The document reference the conditions are written against.
     * @param array      $auth   The request-level authorizer, captured at the root and passed down.
     *
     * @return ?string The AQL condition, or `null` when nothing constrains the query.
     *
     * @throws RequestValidationException When the filter has a shape no filter reads, names an unknown key, no key, a mis-spelled `[*]` marker, or an operator / function the filter cannot honour.
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    public function prepareFilter
    (
        ?array $init   = [] ,
        ?array &$binds = null ,
        string $docRef = AQL::DOC ,
        array  $auth   = []
    )
    :?string
    {
        // Capture the request-level authorizer BEFORE `$init` is narrowed to the
        // filter payload — it powers the permission gate at every nesting depth.
        // The root call reads it from `$init`; recursive calls receive it via `$auth`.
        if ( empty( $auth ) && is_array( $init ) && array_key_exists( Arango::AUTHORIZER , $init ) )
        {
            $auth = [ Arango::AUTHORIZER => $init[ Arango::AUTHORIZER ] , Arango::PROJECTIONS => $init[ Arango::PROJECTIONS ] ?? [] ] ;
        }

        // The filter itself, when the init names it. Without that wrapper, the init is a
        // bare filter when it speaks the grammar or is a list — otherwise it is the init
        // of an unfiltered read (`limit`, `offset`, the raw AQL::CONDITIONS…), no filter.
        if ( is_array( $init ) && array_key_exists( Arango::FILTER , $init ) )
        {
            $filter = $init[ Arango::FILTER ] ;
        }
        else if ( is_array( $init ) && $init !== [] && isFilterSegment( $init ) )
        {
            $filter = $init ;
        }
        else
        {
            return null ;
        }

        // `?filter=[]` and `?filter={}` say « no filter », like an absent one.
        if ( $filter === null || $filter === [] )
        {
            return null ;
        }

        return $this->compileFilter( $filter , $binds , $docRef , $auth ) ;
    }

    /**
     * Compiles a filter — the value of `Arango::FILTER`, a member of a group, the operand
     * of a `not` — into its AQL condition.
     *
     * Every shape it cannot read is REFUSED : a scalar or a JSON string, an empty member,
     * an object that speaks no filter grammar (`{"agee":1}`, `{"age":{"$gte":30}}`, the
     * `{"logic":…,"conditions":[…]}` form). They used to be dropped, and dropped, they
     * answered the whole collection — inside an `and`, they loosened the group.
     *
     * @param mixed      $init   The filter : a segment or a group.
     * @param ?array     $binds  The bind variables, populated by reference.
     * @param string     $docRef The document reference the conditions are written against.
     * @param array      $auth   The request-level authorizer, captured at the root and passed down.
     *
     * @return ?string The AQL condition, or `null` when the filter constrains nothing (a
     *                 declared `FilterType::VIRTUAL`, a bound with neither `min` nor `max`).
     *
     * @throws RequestValidationException When the filter cannot be read, or names a key, an operator or a function the model cannot honour.
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function compileFilter
    (
        mixed  $init           ,
        ?array &$binds = null  ,
        string $docRef = AQL::DOC ,
        array  $auth   = []
    )
    :?string
    {
        if ( !is_array( $init ) || ( isAssociative( $init ) && !isFilterSegment( $init ) ) )
        {
            throw unreadableFilter( $init ) ;
        }

        // A model that declares no filterable key cannot honour any filter : one that
        // reaches it is refused like any unknown key, not silenced.
        if ( !is_array( $this->filters ) || empty( $this->filters ) )
        {
            $key = $init[ FilterParam::KEY ] ?? null ;

            throw is_string( $key )
                ? unknownFilterKey( $key )
                : new RequestValidationException( 'No filter is accepted here : the model declares no filterable key.' ) ;
        }

        if( isAssociative( $init ) )
        {
            $key = $init[ FilterParam::KEY ] ?? null ;

            // `{"val":"x"}` speaks the filter grammar but says nothing about what it
            // filters : refused. Inside an `and`, such a segment used to vanish and
            // loosen the group.
            if ( !isset( $key ) )
            {
                throw new RequestValidationException( 'A filter segment names no key.' ) ;
            }

            // Permission gate: a field hidden from the projection (Field::REQUIRES)
            // stays unfilterable (no filter oracle). The refused predicate is
            // NEUTRALISED to `false` — never dropped, which would loosen an AND —
            // so it composes safely in and/or/not (a && false → ∅, a || false → a,
            // NOT false → true). Only the root is gated here, on its presence : what the
            // filter reads of its value is gated further down, where the kind of filter
            // is known, and a relation by its own gate. The gates compose (AND).
            $rootSegment = str_replace( Operator::ARRAY_EXPANSION , Char::EMPTY , explode( Char::DOT , $key )[ 0 ] ) ;

            if ( !isReadAuthorized( $rootSegment , $this->filterProjections( $auth ) , $auth , whole : false ) )
            {
                return Boolean::FALSE ;
            }

            // Gate B — REQUIRES declared on the filter definition itself (symmetric to
            // FacetTrait::isAuthorized($facet)). Lets a filter be gated independently
            // of the projection, e.g. when the projection is guarded by another
            // mechanism and carries no Field::REQUIRES. Neutralises, never drops.
            $rootFilterDef = $this->filters[ $rootSegment ] ?? null ;

            if ( is_array( $rootFilterDef ) && !isAuthorized( $rootFilterDef , $auth ) )
            {
                return Boolean::FALSE ;
            }

            if ( str_contains( $key , Char::DOT ) )
            {
                return $this->prepareHierarchicalFilter( $init , $binds , $docRef , $auth ) ;
            }

            // A single-segment relation key (e.g. `members[*]` for an edge, or a
            // `company` join) carries no leaf field: it is a pure existence /
            // absence / cardinality check on the relation itself. Route it to the
            // hierarchical builder, which owns the traversal logic and `quant`.
            //
            // An OBJECT named on its own (`resolution`, a Filter::DOCUMENT) is the
            // same sentence about a plain sub-document: nothing is being looked for
            // inside it, its presence is the question. It used to fall through to the
            // lookup below, where its array definition is neither a FilterType nor a
            // callable — so the key was logged as "not a valid filterable attribute"
            // and the filter dropped, answering the whole collection in `200`.
            //
            // A LIST OF OBJECTS named on its own (`attachments[*]`, a
            // Filter::ARRAY_EXPANSION) is that sentence about cardinality, and it
            // reads its count through the same `quant` the relations use. It fell
            // through the same way — worse, the lookup below is keyed on the raw
            // `attachments[*]`, which no declaration ever carries.
            $relationKey  = str_replace( Operator::ARRAY_EXPANSION , '' , $key ) ;
            $relationDef  = $this->filters[ $relationKey ] ?? null ;
            $relationType = is_array( $relationDef ) ? ( $relationDef[ AQL::TYPE ] ?? null ) : null ;

            // ⚠ A list of objects carrying a `match` is NOT the cardinality question:
            // it is a multi-field test on the elements, owned by the array filter
            // further down (which also gates every sub-field it names). Routing it here
            // would answer a bare count instead — a plausible page for another
            // question, and one of the sub-field permission gates along with it.
            $isElementMatch = $relationType === Filter::ARRAY_EXPANSION && isset( $init[ FilterParam::MATCH ] ) ;

            if ( !$isElementMatch && in_array( $relationType , [ Filter::ARRAY_EXPANSION , Filter::DOCUMENT , Filter::EDGE , Filter::EDGES , Filter::JOIN , Filter::JOINS ] , true ) )
            {
                return $this->prepareHierarchicalFilter( $init , $binds , $docRef , $auth ) ;
            }

            if ( str_contains( $key , Operator::ARRAY_EXPANSION ) && isset( $init[ FilterParam::MATCH ] ) )
            {
                // Extract base key (e.g., "additionalProperty[*]" → "additionalProperty")
                $baseKey = str_replace( Operator::ARRAY_EXPANSION , '' , $key ) ;

                // Check if base key exists in filters
                $definition = $this->filters[ $baseKey ] ?? null ;

                if ( $definition !== null )
                {
                    // Permission gate (Option B): every sub-field referenced by the
                    // `match` inherits the Field::REQUIRES of its exact sub-field in
                    // the projection. A refused one neutralises the whole predicate to
                    // `false` — never dropped, which would loosen a `none` match into
                    // an existence oracle.
                    if ( is_array( $init[ FilterParam::MATCH ] )
                      && !$this->matchFieldsAuthorized( $init[ FilterParam::MATCH ] , $baseKey , $this->filterProjections( $auth ) , $auth , requestAlt( $init[ FilterParam::ALT ] ?? null ) ) )
                    {
                        return Boolean::FALSE ;
                    }

                    // The elements the response leaves out (Field::WHERE) answer nothing either.
                    $visible = $this->visibleList( $baseKey , $docRef , $init , $this->filterProjections( $auth ) , $auth ) ;
                    $stored  = key( $baseKey , $docRef ) ;

                    if ( $visible === null )
                    {
                        return Boolean::FALSE ;
                    }

                    if ( $visible !== $stored && is_array( $init[ FilterParam::MATCH ] ) )
                    {
                        return $this->buildMatchCondition
                        (
                            $init[ FilterParam::MATCH ] ,
                            $binds ,
                            $visible ,
                            is_array( $definition ) ? $definition[ AQL::FILTERS ] ?? [] : [] ,
                            requestAlt( $init[ FilterParam::ALT ] ?? null ) ,
                            $init[ FilterParam::QUANT ] ?? null ,
                            $key ,
                            $stored ,
                        ) ;
                    }

                    return $this->prepareFilterArray( $init , $binds , $docRef ) ;
                }
            }

            $definition = $this->filters[ $key ] ?? null ;

            if( is_string( $definition ) && FilterType::includes( $definition ) )
            {
                // The value is read, and so is what it holds : the text of a list, or the
                // biggest `cost` of its lines, gives a locked sub-field away.
                [ $path , $whole ] = filterRead( $key , $init ) ;

                if ( $this->isValueFilter( $definition ) && !isReadAuthorized( $path , $this->filterProjections( $auth ) , $auth , $whole ) )
                {
                    return Boolean::FALSE ;
                }

                $source = $this->visibleSource( $definition , $init , $docRef , $this->filterProjections( $auth ) , $auth ) ;

                if ( $source === null )
                {
                    return Boolean::FALSE ;
                }

                [ $init , $docRef , $stored ] = $source ;

                return match( $definition )
                {
                    FilterType::ARRAY   => $this->prepareFilterArray   ( $init , $binds , $docRef , $stored ) ,
                    FilterType::BOOL    => $this->prepareFilterBoolean ( $init , $binds , $docRef ) , // ?filter={ "key":"flag"  , "val":true    }
                    FilterType::DATE    => $this->prepareFilterDate    ( $init , $binds , $docRef ) , // ?filter={ "key":"hello" , "val":"world" }
                    FilterType::GEO     => $this->prepareFilterGeo     ( $init , $binds , $docRef ) , // ?filter={ "key":"geo" , "op":"distance" , "val":{ "latitude":48.85 , "longitude":2.35 } , "max":5000 }
                    FilterType::NUMBER  => $this->prepareFilterNumber  ( $init , $binds , $docRef ) ,
                    FilterType::STRING  => $this->prepareFilterString  ( $init , $binds , $docRef ) , // ?filter={ "key":"hello" , "val":"world" }
                    // FilterType::VIRTUAL => null -> declared filterable but emits no AQL predicate — see FilterType::VIRTUAL
                    default             => null
                };
            }
            else if ( ( $customFilter = resolveCallable( $definition ) ) !== null )
            {
                return writeCustomFilter( $customFilter , $init , $binds , $docRef ) ;
            }
            else if ( $definition === null )
            {
                throw unknownFilterKey( $key ) ;
            }
            else
            {
                // Declared, but under something that is neither a FilterType constant,
                // a callable, nor a relation : the model's fault, not the caller's.
                throw new ValidationException( sprintf
                (
                    'The filter "%s" is misdeclared : expected a FilterType constant, a callable, or an array carrying AQL::TYPE, got %s.' ,
                    $key ,
                    is_string( $definition ) ? sprintf( '"%s"' , $definition ) : get_debug_type( $definition )
                )) ;
            }
        }
        else
        {
            return $this->prepareFilterConditions( $init , $binds , $docRef , $auth ) ;
        }
    }

    /**
     * Collects the field names referenced by a `match` payload, for the permission
     * gate. Mirrors the shape read by {@see \oihana\arango\db\helpers\buildCombinedInlineFilter()}:
     * the explicit `all` / `any` / `none` lists expose their field under `key`,
     * while the simple object form (`{ propertyID: …, value: … }`) uses its keys
     * directly.
     *
     * @param array $match The `match` payload (already validated as an array by the caller).
     *
     * @return array<int,string> The referenced sub-field names (possibly empty).
     */
    /**
     * Decides whether every sub-field a `match` names may be read by this caller.
     *
     * 🔑 **Shared by both depths.** A `match` gates each sub-field it references on the
     * `Field::REQUIRES` of that exact sub-field, and a refused one must neutralise the
     * whole predicate to `false` — **never** drop it, which would loosen a `none` match
     * into an existence oracle. The flat lookup gates against the model's own
     * projection; the hierarchical walk gates against the projection of the level it
     * has reached, with the path it has accumulated. Same rule, two inputs.
     *
     * @param array      $match        The match payload.
     * @param string     $relativeBase The array's path relative to `$projections`
     *                                 (`attachments`, `resolution.steps`).
     * @param array      $projections  The projections to gate against, empty when the
     *                                 model declares none (nothing to inherit).
     * @param array      $auth         The caller's permission context.
     * @param mixed      $alt          The `alt` chain applied to each sub-field.
     *
     * @return bool False as soon as one named sub-field is refused.
     */
    protected function matchFieldsAuthorized( array $match , string $relativeBase , array $projections , array $auth , mixed $alt = null ) :bool
    {
        foreach ( $this->collectMatchFields( $match ) as $matchField )
        {
            [ $path , $whole ] = alteredRead( $relativeBase . Char::DOT . $matchField , $alt ) ;

            if ( !isReadAuthorized( $path , $projections , $auth , $whole ) )
            {
                return false ;
            }
        }

        return true ;
    }

    /**
     * The projections a filter is gated against : those of the model, and those of the documents the filter is written
     * against when they belong to another one (`Arango::PROJECTIONS`). A lock of either refuses.
     *
     * @param array $auth The caller's permission context.
     *
     * @return array<int,array<array-key,mixed>>
     */
    protected function filterProjections( array $auth ) :array
    {
        return [ ...modelProjections( $this ) , ...( $auth[ Arango::PROJECTIONS ] ?? [] ) ] ;
    }

    /**
     * Whether a declared filter compares the value of its attribute.
     *
     * A custom filter is a callable, and `FilterType::VIRTUAL` compiles to nothing : neither reads the attribute here.
     *
     * @param mixed $definition The declaration of the filter.
     *
     * @return bool
     */
    protected function isValueFilter( mixed $definition ) :bool
    {
        return is_string( $definition ) && FilterType::includes( $definition ) && $definition !== FilterType::VIRTUAL ;
    }

    /**
     * The key of a list whose elements are the question, without its `[*]` : the elements the response leaves out
     * (`Field::WHERE`) are not in it.
     *
     * @param string $list        The path of the list, below `$docRef` (`addresses`, `stops[*].scans`).
     * @param string $docRef      The reference the path starts from.
     * @param array  $init        The filter : its `match` names what is read of the elements. Without one, they are counted.
     * @param array  $projections The projections the path is resolved against.
     * @param array  $auth        The caller's permission context.
     * @param string $parent      The path of `$docRef` in the projections.
     *
     * @return string|null The key, or `null` when the filter reads a value that cannot be restricted.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function visibleList( string $list , string $docRef , array $init , array $projections , array $auth , string $parent = Char::EMPTY ) :?string
    {
        $match = $init[ FilterParam::MATCH ] ?? null ;
        $key   = visibleKey
        (
            path        : $list . Operator::ARRAY_EXPANSION ,
            docRef      : $docRef ,
            projections : $projections ,
            init        : $auth ,
            leaves      : is_array( $match ) ? $this->collectMatchFields( $match ) : [] ,
            parent      : $parent ,
            whole       : is_array( $match ) ,
        ) ;

        return $key === null ? null : substr( $key , 0 , -strlen( Operator::ARRAY_EXPANSION ) ) ;
    }

    /**
     * Gives a filter the value it may read : a list keeps only the elements the response shows (`Field::WHERE`).
     *
     * The filter comes back as it is when nothing is restricted. Otherwise its key is the whole expression, to be read without a
     * document reference.
     *
     * @param mixed  $type        The declared type of the filter.
     * @param array  $init        The filter.
     * @param string $docRef      The reference its key starts from.
     * @param array  $projections The projections the key is resolved against.
     * @param array  $auth        The caller's permission context.
     * @param string $parent      The path of `$docRef` in the projections.
     *
     * @return array{0:array,1:string,2:string|null}|null The filter, its reference and the key as it is stored when it was restricted ;
     *                                                    `null` when the value cannot be restricted : the filter answers `false`.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function visibleSource( mixed $type , array $init , string $docRef , array $projections , array $auth , string $parent = Char::EMPTY ) :?array
    {
        // A point reads its two coordinates, and a virtual filter writes nothing.
        if ( $type === FilterType::GEO || $type === FilterType::VIRTUAL )
        {
            return [ $init , $docRef , null ] ;
        }

        $path     = (string) $init[ FilterParam::KEY ] ;
        $relative = str_replace( Operator::ARRAY_EXPANSION , Char::EMPTY , $parent === Char::EMPTY ? $path : $parent . Char::DOT . $path ) ;

        [ $read , $whole ] = filterRead( $relative , $init ) ;

        $visible = visibleKey
        (
            path        : $path ,
            docRef      : $docRef ,
            projections : $projections ,
            init        : $auth ,
            leaves      : substr( $read , strlen( $relative ) + 1 ) ,
            parent      : $parent ,
            // Inside an element, a length would count what the response leaves out.
            whole       : $whole || ( requestAlt( $init[ FilterParam::ALT ] ?? null ) !== null && str_contains( $path , Operator::ARRAY_EXPANSION ) ) ,
        ) ;
        $stored = key( $path , $docRef ) ;

        return match( true )
        {
            $visible === $stored                            => [ $init , $docRef , null ] ,
            $visible === null || $type === FilterType::BOOL => null , // a list is never true nor false
            default                                         => [ [ ...$init , FilterParam::KEY => $visible ] , Char::EMPTY , $stored ] ,
        } ;
    }

    private function collectMatchFields( array $match ) : array
    {
        foreach ( [ FilterMatch::ALL , FilterMatch::ANY , FilterMatch::NONE ] as $logic )
        {
            if ( isset( $match[ $logic ] ) && is_array( $match[ $logic ] ) )
            {
                $names = [] ;
                foreach ( $match[ $logic ] as $condition )
                {
                    if ( is_array( $condition ) && isset( $condition[ FilterParam::KEY ] ) )
                    {
                        $names[] = (string) $condition[ FilterParam::KEY ] ;
                    }
                }
                return $names ;
            }
        }

        // Simple object form: the keys are the field names.
        return array_map( 'strval' , array_keys( $match ) ) ;
    }

    /**
     * Apply the key-side (left) `alt` transformation to a key expression.
     *
     * Thin wrapper over {@see static::alterExpression()}: it resolves the `alt`
     * parameter into its key/value sides via {@see static::resolveAltSides()} and
     * applies the key-side chain. The three legacy `alt` forms (string, list of
     * functions, function-with-params) keep transforming the key only, unchanged.
     *
     * @param string $key The key expression to transform.
     * @param array $init Filter initialization array containing the 'alt' parameter.
     *
     * @return string The transformed key expression.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function alterFilterKey( string $key , array $init = [] , ?array &$binds = null ): string
    {
        // `$init[FilterParam::ALT]` is a request slot: presume the chain came from the
        // wire unless the caller signed it with trustedAlt(). The binder travels with
        // it so its parameters are bound rather than pasted into the query.
        [ $keyChain ] = resolveAltSides( requestAlt( $init[ FilterParam::ALT ] ?? null ) ) ;

        // 🚨 A binder is not the same thing as somewhere to bind.
        //
        // `alterExpression()` refuses a request-supplied chain that arrives with no
        // binder — "a reading point that forgot to supply the binder would otherwise
        // reopen the hole in silence". That check asks whether a binder is *present*,
        // and one always is by the line below. It cannot ask whether it leads
        // anywhere, and a binder built over a `null` does not: `binder()` initialises
        // it in place, so the values land in a local the caller never sees. The query
        // then declares a parameter nothing fills and the server refuses it whole —
        // a `500` for a caller who did nothing wrong, invisible to every assertion
        // made on the emitted AQL, which is exactly the fault `binder()` warns about.
        //
        // So the missing half of the guard is here: a chain that came from a request
        // needs a binds map to write into, and a reading point that did not thread
        // one is a wiring mistake, not a request the caller can fix.
        if ( $binds === null && $keyChain instanceof AltChain && !$keyChain->trusted )
        {
            throw new ValidationException
            (
                'A request-supplied alt chain reached the engine with a binder over no ' .
                'binds map: its parameters would be silently dropped. The reading point ' .
                'must pass its $binds by reference.'
            ) ;
        }

        $init[ Arango::BINDER ] = $this->binder( $binds ) ;
        return alterExpression( $key , $keyChain , $init ) ;
    }

    /**
     * Prepares an inclusive `between` (range) clause: `key >= @min && key <= @max`.
     *
     * The compared key is alt-aware (it flows through {@see static::alterFilterKey()}).
     * Each bound is resolved by `$resolve`, which differs per filter type — a raw
     * bind for numbers/strings, the date machinery (now / timezone) for dates.
     *
     * Bound omission is type-driven:
     * - `$defaultBounds = false` (number/string): an omitted bound drops its side,
     *   yielding a one-sided range (`key >= @min` or `key <= @max`).
     * - `$defaultBounds = true` (date): an omitted bound still emits a clause; the
     *   resolver maps the null value to "now", so the range is always two-sided.
     *
     * @param array $init The filter init (reads `min` / `max`).
     * @param ?array $binds The bind variables, populated by reference.
     * @param string $docRef The document reference.
     * @param callable $resolve fn(mixed $value, ?array &$binds): string — resolves a bound to AQL.
     * @param bool $defaultBounds Whether an omitted bound still emits a clause (dates) or is dropped.
     *
     * @return string|null The range clause, or `null` when no bound was given — no
     *                     constraint expressed is no clause, never an empty one.
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function prepareFilterBetween( array $init , ?array &$binds , string $docRef , callable $resolve , bool $defaultBounds ) :?string
    {
        // 🚨 A bound is a VALUE, not a key.
        //
        // This used to ask `array_key_exists()`, so `{"min":null,"max":null}` — which is
        // what an unfilled range widget serialises — counted as two bounds and compiled
        // `doc.price >= @v && doc.price <= @v` with both binds null. Measured: that
        // selects the records having **no price at all**. "Prices between nothing and
        // nothing" answered "records without a price", plausibly, in `200`.
        $hasMin = ( $init[ FilterParam::MIN ] ?? null ) !== null ;
        $hasMax = ( $init[ FilterParam::MAX ] ?? null ) !== null ;

        // ⚠ The date default (`$defaultBounds`) fills the missing side with "now", which
        // is what makes `min` alone mean "from X until now". It only applies when at
        // least one REAL bound was given: with neither, it used to compile
        // `>= NOW && <= NOW` — a clause that can never match anything.
        $defaultBounds = $defaultBounds && ( $hasMin || $hasMax ) ;

        if ( !$hasMin && !$hasMax && !$defaultBounds )
        {
            return null ; // no bound expressed is no constraint, not an empty condition.
        }

        $left = $this->prepareFilterKey( $init , $docRef , $binds ) ;

        $min = ( $hasMin || $defaultBounds ) ? $resolve( $init[ FilterParam::MIN ] ?? null , $binds ) : null ;
        $max = ( $hasMax || $defaultBounds ) ? $resolve( $init[ FilterParam::MAX ] ?? null , $binds ) : null ;

        return buildBetweenClauses( $left , $min , $max ) ;
    }

    /**
     * Prepares the filter clause with a specific operator.
     *
     * @param array $init
     *
     * @return string
     *
     * @throws RequestValidationException When an operator is supplied that this filter cannot honour.
     */
    protected function prepareFilterComparator( array $init = [] ):string
    {
        return $this->resolveFilterComparator( $init[ FilterParam::OP ] ?? null ) ;
    }

    /**
     * Translates an operator code into its AQL comparator, refusing the ones this filter
     * cannot honour.
     *
     * 🚨 **Reaching this point means the operator was not handled upstream.** The filter
     * types intercept what they can — `sw` / `ew` / `contains` / `regex` on a string,
     * `between` on a string, a number or a date, `distance` on a geo field — and everything
     * else falls through to the infix catalogue. So an operator arriving here that the
     * catalogue does not carry is one of two mistakes, and both used to compile to `==`:
     *
     * - a code that does not exist (`zzz`, `GT`, `>`), plainly a typo ;
     * - a code that exists but not for this field: `{"key":"price","op":"sw","val":12}`
     *   asks for prices *starting with* 12 and used to answer prices *equal to* 12 — a
     *   handful of plausible rows, in `200`, answering a question nobody asked.
     *
     * The second is the dangerous one: an empty page is noticed, a wrong page is not.
     *
     * ⚠ **An absent operator still means equality.** `null` is the documented default and
     * the one case where falling back to `==` is what the caller meant. An empty string is
     * treated the same way rather than refused — an unfilled `<select>` submits one, and
     * that is an absence expressed, not a typo.
     *
     * @param mixed $op The operator code supplied by the caller, if any.
     *
     * @return string The AQL comparator.
     *
     * @throws RequestValidationException When the operator is supplied and cannot be honoured here.
     */
    protected function resolveFilterComparator( mixed $op ) :string
    {
        if ( $op === null || $op === Char::EMPTY )
        {
            return Comparator::EQUAL ;
        }

        $comparator = is_string( $op ) ? FilterComparator::getAlias( $op , null ) : null ;

        if ( $comparator === null )
        {
            throw new RequestValidationException( sprintf
            (
                'Unsupported filter operator "%s". Supported here: %s. The function forms ' .
                '(sw, nsw, ew, new, contains, ncontains, regex, nregex) apply to string filters only, ' .
                'between to string, number and date filters, and distance to geo filters.' ,
                is_string( $op ) ? $op : get_debug_type( $op ) ,
                implode( ', ' , FilterComparator::supported() )
            ) ) ;
        }

        return $comparator ;
    }

    /**
     * Prepares the filter clause with a specific key and document,
     * with optional function transformations via 'alt' parameter.
     *
     * Supports function chaining:
     * - Single function: "alt":"lower"
     * - Multiple functions: "alt":["trim","lower"]
     * - Functions with params: "alt":[["trim",1],"lower"]
     *
     * @param string|array|null $init Filter initialization array
     * @param string $docRef Document reference (default: AQL::DOC)
     *
     * @return string The transformed key expression
     *
     * @throws UnsupportedOperationException
     * @throws ValidationException
     *
     * @example
     * ```php
     * // Simple key
     * prepareFilterKey(['key' => 'name'], 'doc')
     * // Returns: "doc.name"
     *
     * // With single function
     * prepareFilterKey(['key' => 'name', 'alt' => 'lower'], 'doc')
     * // Returns: "LOWER(doc.name)"
     *
     * // With function chain
     * prepareFilterKey(['key' => 'name', 'alt' => ['trim', 'lower']], 'doc')
     * // Returns: "LOWER(TRIM(doc.name))"
     *
     * // With parameters
     * prepareFilterKey(['key' => 'code', 'alt' => [['substring', 0, 3]]], 'doc')
     * // Returns: "SUBSTRING(doc.code, 0, 3)"
     * ```
     */
    protected function prepareFilterKey
    (
        string|array|null $init   = [] ,
        string            $docRef = AQL::DOC ,
        ?array            &$binds = null
    )
    :string
    {
        $key = key( $init[ FilterParam::KEY ] ?? null , $docRef ) ;
        return $this->alterFilterKey( $key , $init , $binds ) ;
    }

    /**
     * Prepare the filter clause with a specific value to evaluates.
     *
     * Binds the raw value, then applies the value-side (right) `alt` chain when
     * one is set (object form `alt:{ key:.. , val:.. }` or `val:true` mirror):
     * - scalar value → the chain wraps the bind placeholder, e.g. `LOWER(@value)`.
     * - array value (e.g. `op:in`) → the chain is mapped over each element via an
     *   inline projection, e.g. `@value[* RETURN LOWER(CURRENT)]`. The single bind
     *   still holds the whole array, so existing binding behavior is preserved.
     *
     * @param array|null $init
     * @param array|null $binds
     *
     * @return string
     *
     * @throws BindException
     * @throws UnsupportedOperationException
     * @throws ValidationException
     */
    protected function prepareFilterValue( ?array $init = [] , ?array &$binds = null ):string
    {
        $value = $init[ FilterParam::VAL ] ?? null ;
        $bound = $this->bind( $value , $binds ) ;

        [ , $valChain ] = resolveAltSides( requestAlt( $init[ FilterParam::ALT ] ?? null ) ) ;

        if ( $valChain === null )
        {
            return $bound ;
        }

        $init[ Arango::BINDER ] = $this->binder( $binds ) ;

        if ( is_array( $value ) )
        {
            return arrayMap( $bound , alterExpression( Clause::CURRENT , $valChain , $init ) ) ;
        }

        return alterExpression( $bound , $valChain , $init ) ;
    }
}