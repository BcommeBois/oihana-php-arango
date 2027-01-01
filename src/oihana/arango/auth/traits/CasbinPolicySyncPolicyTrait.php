<?php

namespace oihana\arango\auth\traits;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\db\enums\AQL;
use oihana\arango\enums\Arango;
use oihana\arango\enums\Filter;
use oihana\arango\models\Documents;
use oihana\arango\models\Edges;
use oihana\enums\Char;
use oihana\exceptions\BindException;
use oihana\exceptions\ValidationException;
use oihana\signals\notices\Payload;

use org\schema\constants\Schema;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionException;
use Throwable;

use function oihana\arango\db\operators\in;
use function oihana\arango\helpers\attemptAll;
use function oihana\arango\helpers\edgeEndKeys;
use function oihana\core\strings\key;

/**
 * Casbin policy synchronization handlers for the `policies` collection.
 *
 * Handles the policy branch of the live RBAC sync : the `policy_has_permissions`
 * propagation (when a permission is added to / removed from a policy, every
 * subject currently attached to that policy gets its Casbin tuples kept in
 * sync), and the cascade-aware cleanup that runs **before** a policy or
 * permission vertex is deleted (since the cascade edge purge bypasses
 * per-edge `afterDelete` signals).
 *
 * The cleanup methods cover both direct subjects (role / user / service via
 * `*_has_permissions`) and the indirect "policy materialised on subject"
 * path (via `policy_has_permissions` × `service_has_policies` ×
 * `role_has_policies`).
 *
 * The trait expects the consumer class to expose the following protected
 * properties (already declared on
 * {@see \oihana\arango\auth\CasbinPolicySync} via constructor promotion) :
 *  - `?Enforcer $enforcer`
 *  - `string $domain`
 *  - `?Documents $permissionsModel`
 *  - `?Documents $policiesModel`
 *  - `?Edges $policyHasPermissions`
 *  - `?Edges $roleHasPermissions`
 *  - `?Edges $roleHasPolicies`
 *  - `?Edges $userHasPermissions`
 *  - `?Edges $serviceHasPermissions`
 *  - `?Edges $serviceHasPolicies`
 *  - `?LoggerInterface $logger`
 *
 * Plus the cross-trait helpers {@see CasbinPolicySyncRoleTrait::resolveRoleSubject},
 * {@see CasbinPolicySyncUserTrait::resolveUserIdentifier},
 * {@see CasbinPolicySyncServiceTrait::resolveServiceSubject},
 * {@see CasbinPolicySyncServiceTrait::resolveServicesForPolicy},
 * {@see CasbinPolicySyncServiceTrait::removeServicePolicyPolicies} and
 * {@see CasbinPolicySyncRoleTrait::removeRolePolicyPolicies}.
 *
 * @package oihana\arango\auth\traits
 * @author  Marc Alcaraz
 */
trait CasbinPolicySyncPolicyTrait
{
    /**
     * The bind variable of the values that select the documents to delete.
     */
    private const string BIND_DELETED = 'deletedValues' ;

    /**
     * Registers cleanup of Casbin tuples when a permission vertex is about to be deleted.
     *
     * Subscribes to the permissions model's `beforeDelete` signal (not
     * `afterDelete` like role / user / service): a permission is not itself
     * a Casbin subject, so the tuples to purge are keyed on the role / user /
     * service vertices that point to it. We must enumerate those subjects
     * via the inbound `*_has_permissions` and `policy_has_permissions` edges
     * **before** the cascade edge purge fires — once `afterDelete` runs,
     * the edges are gone and the subject set is unrecoverable.
     *
     * Wired alongside the existing `registerRoleDelete` / `registerUserDelete`
     * / `registerServiceDelete` so every delete path (HTTP controller, CLI
     * command, raw model call, future transitive cascade) automatically
     * cleans the `rbac` collection.
     *
     * @param Documents $permissionsModel The permissions vertex model.
     */
    public function registerPermissionDelete( Documents $permissionsModel ) :void
    {
        if( !$this->enforcer )
        {
            return ;
        }

        $permissionsModel->beforeDelete?->connect( fn( Payload $p ) => $this->onPermissionDelete( $p ) ) ;
    }

    /**
     * Registers cleanup of Casbin tuples when a policy vertex is about to be deleted.
     *
     * Symmetric to {@see registerPermissionDelete} but for policies. Connects
     * to `beforeDelete` because the cleanup walks `*_has_policies` and
     * `policy_has_permissions` edges that the cascade purge wipes via raw
     * AQL (bypassing per-edge `afterDelete` signals).
     *
     * @param Documents $policiesModel The policies vertex model.
     */
    public function registerPolicyDelete( Documents $policiesModel ) :void
    {
        if( !$this->enforcer )
        {
            return ;
        }

        $policiesModel->beforeDelete?->connect( fn( Payload $p ) => $this->onPolicyDelete( $p ) ) ;
    }

    /**
     * Called before one or more permission vertices are deleted.
     *
     * The payload `context` mirrors the `$init` array passed to
     * `Documents::delete()` : {@see keysToDelete()} reads which permissions
     * it names. Each key triggers the existing edge-walk + Enforcer purge.
     *
     * A rule that cannot be removed throws : the permission is then not deleted,
     * and its deletion can be tried again.
     *
     * @param Payload $payload
     *
     * @return void
     *
     * @throws Throwable The first cleanup that failed, once every permission was tried.
     */
    protected function onPermissionDelete( Payload $payload ) :void
    {
        $keys = $this->keysToDelete( $payload ) ;

        attemptAll( $keys , function( mixed $key ) use ( $keys ) :void
        {
            if( !$key )
            {
                return ;
            }

            try
            {
                $this->cleanupPermissionDerivedPolicies( (string) $key , $keys ) ;
            }
            catch( Throwable $e )
            {
                $this->logger?->error( "CasbinSync: permission cleanup failed for '$key', it is not deleted: " . $e->getMessage() ) ;
                throw $e ;
            }
        }) ;
    }

    /**
     * Called before one or more policy vertices are deleted.
     *
     * Same payload contract as {@see onPermissionDelete}: the keys come from
     * {@see keysToDelete()}. Each key triggers the existing
     * service / role attached-subjects purge, and a failure throws the same way.
     *
     * @param Payload $payload
     *
     * @return void
     *
     * @throws Throwable The first cleanup that failed, once every policy was tried.
     */
    protected function onPolicyDelete( Payload $payload ) :void
    {
        $keys = $this->keysToDelete( $payload ) ;

        attemptAll( $keys , function( mixed $key ) :void
        {
            if( !$key )
            {
                return ;
            }

            try
            {
                $this->cleanupPolicyDerivedPolicies( (string) $key ) ;
            }
            catch( Throwable $e )
            {
                $this->logger?->error( "CasbinSync: policy cleanup failed for '$key', it is not deleted: " . $e->getMessage() ) ;
                throw $e ;
            }
        }) ;
    }

    /**
     * Removes every Casbin policy derived from a permission about to be deleted.
     *
     * Motivation — a permission is not itself a Casbin subject. It surfaces in
     * the `(object, action, effect)` tuple of every policy that references it,
     * keyed on a subject (role identifier, user identifier or service
     * identifier). When the permission vertex is deleted, the native cascade
     * purges the inbound edges (`role_has_permissions`,
     * `user_has_permissions`, `service_has_permissions` and
     * `policy_has_permissions`) via raw AQL `REMOVE`, which bypasses per-edge
     * `afterDelete` signals — so the corresponding `removePolicy` calls never
     * fire and policies survive in the `rbac` collection as orphan rows. Any
     * subject keyed on those rows (role / user / M2M service) keeps passing
     * Casbin checks against an object/action that no longer exists.
     *
     * Strategy (approach B — targeted by edges) :
     *   1. Read the permission to capture `(domain, object, action, effect)`.
     *   2. Walk each direct inbound edge type, resolve every subject's stable
     *      identifier and call `removePolicy(subject, ...)` once per match.
     *   3. Walk `policy_has_permissions` to find policies that hold this
     *      permission, then for each policy walk `service_has_policies` /
     *      `role_has_policies` to find every subject that holds that policy,
     *      and `removePolicy` keyed on the subject's identifier (this covers
     *      the indirect "policy materialised on subject" path that no direct
     *      edge expresses).
     *
     * Two permissions can write the same rule : a subject that still holds another
     * one keeps it.
     *
     * This method must be called **before** the permission vertex is removed
     * from Arango — once the cascade fires, the inbound edges are gone and
     * we can no longer enumerate the subjects to purge.
     *
     * @param string       $permissionKey The `_key` of the permission about to be deleted.
     * @param array<mixed> $deleted       The `_key` of every permission deleted by the same call : none of them gives a right any more.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    public function cleanupPermissionDerivedPolicies( string $permissionKey , array $deleted = [] ) :void
    {
        if( !$this->enforcer || !$this->permissionsModel )
        {
            return ;
        }

        $permission = $this->permissionsModel->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $permissionKey ]) ;

        if( !$permission )
        {
            return ;
        }

        // Narrow the schema-typed `mixed` attributes to `string` so the helpers
        // below can rely on strict types without sprinkling casts at every call
        // site. A non-string value falls back to the same defaults the existing
        // listeners use when the field is absent.
        [ $domain , $object , $action , $effect ] = $this->ruleOf( $permission ) ;

        $permissionId = "permissions/$permissionKey" ;
        $purges       = [] ;
        $purged       = 0 ;

        // A subject that holds the same rule through another permission keeps it. Reading what each one holds is only worth
        // it when such a permission exists.
        $deleted = [ ...array_map( strval( ... ) , $deleted ) , $permissionKey ] ;
        $rule    = $this->ruleKey( $permission ) ;
        $twin    = $this->hasTwinPermission( $permission , $deleted ) ;

        $role    = fn( string $key ) :?string => $twin && isset( $this->roleHeldRules   ( $key , null , $deleted )[ $rule ] ) ? null : $this->resolveRoleSubject   ( $key ) ;
        $service = fn( string $key ) :?string => $twin && isset( $this->serviceHeldRules( $key , null , $deleted )[ $rule ] ) ? null : $this->resolveServiceSubject( $key ) ;
        $user    = fn( string $key ) :?string => $twin && isset( $this->userHeldRules   ( $key ,        $deleted )[ $rule ] ) ? null : $this->resolveUserIdentifier( $key ) ;

        // Direct subjects: role, user, service
        if( $this->roleHasPermissions )
        {
            $purges[] = fn() :int => $this->purgePoliciesByEdges
            (
                $this->roleHasPermissions ,
                $permissionId ,
                $role ,
                $domain , $object , $action , $effect
            ) ;
        }

        if( $this->userHasPermissions )
        {
            $purges[] = fn() :int => $this->purgePoliciesByEdges
            (
                $this->userHasPermissions ,
                $permissionId ,
                $user ,
                $domain , $object , $action , $effect
            ) ;
        }

        if( $this->serviceHasPermissions )
        {
            $purges[] = fn() :int => $this->purgePoliciesByEdges
            (
                $this->serviceHasPermissions ,
                $permissionId ,
                $service ,
                $domain , $object , $action , $effect
            ) ;
        }

        // Indirect subjects: policy_has_permissions → (service_has_policies | role_has_policies)
        if( $this->policyHasPermissions && ( $this->serviceHasPolicies || $this->roleHasPolicies ) )
        {
            $purges[] = fn() :int => $this->purgePoliciesViaPolicy( $permissionId , $service , $role , $domain , $object , $action , $effect ) ;
        }

        attemptAll( $purges , function( callable $purge ) use ( &$purged ) :void { $purged += $purge() ; } ) ;

        $this->logger?->info( "CasbinSync: permission '$permissionKey' derived policies cleaned ($purged purged)" ) ;
    }

    /**
     * Removes every Casbin policy derived from attaching the given policy to a
     * subject (service OR role), for every subject currently holding the
     * policy.
     *
     * Motivation — policies are not Casbin subjects: when a policy is attached
     * to a service via `service_has_policies` (or to a role via
     * `role_has_policies`), the corresponding edge listener materialises one
     * Casbin policy per permission in the policy, keyed by the subject :
     *
     * ```
     * p, service:<service._key>, <domain>, <object>, <action>, <effect>
     * p, <roleIdentifier>, <domain>, <object>, <action>, <effect>
     * ```
     *
     * Deleting a policy triggers a cascade purge of the `*_has_policies`
     * edges via raw AQL `REMOVE`, which bypasses per-edge `afterDelete`
     * signals — so the derived policies would survive in the `rbac`
     * collection and M2M subjects would keep passing Casbin checks for
     * capabilities that no longer exist. Silent security gap.
     *
     * This method must be called **before** the policy vertex is removed from
     * Arango (it reads `policy.permissions` and the current `*_has_policies`
     * edges, which both disappear once the cascade runs).
     *
     * @param string $policyKey The `_key` of the policy about to be deleted.
     *
     * @return void
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    public function cleanupPolicyDerivedPolicies( string $policyKey ) :void
    {
        if( !$this->enforcer || ( !$this->serviceHasPolicies && !$this->roleHasPolicies ) )
        {
            return ;
        }

        $serviceKeys = $this->resolveServicesForPolicy( $policyKey ) ;
        $roleKeys    = $this->resolveRolesForPolicy   ( $policyKey ) ;

        attemptAll
        (
            [
                ...array_map( fn( string $serviceKey ) => fn() => $this->removeServicePolicyPolicies( $serviceKey , $policyKey ) , $serviceKeys ) ,
                ...array_map( fn( string $roleKey    ) => fn() => $this->removeRolePolicyPolicies   ( $roleKey    , $policyKey ) , $roleKeys    ) ,
            ] ,
            fn( callable $removal ) => $removal()
        ) ;

        $this->logger?->info( "CasbinSync: policy '$policyKey' derived policies cleaned for " . count( $serviceKeys ) . ' service(s) + ' . count( $roleKeys ) . ' role(s)' ) ;
    }

    /**
     * Propagates a `policy_has_permissions` insertion to every subject
     * (service or role) currently attached to the policy.
     *
     * Walks both `service_has_policies` and `role_has_policies` for the
     * policy, then for each attached subject adds one Casbin row :
     *
     * ```
     * p, service:<service._key>, <domain>, <object>, <action>, <effect>
     * p, <roleIdentifier>, <domain>, <object>, <action>, <effect>
     * ```
     *
     * Without this propagation, an admin attaching a permission to a policy
     * would only update the rbac collection at the next full materialization
     * (`php bin/console.php auth:materialize`) — subjects already attached to the policy
     * would keep operating on a stale permission set until then.
     *
     * Casbin's `addPolicy` is idempotent (returns false on duplicates) so a
     * subject already granted the same permission via another source (a
     * sibling policy or a direct `*_has_permissions` edge) keeps a single
     * row in rbac.
     *
     * @param string $policyKey The policy ArangoDB `_key`.
     * @param string $permissionKey The permission ArangoDB `_key`.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function addPolicyPermissionPolicy( string $policyKey , string $permissionKey ) :void
    {
        $ctx = $this->loadPolicyPermissionContext( $policyKey , $permissionKey ) ;

        if( !$ctx )
        {
            return ;
        }

        $count = 0 ;

        foreach( $ctx[ 'serviceKeys' ] as $serviceKey )
        {
            $subject = $this->resolveServiceSubject( $serviceKey ) ;

            if( $this->enforcer->addPolicy( $subject , ...$ctx[ 'rule' ] ) )
            {
                $count++ ;
            }
        }

        foreach( $ctx[ 'roleKeys' ] as $roleKey )
        {
            $subject = $this->resolveRoleSubject( $roleKey ) ;

            if( !$subject )
            {
                continue ;
            }

            if( $this->enforcer->addPolicy( $subject , ...$ctx[ 'rule' ] ) )
            {
                $count++ ;
            }
        }

        $this->logger?->info( "CasbinSync: +perm '$permissionKey' on $count subject(s) via policy '$policyKey'" ) ;
    }

    /**
     * Propagates a `policy_has_permissions` deletion to every service AND
     * every role currently attached to the policy.
     *
     * Symmetric to {@see addPolicyPermissionPolicy}: removes the
     * `(subject, domain, object, action, effect)` row keyed on each
     * attached subject (the service's namespaced `service:{_key}` or
     * the role identifier). A subject that still holds the same rule by
     * another path keeps it ({@see CasbinPolicySyncGrantTrait}).
     *
     * @param string $policyKey The policy ArangoDB `_key`.
     * @param string $permissionKey The permission ArangoDB `_key`.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function removePolicyPermissionPolicy( string $policyKey , string $permissionKey ) :void
    {
        $ctx = $this->loadPolicyPermissionContext( $policyKey , $permissionKey ) ;

        if( !$ctx )
        {
            return ;
        }

        $count   = 0 ;
        $ruleKey = $this->ruleKey( $ctx[ 'permission' ] ) ;

        $remove = function( ?string $subject , ?array $held ) use ( $ctx , $ruleKey , &$count ) :void
        {
            if( $subject && !isset( $held[ $ruleKey ] ) && $this->enforcer->removePolicy( $subject , ...$ctx[ 'rule' ] ) )
            {
                $count++ ;
            }
        } ;

        attemptAll
        (
            [
                ...array_map( fn( string $key ) => fn() => $remove( $this->resolveServiceSubject( $key ) , $this->serviceHeldRules( $key ) ) , $ctx[ 'serviceKeys' ] ) ,
                ...array_map( fn( string $key ) => fn() => $remove( $this->resolveRoleSubject   ( $key ) , $this->roleHeldRules   ( $key ) ) , $ctx[ 'roleKeys'    ] ) ,
            ] ,
            fn( callable $removal ) => $removal()
        ) ;

        $this->logger?->info( "CasbinSync: -perm '$permissionKey' on $count subject(s) via policy '$policyKey'" ) ;
    }

    /**
     * Returns the `_key` of every document a deletion is about to remove.
     *
     * A deletion by `_key` carries them. One by another attribute, or with conditions, carries what selects the documents :
     * they are read with the same selection, while they are still there.
     *
     * @param Payload $payload The `beforeDelete` notice : its `context` is what `Documents::delete()` received, its `target` the model.
     *
     * @return array<mixed> The keys. Given by the caller, they are not checked : an empty one may be among them.
     *
     * @throws Throwable When the documents cannot be read.
     */
    private function keysToDelete( Payload $payload ) :array
    {
        $context    = $payload->context ?? [] ;
        $values     = $context[ Arango::VALUE ] ?? [] ;
        $values     = is_array( $values ) ? array_values( $values ) : [ $values ] ;
        $conditions = $context[ Arango::CONDITIONS ] ?? [] ;
        $key        = $context[ Arango::KEY        ] ?? Schema::_KEY ;
        $model      = $payload->target ;

        if( $values === [] || ( $key === Schema::_KEY && $conditions === [] ) || !( $model instanceof Documents ) )
        {
            return $values ;
        }

        $documents = $model->list
        ([
            Arango::BINDS        => [ ...( $context[ Arango::BINDS ] ?? [] ) , self::BIND_DELETED => $values ] ,
            Arango::CONDITIONS   => [ in( key( $key , AQL::DOC ) , Char::AT_SIGN . self::BIND_DELETED ) , ...$conditions ] ,
            Arango::LIMIT        => 0 ,
            Arango::QUERY_FIELDS => [ Schema::_KEY => Filter::DEFAULT ] ,
        ]) ;

        return array_column( $documents , Schema::_KEY ) ;
    }

    /**
     * Loads the shared context used by `addPolicyPermissionPolicy` and
     * `removePolicyPermissionPolicy` : looks up the permission, resolves
     * every service AND role currently attached to the policy, and
     * returns a precomputed bundle. Returns null when nothing can be
     * done (no enforcer, missing permission, no attached subjects).
     *
     * Lifted out of the two propagation handlers to avoid duplicating
     * the early-return + lookup + (domain, object, action, effect)
     * extraction. Keeps both handlers down to a clean two-loop body.
     *
     * @param string $policyKey The policy ArangoDB `_key`.
     * @param string $permissionKey The permission ArangoDB `_key`.
     *
     * @return array{
     *   permission:  object ,
     *   serviceKeys: string[] ,
     *   roleKeys:    string[] ,
     *   rule:        array{0:string,1:string,2:string,3:string} ,
     * }|null
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function loadPolicyPermissionContext( string $policyKey , string $permissionKey ) :?array
    {
        if( !$this->enforcer || !$this->permissionsModel )
        {
            return null ;
        }

        $permission = $this->permissionsModel->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $permissionKey ]) ;

        if( !$permission )
        {
            return null ;
        }

        $serviceKeys = $this->serviceHasPolicies ? $this->resolveServicesForPolicy( $policyKey ) : [] ;
        $roleKeys    = $this->roleHasPolicies    ? $this->resolveRolesForPolicy   ( $policyKey ) : [] ;

        if( empty( $serviceKeys ) && empty( $roleKeys ) )
        {
            return null ;
        }

        return
        [
            'permission'  => $permission ,
            'serviceKeys' => $serviceKeys ,
            'roleKeys'    => $roleKeys ,
            'rule'        => $this->ruleOf( $permission ) ,
        ] ;
    }

    /**
     * Lists every edge of the given relation pointing to `$permissionId`,
     * resolves each `_from` vertex into its Casbin subject through `$resolver`,
     * and removes the matching `(subject, domain, object, action, effect)`
     * policy via the Enforcer.
     *
     * Used by {@see cleanupPermissionDerivedPolicies} for the three direct
     * inbound relations: `role_has_permissions`, `user_has_permissions` and
     * `service_has_permissions`.
     *
     * @param Edges    $edges        The inbound edge relation.
     * @param string   $permissionId The permission's `_id` (e.g. `permissions/123`).
     * @param callable $resolver     Maps an Arango `_key` to its Casbin subject string,
     *                               or null if the subject cannot be resolved, or keeps the rule.
     * @param string   $domain
     * @param string   $object
     * @param string   $action
     * @param string   $effect
     *
     * @return int The number of policies actually removed.
     *
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws ArangoException
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     */
    private function purgePoliciesByEdges
    (
        Edges    $edges ,
        string   $permissionId ,
        callable $resolver ,
        string   $domain ,
        string   $object ,
        string   $action ,
        string   $effect
    )
    :int
    {
        $rows = $edges->list
        ([
            Arango::CONDITIONS => [ 'doc._to == @permId' ] ,
            Arango::BINDS      => [ 'permId' => $permissionId ] ,
        ]) ;

        $purged = 0 ;

        attemptAll( edgeEndKeys( $rows , Schema::_FROM ) , function( string $key ) use ( $resolver , $domain , $object , $action , $effect , &$purged ) :void
        {
            $subject = $resolver( $key ) ;

            if( !$subject )
            {
                return ;
            }

            $this->enforcer->removePolicy( $subject , $domain , $object , $action , $effect ) ;
            $purged++ ;
        }) ;

        return $purged ;
    }

    /**
     * Removes every Casbin policy derived from the permission via the
     * indirect "policy materialised on subject" path: lists policies
     * that hold the permission, then for each policy lists the
     * services and roles that hold the policy, and removes the
     * `(subject, domain, object, action, effect)` policy keyed on
     * each of them.
     *
     * Used by {@see cleanupPermissionDerivedPolicies}. Direct edges
     * are already covered by {@see purgePoliciesByEdges}; this method
     * covers the case where the policy was materialised by the
     * `service_policy` / `role_policy` listener and no direct
     * `service_has_permissions` / `role_has_permissions` edge ever
     * existed.
     *
     * @param string   $permissionId
     * @param callable $service Maps the `_key` of a service to its Casbin subject, or null when it has none or keeps the rule.
     * @param callable $role    Maps the `_key` of a role to its Casbin subject, or null when it has none or keeps the rule.
     * @param string   $domain
     * @param string   $object
     * @param string   $action
     * @param string   $effect
     *
     * @return int The number of policies actually removed.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    private function purgePoliciesViaPolicy
    (
        string   $permissionId ,
        callable $service ,
        callable $role ,
        string   $domain ,
        string   $object ,
        string   $action ,
        string   $effect
    )
    :int
    {
        $policyRows = $this->policyHasPermissions->list
        ([
            Arango::CONDITIONS => [ 'doc._to == @permId' ] ,
            Arango::BINDS      => [ 'permId' => $permissionId ] ,
        ]) ;

        $purged = 0 ;

        $purge = function( ?string $subject ) use ( $domain , $object , $action , $effect , &$purged ) :void
        {
            if( $subject )
            {
                $this->enforcer->removePolicy( $subject , $domain , $object , $action , $effect ) ;
                $purged++ ;
            }
        } ;

        // The subjects of a policy are its services, by their namespaced subject, and its roles, by their stable identifier.
        attemptAll( edgeEndKeys( $policyRows , Schema::_FROM ) , fn( string $policyKey ) => attemptAll
        (
            [
                fn() => attemptAll( $this->resolveServicesForPolicy( $policyKey ) , fn( string $key ) => $purge( $service( $key ) ) ) ,
                fn() => attemptAll( $this->resolveRolesForPolicy   ( $policyKey ) , fn( string $key ) => $purge( $role   ( $key ) ) ) ,
            ] ,
            fn( callable $removal ) => $removal()
        )) ;

        return $purged ;
    }

    /**
     * Lists every role currently attached to the given policy via the
     * `role_has_policies` edge.
     *
     * @param string $policyKey The policy ArangoDB `_key`.
     *
     * @return string[] Distinct role `_key`s — empty array when no role is attached.
     *
     * @throws Throwable When the edges cannot be read : taking the policy for unattached would leave its rules.
     */
    private function resolveRolesForPolicy( string $policyKey ) :array
    {
        if( !$this->roleHasPolicies )
        {
            return [] ;
        }

        $edges = $this->roleHasPolicies->list
        ([
            Arango::CONDITIONS => [ 'doc._to == @policyId' ] ,
            Arango::BINDS      => [ 'policyId' => "policies/$policyKey" ] ,
        ]) ;

        return edgeEndKeys( $edges , Schema::_FROM ) ;
    }
}
