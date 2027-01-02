<?php

namespace oihana\arango\models\traits\aql;

use Closure;
use DateInvalidTimeZoneException;
use DateMalformedStringException;
use InvalidArgumentException;

use oihana\arango\db\enums\AQL;
use oihana\arango\db\enums\EmptyObject;
use oihana\arango\db\enums\Operation;
use oihana\arango\db\enums\OverwriteMode;
use oihana\arango\enums\Arango;
use oihana\core\options\CompressOption;
use oihana\enums\Char;
use oihana\exceptions\BindException;

use org\schema\constants\Schema;

use function oihana\arango\db\functions\dates\dateISO8601;
use function oihana\arango\db\functions\document;
use function oihana\arango\db\functions\documents\keep;
use function oihana\arango\db\functions\documents\merge;
use function oihana\arango\db\functions\notNull;
use function oihana\arango\db\helpers\aqlDocument;
use function oihana\arango\db\operators\equal;
use function oihana\arango\db\operators\ternary;
use function oihana\core\accessors\ensureKeyValue;
use function oihana\core\arrays\compress;
use function oihana\core\date\now;
use function oihana\core\objects\toAssociativeArray;
use function oihana\core\strings\key;
use function oihana\core\strings\keyValue;
use function oihana\core\strings\lower;

/**
 * This trait contains methods to prepare a document in the insert/update/replace/upsert methods.
 */
trait PrepareDocumentTrait
{
    use AqlConditionsTrait ,
        BindTrait          ;

    /**
     * The deprecation logged when a write still carries its compression predicates
     * under the shared `Arango::CONDITIONS` key.
     */
    public const string OMIT_WHEN_DEPRECATION = 'Arango::CONDITIONS carrying callables on a write is deprecated, use Arango::OMIT_WHEN — the key means AQL predicates everywhere else.' ;

    /**
     * Refuses a write that gives no document. The public methods call it before they tell their listeners : a `before…` signal
     * announces a write, and there is none to announce here.
     *
     * @param mixed  $doc       The document to write, as the call gives it.
     * @param string $operation The operation, for the message (e.g., `Operation::INSERT`).
     *
     * @return void
     *
     * @throws InvalidArgumentException When the document is not a non-empty string, an object, or an array.
     */
    protected function assertWritableDocument( mixed $doc , string $operation ) :void
    {
        if( is_array( $doc ) || is_object( $doc ) || ( is_string( $doc ) && $doc !== Char::EMPTY ) )
        {
            return ;
        }

        throw new InvalidArgumentException
        (
            $operation . ' failed, the `doc` option must be a non-empty string, an object, or an associative array.'
        ) ;
    }

    /**
     * Prepares the document clause for a write operation (INSERT, UPDATE, REPLACE, UPSERT).
     *
     * This method processes a document (array, object, or AQL string) to transform it into a usable AQL string.
     * It also handles the automatic addition of `created` and `modified` fields, and binds the values to query variables.
     * An `INSERT` keeps the `created` the document gives : a copy was created where it comes from. `modified` is always the date of the write.
     * The counter of an embedded array the document gives is its length ({@see \oihana\arango\models\traits\DocumentsArrayTrait::countArrays()}).
     *
     * @param mixed      $doc        The document to prepare (associative array, object, or AQL string).
     * @param string     $operation  The current operation (e.g., `Operation::UPDATE`, `Operation::INSERT`, `Operation::REPLACE`, `Operation::SEARCH`).
     * @param array      $binds      The binds array, passed by reference to be modified.
     * @param array|null $removeKeys An array of attributes to remove keys from the document.
     * @param array|null $conditions One or more callback conditions: fn(mixed $value): bool.
     *                               If null, the null properties (object) and keys (array) are unset.
     *                               If [], the document is not compressed.
     * @param Closure|null $ensure   A callback function to ensure some attributes in the final document clause {@see ensureKeyValue()}
     * @param bool       $touch      Whether the clause stamps the housekeeping dates (default `true`).
     *                               When `false`, nothing is stamped : the document carries its own
     *                               `created` / `modified` — what a replication or an import needs,
     *                               since a record copied from another system is not *modified* by
     *                               being copied ({@see \oihana\arango\enums\Arango::TOUCH}).
     * @param string|null $former    The variable of the document a `REPLACE` overwrites. Its `created` is kept, unless the
     *                               new document gives one or `$touch` is `false`.
     * @param string|null $overwriteMode The mode of an `INSERT` that may write a document already stored ({@see OverwriteMode::UPDATE} or
     *                               {@see OverwriteMode::REPLACE}). That document keeps its `created`, and its arrays when it is updated :
     *                               see {@see initialClause()}.
     *
     * @return string The AQL document clause as a string.
     *
     * @throws BindException
     * @throws DateMalformedStringException
     * @throws DateInvalidTimeZoneException
     */
    protected function prepareDocumentClause
    (
        mixed    $doc ,
        string   $operation ,
        array    &$binds ,
        ?array   $removeKeys = null ,
        ?array   $conditions = null ,
        ?Closure $ensure     = null ,
        bool     $touch      = true ,
        ?string  $former     = null ,
        ?string  $overwriteMode = null ,
    )
    : string
    {
        $this->assertWritableDocument( $doc , $operation ) ;

        if( is_string( $doc ) )
        {
            $expressions = [ $doc ] ;

            if ( $touch && ( $operation === Operation::INSERT || $operation === Operation::REPLACE || $operation === Operation::UPDATE ) )
            {
                $expressions[] = aqlDocument( [ keyValue( Schema::MODIFIED , dateISO8601() ) ] ) ;
            }

            if ( $touch && $operation === Operation::INSERT )
            {
                $initial = aqlDocument( [ keyValue( Schema::CREATED , dateISO8601() ) ] ) ;

                array_unshift( $expressions , $overwriteMode !== null ? $this->initialClause( $initial , $doc , $overwriteMode ) : $initial ) ; // first : the document wins when it gives one
            }

            if ( $touch && $former !== null && $operation === Operation::REPLACE )
            {
                array_unshift( $expressions , keep( $former , Schema::CREATED ) ) ; // first : the document wins when it gives one
            }

            return merge( $expressions ) ;
        }
        else
        {
            $doc = compress( toAssociativeArray( $doc ) ,
            [
                CompressOption::CONDITIONS  => $conditions ,
                CompressOption::REMOVE_KEYS => $removeKeys ,
                CompressOption::RECURSIVE   => true ,
            ]);

            $now   = now() ;
            $given = $doc ;

            if ( $touch && $operation === Operation::INSERT )
            {
                $doc[ Schema::CREATED ] ??= $now ;
            }

            if ( $touch && ( $operation === Operation::INSERT || $operation === Operation::REPLACE || $operation === Operation::UPDATE ) )
            {
                $doc[ Schema::MODIFIED ] = $now ;
            }

            if( $ensure instanceof Closure )
            {
                $doc = $ensure( $doc ) ;
            }

            if ( $operation !== Operation::SEARCH && method_exists( $this , 'countArrays' ) )
            {
                $doc = $this->countArrays( $doc ) ; // last : the arrays are the ones written
            }

            $initial = [] ;

            if ( $operation === Operation::INSERT && $overwriteMode !== null )
            {
                $doc = is_object( $doc ) ? toAssociativeArray( $doc ) : $doc ; // Arango::ENSURE may return an object

                if ( !isset( $given[ Schema::CREATED ] ) && ( $doc[ Schema::CREATED ] ?? null ) === $now )
                {
                    $initial[ Schema::CREATED ] = $now ;
                }

                if ( $overwriteMode === OverwriteMode::UPDATE && method_exists( $this , 'addedArrayDefaults' ) )
                {
                    $initial = [ ...$initial , ...$this->addedArrayDefaults( $given , $doc ) ] ;
                }

                $doc = array_diff_key( $doc , $initial ) ;
            }

            $keepsCreated = $touch && $former !== null && $operation === Operation::REPLACE && !isset( $doc[ Schema::CREATED ] ) ;

            if ( $keepsCreated )
            {
                unset( $doc[ Schema::CREATED ] ) ; // a null would win over the date kept
            }

            $clause = $this->bind( $doc , $binds , lower($operation) ) ;

            if ( $initial !== [] )
            {
                return merge( [ $this->initialClause( $this->bind( $initial , $binds ) , $clause , $overwriteMode ) , $clause ] ) ;
            }

            return $keepsCreated ? merge( [ keep( $former , Schema::CREATED ) , $clause ] ) : $clause ;
        }
    }

    /**
     * Builds the part of a document that only a new one receives, for an `INSERT` that may write a document already stored.
     *
     * The query reads the document of the same key when it writes it :
     * ```aql
     * DOCUMENT(@@collection,@insert._key) == null ? @initial : {}             // update  : a stored document receives nothing
     * KEEP(NOT_NULL(DOCUMENT(@@collection,@insert._key),@initial),"created") // replace : it gives its own date
     * ```
     *
     * @param string $initial       The attributes of a new document, as an AQL expression.
     * @param string $doc           The document to write, as an AQL expression : its `_key` tells which document is stored.
     * @param string $overwriteMode {@see OverwriteMode::UPDATE} or {@see OverwriteMode::REPLACE}.
     *
     * @return string
     */
    private function initialClause( string $initial , string $doc , string $overwriteMode ) : string
    {
        $stored = document( AQL::VAR_COLLECTION , key( Schema::_KEY , $doc ) ) ;

        return $overwriteMode === OverwriteMode::REPLACE
             ? keep( notNull( $stored , $initial ) , Schema::CREATED )
             : ternary( equal( $stored , 'null' ) , $initial , EmptyObject::COMPACT ) ;
    }

    /**
     * Resolves the predicates deciding which attributes of the payload are dropped
     * before a write, from the new {@see Arango::OMIT_WHEN} key or the deprecated
     * {@see Arango::CONDITIONS} one.
     *
     * `CONDITIONS` is read as **AQL predicate strings** by every read of the model
     * — and by `delete()` — but as **callables** by the four writes, which is why a
     * cross-cutting hook posing a scope on every model call used to answer
     * `All conditions in the array must be callable` on `POST` / `PATCH` / `PUT`.
     * `OMIT_WHEN` gives the write meaning a name of its own, so the shared key can
     * eventually mean one thing everywhere.
     *
     * Resolution, in order:
     * - `OMIT_WHEN` present → used as-is, including an explicit `null` (restore the
     *   default null-compression) or `[]` (disable it) ;
     * - otherwise `CONDITIONS` is read with the caller's own default, and a
     *   deprecation is logged **only** when it actually carries callables — the
     *   legacy write usage. A caller that never used it sees nothing.
     *
     * Strings are handed through untouched, so they keep raising in `compress()`
     * rather than being silently ignored: the write `FILTER` does not read them
     * yet, and turning a loud failure into a write that proceeds without the scope
     * its author intended would be the worse outcome.
     *
     * @param array $init    The write configuration.
     * @param mixed $default The caller's own default — `null` restores the null-compression, `[]` disables it.
     *
     * @return mixed The compression predicates to hand to `prepareDocumentClause()`.
     */
    protected function resolveOmitWhen( array $init , mixed $default = null ) :mixed
    {
        if ( array_key_exists( Arango::OMIT_WHEN , $init ) )
        {
            return $init[ Arango::OMIT_WHEN ] ;
        }

        $legacy = $init[ Arango::CONDITIONS ] ?? $default ;

        // An empty array is not a list of predicates, it is an explicit "compress
        // nothing" — it must reach the caller untouched rather than fall back on a
        // default that would switch the compression back on.
        if ( is_array( $legacy ) && $legacy !== [] )
        {
            $callables = array_values( array_filter( $legacy , 'is_callable' ) ) ;

            if ( count( $callables ) === 0 )
            {
                // AQL predicate strings: the read meaning, now consumed by the write
                // FILTER through resolveAqlConditions(). Nothing to compress here.
                return $default ;
            }

            // Nullsafe : a model wired without a logger still writes.
            $this->logger?->warning( self::OMIT_WHEN_DEPRECATION ) ;

            // Only the callables — any string alongside them is a FILTER predicate.
            return $callables ;
        }

        return $legacy ;
    }
}
