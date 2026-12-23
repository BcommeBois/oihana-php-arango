<?php

namespace oihana\arango\models\enums;

use oihana\arango\enums\Arango;
use oihana\reflect\traits\ConstantsTrait;

/**
 * What happens to a `?group=` aggregate whose field is **absent** from the model's
 * {@see Arango::AGGREGATABLE} whitelist.
 *
 * Both halves of a group spec are closed until declared: `by` (the dimensions)
 * through {@see Arango::GROUPABLE}, `agg` (the aggregates) through
 * {@see Arango::AGGREGATABLE}. A `MAX` returns a whole value of its field, so an
 * undeclared one could hand over what the projection hides; and an aggregate over a
 * field no document carries is not an error in AQL — `SUM(null)` is `0` — so the
 * answer comes back well-formed, in `200`, and wrong. This policy says what an
 * undeclared aggregate meets.
 *
 * ```php
 * new Documents( $container ,
 * [
 *     Arango::COLLECTION          => 'measures' ,
 *     Arango::AGGREGATABLE        => [ 'speed' => 'speed.value' , 'weight' ] ,
 *     Arango::AGGREGATABLE_POLICY => AggregatablePolicy::STRICT ,
 * ]) ;
 * ```
 *
 * The default is {@see AggregatablePolicy::DROP}, whether a whitelist is declared
 * or not: a model that declares no aggregate serves none.
 *
 * 🚨 Whatever the policy, it gates the **whitelist only**, never the permission gate:
 * a whitelisted field refused by `Field::REQUIRES` is always dropped in silence, even
 * under {@see AggregatablePolicy::STRICT}. An error naming a protected field would
 * tell the client that field exists — the very oracle the gate is there to close.
 *
 * @package oihana\arango\models\enums
 * @since   1.6.0
 * @author  Marc Alcaraz
 */
class AggregatablePolicy
{
    use ConstantsTrait ;

    /**
     * The aggregate is **dropped** from the response, like an undeclared grouping
     * dimension. The rest of the group survives untouched — dimensions, count, and
     * the group sort (which never references a variable the `COLLECT` did not emit).
     *
     * The default. Suited to a public API, where a missing column is seen at once.
     */
    public const string DROP = 'drop' ;

    /**
     * The aggregate **passes**, on its raw field path. A declared alias still
     * resolves, so the whitelist works as a pure `publicKey => fieldPath` mapping
     * with no gate — the migration ramp for a surface that wants the aliases before
     * it can afford to close the door.
     *
     * 🚨 The permission gate reads the path and what is above it, never what is
     * below: the parent of a locked field is served with that field in it, and so is
     * a field the projection does not declare. Only for a model that hides nothing.
     */
    public const string OPEN = 'open' ;

    /**
     * The query **fails** with a `ValidationException` naming the refused token.
     * Suited to an internal API, where a plain refusal beats a plausible zero.
     */
    public const string STRICT = 'strict' ;
}
