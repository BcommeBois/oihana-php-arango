<?php

namespace oihana\arango\auth\traits;

use oihana\arango\clients\exceptions\ArangoException;
use oihana\arango\enums\Arango;
use oihana\arango\models\Documents;
use oihana\controllers\enums\Skin;
use oihana\exceptions\BindException;
use oihana\exceptions\ValidationException;
use oihana\signals\notices\Payload;

use org\schema\constants\Schema;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionException;
use Throwable;

use function oihana\arango\helpers\attemptAll;
use function oihana\auth\helpers\casbinSafeSubject;

/**
 * Casbin policy synchronization handlers for the `roles` collection.
 *
 * Handles the role branch of the live RBAC sync : direct
 * `role_has_permissions` edges, indirect `role_has_policies` propagation
 * (one Casbin row per permission of the policy keyed on the role
 * identifier), and the cascade-aware role vertex deletion which wipes
 * every Casbin trace of the role in one shot.
 *
 * Subject convention : every Casbin row keyed on a role uses the role's
 * stable `identifier` (Zitadel role key, pinned at POST time and never
 * mutated). Legacy roles created before the pin convention fall back to
 * `name`, which is also their current Zitadel key — once
 * `php bin/console.php auth:roles:backfill-identifiers` has run, the fallback becomes
 * dead code.
 *
 * The trait expects the consumer class to expose the following protected
 * properties (already declared on
 * {@see \oihana\arango\auth\CasbinPolicySync} via constructor promotion) :
 *  - `?Enforcer $enforcer`
 *  - `string $baseRole`
 *  - `string $domain`
 *  - `?Documents $rolesModel`
 *  - `?Documents $permissionsModel`
 *  - `?Documents $policiesModel`
 *  - `?LoggerInterface $logger`
 *
 * Plus the standalone helper `casbinSafeSubject()`.
 *
 * @package oihana\arango\auth\traits
 * @author  Marc Alcaraz
 */
trait CasbinPolicySyncRoleTrait
{
    /**
     * Makes a role inherit from the base role : adds the grouping `g, <role>, <base role>, <domain>`, so that every
     * permission of the base role — given now or later — is a permission of the role, without being copied onto it.
     *
     * Called once the role holds its stable `identifier` — after its creation, not on its `afterInsert` signal, which
     * fires before the identifier is pinned. The rebuild of the policies writes the same row for every role.
     *
     * Nothing is written without an enforcer or a base role, for the base role itself, for a role that does not exist,
     * or when no role bears the name of the base role — this last case is logged.
     *
     * ```php
     * $sync->inheritBaseRole( '74150077' ) ; // g, role_74150077, guest, my-api
     * ```
     *
     * @param string $roleKey The ArangoDB `_key` of the role.
     *
     * @return bool True when the grouping was written.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    public function inheritBaseRole( string $roleKey ) :bool
    {
        if( !$this->enforcer || $this->baseRole === '' )
        {
            return false ;
        }

        $roleSubject = $this->resolveRoleSubject( $roleKey ) ;

        if( $roleSubject === null )
        {
            return false ;
        }

        $baseSubject = $this->resolveBaseRoleSubject() ;

        if( $baseSubject === null )
        {
            $this->logger?->warning( "CasbinSync: no role named '$this->baseRole' — role '$roleSubject' inherits from no base role" ) ;
            return false ;
        }

        if( $roleSubject === $baseSubject )
        {
            return false ;
        }

        $this->enforcer->addGroupingPolicy( $roleSubject , $baseSubject , $this->domain ) ;

        $this->logger?->info( "CasbinSync: +grouping role '$roleSubject' → base role '$baseSubject'" ) ;

        return true ;
    }

    /**
     * Registers cleanup of Casbin policies / groupings when a role vertex is deleted.
     *
     * The cascade edge purge wired on the Roles model (`role_has_permissions`,
     * `user_has_roles`, declared under `AQL::EDGES` in the model definition,
     * whose `OnDeleteVertex` listener answers the vertex's `afterDelete`
     * signal) removes the edges with a raw AQL query, which bypasses per-edge
     * `afterDelete` signals.
     * As a consequence the normal edge-level Casbin sync is never triggered
     * for those cascaded deletes and policies/groupings would leak.
     *
     * This listener subscribes to the role model's `afterDelete` signal and
     * calls `Enforcer::deleteRole($name)` for every deleted role — which wipes
     * both the `p, <roleName>, ...` policies and the `g, <userId>, <roleName>, ...`
     * groupings in one shot — then `Enforcer::deleteUser($name)`, for the
     * `g, <roleName>, <baseRole>, ...` grouping {@see self::inheritBaseRole()} wrote.
     *
     * @param Documents $rolesModel The roles vertex model.
     */
    public function registerRoleDelete( Documents $rolesModel ) :void
    {
        if( !$this->enforcer )
        {
            return ;
        }

        $rolesModel->afterDelete?->connect( fn( Payload $p ) => $this->onRoleDelete( $p ) , self::REMOVAL_PRIORITY ) ;
    }

    /**
     * Adds: p, roleIdentifier, domain, object, action, effect
     *
     * The Casbin subject for role-level policies is the role's stable
     * `identifier` (Zitadel role key), never the mutable `name`. This way
     * a PATCH rename never has to rewrite policies — `name` drifts but
     * `identifier` is set once at POST time and pinned forever.
     *
     * Legacy fallback: for roles created before the identifier pin
     * convention landed (typically the 3 seeded ones: admin/guest/superadmin
     * when not yet backfilled) we fall back to `$role->name`, which **is**
     * their current Zitadel key. Backfill command:
     * `php bin/console.php auth:roles:backfill-identifiers`.
     *
     * @param string $roleKey
     * @param string $permissionKey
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
    protected function addRolePermissionPolicy( string $roleKey , string $permissionKey ) :void
    {
        $roleSubject = $this->resolveRoleSubject( $roleKey ) ;
        $permission  = $this->permissionsModel?->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $permissionKey ]) ;

        if( !$roleSubject || !$permission )
        {
            return ;
        }

        $this->enforcer->addPolicy( $roleSubject , ...$this->ruleOf( $permission ) ) ;

        $this->logger?->info( "CasbinSync: +policy role '$roleSubject' → perm '$permissionKey'" ) ;
    }

    /**
     * Adds policies for every permission of a policy attached to a role.
     *
     * When a policy vertex is attached to a role via the
     * `role_has_policies` edge, every permission contained in the policy
     * must be materialised in Casbin keyed on the role's stable
     * identifier — otherwise `getImplicitPermissionsForUser` will not
     * walk through `policy_has_permissions` and the role's effective
     * permission set silently misses the policy's permissions.
     *
     * Without this method, the M2M branch (service → policy) is the
     * only path Casbin sees, and self-service callers whose effective
     * permissions depend on a role-attached policy fail
     * `validatePolicyAttachmentPermissions` even though they have the
     * permission "on paper" (in the role's policies tab).
     *
     * @param string $roleKey The role ArangoDB `_key`.
     * @param string $policyKey The policy ArangoDB `_key`.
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
    protected function addRolePolicyPolicies( string $roleKey , string $policyKey ) :void
    {
        $roleSubject = $this->resolveRoleSubject( $roleKey ) ;

        if( !$roleSubject )
        {
            return ;
        }

        $policy = $this->policiesModel?->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $policyKey , Arango::SKIN => Skin::FULL ]) ;

        if( !$policy || empty( $policy->permissions ) )
        {
            return ;
        }

        foreach( $policy->permissions as $permission )
        {
            $this->enforcer->addPolicy( $roleSubject , ...$this->ruleOf( $permission ) ) ;
        }

        $count = count( $policy->permissions ) ;
        $this->logger?->info( "CasbinSync: +$count policies role '$roleSubject' via policy '$policyKey'" ) ;
    }

    /**
     * Called when a role vertex is deleted — wipes every Casbin trace of that role.
     *
     * The payload `data` is the `OLD` document (or list of documents) returned
     * by the ArangoDB `REMOVE` query, so role names are still accessible even
     * though the vertex is gone.
     *
     * @param Payload $payload
     *
     * @return void
     *
     * @throws Throwable The first removal that failed, once every role was tried.
     */
    protected function onRoleDelete( Payload $payload ) :void
    {
        $data = $payload->data ?? null ;

        if( !$data )
        {
            return ;
        }

        $roles = is_array( $data ) ? $data : [ $data ] ;

        attemptAll( $roles , function( mixed $role ) :void
        {
            // Mirror the add/remove convention: policies + groupings are keyed
            // on the role's stable identifier. Fall back to `name` for the
            // legacy roles that still lack an identifier (backfill pending).
            $subject = is_object( $role )
                ? ( $role->identifier ?? $role->name ?? null )
                : ( $role[ 'identifier' ] ?? $role[ 'name' ] ?? null ) ;

            if( !$subject )
            {
                return ;
            }

            // Normalise to a non-purely-numeric string — PHP would otherwise
            // coerce numeric keys and break Casbin's in-memory role manager.
            $subject = casbinSafeSubject( (string) $subject ) ;

            // `deleteRole()` removes the rules of the role and its holders. `deleteUser()` removes the groupings the
            // role is the subject of : the role inherits from the base role as a user holds a role.
            attemptAll
            (
                [
                    fn() :bool => $this->enforcer->deleteRole( $subject ) ,
                    fn() :bool => $this->enforcer->deleteUser( $subject ) ,
                ] ,
                fn( callable $removal ) => $removal()
            ) ;

            $this->logger?->info( "CasbinSync: deleted role '$subject' (purged policies + groupings)" ) ;
        }) ;
    }

    /**
     * Removes: p, roleIdentifier, domain, object, action, effect
     *
     * Same identifier-vs-name convention as `addRolePermissionPolicy`.
     *
     * @param string $roleKey
     * @param string $permissionKey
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
    protected function removeRolePermissionPolicy( string $roleKey , string $permissionKey ) :void
    {
        $roleSubject = $this->resolveRoleSubject( $roleKey ) ;
        $permission  = $this->permissionsModel?->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $permissionKey ]) ;

        if( !$roleSubject || !$permission )
        {
            return ;
        }

        if( isset( $this->roleHeldRules( $roleKey )[ $this->ruleKey( $permission ) ] ) )
        {
            $this->logger?->info( "CasbinSync: =policy role '$roleSubject' → perm '$permissionKey' kept, still granted by a policy" ) ;
            return ;
        }

        $this->enforcer->removePolicy( $roleSubject , ...$this->ruleOf( $permission ) ) ;

        $this->logger?->info( "CasbinSync: -policy role '$roleSubject' → perm '$permissionKey'" ) ;
    }

    /**
     * Removes policies for every permission of a policy detached from a role.
     *
     * Mirror of {@see addRolePolicyPolicies}.
     *
     * @param string $roleKey The role ArangoDB `_key`.
     * @param string $policyKey The policy ArangoDB `_key`.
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
    protected function removeRolePolicyPolicies( string $roleKey , string $policyKey ) :void
    {
        $roleSubject = $this->resolveRoleSubject( $roleKey ) ;

        if( !$roleSubject )
        {
            return ;
        }

        $policy = $this->policiesModel?->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $policyKey , Arango::SKIN => Skin::FULL ]) ;

        if( !$policy || empty( $policy->permissions ) )
        {
            return ;
        }

        // The policy itself never counts : detached, its edge is already gone ; deleted, it is still there.
        $removed = $this->removeUnheldRules( $roleSubject , $policy->permissions , $this->roleHeldRules( $roleKey , $policyKey ) ) ;

        $kept = count( $policy->permissions ) - $removed ;
        $this->logger?->info( "CasbinSync: -$removed policies role '$roleSubject' via policy '$policyKey', $kept kept (still granted by another path)" ) ;
    }

    /**
     * Resolves the Casbin subject of the base role, found by its name : its `identifier`, or its `name` for a legacy
     * role without one.
     *
     * @return string|null null without a base role, or when no role bears its name.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function resolveBaseRoleSubject() :?string
    {
        if( $this->baseRole === '' )
        {
            return null ;
        }

        $role = $this->rolesModel?->get([ Arango::KEY => Schema::NAME , Arango::VALUE => $this->baseRole ]) ;

        if( !$role )
        {
            return null ;
        }

        $subject = $role->identifier ?? $role->name ?? null ;

        return $subject !== null ? casbinSafeSubject( (string) $subject ) : null ;
    }

    /**
     * Resolves the Casbin subject for a role.
     *
     * Roles created since the Zitadel pin convention carry their stable
     * `identifier` (Zitadel role key = Arango `_key` of the role vertex).
     * Legacy roles (admin / guest / superadmin seeded before the pin
     * landed, not yet backfilled) fall back to `name`, which **is** their
     * current Zitadel key — safe for Casbin. Once the backfill command
     * `php bin/console.php auth:roles:backfill-identifiers` has run, every role has an
     * identifier and the fallback becomes dead code.
     *
     * @param string $roleKey The ArangoDB `_key` of the role vertex.
     * @return string|null null if the role vertex is gone.
     *
     * @throws ArangoException
     * @throws BindException
     * @throws ContainerExceptionInterface
     * @throws NotFoundExceptionInterface
     * @throws ReflectionException
     * @throws ValidationException
     */
    protected function resolveRoleSubject( string $roleKey ) :?string
    {
        $role = $this->rolesModel?->get([ Arango::KEY => Schema::_KEY , Arango::VALUE => $roleKey ]) ;

        if( !$role )
        {
            return null ;
        }

        $subject = $role->identifier ?? $role->name ?? null ;

        return $subject !== null ? casbinSafeSubject( (string) $subject ) : null ;
    }
}
