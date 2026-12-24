<?php

namespace oihana\arango\db\results;

use oihana\arango\db\enums\DiffKind;
use oihana\arango\db\enums\DiffStatus;

/**
 * The typed result of a declaration ↔ server comparison for one structure
 * object — a collection, the declared indexes of a collection, or an
 * ArangoSearch View ({@see DiffKind}).
 *
 * Produced by the diff primitives (`collectionDiff()` / `indexesDiff()` /
 * `viewDiff()`) and returned by their sync counterparts with `$applied`
 * set when something was actually created or updated. The model-level
 * `diagnose()` / `repair()` and the `doctor` command aggregate lists of
 * these reports.
 *
 * `$changes` carries one human-readable line per detected difference
 * (e.g. `places.fields.description : not indexed on the server`), empty
 * when the object is {@see DiffStatus::IN_SYNC}.
 *
 * `$notes` carries what is worth a look and is no difference : a report keeps
 * its status, whatever its notes say.
 *
 * A sync may settle a part of the differences only — an index created, another
 * one refused by the server. `$repaired` then tells what was done, `$remaining`
 * what is left and why, and {@see settled()} answers for the whole.
 *
 * @package oihana\arango\db\results
 * @author  Marc Alcaraz (ekameleon)
 * @since   1.2.0
 */
readonly class DiffReport
{
    /**
     * @param string             $name      The name of the object the report is about (View name, collection name, …).
     * @param string             $status    One of the {@see DiffStatus} constants.
     * @param array<int, string> $changes   One line per difference, error or warning — empty when in sync.
     * @param bool               $applied   Whether the sync counterpart actually created or updated the object, or a part of it.
     * @param string             $kind      The kind of object — one of the {@see DiffKind} constants.
     * @param array<int, string> $notes     One line per remark, which changes neither the status nor the exit code.
     * @param array<int, string> $repaired  One line per part the sync created or rebuilt.
     * @param array<int, string> $remaining One line per difference the sync leaves, with its reason when it failed.
     */
    public function __construct
    (
        public string $name ,
        public string $status ,
        public array  $changes   = [] ,
        public bool   $applied   = false ,
        public string $kind      = DiffKind::VIEW ,
        public array  $notes     = [] ,
        public array  $repaired  = [] ,
        public array  $remaining = [] ,
    )
    {
    }

    /**
     * Returns true when the object matches its declaration ({@see DiffStatus::IN_SYNC}).
     *
     * @return bool
     */
    public function inSync() : bool
    {
        return $this->status === DiffStatus::IN_SYNC ;
    }

    /**
     * Returns true when nothing is left to repair : the object matched its
     * declaration, or the sync settled every difference.
     *
     * @return bool
     *
     * @since 1.12.0
     */
    public function settled() : bool
    {
        return $this->inSync() || ( $this->applied && $this->remaining === [] ) ;
    }
}
