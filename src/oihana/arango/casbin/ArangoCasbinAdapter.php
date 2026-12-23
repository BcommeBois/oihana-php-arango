<?php

namespace oihana\arango\casbin;

use Closure;
use DateInvalidTimeZoneException;
use DateMalformedStringException;
use ReflectionException;
use Throwable;

use DI\DependencyException;
use DI\NotFoundException;

use Casbin\Exceptions\CasbinException;
use Casbin\Exceptions\InvalidFilterTypeException;
use Casbin\Model\Assertion;
use Casbin\Model\Model;
use Casbin\Persist\Adapter;
use Casbin\Persist\AdapterHelper;
use Casbin\Persist\Adapters\Filter;
use Casbin\Persist\BatchAdapter;
use Casbin\Persist\FilteredAdapter;
use Casbin\Persist\UpdatableAdapter;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\exceptions\http\Error409;
use oihana\exceptions\BindException;
use oihana\exceptions\UnsupportedOperationException;
use oihana\models\interfaces\DocumentsModel;
use oihana\reflect\exceptions\ConstantException;

use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Psr\Log\LoggerInterface;

use function oihana\arango\helpers\attemptAll;

/**
 * ArangoDB adapter for Casbin using composition with a Documents model.
 *
 * Delegates all CRUD operations to an `oihana\models\interfaces\Documents`
 * instance configured for the `rbac` collection. This ensures consistent
 * query building, bind variable management, and alignment with the
 * project's existing model architecture.
 *
 * The adapter implements all Casbin persistence interfaces:
 * - Adapter       : basic load/save/add/remove policy
 * - BatchAdapter  : batch add/remove policies
 * - FilteredAdapter : filtered policy loading
 * - UpdatableAdapter : policy updates
 *
 * @package oihana\arango\casbin
 * @author  Marc Alcaraz
 */
class ArangoCasbinAdapter implements Adapter, BatchAdapter, FilteredAdapter, UpdatableAdapter
{
    /**
     * Creates a new ArangoCasbinAdapter instance.
     *
     * @param Documents|DocumentsModel $model  The Documents model for the rbac collection.
     * @param LoggerInterface|null    $logger An optional PSR logger.
     */
    public function __construct( Documents|DocumentsModel $model , ?LoggerInterface $logger = null )
    {
        $this->model  = $model  ;
        $this->logger = $logger ;
    }

    use AdapterHelper;

    /**
     * The Casbin policy field keys.
     */
    public const array KEYS = [ 'ptype' , 'v0' , 'v1' , 'v2' , 'v3' , 'v4' , 'v5' ] ;

    /**
     * Whether the loaded policies have been filtered.
     */
    private bool $filtered = false ;

    /**
     * The Documents model for the rbac collection.
     */
    protected Documents|DocumentsModel $model ;

    /**
     * The optional logger.
     */
    protected ?LoggerInterface $logger ;

    // ----------- Adapter

    /**
     * Loads all policy rules from the storage.
     *
     * @param Model $model
     * @return void
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws DependencyException
     * @throws NotFoundException
     * @throws ArangoException
     * @throws UnsupportedOperationException
     * @throws ConstantException
     */
    public function loadPolicy( Model $model ): void
    {
        $rows = $this->model->list([ Arango::RAW => true ]) ;

        foreach ( $rows as $row )
        {
            $this->loadPolicyFromRow( (array) $row , $model ) ;
        }

        $this->setFiltered( false ) ;
    }

    /**
     * Saves all policy rules to the storage.
     * Clears the collection first, then inserts all rules.
     *
     * @param Model $model
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    public function savePolicy( Model $model ): void
    {
        $this->model->truncate() ;

        foreach ( $model['p'] as $ptype => $ast )
        {
            foreach ( $ast->policy as $rule )
            {
                $this->insertPolicyLine( $ptype , $rule ) ;
            }
        }

        foreach ( $model['g'] as $ptype => $ast )
        {
            foreach ( $ast->policy as $rule )
            {
                $this->insertPolicyLine( $ptype , $rule ) ;
            }
        }
    }

    /**
     * Adds a single policy rule to the storage.
     *
     * @param string $sec
     * @param string $ptype
     * @param array $rule
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    public function addPolicy( string $sec , string $ptype , array $rule ): void
    {
        $this->insertPolicyLine( $ptype , $rule ) ;
    }

    /**
     * Removes a single policy rule from the storage.
     *
     * @param string $sec
     * @param string $ptype
     * @param array $rule
     *
     * @return void
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable
     */
    public function removePolicy( string $sec , string $ptype , array $rule ): void
    {
        $this->logger?->debug( __METHOD__ . ' sec:' . $sec . ' ptype:' . $ptype . ' rule:' . json_encode( $rule ) ) ;

        try
        {
            $this->deleteRows( $this->ruleKeys( $ptype , $rule ) ) ;
        }
        catch ( Throwable $exception )
        {
            throw $this->removalFailure( __METHOD__ , [ $ptype , ...$rule ] , $exception ) ;
        }
    }

    /**
     * Removes policy rules that match the filter from the storage.
     *
     * @param string $sec
     * @param string $ptype
     * @param int $fieldIndex
     * @param string ...$fieldValues
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    public function removeFilteredPolicy( string $sec , string $ptype , int $fieldIndex , string ...$fieldValues ): void
    {
        try
        {
            $this->_removeFilteredPolicy( $sec , $ptype , $fieldIndex , ...$fieldValues ) ;
        }
        catch ( Throwable $exception )
        {
            throw $this->removalFailure( __METHOD__ , [ $ptype , ...$fieldValues ] , $exception ) ;
        }
    }

    // ----------- BatchAdapter

    /**
     * Adds multiple policy rules to the storage.
     *
     * @param string $sec
     * @param string $ptype
     * @param array $rules
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    public function addPolicies( string $sec , string $ptype , array $rules ): void
    {
        foreach ( $rules as $rule )
        {
            $this->insertPolicyLine( $ptype , $rule ) ;
        }
    }

    /**
     * Removes multiple policy rules from the storage.
     *
     * @param string $sec
     * @param string $ptype
     * @param array $rules
     *
     * @return void
     *
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws Throwable
     */
    public function removePolicies( string $sec , string $ptype , array $rules ): void
    {
        attemptAll( $rules , fn( array $rule ) => $this->removePolicy( $sec , $ptype , $rule ) ) ;
    }

    // ----------- FilteredAdapter

    /**
     * Returns whether the loaded policy has been filtered.
     *
     * @inheritDoc
     */
    public function isFiltered(): bool
    {
        return $this->filtered ;
    }

    /**
     * Sets the filtered flag.
     */
    public function setFiltered( bool $filtered ): void
    {
        $this->filtered = $filtered ;
    }

    /**
     * Loads only policy rules that match the filter.
     *
     * Supported filter types:
     * - `Filter` object : uses `$filter->p` as field names and `$filter->g` as values
     * - `Closure`       : receives `($this->model, self::KEYS, &$rows)` for custom loading
     * - `array`         : associative array of field => value conditions
     *
     * @inheritDoc
     *
     * @param Model $model
     * @param mixed $filter
     *
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws InvalidFilterTypeException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws UnsupportedOperationException
     * @throws ArangoException
     */
    public function loadFilteredPolicy( Model $model , mixed $filter ): void
    {
        $rows = [] ;

        if ( $filter instanceof Filter )
        {
            $conditions = [] ;

            foreach ( $filter->p as $k => $v )
            {
                if ( isset( $filter->g[ $k ] ) )
                {
                    $conditions[] = [ $v , $filter->g[ $k ] ] ;
                }
            }

            $rows = $this->model->list
            ([
                Arango::RAW        => true ,
                Arango::CONDITIONS => $this->buildFilterConditions( $conditions ) ,
            ]) ;
        }
        elseif ( $filter instanceof Closure )
        {
            $filter( $this->model , self::KEYS , $rows ) ;
        }
        elseif ( is_array( $filter ) )
        {
            $rows = $this->model->list
            ([
                Arango::RAW        => true ,
                Arango::CONDITIONS => $this->buildConditionsFromArray( $filter ) ,
            ]) ;
        }
        else
        {
            throw new InvalidFilterTypeException( 'Invalid filter type' ) ;
        }

        foreach ( $rows as $row )
        {
            $this->loadPolicyFromRow( (array) $row , $model ) ;
        }

        $this->setFiltered( true ) ;
    }

    // ----------- UpdatableAdapter

    /**
     * Updates a policy rule in the storage.
     *
     * @param string $sec
     * @param string $ptype
     * @param array $oldRule
     * @param array $newPolicy
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws Error409
     */
    public function updatePolicy( string $sec , string $ptype , array $oldRule , array $newPolicy ): void
    {
        $keys = $this->ruleKeys( $ptype , $oldRule ) ;

        if ( empty( $keys ) )
        {
            $this->logger?->warning( __METHOD__ . ' nothing updated, the collection does not hold the rule ' . $this->describeRule( [ $ptype , ...$oldRule ] ) ) ;
            return ;
        }

        // A shorter rule empties the fields it no longer has.
        $values = array_pad( array_values( $newPolicy ) , count( $oldRule ) , '' ) ;

        $doc = [ 'ptype' => $ptype ] ;

        foreach ( $values as $index => $value )
        {
            $doc[ 'v' . $index ] = $value ;
        }

        // `Documents::update()` needs the `_key` in `Arango::VALUE` : with conditions alone, it writes nothing.
        foreach ( $keys as $key )
        {
            $this->model->update
            ([
                Arango::DOC   => $doc ,
                Arango::VALUE => $key ,
            ]) ;
        }
    }

    /**
     * Updates multiple policy rules in the storage.
     *
     * @param string $sec
     * @param string $ptype
     * @param array $oldRules
     * @param array $newRules
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    public function updatePolicies( string $sec , string $ptype , array $oldRules , array $newRules ): void
    {
        foreach ( $oldRules as $i => $oldRule )
        {
            $this->updatePolicy( $sec , $ptype , $oldRule , $newRules[ $i ] ) ;
        }
    }

    /**
     * Deletes old rules matching the filter and adds new rules.
     *
     * @param string $sec
     * @param string $ptype
     * @param array $newPolicies
     * @param int $fieldIndex
     * @param string ...$fieldValues
     *
     * @return array
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    public function updateFilteredPolicies
    (
        string $sec ,
        string $ptype ,
        array  $newPolicies ,
        int    $fieldIndex  ,
        string ...$fieldValues
    ): array
    {
        $oldRules = $this->_removeFilteredPolicy( $sec , $ptype , $fieldIndex , ...$fieldValues ) ;
        $this->addPolicies( $sec , $ptype , $newPolicies ) ;
        return $oldRules ;
    }

    // ----------- Protected / Private

    /**
     * Deletes rows by their `_key`.
     *
     * `Documents::delete()` needs the keys in `Arango::VALUE` : with conditions alone, it deletes nothing and says
     * nothing. The rows are therefore always listed first ({@see self::ruleKeys()}), then deleted here.
     *
     * @param array<string> $keys The `_key` of the rows, none to do nothing.
     *
     * @return void
     *
     * @throws Throwable When a row cannot be deleted.
     */
    protected function deleteRows( array $keys ): void
    {
        if ( !empty( $keys ) )
        {
            $this->model->delete([ Arango::VALUE => $keys ]) ;
        }
    }

    /**
     * Writes a rule on one line, for the messages.
     *
     * @param array<string> $rule The policy type, then the values.
     *
     * @return string
     */
    protected function describeRule( array $rule ): string
    {
        return '"' . implode( ', ' , $rule ) . '"' ;
    }

    /**
     * Inserts a single policy line as a document in the rbac collection.
     * @param string $ptype
     * @param array $rule
     * @return void
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws DateInvalidTimeZoneException
     * @throws DateMalformedStringException
     * @throws DependencyException
     * @throws Error409
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    protected function insertPolicyLine( string $ptype , array $rule ): void
    {
        $doc = [ 'ptype' => $ptype ] ;

        foreach ( $rule as $key => $value )
        {
            $doc[ 'v' . $key ] = $value ;
        }

        $this->model->insert([ Arango::DOC => $doc ]) ;
    }

    /**
     * Loads a rule from a raw document row into the Casbin model.
     *
     * The values are handed over as they are stored : a comma, a quote or an empty field stays in its place. The fields
     * the row does not have, at the end of the rule, are completed with empty ones up to the size the model declares —
     * a single rule too short would make every enforcement fail.
     */
    protected function loadPolicyFromRow( array $row , Model $model ): void
    {
        [ $ptype , $values ] = $this->splitRow( $row ) ;

        $rule = $this->filterRule( $values ) ;

        if ( $ptype === '' || empty( $rule ) )
        {
            return ;
        }

        $assertion = $model[ $ptype[ 0 ] ][ $ptype ] ?? null ;
        $size      = $assertion instanceof Assertion ? count( $assertion->tokens ) : 0 ;

        $this->loadPolicyArray( [ $ptype , ...array_pad( $rule , $size , '' ) ] , $model ) ;
    }

    /**
     * Builds AQL filter conditions from a ptype and a Casbin rule array.
     *
     * Returns an array of AQL condition strings like :
     * `['doc.ptype == "p"', 'doc.v0 == "role:admin"', ...]`
     *
     * @param string $ptype The policy type (p, g, etc.)
     * @param array  $rule  The rule values [v0, v1, ...]
     * @return array<string>
     */
    protected function buildConditions( string $ptype , array $rule ): array
    {
        $conditions = [] ;
        $conditions[] = 'doc.ptype == "' . addslashes( $ptype ) . '"' ;

        foreach ( $rule as $key => $value )
        {
            // An empty field may be stored empty, or not stored at all.
            $conditions[] = $value === ''
                          ? 'doc.v' . $key . ' IN ["",null]'
                          : 'doc.v' . $key . ' == "' . addslashes( $value ) . '"' ;
        }

        return $conditions ;
    }

    /**
     * Builds AQL conditions from Filter pairs [[field, value], ...].
     *
     * @param array $pairs
     * @return array<string>
     */
    protected function buildFilterConditions( array $pairs ): array
    {
        $conditions = [] ;

        foreach ( $pairs as [ $field , $value ] )
        {
            $conditions[] = 'doc.' . $field . ' == "' . addslashes( $value ) . '"' ;
        }

        return $conditions ;
    }

    /**
     * Builds AQL conditions from an associative array.
     *
     * @param array $filter Associative array [ 'ptype' => 'p', 'v0' => 'role:admin', ... ]
     * @return array<string>
     */
    protected function buildConditionsFromArray( array $filter ): array
    {
        $conditions = [] ;

        foreach ( $filter as $field => $value )
        {
            $conditions[] = 'doc.' . $field . ' == "' . addslashes( $value ) . '"' ;
        }

        return $conditions ;
    }

    /**
     * Logs a removal that failed, and builds the exception that tells it.
     *
     * 🚨 A removal must never fail in silence : Casbin forgets the rule in memory as soon as the adapter returns, while
     * the collection still holds it — the right comes back with the next enforcer. Thrown, the exception stops Casbin
     * before it forgets the rule, and the caller knows the right was not taken away.
     *
     * @param string        $method    The method that failed.
     * @param array<string> $rule      The policy type, then the values to remove.
     * @param Throwable     $exception The failure.
     *
     * @return CasbinException
     */
    protected function removalFailure( string $method , array $rule , Throwable $exception ): CasbinException
    {
        $rule = $this->describeRule( $rule ) ;

        $this->logger?->error( $method . ' failed for ' . $rule . ' : ' . $exception->getMessage() ) ;

        return new CasbinException( 'The authorization rule ' . $rule . ' could not be removed, it may still apply.' , 0 , $exception ) ;
    }

    /**
     * Lists the `_key` of the rows that hold a rule.
     *
     * @param string        $ptype The policy type (p, g, etc.)
     * @param array<string> $rule  The rule values [v0, v1, ...]
     *
     * @return array<string>
     *
     * @throws Throwable When the collection cannot be read.
     */
    protected function ruleKeys( string $ptype , array $rule ): array
    {
        $rows = $this->model->list
        ([
            Arango::RAW        => true ,
            Arango::CONDITIONS => $this->buildConditions( $ptype , $rule ) ,
        ]) ;

        $keys = [] ;

        foreach ( $rows as $row )
        {
            $key = ( (array) $row )[ '_key' ] ?? null ;

            if ( $key !== null )
            {
                $keys[] = (string) $key ;
            }
        }

        return $keys ;
    }

    /**
     * Splits a raw document row into its policy type and its values, in the order of {@see self::KEYS} whatever the
     * order of the attributes in the row. A missing value is an empty one.
     *
     * @param array<string, mixed> $row The raw row.
     *
     * @return array{0:string, 1:array<string>} The policy type, then the values.
     */
    protected function splitRow( array $row ): array
    {
        $values = array_map( static fn( string $key ): string => (string) ( $row[ $key ] ?? '' ) , self::KEYS ) ;
        $ptype  = array_shift( $values ) ;

        return [ $ptype , $values ] ;
    }

    /**
     * Removes filtered policies and returns the removed rules.
     *
     * @param string $sec
     * @param string $ptype
     * @param int $fieldIndex
     * @param string ...$fieldValues
     *
     * @return array The removed rules
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ConstantException
     * @throws ContainerExceptionInterface
     * @throws DependencyException
     * @throws NotFoundException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws Throwable
     * @throws UnsupportedOperationException
     */
    protected function _removeFilteredPolicy( string $sec , string $ptype , int $fieldIndex , string ...$fieldValues ): array
    {
        $conditions = [] ;
        $conditions[] = 'doc.ptype == "' . addslashes( $ptype ) . '"' ;

        foreach ( range( 0 , 5 ) as $i )
        {
            if
            (
                   $fieldIndex <= $i
                && $i < $fieldIndex + count( $fieldValues )
                && $fieldValues[ $i - $fieldIndex ] !== ''
            )
            {
                $conditions[] = 'doc.v' . $i . ' == "' . addslashes( $fieldValues[ $i - $fieldIndex ] ) . '"' ;
            }
        }

        // The matching rules are listed first : they are returned, and deleted by their `_key`.
        $rows = $this->model->list
        ([
            Arango::RAW        => true ,
            Arango::CONDITIONS => $conditions ,
        ]) ;

        $removedRules = [] ;
        $keysToDelete = [] ;

        foreach ( $rows as $row )
        {
            $row = (array) $row ;
            $key = $row[ '_key' ] ?? null ;

            if( $key !== null )
            {
                $keysToDelete[] = (string) $key ;
            }

            [ , $values ] = $this->splitRow( $row ) ;

            $removedRules[] = $this->filterRule( $values ) ;
        }

        $this->deleteRows( $keysToDelete ) ;

        return $removedRules ;
    }

    /**
     * Filters trailing empty values from a rule array.
     *
     * @param array $rule
     * @return array
     */
    public function filterRule( array $rule ): array
    {
        $rule = array_values( $rule ) ;
        $i = count( $rule ) - 1 ;

        for ( ; $i >= 0 ; $i-- )
        {
            if ( $rule[ $i ] !== '' && $rule[ $i ] !== null )
            {
                break ;
            }
        }

        return array_slice( $rule , 0 , $i + 1 ) ;
    }
}
