<?php

namespace oihana\arango\models\traits\aql;

use oihana\arango\enums\Arango;

/**
 * Reads the **AQL predicates** a write adds to its own `FILTER`.
 *
 * Shared by the writes of a whole document ({@see PrepareDocumentTrait}) and by the writes of an embedded array
 * ({@see \oihana\arango\models\traits\DocumentsArrayTrait}), so that {@see Arango::CONDITIONS} means the same thing on both.
 *
 * @package oihana\arango\models\traits\aql
 * @author  Marc Alcaraz (ekameleon)
 */
trait AqlConditionsTrait
{
    /**
     * Resolves the **AQL predicates** a write adds to its `FILTER`, from
     * {@see Arango::CONDITIONS} — the same key, and the same meaning, as every read
     * of the model and as `delete()`.
     *
     * This is what makes a write conditional: an `UPDATE` / `REPLACE` narrowed by the
     * caller's predicate matches nothing when the document does not meet it, so
     * it writes nothing and `RETURN NEW` yields null.
     *
     * Only the **strings** are kept. During the deprecation window the key can still
     * carry the write-side callables, which belong to {@see PrepareDocumentTrait::resolveOmitWhen()}
     * and would break `predicates()` if they reached the `FILTER`. Once the deprecation
     * is removed the filter becomes unnecessary and the key can be spread as-is,
     * exactly like the reads do.
     *
     * @param array $init The write configuration.
     *
     * @return array The AQL predicate strings to append to the write's FILTER.
     */
    protected function resolveAqlConditions( array $init ) :array
    {
        $conditions = $init[ Arango::CONDITIONS ] ?? [] ;
        return is_array( $conditions ) ? array_values( array_filter( $conditions , 'is_string' ) ) : [] ;
    }
}
