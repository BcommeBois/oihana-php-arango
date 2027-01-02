<?php

namespace oihana\arango\models\traits;

use Closure;
use Error;
use Generator;
use oihana\arango\db\enums\AQL;
use ReflectionException;
use org\schema\helpers\SchemaResolver;

use DI\DependencyException;
use DI\NotFoundException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;

use oihana\arango\clients\aql\AqlQuery;
use oihana\arango\clients\collection\Collection;
use oihana\arango\clients\collection\indexes\IndexDefinition;
use oihana\arango\clients\collection\enums\CollectionField;
use oihana\arango\clients\collection\enums\CollectionType;
use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\clients\cursor\enums\CursorField;
use oihana\arango\db\ArangoDB;
use oihana\arango\db\binds\AqlBindReference;
use oihana\arango\db\options\indexes\IndexOptions;
use oihana\arango\db\options\QueryOptions;
use oihana\arango\db\results\ExecutionStats;
use oihana\arango\db\results\ExplainResult;
use oihana\arango\db\results\ProfileResult;
use oihana\arango\enums\Arango;

use oihana\enums\Char;
use oihana\exceptions\ValidationException;
use oihana\logging\DebugTrait;
use oihana\models\traits\AlterDocumentTrait;
use oihana\models\traits\SchemaTrait;
use oihana\traits\LazyTrait;

use function oihana\arango\db\helpers\unknownOptions;
use function oihana\arango\models\helpers\assertCursorOption;

/**
 * This class is the generic Model class.
 */
trait ArangoTrait
{
    use AlterDocumentTrait ,
        DebugTrait         ,
        HydrationTrait     ,
        LazyTrait          ,
        SchemaTrait        ;

    /**
     * The ArangoDB database reference.
     */
    protected ?ArangoDB $arangodb = null ;

    /**
     * The default collection name.
     * @var string|null
     */
    public ?string $collection ;

    /**
     * Why there is no database, told by {@see getDatabase()}.
     */
    protected string $databaseFault = 'AQL::DATABASE is not declared.' ;

    /**
     * What the server measured of the last query this model ran — its statistics, its warnings
     * and, for a profiled read, its profile and its plan —, or null before its first query.
     *
     * Kept for the reason {@see $fullCount} is : the connection only knows the last query of all
     * the models. The measures alone are kept, never the rows.
     * @var array<string,mixed>|null
     */
    protected ?array $extra = null ;

    /**
     * The full count of the last query this model ran — the rows it would have
     * returned without its `LIMIT` —, or null before its first query.
     *
     * The connection keeps only the cursor of the last query run by **any** model :
     * a query an `alter()` runs while a list is read takes that slot. The model
     * records its own count instead, so {@see foundRows()} answers for its own read.
     * @var int|null
     */
    protected ?int $fullCount = null ;

    /**
     * The declared indexes of the collection (the `AQL::INDEXES` list of
     * {@see IndexOptions} or raw definitions). Retained at initialization —
     * whether the lazy provisioning ran or not — so the declaration can be
     * compared with the server later ({@see DoctorTrait::diagnose()}).
     * @var array|null
     */
    public ?array $indexes = null ;

    /**
     * The unknown options already told in the log.
     *
     * @var array<string, bool>
     */
    private array $toldOptions = [] ;

    /**
     * Indicates the type of the collection when is created (document or edge).
     */
    protected int $type ;

    /**
     * Checks if an analyzer exists on the server (built-in analyzers are
     * always reported).
     * @param string $name The name of the analyzer.
     * @return bool
     * @throws ArangoException When the server does not answer, or refuses the question.
     */
    public function analyzerExists( string $name ) :bool
    {
        return $this->arangodb?->analyzerExists( $name ) ?? false ;
    }

    /**
     * Creates a new collection if not exist.
     * @param string $name The name of the new collection
     * @param array $options - an array of options.
     * <p>Options are:<br>
     * <li>'type'                 - 2 -> normal collection, 3 -> edge-collection</li>
     * <li>'waitForSync'          - if set to true, then all removal operations will instantly be synchronised to disk / If this is not specified, then the collection's default sync behavior will be applied.</li>
     * <li>'isSystem'             - false->user collection(default), true->system collection .</li>
     * <li>'keyOptions'           - key options to use.</li>
     * <li>'distributeShardsLike' - name of prototype collection for identical sharding.</li>
     * <li>'numberOfShards'       - number of shards for the collection.</li>
     * <li>'replicationFactor'    - number of replicas to keep (default: 1).</li>
     * <li>'writeConcern'         - minimum number of replicas to be successful when writing (default: 1).</li>
     * <li>'shardKeys'            - array of shard key attributes.</li>
     * <li>'shardingStrategy'     - sharding strategy to use in cluster.</li>
     * <li>'smartJoinAttribute'   - attribute name for smart joins (if not shard key).</li>
     * <li>'schema'               - collection schema.</li>
     * </p>
     * @return bool Returns true if the new collection is created.
     */
    public function collectionCreate( string $name , array $options = [] ) :bool
    {
        return $this->arangodb?->collectionCreate( $name , $options ) ?? false ;
    }

    /**
     * Drops a collection if exist.
     * @param string $name The name of the new collection
     * @return bool Returns true if the new collection is dropped.
     */
    public function collectionDrop( string $name ) :bool
    {
        return $this->arangodb?->collectionDrop( $name ) ?? false ;
    }

    /**
     * Check if collection exists
     * @param string $name The name of the collection
     * @return bool
     * @throws ArangoException When the server does not answer, or refuses the question.
     */
    public function collectionExists( string $name ) :bool
    {
        return $this->arangodb?->collectionExists( $name ) ?? false ;
    }

    /**
     * Renames a collection if exist.
     * @param string $oldName The old name of the collection
     * @param string $name The new name of the collection
     * @return bool Returns true if the collection is renamed.
     * @throws ArangoException
     */
    public function collectionRename( string $oldName , string $name ) :bool
    {
        return $this->arangodb?->collectionRename( $oldName , $name ) ?? false ;
    }

    /**
     * Truncate a collection if exist.
     * @param string $name The name of the collection to truncate.
     * @return bool
     */
    public function collectionTruncate( string $name ) :bool
    {
        return $this->arangodb?->collectionTruncate( $name ) ?? false ;
    }

    /**
     * Creates an index on a collection on the server.
     *
     * @param string|Collection                  $collection   Collection name or {@see Collection} client handle.
     * @param IndexDefinition|IndexOptions|array $indexOptions An {@see IndexDefinition} value object (an {@see \oihana\arango\clients\collection\indexes\InvertedIndex}…),
     *                                                         an {@see IndexOptions} definition, or an associative array of options for the index
     *                                                         like array('type' => 'persistent', 'fields' => ['id','additionalType'], 'sparse' => false)
     *
     * @return array|null The server response of the created index or null
     *
     * @throws ReflectionException
     */
    public function createIndex( string|Collection $collection, IndexDefinition|IndexOptions|array $indexOptions ) :?array
    {
        return $this->getDatabase()->createIndex( $collection , $indexOptions ) ;
    }

    /**
     * Debug the passed-in query and binds variables.
     * @param string $method
     * @param string $query
     * @param array|null $binds
     * @return void
     */
    public function debugQuery( string $method , string $query , ?array $binds ) :void
    {
        $this->logger?->debug( $method  ) ;
        $this->logger?->debug( '------ DEBUG QUERY' ) ;
        $this->logger?->debug( $query ) ;
        $this->logger?->debug( json_encode( $binds , JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) ;
        $this->logger?->debug( '------' ) ;
    }

    /**
     * For a read with a limit or an offset, returns the number of rows that would be returned without them.
     *
     * The count belongs to the last read of **this** model, not to the last query of
     * the shared connection : the queries the `alter()` of a list runs through other
     * models — enriching each document with a `get()` — do not change it. Before the
     * model's first query, the connection's last cursor answers, as it always did.
     *
     * @return int
     */
    public function foundRows():int
    {
        return $this->fullCount ?? $this->getDatabase()->getFoundRows() ;
    }

    /**
     * Returns the ArangoDB database singleton reference.
     *
     * A model is built without a database, and fails on its first query. The failure is an {@see Error} : the
     * declaration is at fault, not the request, and no controller answers its message to a client.
     *
     * @return ArangoDB
     *
     * @throws Error When there is no database : the message names the collection, and what was declared.
     */
    public function getDatabase():ArangoDB
    {
        return $this->arangodb ?? throw new Error( sprintf
        (
            '%s has no database : %s' ,
            isset( $this->collection ) ? sprintf( 'The model of the collection "%s"' , $this->collection ) : static::class ,
            $this->databaseFault
        )) ;
    }

    /**
     * Returns what the server measured of the last query of **this** model : its statistics, its
     * warnings and, for a profiled read, its profile and its plan.
     *
     * As {@see foundRows()}, the queries the `alter()` of a read runs do not change it, and the
     * connection's last cursor answers before the model's first query.
     *
     * @return array
     */
    public function getExtra():array
    {
        return $this->extra ?? $this->getDatabase()->getExtra() ;
    }

    /**
     * Returns the typed execution statistics of the last query of this model (scanned /
     * filtered / time / memory …), see {@see getExtra()}. Most meaningful right after a
     * profiled read (see {@see Arango::PROFILE}).
     *
     * @return ExecutionStats
     */
    public function getStats():ExecutionStats
    {
        return $this->getProfile()->stats() ;
    }

    /**
     * Returns the typed profile of the last query of this model (per-phase timings,
     * {@see ExecutionStats}, warnings), see {@see getExtra()}. The timings are there for a
     * profiled read only (see {@see Arango::PROFILE}).
     *
     * @return ProfileResult
     */
    public function getProfile():ProfileResult
    {
        return new ProfileResult( $this->getExtra() ) ;
    }

    /**
     * Returns the cursor options of a read : the ones the read decides itself
     * (`$options`, e.g. the `fullCount` of a limited list), the `profile` asked through
     * {@see Arango::PROFILE}, then the ones the caller names through
     * {@see Arango::CURSOR_OPTIONS}.
     *
     * The caller's options never meet the read's own : `fullCount` and `profile` are
     * not among them. What they do meet are the defaults of the façade
     * (`batchSize`, `maxRuntime`), which fill only what is absent — the caller wins.
     *
     * Every refusal is ours, since the server says nothing : an option it does not
     * know and a value of the wrong type both run as if absent.
     *
     * @param array $init    The model input array.
     * @param array $options The cursor options the read decides itself.
     *
     * @return array
     *
     * @throws ValidationException When the caller's options are not an array, name an
     *                             option outside the five, carry a value of the wrong
     *                             type, or ask a limited read to stream.
     */
    protected function cursorOptions( array $init , array $options = [] ) :array
    {
        $options = $this->profileOptions( $init , $options ) ;
        $caller  = $init[ Arango::CURSOR_OPTIONS ] ?? [] ;

        if ( !is_array( $caller ) )
        {
            throw new ValidationException( 'The cursor options must be an array, ' . get_debug_type( $caller ) . ' given.' ) ;
        }

        foreach ( $caller as $name => $value )
        {
            assertCursorOption( $name , $value ) ;
            $options[ $name ] = $value ;
        }

        // A streaming cursor answers fullCount: null, even once drained — the total of
        // a limited read, or of one that skips rows, would come back 0 without a word.
        if ( ( $options[ CursorField::STREAM ] ?? false ) === true && ( $options[ CursorField::FULL_COUNT ] ?? false ) === true )
        {
            throw new ValidationException
            (
                'The cursor option "stream" is refused on a limited read, by a LIMIT or an OFFSET: a streaming cursor does not count the rows left out, so the total would read 0.'
            ) ;
        }

        return $options ;
    }

    /**
     * Merges the cursor `profile` option into `$options` when the `$init` array
     * requests profiling via {@see Arango::PROFILE} (`true` → profile level 2, or
     * an explicit integer level). Returns `$options` unchanged otherwise.
     *
     * @param array $init    The model input array.
     * @param array $options The cursor options to augment.
     *
     * @return array
     */
    protected function profileOptions( array $init , array $options = [] ):array
    {
        $profile = $init[ Arango::PROFILE ] ?? null ;
        if ( $profile )
        {
            $options[ CursorField::PROFILE ] = $profile === true ? 2 : (int) $profile ;
        }
        return $options ;
    }

    /**
     * Explains an AQL query — returns the optimizer's execution plan as a typed
     * {@see ExplainResult} (rules applied, collections, estimated cost, indexes
     * actually used) **without executing the query**.
     *
     * @param AqlQuery|string     $query    The AQL query to explain.
     * @param array<string,mixed> $bindVars Bind variables (omit when `$query` is an {@see AqlQuery}).
     * @param array<string,mixed> $options  Explain options (`allPlans`, `optimizer.rules`, …).
     *
     * @return ExplainResult
     * @throws ArangoException
     */
    public function explain( AqlQuery|string $query , array $bindVars = [] , array $options = [] ) : ExplainResult
    {
        return $this->getDatabase()->explain( $query , $bindVars , $options ) ;
    }

    /**
     * Runs a single-row aggregate query and normalizes its result to an array.
     *
     * The aggregate queries — {@see \oihana\arango\models\traits\documents\DocumentsBoundsTrait::bounds()},
     * {@see \oihana\arango\models\traits\documents\DocumentsFacetCountsTrait::facetCounts()} —
     * all return one row holding one entry per requested dimension, and all face
     * the same two shapes: their builder yields an empty string when nothing is
     * computable, and the row itself comes back as an object or as an array
     * depending on how the driver decoded it. Both are handled here rather than
     * at each call site.
     *
     * The result is read `raw` — no schema, no `alter()` — because the row is a
     * map of computed values, not a document.
     *
     * @param string $query    The compiled aggregate query, or an empty string when there is nothing to compute.
     * @param array  $bindVars The bind variables of that query.
     * @param array  $options  The cursor options of the query, see {@see cursorOptions()}.
     *
     * @return array The single row as an associative array; an empty array when the
     *               query is empty or the row is neither an object nor an array.
     *
     * @throws ArangoException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    protected function firstRowAsArray( string $query , array $bindVars = [] , array $options = [] ) :array
    {
        if ( $query === Char::EMPTY )
        {
            return [] ;
        }

        $result = $this->getFirstResult( $query , $bindVars , $options , raw: true ) ;

        return match ( true )
        {
            is_object( $result ) => get_object_vars( $result ) ,
            is_array ( $result ) => $result ,
            default              => [] ,
        } ;
    }

    /**
     * Prepare, execute and returns an array of all documents with the passed-in AQL query.
     *
     * @param string                             $query    The AQL query string to execute
     * @param array                              $bindVars Optional bind variables for the query
     * @param array                              $options  Optional execution options
     * @param bool                               $raw      If true, returns the object raw (no schema or alter applied)
     * @param null|SchemaResolver|Closure|string $schema   The optional class name to map the document.
     * @param array                              $context  Optional opaque context forwarded to {@see AlterDocumentTrait::alter()} and thus to the `Alter::MAP` callbacks (e.g. the originating `$init`, a skin, a locale…). Default `[]`.
     *
     * @return array
     * @throws ArangoException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function getDocuments
    (
        string                             $query    ,
        array                              $bindVars = [] ,
        array                              $options  = [] ,
        bool                               $raw      = false  ,
        null|SchemaResolver|Closure|string $schema   = null ,
        array                              $context  = [] ,
    )
    :array
    {
        $this->prepareAndExecute( $query , $bindVars , $options ) ;
        $docs = $this->arangodb->getDocuments($raw ? null : ( $schema ?? $this->schema ) , $this->hydration );
        return $this->keepMeasures( fn() => $raw ? $docs : $this->alter( $docs , context: $context ) ) ;
    }

    /**
     * Prepare, execute and returns the first result of the passed-in AQL query.
     *
     * @param string                             $query    The AQL query string to execute
     * @param array                              $bindVars Optional bind variables for the query
     * @param array                              $options  Optional execution options
     * @param bool                               $raw      If true, returns the object raw (no schema or alter applied)
     * @param null|SchemaResolver|Closure|string $schema   The optional class name to map the document.
     * @param array                              $context  Optional opaque context forwarded to {@see AlterDocumentTrait::alter()} and thus to the `Alter::MAP` callbacks (e.g. the originating `$init`, a skin, a locale…). Default `[]`.
     *
     * @return mixed
     *
     * @throws ArangoException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function getFirstResult
    (
        string                             $query    ,
        array                              $bindVars = [] ,
        array                              $options  = [] ,
        bool                               $raw      = false ,
        null|SchemaResolver|Closure|string $schema   = null ,
        array                              $context  = [] ,
    )
    :mixed
    {
        $this->prepareAndExecute( $query , $bindVars , $options ) ;
        $result = $this->arangodb->getFirstResult($raw ? null : ( $schema ?? $this->schema ) , $this->hydration ) ;
        return $this->keepMeasures( fn() => $raw ? $result : $this->alter( $result , context: $context ) ) ;
    }

    /**
     * Prepare, execute and returns an object with the passed-in AQL query.
     *
     * @param string                             $query    The AQL query string to execute
     * @param array                              $bindVars Optional bind variables for the query
     * @param array                              $options  Optional execution options
     * @param bool                               $raw      If true, returns the object raw (no schema or alter applied)
     * @param null|SchemaResolver|Closure|string $schema   The optional class name to map the document.
     * @param array                              $context  Optional opaque context forwarded to {@see AlterDocumentTrait::alter()} and thus to the `Alter::MAP` callbacks (e.g. the originating `$init`, a skin, a locale…). Default `[]`.
     *
     * @return object|null
     *
     * @throws ArangoException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws DependencyException
     * @throws NotFoundException
     */
    public function getObject
    (
        string                             $query    ,
        array                              $bindVars = [] ,
        array                              $options  = [] ,
        bool                               $raw      = false ,
        null|SchemaResolver|Closure|string $schema   = null ,
        array                              $context  = [] ,
    )
    :?object
    {
        $this->prepareAndExecute( $query , $bindVars , $options ) ;
        $obj = $this->arangodb->getObject($raw ? null : ( $schema ?? $this->schema ) , $this->hydration ) ;
        return $this->keepMeasures( fn() => $raw ? $obj : $this->alter( $obj , context: $context ) ) ;
    }

    /**
     * Prepare, execute and returns an array with the passed-in AQL query.
     *
     * @param string                             $query    The AQL query string to execute
     * @param array                              $bindVars Optional bind variables for the query
     * @param array                              $options  Optional execution options
     * @param bool                               $raw      If true, returns the object raw (no schema or alter applied)
     * @param null|SchemaResolver|Closure|string $schema   The optional class name to map the document.
     * @param array                              $context  Optional opaque context forwarded to {@see AlterDocumentTrait::alter()} and thus to the `Alter::MAP` callbacks (e.g. the originating `$init`, a skin, a locale…). Default `[]`.
     *
     * @return array|null
     *
     * @throws ArangoException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function getResult
    (
        string                             $query    ,
        array                              $bindVars = [] ,
        array                              $options  = [] ,
        bool                               $raw      = false ,
        null|SchemaResolver|Closure|string $schema   = null ,
        array                              $context  = [] ,
    )
    :?array
    {
        $this->prepareAndExecute( $query , $bindVars , $options ) ;
        $res = $this->arangodb->getResult($raw ? null : ( $schema ?? $this->schema ) , $this->hydration ) ;
        return $this->keepMeasures( fn() => $raw ? $res : $this->alter( $res , context: $context ) ) ;
    }

    /**
     * Sets the internal collection reference.
     *
     * @param array $init The options to lazy creates the collection (document or edge) or not.
     *  - collection (string) Indicates if the name of the collection.
     *  - indexes (array) The optional list of indexes to creates (if not exist and lazy).
     *  - lazy (bool) Indicates if the collection is created if not exist — resolved through
     *    {@see LazyTrait::isLazy()}, so a `lazy` entry defined in the DI container always wins
     *    (orchestration kill-switch), then this init key, then the property default.
     *  - options (array) The options are:
     *    - 'waitForSync'          : if set to true, then all removal operations will instantly be synchronised to disk / If this is not specified, then the collection's default sync behavior will be applied.
     *    - 'isSystem'             : false->user collection(default), true->system collection .
     *    - 'keyOptions'           : key options to use.
     *    - 'distributeShardsLike' : name of prototype collection for identical sharding.
     *    - 'numberOfShards'       : number of shards for the collection.
     *    - 'replicationFactor'    : number of replicas to keep (default: 1).
     *    - 'writeConcern'         : minimum number of replicas to be successful when writing (default: 1).
     *    - 'shardKeys'            : array of shard key attributes.
     *    - 'shardingStrategy'     : sharding strategy to use in cluster.
     *    - 'smartJoinAttribute'   : attribute name for smart joins (if not shard key).
     *    - 'schema'               : collection schema.
     *
     * @param int $type The default type of the collection (Default {@seeollection::TYPE_DOCUMENT} -> 'document' [2] )
     *
     * @return static
     *
     * @throws ContainerExceptionInterface If an error occurs while reading the container `lazy` entry.
     * @throws NotFoundExceptionInterface If the container `lazy` entry vanishes between check and read.
     * @throws ReflectionException
     */
    public function initializeCollection
    (
        array $init = [] ,
        int   $type = CollectionType::DOCUMENT
    )
    :static
    {
        $this->collection = $init[ AQL::COLLECTION ] ?? null ;
        $this->type       = $init[ AQL::TYPE       ] ?? $type ;

        $this->initializeIndexes( $init ) ;

        $lazy    = $this->initializeLazy( $init )->isLazy() ;
        $options = $init[ AQL::OPTIONS ] ?? [] ;

        if( $lazy && !empty( $this->collection ) && $this->isMissing( $this->collection , $this->collectionExists( ... ) ) )
        {
            $this->collectionCreate
            (
                $this->collection ,
                [
                    ...$options ,
                    CollectionField::TYPE => $this->type
                ]
            ) ;

            // optional index registration when the collection is created.
            //
            // 🚨 An index the server refuses is NAMED : `createIndex()` answers
            // null and leaves a warning that says what the server said, not which
            // index it said it of — the collection was born without one of its
            // indexes, and nothing pointed at it before the next `doctor`.
            if( !empty( $this->indexes ) )
            {
                foreach( $this->indexes as $options )
                {
                    if ( $this->createIndex( $this->collection , $options ) === null )
                    {
                        $this->logger?->error
                        (
                            sprintf( 'The index %s of the collection "%s" could not be created — see the warning above ; `doctor` reports it missing.' , $this->indexLabelOf( $options ) , $this->collection )
                        ) ;
                    }
                }
            }
        }

        return $this ;
    }

    /**
     * Sets the declared indexes of the collection from the init definition,
     * normalizing a single {@see IndexOptions} or {@see IndexDefinition} value to
     * a one-element list (a raw array always stays the index list) — so every
     * consumer sees a plain list : the {@see initializeCollection()} lazy
     * provisioning and the {@see DoctorTrait} diagnose/repair diffs.
     *
     * @param array $init The init definition (reads the `Arango::INDEXES` key).
     *
     * @return static
     */
    public function initializeIndexes( array $init = [] ) :static
    {
        $indexes = $init[ AQL::INDEXES ] ?? $this->indexes ;
        $this->indexes = $indexes instanceof IndexOptions || $indexes instanceof IndexDefinition ? [ $indexes ] : $indexes ;
        return $this ;
    }

    /**
     * How a declared index is named in a message : its `name` when it has one,
     * its `type(field, …)` signature otherwise.
     *
     * @param IndexDefinition|IndexOptions|array<string, mixed> $index The declared index.
     *
     * @return string
     *
     * @throws ReflectionException When the {@see IndexOptions} cannot be serialised.
     */
    private function indexLabelOf( IndexDefinition|IndexOptions|array $index ) :string
    {
        $body = match( true )
        {
            $index instanceof IndexDefinition => $index->toArray() ,
            $index instanceof IndexOptions    => $index->jsonSerialize() ,
            default                           => $index ,
        } ;

        $name = $body[ IndexOptions::NAME ] ?? null ;

        if ( is_string( $name ) && $name !== Char::EMPTY )
        {
            return sprintf( '"%s"' , $name ) ;
        }

        $fields = is_array( $body[ IndexOptions::FIELDS ] ?? null ) ? $body[ IndexOptions::FIELDS ] : [] ;

        return sprintf( '%s(%s)' , $body[ IndexOptions::TYPE ] ?? '?' , implode( ', ' , array_filter( $fields , 'is_string' ) ) ) ;
    }

    /**
     * Set the internal arangoDB reference.
     * @param array $init
     * @param ContainerInterface|null $container
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @return static
     */
    public function initializeDatabase( array $init = [] , ?ContainerInterface $container = null ):static
    {
        $database = $init[ AQL::DATABASE ] ?? null ;

        $name     = is_string( $database ) && $database !== Char::EMPTY ? $database : null ;
        $known    = $name !== null && $container?->has( $name ) ;

        if( $known )
        {
            $database = $container->get( $name ) ;
        }

        $this->arangodb = $database instanceof ArangoDB ? $database : $this->arangodb ;

        $this->databaseFault = match( true )
        {
            $known                                          => sprintf( '"%s" is not an ArangoDB object in the container.' , $name ) ,
            $name !== null                                  => sprintf( '"%s" is not in the container.' , $name ) ,
            $database === null || $database === Char::EMPTY => 'AQL::DATABASE is not declared.' ,
            default                                         => 'AQL::DATABASE is neither an identifier nor an ArangoDB object.' ,
        } ;

        return $this ;
    }

    /**
     * Runs what follows a read — the `alter()` of its documents — and gives the model back what
     * that read measured : an alter may query this same model again, and the count and the
     * statistics stay the ones of the read.
     *
     * Called once the rows are fetched : a streaming cursor receives its statistics with its
     * last batch.
     *
     * @param Closure():mixed $alter What follows the read.
     *
     * @return mixed What `$alter` returns.
     */
    protected function keepMeasures( Closure $alter ) :mixed
    {
        $extra     = $this->arangodb->getExtra() ;
        $fullCount = $this->fullCount ;

        $result = $alter() ;

        $this->extra     = $extra ;
        $this->fullCount = $fullCount ;

        return $result ;
    }

    /**
     * Prepare and execute an ArangoDB AQL query.
     *
     * A bind variable may be *optional* : supplied by the caller (through
     * `Arango::BINDS`) yet not guaranteed to appear in the final query text. This
     * happens with a conditional projection — e.g. an `aqlBindRef()` inside a
     * `Field::WHERE` / `Field::WHEN` carried by a field that the active skin (or an
     * explicit `?fields`) does not project. ArangoDB rejects a query that declares
     * a bind it never references (*"bind parameter 'x' was not declared in the
     * query"*), so such a leftover bind must be dropped before execution.
     *
     * `$optionalBinds` names the binds that are *allowed* to be absent :
     * - it is **opt-in and bounded** — a bind whose name is not listed is *never*
     *   touched, so a query that uses no conditional bind behaves exactly as before ;
     * - a listed bind is kept only when the query actually references it
     *   (`@name`, word-boundary matched to avoid a prefix collision such as
     *   `@offers` matching inside `@offersScope`) ;
     * - passing `[]` disables the pruning explicitly.
     *
     * When `$optionalBinds` is `null` (the default), the list is **derived from the
     * model's own declarations** — the default binds of the model (`AQL::BINDS`), which
     * every read receives and only some of them name, and every `AqlBindReference` found anywhere in
     * `$this->fields` / `$this->skinFields` **and in the relation registries
     * `$this->edges` / `$this->joins`** (see {@see collectOptionalBindNames()}).
     * The registries matter as much as the projections: a relation definition is a
     * declaration tree of its own, it can carry a conditional bind (in its own
     * `AQL::FIELDS` sub-projection, or in a definition-level predicate), and a skin
     * dropping the relation leaves that bind unreferenced exactly the same way.
     * The source of truth is the same `aqlBindRef()` that declared the conditional
     * bind, so no host wiring is required, and over-listing a bind that turns out to
     * be always present is inert (a referenced bind is always kept). Because this
     * runs at the single execution chokepoint, it protects every query method
     * (`get()`, `list()`, `count()`, `exist()`, edges…) uniformly.
     *
     * Once the query has run, its full count and its measures are recorded on the model : they
     * are what {@see foundRows()} and {@see getExtra()} answer, whatever other models run afterwards.
     *
     * @param string     $query         The AQL query string to execute.
     * @param array      $bindVars      Optional bind variables for the query.
     * @param array      $options       Optional execution options.
     * @param array|null $optionalBinds Names of binds allowed to be absent from the query.
     *                                  `null` derives the list from the model field
     *                                  definitions and relation registries ; `[]`
     *                                  disables the pruning.
     *
     * @return static
     *
     * @throws ArangoException
     */
    public function prepareAndExecute
    (
        string     $query         ,
        array      $bindVars      = [] ,
        array      $options       = [] ,
        ?array     $optionalBinds = null
    )
    :static
    {
        $bindVars = $this->pruneOptionalBinds( $query , $bindVars , $optionalBinds ) ;

        $this->getDatabase()->prepare
        ([
            CursorField::QUERY     => $query ,
            CursorField::BIND_VARS => $bindVars ,
            ...$options
        ])->execute() ;

        $this->extra     = $this->arangodb->getExtra() ;
        $this->fullCount = $this->arangodb->getFoundRows() ;

        return $this ;
    }

    /**
     * Collects every {@see AqlBindReference} name declared anywhere in one or more
     * declaration trees — the projections (`$fields` / `$skinFields`) **and** the
     * relation registries (`$edges` / `$joins`), typically inside a `Field::WHERE` /
     * `Field::WHEN` condition. These are the *optional* binds : a skin (or an
     * explicit `?fields`) can drop the carrying field — or the whole relation — from
     * the projection, so the declared bind may not reach the final query text.
     *
     * The walk is recursive and depth-agnostic : it descends into `Field::FIELDS`,
     * edges and joins sub-definitions, and picks up a bind reference wherever it
     * sits. Non-array leaves are visited but ignored, so a registry holding a
     * resolved model instance or a callable is harmless. Collecting the *raw*
     * (un-skinned) definitions is intentional — the superset of all
     * possibly-optional binds is exactly what the execution layer must be allowed
     * to prune.
     *
     * @param array ...$trees One or more declaration arrays to scan.
     *
     * @return array<int,string> The de-duplicated list of bind names.
     */
    private function collectOptionalBindNames( array ...$trees ) :array
    {
        $names = [] ;

        foreach ( $trees as $tree )
        {
            array_walk_recursive( $tree , function ( mixed $leaf ) use ( &$names ) :void
            {
                if ( $leaf instanceof AqlBindReference )
                {
                    $names[] = $leaf->name ;
                }
            } ) ;
        }

        return array_values( array_unique( $names ) ) ;
    }

    /**
     * Leaves out the optional binds a query does not reference : ArangoDB refuses a bind the query never names.
     *
     * The names are the ones **this** model declares — its default binds, its projections and its relations. A query that reads the
     * documents of another model asks that model : it is the one whose fields the query projects, or not.
     *
     * @param string     $query         The AQL query.
     * @param array      $bindVars      The bind variables of the query.
     * @param array|null $optionalBinds The names allowed to be absent ; null derives them from the declarations of the
     *                                  model, `[]` disables the pruning. See {@see prepareAndExecute()}.
     *
     * @return array The bind variables the query takes.
     */
    protected function pruneOptionalBinds( string $query , array $bindVars = [] , ?array $optionalBinds = null ) :array
    {
        $optionalBinds ??=
        [
            ...array_map( strval( ... ) , array_keys( $this->binds ?? [] ) ) ,
            ...$this->collectOptionalBindNames
            (
                $this->fields     ?? [] ,
                $this->skinFields ?? [] ,
                $this->edges      ?? [] ,
                $this->joins      ?? [] ,
            ) ,
        ] ;

        if ( $optionalBinds === [] )
        {
            return $bindVars ;
        }

        return array_filter
        (
            $bindVars ,
            function ( mixed $value , int|string $key ) use ( $query , $optionalBinds ) :bool
            {
                // A bind that is not declared optional is always kept (bounded, opt-in pruning).
                if ( !in_array( (string) $key , $optionalBinds , true ) )
                {
                    return true ;
                }

                // An optional bind is kept only when the query really references it. The
                // '@key' token is word-boundary matched so '@offers' is not seen inside
                // '@offersScope', and the negative lookbehind avoids matching a '@@key'
                // collection reference (optional binds are always value binds).
                return preg_match( '/(?<!@)@' . preg_quote( (string) $key , '/' ) . '(?![A-Za-z0-9_])/' , $query ) === 1 ;
            } ,
            ARRAY_FILTER_USE_BOTH
        ) ;
    }

    /**
     * Register a specific dynamic property in the binds and values collection to generates a query.
     * @param string $name
     * @param mixed $value
     * @param array $binds
     * @param array $values
     * @param string $prefix
     * @param string $separator
     * @return void
     */
    public function registerProperty( string $name , mixed $value , array &$binds , array &$values , string $prefix = Char::EMPTY , string $separator = ': ' ):void
    {
        $values[] = $prefix . $name . $separator . Char::AT_SIGN . $name ;
        $binds[ $name ] = $value ;
    }

    /**
     * Prepare, execute and returns a generator of documents with the passed-in AQL query.
     * Documents are yielded one by one, allowing efficient memory usage for large result sets.
     *
     * @param string                             $query    The AQL query string to execute
     * @param array                              $bindVars Optional bind variables for the query
     * @param array                              $options  Optional execution options
     * @param bool                               $raw      If true, returns the object raw (no schema or alter applied)
     * @param null|SchemaResolver|Closure|string $schema   The optional class name to map the document.
     * @param array                              $context  Optional opaque context forwarded to {@see AlterDocumentTrait::alter()} and thus to the `Alter::MAP` callbacks (e.g. the originating `$init`, a skin, a locale…). Default `[]`.
     *
     * @return Generator<mixed> Generator yielding documents one by one
     *
     * @throws ArangoException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    public function streamDocuments
    (
        string                             $query    ,
        array                              $bindVars = [] ,
        array                              $options  = [] ,
        bool                               $raw      = false  ,
        null|SchemaResolver|Closure|string $schema   = null ,
        array                              $context  = [] ,
    )
    :Generator
    {
        $this->prepareAndExecute( $query , $bindVars , $options ) ;

        $cursor    = $this->arangodb->getCursor() ;
        $extra     = $this->extra ;
        $fullCount = $this->fullCount ;

        $generator = $this->arangodb->streamDocuments( $raw ? null : ( $schema ?? $this->schema ) , $this->hydration ) ;

        if ( !$raw )
        {
            foreach ( $generator as $document )
            {
                yield $this->alter( $document , context: $context ) ;
            }
        }
        else
        {
            // En mode raw, on passe directement les documents
            yield from $generator ;
        }

        // A read of this same model inside the loop leaves neither its count nor its
        // measures : the ones of the stream are readable after the loop, from its own cursor,
        // which receives them with its last batch. A loop left before its end never reaches
        // these lines.
        $this->extra     = $cursor?->getExtra() ?? $extra ;
        $this->fullCount = $fullCount ;
    }

    /**
     * Creates an `arangosearch` View if it does not already exist.
     * @param string $name    The name of the new View.
     * @param array  $links   Per-collection link map (collection name → link definition).
     * @param array  $options Extra arangosearch options forwarded verbatim.
     * @return bool Returns true if the new View has been created.
     */
    public function viewCreate( string $name , array $links = [] , array $options = [] ) :bool
    {
        return $this->arangodb?->viewCreate( $name , $links , $options ) ?? false ;
    }

    /**
     * Checks if a View exists.
     * @param string $name The name of the View.
     * @return bool
     * @throws ArangoException When the server does not answer, or refuses the question.
     */
    public function viewExists( string $name ) :bool
    {
        return $this->arangodb?->viewExists( $name ) ?? false ;
    }

    /**
     * Whether the server answers that a declared object does not exist, so that it can be created.
     *
     * A server that does not answer says nothing : the model is built, nothing is created, and the
     * reason is written in the log.
     *
     * @param string                 $name   The name of the collection or of the View.
     * @param callable(string): bool $exists The question to ask.
     *
     * @return bool
     */
    protected function isMissing( string $name , callable $exists ) :bool
    {
        try
        {
            return !$exists( $name ) ;
        }
        catch ( ArangoException $exception )
        {
            $this->logger?->error( sprintf( '"%s" could not be looked for, nothing was created : %s' , $name , $exception->getMessage() ) ) ;
            return false ;
        }
    }

    /**
     * Returns the options of a write ({@see Arango::OPTIONS}), and tells in the log the ones its operation does not know.
     *
     * An unknown option never stops a write : it is left out of the query. It is told once by model and by operation,
     * since an import writes by thousands.
     *
     * @param array                      $init      The model input array.
     * @param class-string<QueryOptions> $schema    The class that declares the options of the operation.
     * @param string                     $operation The operation, as the message names it.
     *
     * @return mixed The options, as they were given.
     */
    protected function writeOptions( array $init , string $schema , string $operation ) :mixed
    {
        $options = $init[ Arango::OPTIONS ] ?? null ;

        foreach ( unknownOptions( $options , $schema ) as $name )
        {
            $message = sprintf( '%s : the option "%s" is unknown to %s, it is ignored.' , $this->collection , $name , $operation ) ;

            if ( !isset( $this->toldOptions[ $message ] ) )
            {
                $this->toldOptions[ $message ] = true ;
                $this->logger?->warning( $message ) ;
            }
        }

        return $options ;
    }
}
