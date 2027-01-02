<?php

namespace oihana\arango\models\traits;

use ReflectionException;

use oihana\arango\clients\collection\enums\CollectionField;
use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\DiffKind;
use oihana\arango\db\enums\DiffStatus;
use oihana\arango\db\results\DiffReport;
use oihana\arango\enums\Field;
use oihana\arango\models\Edges;
use oihana\enums\Char;

use function oihana\arango\models\helpers\declarations\hydratedKeys;
use function oihana\arango\models\helpers\declarations\ignoredAlters;
use function oihana\arango\models\helpers\declarations\misplacedKeys;
use function oihana\arango\models\helpers\declarations\schemaClasses;
use function oihana\arango\models\helpers\declarations\servedKeys;
use function oihana\arango\models\helpers\declarations\undeclaredRelations;
use function oihana\arango\models\helpers\declarations\unknownKeys;
use function oihana\arango\models\helpers\declarations\unknownTreatments;
use function oihana\arango\models\helpers\declarations\unknownTypes;
use function oihana\arango\models\helpers\declarations\unresolvedCascades;
use function oihana\arango\models\helpers\declarations\unresolvedRelations;
use function oihana\arango\models\helpers\declarations\unscopedRelations;

/**
 * The model-level structure health check — the `doctor` of a model.
 *
 * A model *declares* its desired structure through its DI definition: a
 * collection (`AQL::COLLECTION` + type), indexes (`AQL::INDEXES`) and
 * optionally an ArangoSearch View (`AQL::VIEW`). The lazy provisioning
 * only ever **creates what is missing at first boot** — it never updates
 * anything afterwards, so editing a declaration leaves every existing
 * environment silently out of date (an added index is never created, an
 * added View field is never indexed).
 *
 * This trait closes that gap with two explicit operations:
 *
 * - {@see diagnose()} answers "does the server still match what this model
 *   declares?" — read-only, one {@see DiffReport} per structure object;
 * - {@see repair()} reconciles the server with the declarations — creates
 *   what is missing, resynchronizes the View, and (only when forced)
 *   rebuilds drifted indexes.
 *
 * Both are meant to be run at deployment time (the `doctor` action of
 * `command:arangodb` calls them on every configured model), not on the
 * request path.
 *
 * @package oihana\arango\models\traits
 * @author  Marc Alcaraz (ekameleon)
 * @since   1.2.0
 */
trait DoctorTrait
{
    /**
     * Compares everything this model declares with the server state,
     * without touching anything — the read-only half of {@see repair()}.
     *
     * The returned list carries one {@see DiffReport} per declared
     * structure object, in dependency order:
     *
     * 1. the **collection** ({@see DiffKind::COLLECTION}) — existence and
     *    type (`2` document / `3` edge);
     * 2. the **declared indexes** ({@see DiffKind::INDEXES}, only when the
     *    model declares `AQL::INDEXES`) — one aggregated report: missing
     *    indexes, definition drifts (immutable → drop + recreate required),
     *    server indexes that are no longer declared;
     * 3. the **View** ({@see DiffKind::VIEW}, only when the model declares
     *    an `AQL::VIEW` block) — the {@see SearchTrait::viewDiff()} report
     *    with its declaration-coherence checks ;
     * 4. each **class that does not exist** ({@see DiffKind::SCHEMA}) — a
     *    {@see DiffStatus::INVALID} report by name `AQL::SCHEMA` gives and PHP
     *    cannot find : the documents are then served as plain objects.
     *
     * The report of the collection also carries **notes** ({@see DiffReport::$notes}),
     * read in the declarations alone : the fields the class does not declare, which
     * every answer loses, the fields that ask for a treatment that does not exist,
     * the keys nothing reads, the types of filter and of facet that do not exist,
     * the relations whose model is not found, those a field asks for and nothing
     * declares, and the relations that lead to a model with conditions without any
     * of their own. The server has nothing to do with them : a note is not a drift.
     *
     * A model without a collection resolves to a single
     * {@see DiffStatus::INVALID} report; without a database to a single
     * {@see DiffStatus::UNREACHABLE} report.
     *
     * @return DiffReport[] One report per declared structure object.
     *
     * @throws ReflectionException When a declared {@see \oihana\arango\db\options\indexes\IndexOptions} cannot be serialised.
     */
    public function diagnose() :array
    {
        if( empty( $this->collection ) )
        {
            return [ new DiffReport( Char::EMPTY , DiffStatus::INVALID , [ 'declaration : no collection' ] , kind : DiffKind::COLLECTION ) ] ;
        }

        if( $this->arangodb === null )
        {
            return [ new DiffReport( $this->collection , DiffStatus::UNREACHABLE , [ 'no database available' ] , kind : DiffKind::COLLECTION ) ] ;
        }

        $reports = [ $this->withDeclarationNotes( $this->arangodb->collectionDiff( $this->collection , $this->type ) ) ] ;

        if( !empty( $this->indexes ) )
        {
            $reports[] = $this->arangodb->indexesDiff( $this->collection , $this->indexes ) ;
        }

        if( is_array( $this->view ) )
        {
            $reports[] = $this->viewDiff() ;
        }

        return [ ...$reports , ...$this->unknownClasses() ] ;
    }

    /**
     * Reconciles the server with everything this model declares — the
     * acting half of {@see diagnose()}:
     *
     * 1. a missing **collection** is created with its declared type and its
     *    declared indexes (exactly what the lazy provisioning would do);
     * 2. missing **indexes** are created on an existing collection — the
     *    case the lazy provisioning never covers; a *drifted* index is only
     *    rebuilt (drop + recreate) when `$force` is true, because the
     *    rebuild opens a window where queries lose the index and a unique
     *    index may fail to recreate over duplicated data;
     * 3. the **View** is created or resynchronized through
     *    {@see SearchTrait::viewSync()} (`updateProperties()` ; a
     *    search is empty, then partial, until the server has finished).
     *
     * {@see DiffStatus::INVALID} and {@see DiffStatus::UNREACHABLE} reports
     * are never acted on; a drifted collection *type* is never repaired
     * (recreating a collection means losing its documents — that is a
     * migration, not a repair). A class that does not exist and the notes are
     * reported as {@see diagnose()} does : they are corrected in the code.
     *
     * @param bool $force Allow the drop + recreate of drifted indexes.
     *
     * @return DiffReport[] The {@see diagnose()} reports, with `$applied` set on every object actually created or updated.
     *
     * @throws ReflectionException When a declared {@see \oihana\arango\db\options\indexes\IndexOptions} cannot be serialised.
     */
    public function repair( bool $force = false ) :array
    {
        if( empty( $this->collection ) || $this->arangodb === null )
        {
            return $this->diagnose() ;
        }

        $collection = $this->arangodb->collectionDiff( $this->collection , $this->type ) ;

        if( $collection->status === DiffStatus::MISSING )
        {
            $applied = $this->collectionCreate( $this->collection , [ CollectionField::TYPE => $this->type ] ) ;

            $collection = new DiffReport( $collection->name , $collection->status , $collection->changes , $applied , DiffKind::COLLECTION ) ;
        }

        $reports = [ $this->withDeclarationNotes( $collection ) ] ;

        if( !empty( $this->indexes ) )
        {
            $reports[] = $this->arangodb->indexesSync( $this->collection , $this->indexes , $force ) ;
        }

        if( is_array( $this->view ) )
        {
            $reports[] = $this->viewSync() ;
        }

        return [ ...$reports , ...$this->unknownClasses() ] ;
    }

    /**
     * Reports each class of `AQL::SCHEMA` that does not exist.
     *
     * @return DiffReport[] One {@see DiffStatus::INVALID} report by missing class.
     */
    private function unknownClasses() :array
    {
        $missing = array_filter( schemaClasses( $this->schema ) , fn( string $class ) :bool => !class_exists( $class ) ) ;

        return array_map
        (
            fn( string $class ) :DiffReport => new DiffReport
            (
                $class ,
                DiffStatus::INVALID ,
                [ 'the class does not exist : the documents are served as plain objects' ] ,
                kind : DiffKind::SCHEMA
            ) ,
            array_values( $missing )
        ) ;
    }

    /**
     * Adds to the report of the collection what the declarations of the model leave to be checked.
     *
     * @param DiffReport $report The report of the collection.
     *
     * @return DiffReport The same report, with its notes.
     *
     * @throws ReflectionException
     */
    private function withDeclarationNotes( DiffReport $report ) :DiffReport
    {
        $notes = [] ;

        foreach ( array_filter( schemaClasses( $this->schema ) , class_exists( ... ) ) as $class )
        {
            $dropped = array_diff( servedKeys( $this ) , hydratedKeys( $class , $this->hydration ) ) ;

            if ( $dropped !== [] )
            {
                $notes[] = sprintf( '%s does not declare %s : dropped from every document built with this class' , $class , implode( ', ' , $dropped ) ) ;
            }
        }

        foreach ( unknownTreatments( $this ) as $path => $filter )
        {
            $notes[] = sprintf( '%s asks for the treatment "%s", which does not exist : the value is served as it is stored' , $path , $filter ) ;
        }

        foreach ( ignoredAlters( $this ) as $path => $filter )
        {
            $notes[] = sprintf( '%s has the key "%s", which the treatment "%s" does not read' , $path , Field::ALTERS , $filter ) ;
        }

        foreach ( unknownKeys( $this ) as $path => $keys )
        {
            $notes[] = sprintf
            (
                '%s has the %s "%s", which nothing reads' ,
                $path === Char::EMPTY ? 'the model' : $path ,
                count( $keys ) > 1 ? 'keys' : 'key' ,
                implode( '", "' , $keys )
            ) ;
        }

        $misplaced = misplacedKeys( $this ) ;

        if ( $misplaced !== [] )
        {
            $notes[] = sprintf
            (
                'the model has the %s "%s", which it does not read' ,
                count( $misplaced ) > 1 ? 'keys' : 'key' ,
                implode( '", "' , $misplaced )
            ) ;
        }

        foreach ( unknownTypes( $this ) as $path => $type )
        {
            $notes[] = $type === Char::EMPTY
                     ? sprintf( '%s has no type' , $path )
                     : sprintf( '%s has the type "%s", which does not exist' , $path , $type ) ;
        }

        foreach ( [ ...unresolvedRelations( $this ) , ...unresolvedCascades( $this ) ] as $path => $reference )
        {
            $notes[] = $reference === Char::EMPTY
                     ? sprintf( '%s leads to no model' , $path )
                     : sprintf( '%s leads to the model "%s", which is not found' , $path , $reference ) ;
        }

        $resolve = $this->edges[ AQL::RESOLVE ] ?? [] ;

        if ( !is_array( $resolve ) || !array_is_list( $resolve ) )
        {
            $notes[] = sprintf( '%s.%s is not a list : the models it names are not read' , AQL::EDGES , AQL::RESOLVE ) ;
        }

        if ( $this instanceof Edges && $this->unknownPurge !== null )
        {
            $notes[] = sprintf( '%s has the value "%s", which does not exist : nothing is purged' , AQL::PURGE , $this->unknownPurge ) ;
        }

        foreach ( undeclaredRelations( $this ) as $path => $registry )
        {
            $notes[] = sprintf( '%s asks for a relation that %s does not declare' , $path , $registry ) ;
        }

        foreach ( unscopedRelations( $this->edges ?? [] , $this->joins ?? [] , $this->container ) as $path => $collection )
        {
            $notes[] = sprintf( '%s leads to %s, whose model has conditions, and declares none : it may serve documents they leave out' , $path , $collection ) ;
        }

        return new DiffReport( $report->name , $report->status , $report->changes , $report->applied , $report->kind , $notes ) ;
    }
}
