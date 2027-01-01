<?php

namespace oihana\arango\models\helpers\joins;

use Exception;
use ReflectionException;
use UnexpectedValueException;

use Psr\Container\ContainerInterface;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\db\enums\AQL;
use oihana\arango\models\Documents;
use oihana\exceptions\UnsupportedOperationException;

use org\schema\constants\Schema;

use function oihana\arango\db\functions\arrays\first;
use function oihana\arango\db\functions\isArray;
use function oihana\arango\db\functions\notNull;
use function oihana\arango\db\helpers\aqlArray;
use function oihana\arango\db\helpers\aqlFields;
use function oihana\arango\db\helpers\aqlSafeArray;
use function oihana\arango\db\helpers\fields\resolveWhenElse;
use function oihana\arango\db\operations\aqlFilter;
use function oihana\arango\db\operations\aqlFor;
use function oihana\arango\db\operations\aqlLet;
use function oihana\arango\db\operations\aqlLimit;
use function oihana\arango\db\operations\aqlReturn;
use function oihana\arango\db\operators\equal;
use function oihana\arango\db\operators\in;
use function oihana\arango\db\operators\ternary;
use function oihana\arango\models\helpers\authorizeRelationFields;
use function oihana\arango\models\helpers\buildVariables;
use function oihana\arango\models\helpers\enterRelation;
use function oihana\arango\models\helpers\getDocuments;
use function oihana\arango\models\helpers\linkedFields;
use function oihana\core\strings\betweenBraces;
use function oihana\core\strings\betweenBrackets;
use function oihana\core\strings\betweenParentheses;
use function oihana\core\strings\compile;
use function oihana\core\strings\key;
use function oihana\core\strings\randomKey;

/**
 * Builds the inner AQL join sub-query body — everything a join `LET` wraps, WITHOUT the enclosing `LET name = ( … )`.
 *
 * The returned string is the compiled body:
 * ```
 * FOR doc_join IN collection [<nested LETs>] FILTER … [SORT …] RETURN …
 * ```
 * {@see buildJoinVariable()} wraps it into `LET name = ( … )` for a regular
 * join, while {@see buildPolymorphicJoinVariable()} wraps several such bodies
 * into a single `APPEND( ( … ) , ( … ) )` array so the collection can vary
 * with a discriminator field.
 *
 * Extracting this body from {@see buildJoinVariable()} lets a polymorphic join
 * reuse the whole join machinery (filtering, sorting, skinning, nested edges /
 * joins, definition-level gating) per branch. The only addition over the
 * historical logic is `$extraConditions`, a list of ready-made AQL predicates
 * (typically the discriminator guard) prepended to the branch filter.
 *
 * ### A list join that keeps what it cannot resolve — `Field::ELSE`
 *
 * A list join returns the documents it FINDS, in place of the stored list : a reference
 * whose document the target does not hold drops out of the answer. With a `Field::ELSE`
 * on the field, the list is walked element by element instead, and keeps its stored order :
 *
 * ```
 * FOR item IN ( IS_ARRAY( doc.refs ) ? doc.refs : [] )
 *     LET doc_join_hit = FIRST( ( FOR doc_join IN @@collection FILTER doc_join._key == item._key LIMIT 1 RETURN { … } ) )
 *     RETURN NOT_NULL( doc_join_hit , item )
 * ```
 *
 * Each element is looked up by equality — the primary index when the key is `_key`.
 * The key of an element is the part of `Arango::PROPERTY` after its expansion
 * (`'[*]._key'` → `item._key`) ; with no expansion the elements are the keys.
 *
 * ### `Arango::CONDITIONS` — restricting which joined documents are kept
 *
 * The definition may carry extra predicates, appended to the key match. Two shapes:
 * a plain **array** of AQL predicate strings, or — the useful one — a **callable**
 * returning such an array. The callable receives three arguments, always:
 *
 * ```php
 * Arango::CONDITIONS => fn( string $join , string $parent , array $init ) :array =>
 *     [ $join . '.active == true' ] ,
 * ```
 * 1. `$join`   — the generated loop variable (a `randomKey`, so it cannot be hardcoded);
 * 2. `$parent` — the enclosing document reference, to compare against the parent;
 * 3. `$init`   — the request-level init. **Contractual keys only**:
 *    `Arango::AUTHORIZER`, `AQL::SKIN` and `Arango::BINDS`; the rest is internal.
 *
 * **Declare only the parameters you need.** PHP discards the surplus handed to a
 * userland callable, so a one- or two-parameter closure keeps working untouched. An
 * object method or an invokable is accepted too.
 *
 * Returning `[]` emits **no** predicate, which is how a scope stays inert outside an
 * HTTP request (a CLI run has no authorizer): the query is then byte-for-byte the
 * unrestricted one, and no bind is required. A non-array return raises.
 *
 * ⚠️ A bind referenced **as text** inside a predicate (`… NOT IN @hidden`) cannot be
 * discovered by the optional-bind pruning of `prepareAndExecute()`, which looks for
 * `aqlBindRef()` objects. If a skin can drop this join, name that bind explicitly in
 * the 4th argument of `prepareAndExecute()`, or ArangoDB rejects the whole query.
 *
 * @param string|null            $name       The logical name of the join relation — used to skin the
 *                                            projection and to prefix the generated variable names of
 *                                            nested relations. Also the default parent key path when
 *                                            `$keyPath` is null.
 * @param array                  $definition Configuration array for the join — same keys as
 *                                           {@see buildJoinVariable()} (`AQL::MODEL`, `AQL::FIELDS`,
 *                                           `Arango::KEY`, `Arango::PROPERTY`, `Arango::CONDITIONS`, …).
 * @param string                 $docRef     The AQL variable name of the main document reference.
 * @param ContainerInterface|null $container Optional DI container used to resolve models.
 * @param array                  $init       Optional associative array used for variable initialization.
 * @param bool|null              $isArray    If true, the join key is treated as an array of keys (`IN`) ; if false, as
 *                                            one key (`==`). Null when no field says which : the stored value tells,
 *                                            a list gives its keys and any other value is one key.
 * @param array                  $extraConditions Ready-made AQL predicate strings prepended to the
 *                                                 branch filter, right after the key match (e.g. the
 *                                                 discriminator guard of a polymorphic join).
 * @param string|null            $keyPath    The parent key path used to match the join, absolute from
 *                                            `$docRef` (e.g. `selector.providerId` → `doc.selector.providerId`).
 *                                            Null falls back on `$name`, keeping the historical
 *                                            "output name = key path" behaviour. Decoupling it from
 *                                            `$name` lets `Arango::SOURCE` anchor the key elsewhere and
 *                                            keeps nested-variable prefixes free of the (possibly dotted)
 *                                            key path. A polymorphic branch passes the shared key path here.
 * @param mixed                  $else      The `Field::ELSE` of a LIST join (`$isArray`), or null. When set, the
 *                                            list is resolved ELEMENT BY ELEMENT, in its stored order : each element
 *                                            becomes its joined document, or — when the target holds none — what
 *                                            `$else` says, read on the element (`true` : the element as stored ;
 *                                            `[ Field::PROPERTY => 'id' ]` : one of its attributes ; anything else : a
 *                                            literal). Ignored on a single join, whose fallback is projected by
 *                                            {@see aqlFields()}. Refused with an `Arango::SORT` (see below).
 *
 * @return string The compiled join sub-query body (no `LET`, no enclosing parentheses).
 *
 * @throws Exception                   If a traversal or join cannot be built properly.
 * @throws ContainerExceptionInterface If the Documents model cannot be resolved from the container.
 * @throws NotFoundExceptionInterface  If the Documents model cannot be found in the container.
 * @throws ReflectionException         If a nested projection or relation fails reflection.
 * @throws UnexpectedValueException    If $name is empty, the model is invalid, collection not set,
 *                                     CONDITIONS does not return an array, or the relation
 *                                     leads back to itself ({@see enterRelation()}).
 * @throws UnsupportedOperationException If a list join resolved element by element declares a sort, or if its
 *                                       property expands more than one list.
 */
function buildJoinSubquery
(
    ?string             $name            ,
    array               $definition      = [] ,
    string              $docRef          = AQL::DOC ,
    ?ContainerInterface $container        = null ,
    array               $init            = [] ,
    ?bool               $isArray         = false ,
    array               $extraConditions = [] ,
    ?string             $keyPath         = null ,
    mixed               $else            = null ,
)
: string
{
    if( empty( $name ) )
    {
        throw new UnexpectedValueException( __FUNCTION__ . ' failed, the name of the join attribute not must be null or empty.' ) ;
    }

    $documents = getDocuments( $definition[ AQL::MODEL ] ?? null , $container ) ;
    if( !( $documents instanceof Documents ) )
    {
        throw new UnexpectedValueException( __FUNCTION__ . ' failed, the model reference must be an instance of Documents.' ) ;
    }

    $collection = $documents->collection ;
    if( empty( $collection ) )
    {
        throw new UnexpectedValueException( __FUNCTION__ . ' failed, the edge collection not must be null or empty.' ) ;
    }

    $init = enterRelation( $name , $definition , $init ) ;

    // The relations of the target model, unless the definition declares its own — as an edge does.
    $edges    = !empty( $definition[ AQL::EDGES ] ) ? $definition[ AQL::EDGES ] : ( $documents->edges ?? [] ) ;
    $joins    = !empty( $definition[ AQL::JOINS ] ) ? $definition[ AQL::JOINS ] : ( $documents->joins ?? [] ) ;
    $key      = $definition[ AQL::KEY      ] ?? Schema::_KEY ;
    $property = $definition[ AQL::PROPERTY ] ?? null ; // string or array
    $skin     = $definition[ AQL::SKIN     ] ?? $init[ AQL::SKIN ] ?? null ; // Fall back on the request-level skin from $init so a join projection can vary with `?skin=...` (sub-fields opt in via Field::SKINS).

    $subVariables = [] ;

    $docJoin = randomKey( AQL::DOC_JOIN ) ;
    $itemRef = randomKey( AQL::ITEM ) ;

    // The key path (racine of the match) is decoupled from $name: $name still
    // prefixes the nested-relation variable names below (prepareQueryFields),
    // while $keyPath — when supplied by Arango::SOURCE or a polymorphic branch —
    // anchors the match elsewhere in the document. Null keeps the historical
    // "output name = key path" behaviour (doc.<name>).
    $anchor = key( $keyPath ?? $name , $docRef ) ;

    // Null : no field says whether the value is a key or a list of keys, the filter below reads both.
    $isList = $isArray !== false ;

    // A list join reads its keys through joinKeyPaths() : an expansion in the property
    // (`'[*]._key'`) splits the list from the key each element carries. A single join
    // appends the property as it always did.
    [ $docKey , $listPath , $itemKey ] = $isList
                                       ? joinKeyPaths( $anchor , $property )
                                       : [ $property === null ? $anchor : key( $property , $anchor ) , null , null ] ;

    $perElement = $isArray && $else !== null ;

    // 🚨 A list resolved element by element keeps the order it is STORED in : a sort
    // over a mix of joined documents and of references left as stored has no safe
    // meaning — the references do not carry the attributes the sort reads.
    if ( $perElement && isset( $definition[ AQL::SORT ] ) )
    {
        throw new UnsupportedOperationException
        (
            __FUNCTION__ . " failed, the join '" . $name . "' declares both a sort and a Field::ELSE : a list that keeps what it cannot resolve keeps its stored order."
        ) ;
    }

    $for = aqlFor([ AQL::DOC_REF => $docJoin , AQL::IN => $collection ]);

    $conditions = resolveJoinConditions( $definition , $docJoin , $docRef , $init ) ;

    // The discriminator guard (and any other injected predicate) sits right
    // after the key match, before the definition-level CONDITIONS.
    $conditions = [ ...$extraConditions , ...$conditions ] ;

    if( $perElement )
    {
        // FOR doc_join IN @@collection
        // FILTER doc_join._key == item._key
        // LIMIT 1
        // RETURN doc_join
        $filter = aqlFilter
        ([
            equal( key( $key , $docJoin ) , $itemKey === null ? $itemRef : key( $itemKey , $itemRef ) ) ,
            ...$conditions
        ]) ;
    }
    else if( $isList )
    {
        // FOR doc_join IN @@collection
        // FILTER doc_join._key IN ( IS_ARRAY( doc_ref.name ) ? doc_ref.name : [] )
        // When no field says it is a list, a value that is not one is a key : … : [ doc_ref.name ] )
        // RETURN doc_join
        $filter = aqlFilter
        ([
            in
            (
                key( $key , $docJoin ) ,
                betweenParentheses( ternary( isArray( $docKey ) , $docKey , $isArray === null ? betweenBrackets( $docKey ) : aqlArray() ) ) ,
            )
            ,
            ...$conditions
        ]) ;
    }
    else
    {
        // FOR doc_join IN @@collection
        // FILTER doc_join._key == doc_ref.name
        // RETURN doc_join
        $filter = aqlFilter
        ([
            equal( key( $key  , $docJoin ) , $docKey ) ,
            ...$conditions
        ]) ;
    }

    // The fields of the definition for this skin, or those of the target model, without
    // what the caller may not read. An empty list is an empty object, not the whole document.
    $fields = linkedFields( $definition , $documents , $skin , $name , $init ) ;

    if( $fields !== null )
    {
        // Definition-level gating: purge the relation markers whose nested
        // definition is denied BEFORE the `LET` walk (buildVariables) and the
        // projection walk (aqlFields), which share this fields array.
        $fields = authorizeRelationFields( $fields , $edges , $joins , $init ) ;

        buildVariables
        (
            $subVariables ,
            $fields ,
            $edges ,
            $joins ,
            $container ,
            $docJoin ,
            $init
        ) ;
        $return = aqlReturn( betweenBraces( aqlFields( $fields , $docJoin , $container , $init ) ) ) ;
    }
    else
    {
        $return = aqlReturn( $docJoin ) ;
    }

    if( $perElement )
    {
        // FOR item IN ( IS_ARRAY( doc.refs ) ? doc.refs : [] )
        //   LET hit = FIRST( ( FOR doc_join IN @@collection FILTER … LIMIT 1 RETURN … ) )
        //   RETURN NOT_NULL( hit , item )
        $hitRef = $docJoin . '_hit' ;

        return compile
        ([
            aqlFor( [ AQL::DOC_REF => $itemRef , AQL::IN => aqlSafeArray( $listPath ) ] ) ,
            aqlLet( $hitRef , first( betweenParentheses( compile( [ $for , $subVariables , $filter , aqlLimit( 1 ) , $return ] ) ) ) ) ,
            aqlReturn( notNull( $hitRef , $else === true ? $itemRef : resolveWhenElse( $else , $itemRef ) ) ) ,
        ]) ;
    }

    $sort = $isList ? sortJoinVariable( $definition , $docJoin ) : null ;

    return compile( [ $for , $subVariables , $filter , $sort , $return ] ) ;
}
