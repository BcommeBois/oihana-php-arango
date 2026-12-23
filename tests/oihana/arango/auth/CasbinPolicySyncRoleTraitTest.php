<?php

namespace tests\oihana\arango\auth;

use oihana\arango\auth\CasbinPolicySync;
use oihana\auth\enums\PermissionEffect;
use oihana\signals\Signal;
use oihana\signals\notices\Payload;

use RuntimeException;

use stdClass;

use PHPUnit\Framework\Attributes\CoversClass;

use tests\oihana\arango\auth\mocks\MockCasbinPolicySync;
use tests\oihana\arango\auth\mocks\SpyEnforcer;
use tests\oihana\arango\auth\mocks\SpyLogger;

/**
 * Characterization coverage for {@see CasbinPolicySyncRoleTrait} — the role
 * branch of the live Casbin RBAC sync.
 *
 * @package tests\oihana\arango\auth
 * @author  Marc Alcaraz
 */
#[CoversClass( CasbinPolicySync::class )]
class CasbinPolicySyncRoleTraitTest extends CasbinSyncTestCase
{
    // ---- addRolePermissionPolicy ----------------------------------------

    public function testAddRolePermissionAddsPolicyKeyedOnRoleIdentifier() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1' ] = $this->role( 'role-id' , 'editor' ) ;

        $permissions = $this->documents( 'permissions' ) ;
        $permissions->getResults[ 'perm1' ] = $this->permission( 'my-api' , 'article' , 'read' ) ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'         => $enforcer ,
            'domain'           => 'fallback' ,
            'rolesModel'       => $roles ,
            'permissionsModel' => $permissions ,
        ]) ;

        $sync->invoke( 'addRolePermissionPolicy' , 'r1' , 'perm1' ) ;

        $this->assertSame
        (
            [ [ 'role-id' , 'my-api' , 'article' , 'read' , 'allow' ] ] ,
            $enforcer->callsFor( 'addPolicy' )
        ) ;
    }

    public function testAddRolePermissionUsesSyncDomainAndAllowDefault() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1' ] = $this->role( 'role-id' ) ;

        // permission lacks domain + effect → fall back to sync domain + ALLOW
        $perm = new stdClass() ;
        $perm->object = 'o' ;
        $perm->action = 'a' ;

        $permissions = $this->documents( 'permissions' ) ;
        $permissions->getResults[ 'perm1' ] = $perm ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'         => $enforcer ,
            'domain'           => 'sync-domain' ,
            'rolesModel'       => $roles ,
            'permissionsModel' => $permissions ,
        ]) ;

        $sync->invoke( 'addRolePermissionPolicy' , 'r1' , 'perm1' ) ;

        $this->assertSame
        (
            [ [ 'role-id' , 'sync-domain' , 'o' , 'a' , PermissionEffect::ALLOW ] ] ,
            $enforcer->callsFor( 'addPolicy' )
        ) ;
    }

    public function testAddRolePermissionIsNoOpWhenRoleOrPermissionMissing() :void
    {
        $enforcer = new SpyEnforcer() ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'         => $enforcer ,
            'rolesModel'       => $this->documents( 'roles' ) ,       // r1 unmapped → null subject
            'permissionsModel' => $this->documents( 'permissions' ) ,
        ]) ;

        $sync->invoke( 'addRolePermissionPolicy' , 'r1' , 'perm1' ) ;

        // role resolves to a value but permission missing also short-circuits
        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1' ] = $this->role( 'role-id' ) ;

        $sync2 = new MockCasbinPolicySync
        ([
            'enforcer'         => $enforcer ,
            'rolesModel'       => $roles ,
            'permissionsModel' => $this->documents( 'permissions' ) , // perm missing
        ]) ;

        $sync2->invoke( 'addRolePermissionPolicy' , 'r1' , 'perm1' ) ;

        $this->assertSame( [] , $enforcer->calls ) ;
    }

    // ---- addRolePolicyPolicies ------------------------------------------

    public function testAddRolePolicyAddsOnePolicyPerPermission() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1' ] = $this->role( 'role-id' ) ;

        $policies = $this->documents( 'policies' ) ;
        $policies->getResults[ 'p1' ] = $this->policy
        ([
            $this->permission( 'my-api' , 'a' , 'read' ) ,
            $this->permission( 'my-api' , 'b' , 'write' ) ,
        ]) ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'      => $enforcer ,
            'rolesModel'    => $roles ,
            'policiesModel' => $policies ,
        ]) ;

        $sync->invoke( 'addRolePolicyPolicies' , 'r1' , 'p1' ) ;

        $this->assertSame
        (
            [
                [ 'role-id' , 'my-api' , 'a' , 'read'  , 'allow' ] ,
                [ 'role-id' , 'my-api' , 'b' , 'write' , 'allow' ] ,
            ] ,
            $enforcer->callsFor( 'addPolicy' )
        ) ;
    }

    public function testAddRolePolicyIsNoOpWhenRoleUnresolved() :void
    {
        $enforcer = new SpyEnforcer() ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'      => $enforcer ,
            'rolesModel'    => $this->documents( 'roles' ) , // unmapped
            'policiesModel' => $this->documents( 'policies' ) ,
        ]) ;

        $sync->invoke( 'addRolePolicyPolicies' , 'r1' , 'p1' ) ;

        $this->assertSame( [] , $enforcer->calls ) ;
    }

    public function testAddRolePolicyIsNoOpWhenPolicyMissingOrEmpty() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1' ] = $this->role( 'role-id' ) ;

        // policy with no permissions
        $policies = $this->documents( 'policies' ) ;
        $policies->getResults[ 'p1' ] = $this->policy( [] ) ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'      => $enforcer ,
            'rolesModel'    => $roles ,
            'policiesModel' => $policies ,
        ]) ;

        $sync->invoke( 'addRolePolicyPolicies' , 'r1' , 'p1' ) ; // empty perms
        $sync->invoke( 'addRolePolicyPolicies' , 'r1' , 'absent' ) ; // policy missing

        $this->assertSame( [] , $enforcer->calls ) ;
    }

    // ---- removeRolePermissionPolicy / removeRolePolicyPolicies ----------

    public function testRemoveRolePermissionRemovesPolicy() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1' ] = $this->role( 'role-id' ) ;

        $permissions = $this->documents( 'permissions' ) ;
        $permissions->getResults[ 'perm1' ] = $this->permission( 'my-api' , 'x' , 'del' ) ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'         => $enforcer ,
            'rolesModel'       => $roles ,
            'permissionsModel' => $permissions ,
        ]) ;

        $sync->invoke( 'removeRolePermissionPolicy' , 'r1' , 'perm1' ) ;

        $this->assertSame
        (
            [ [ 'role-id' , 'my-api' , 'x' , 'del' , 'allow' ] ] ,
            $enforcer->callsFor( 'removePolicy' )
        ) ;
    }

    public function testRemoveRolePermissionIsNoOpWhenUnresolved() :void
    {
        $enforcer = new SpyEnforcer() ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'         => $enforcer ,
            'rolesModel'       => $this->documents( 'roles' ) , // unmapped
            'permissionsModel' => $this->documents( 'permissions' ) ,
        ]) ;

        $sync->invoke( 'removeRolePermissionPolicy' , 'r1' , 'perm1' ) ;

        $this->assertSame( [] , $enforcer->calls ) ;
    }

    public function testRemoveRolePolicyRemovesOnePerPermission() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1' ] = $this->role( 'role-id' ) ;

        $policies = $this->documents( 'policies' ) ;
        $policies->getResults[ 'p1' ] = $this->policy
        ([
            $this->permission( 'my-api' , 'a' , 'read' ) ,
        ]) ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'      => $enforcer ,
            'rolesModel'    => $roles ,
            'policiesModel' => $policies ,
        ]) ;

        $sync->invoke( 'removeRolePolicyPolicies' , 'r1' , 'p1' ) ;

        $this->assertSame
        (
            [ [ 'role-id' , 'my-api' , 'a' , 'read' , 'allow' ] ] ,
            $enforcer->callsFor( 'removePolicy' )
        ) ;
    }

    public function testRemoveRolePermissionKeepsARuleAPolicyOfTheRoleStillGrants() :void
    {
        $enforcer   = new SpyEnforcer() ;
        $permission = $this->permission( 'my-api' , 'a' , 'read' ) ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1' ] = $this->role( 'role-id' ) ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'             => $enforcer ,
            'domain'               => 'my-api' ,
            'rolesModel'           => $roles ,
            'permissionsModel'     => $this->permissionsByKey([ 'k1' => $permission ]) ,
            'roleHasPermissions'   => $this->edgesFrom( 'role_has_permissions'   , [] ) , // the direct edge is already gone
            'roleHasPolicies'      => $this->edgesFrom( 'role_has_policies'      , [ 'roles/r1'    => [ 'policies/p1'    ] ] ) ,
            'policyHasPermissions' => $this->edgesFrom( 'policy_has_permissions' , [ 'policies/p1' => [ 'permissions/k1' ] ] ) ,
        ]) ;

        $sync->invoke( 'removeRolePermissionPolicy' , 'r1' , 'k1' ) ;

        $this->assertSame( [] , $enforcer->callsFor( 'removePolicy' ) ) ;
    }

    public function testRemoveRolePolicyKeepsTheRulesTheRoleHoldsDirectly() :void
    {
        $enforcer = new SpyEnforcer() ;
        $read     = $this->permission( 'my-api' , 'a' , 'read'  ) ;
        $write    = $this->permission( 'my-api' , 'a' , 'write' ) ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1' ] = $this->role( 'role-id' ) ;

        $policies = $this->documents( 'policies' ) ;
        $policies->getResults[ 'p1' ] = $this->policy([ $read , $write ]) ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'           => $enforcer ,
            'domain'             => 'my-api' ,
            'rolesModel'         => $roles ,
            'policiesModel'      => $policies ,
            'permissionsModel'   => $this->permissionsByKey([ 'k1' => $read ]) ,
            'roleHasPermissions' => $this->edgesFrom( 'role_has_permissions' , [ 'roles/r1' => [ 'permissions/k1' ] ] ) ,
            'roleHasPolicies'    => $this->edgesFrom( 'role_has_policies'    , [] ) , // the detached edge is already gone
        ]) ;

        $sync->invoke( 'removeRolePolicyPolicies' , 'r1' , 'p1' ) ;

        $this->assertSame
        (
            [ [ 'role-id' , 'my-api' , 'a' , 'write' , 'allow' ] ] ,
            $enforcer->callsFor( 'removePolicy' ) ,
            'the read rule the role holds directly is kept'
        ) ;
    }

    public function testRemoveRolePolicyRemovesEveryRuleWhenTheGraphCannotBeRead() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1' ] = $this->role( 'role-id' ) ;

        $policies = $this->documents( 'policies' ) ;
        $policies->getResults[ 'p1' ] = $this->policy([ $this->permission( 'my-api' , 'a' , 'read' ) ]) ;

        $direct = $this->edges( 'role_has_permissions' ) ;
        $direct->listThrows = new RuntimeException( 'connection lost' ) ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'           => $enforcer ,
            'rolesModel'         => $roles ,
            'policiesModel'      => $policies ,
            'permissionsModel'   => $this->permissionsByKey( [] ) ,
            'roleHasPermissions' => $direct ,
        ]) ;

        $sync->invoke( 'removeRolePolicyPolicies' , 'r1' , 'p1' ) ;

        $this->assertSame( [ [ 'role-id' , 'my-api' , 'a' , 'read' , 'allow' ] ] , $enforcer->callsFor( 'removePolicy' ) ) ;
    }

    public function testRemoveRolePolicyIsNoOpWhenRoleUnresolvedOrPolicyEmpty() :void
    {
        $enforcer = new SpyEnforcer() ;

        // unresolved role
        $sync = new MockCasbinPolicySync
        ([
            'enforcer'      => $enforcer ,
            'rolesModel'    => $this->documents( 'roles' ) ,
            'policiesModel' => $this->documents( 'policies' ) ,
        ]) ;

        $sync->invoke( 'removeRolePolicyPolicies' , 'r1' , 'p1' ) ;

        // resolved role but empty policy
        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1' ] = $this->role( 'role-id' ) ;

        $policies = $this->documents( 'policies' ) ;
        $policies->getResults[ 'p1' ] = $this->policy( [] ) ;

        $sync2 = new MockCasbinPolicySync
        ([
            'enforcer'      => $enforcer ,
            'rolesModel'    => $roles ,
            'policiesModel' => $policies ,
        ]) ;

        $sync2->invoke( 'removeRolePolicyPolicies' , 'r1' , 'p1' ) ;

        $this->assertSame( [] , $enforcer->calls ) ;
    }

    // ---- inheritBaseRole ------------------------------------------------

    public function testInheritBaseRoleAddsTheGroupingOfTheRoleUnderTheBaseRole() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1'    ] = $this->role( 'role_r1' , 'seller' ) ;
        $roles->getResults[ 'guest' ] = $this->role( 'guest' , 'guest' ) ;

        $sync = new MockCasbinPolicySync
        ([
            'enforcer'   => $enforcer ,
            'domain'     => 'my-api' ,
            'baseRole'   => 'guest' ,
            'rolesModel' => $roles ,
        ]) ;

        $this->assertTrue( $sync->inheritBaseRole( 'r1' ) ) ;

        $this->assertSame( [ [ 'role_r1' , 'guest' , 'my-api' ] ] , $enforcer->callsFor( 'addGroupingPolicy' ) ) ;
    }

    public function testInheritBaseRoleFallsBackOnTheNameOfALegacyBaseRole() :void
    {
        $enforcer = new SpyEnforcer() ;

        $legacy       = new stdClass() ;
        $legacy->name = 'guest' ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1'    ] = $this->role( 'role_r1' ) ;
        $roles->getResults[ 'guest' ] = $legacy ;

        $sync = new MockCasbinPolicySync([ 'enforcer' => $enforcer , 'domain' => 'my-api' , 'baseRole' => 'guest' , 'rolesModel' => $roles ]) ;

        $this->assertTrue( $sync->inheritBaseRole( 'r1' ) ) ;

        $this->assertSame( [ [ 'role_r1' , 'guest' , 'my-api' ] ] , $enforcer->callsFor( 'addGroupingPolicy' ) ) ;
    }

    public function testInheritBaseRoleWritesNothingForTheBaseRoleItself() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'g1'    ] = $this->role( 'guest' , 'guest' ) ;
        $roles->getResults[ 'guest' ] = $this->role( 'guest' , 'guest' ) ;

        $sync = new MockCasbinPolicySync([ 'enforcer' => $enforcer , 'baseRole' => 'guest' , 'rolesModel' => $roles ]) ;

        $this->assertFalse( $sync->inheritBaseRole( 'g1' ) ) ;
        $this->assertSame( [] , $enforcer->calls ) ;
    }

    public function testInheritBaseRoleWritesNothingWithoutABaseRoleOrAnEnforcer() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1'    ] = $this->role( 'role_r1' ) ;
        $roles->getResults[ 'guest' ] = $this->role( 'guest' ) ;

        $withoutBase     = new MockCasbinPolicySync([ 'enforcer' => $enforcer , 'rolesModel' => $roles ]) ;
        $withoutEnforcer = new MockCasbinPolicySync([ 'baseRole' => 'guest' , 'rolesModel' => $roles ]) ;

        $this->assertFalse( $withoutBase->inheritBaseRole( 'r1' ) ) ;
        $this->assertFalse( $withoutEnforcer->inheritBaseRole( 'r1' ) ) ;
        $this->assertSame( [] , $enforcer->calls ) ;
    }

    public function testInheritBaseRoleWritesNothingForAMissingRole() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'guest' ] = $this->role( 'guest' ) ;

        $sync = new MockCasbinPolicySync([ 'enforcer' => $enforcer , 'baseRole' => 'guest' , 'rolesModel' => $roles ]) ;

        $this->assertFalse( $sync->inheritBaseRole( 'unknown' ) ) ;
        $this->assertSame( [] , $enforcer->calls ) ;
    }

    public function testInheritBaseRoleLogsAndWritesNothingWhenNoRoleBearsTheBaseName() :void
    {
        $enforcer = new SpyEnforcer() ;
        $logger   = new SpyLogger() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->getResults[ 'r1' ] = $this->role( 'role_r1' ) ;

        $sync = new MockCasbinPolicySync([ 'enforcer' => $enforcer , 'baseRole' => 'nobody' , 'rolesModel' => $roles , 'logger' => $logger ]) ;

        $this->assertFalse( $sync->inheritBaseRole( 'r1' ) ) ;
        $this->assertSame( [] , $enforcer->calls ) ;
        $this->assertCount( 1 , $logger->messages( 'warning' ) ) ;
    }

    // ---- registerRoleDelete / onRoleDelete ------------------------------

    public function testRegisterRoleDeleteIsNoOpWithoutEnforcer() :void
    {
        $roles = $this->documents( 'roles' ) ;
        $roles->afterDelete = new Signal() ;

        $sync = new MockCasbinPolicySync([ 'rolesModel' => $roles ]) ;
        $sync->registerRoleDelete( $roles ) ;

        $roles->afterDelete->emit( new Payload( type: 'afterDelete' , data: $this->role( 'x' ) ) ) ;

        $this->assertTrue( true ) ;
    }

    public function testRegisterRoleDeleteRemovesTheRulesOfTheRoleAndWhatItInherits() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->afterDelete = new Signal() ;

        $sync = new MockCasbinPolicySync([ 'enforcer' => $enforcer , 'rolesModel' => $roles ]) ;
        $sync->registerRoleDelete( $roles ) ;

        $roles->afterDelete->emit( new Payload( type: 'afterDelete' , data: $this->role( 'role-del' ) ) ) ;

        $this->assertSame( [ [ 'deleteRole' , [ 'role-del' ] ] , [ 'deleteUser' , [ 'role-del' ] ] ] , $enforcer->calls ) ;
    }

    public function testTheRulesOfADeletedRoleAreRemovedAfterEveryOtherListener() :void
    {
        $enforcer = new SpyEnforcer() ;

        $roles = $this->documents( 'roles' ) ;
        $roles->afterDelete = new Signal() ;

        $sync = new MockCasbinPolicySync([ 'enforcer' => $enforcer , 'rolesModel' => $roles ]) ;
        $sync->registerRoleDelete( $roles ) ;

        $before = null ;
        $roles->afterDelete->connect( function() use ( $enforcer , &$before ) :void { $before = $enforcer->calls ; } ) ;

        $roles->afterDelete->emit( new Payload( type: 'afterDelete' , data: $this->role( 'role-del' ) ) ) ;

        $this->assertSame( [] , $before ) ;
        $this->assertNotSame( [] , $enforcer->calls ) ;
    }

    public function testOnRoleDeleteUsesIdentifierThenNameFallbackAndSkipsKeyless() :void
    {
        $enforcer = new SpyEnforcer() ;

        $sync = new MockCasbinPolicySync([ 'enforcer' => $enforcer ]) ;

        // legacy role: no identifier → falls back to name
        $legacy = new stdClass() ;
        $legacy->name = 'legacy-role' ;

        // array-shaped role with identifier
        $arrayRole = [ 'identifier' => 'arr-role' ] ;

        // numeric identifier → casbinSafeSubject prefixes n_
        $numeric = $this->role( '12345' ) ;

        // keyless → skipped
        $keyless = new stdClass() ;

        $sync->invoke( 'onRoleDelete' , new Payload
        (
            type: 'afterDelete' ,
            data: [ $this->role( 'id-role' ) , $legacy , $arrayRole , $numeric , $keyless ]
        ) ) ;

        $this->assertSame
        (
            [
                [ 'deleteRole' , [ 'id-role' ] ] ,
                [ 'deleteUser' , [ 'id-role' ] ] ,
                [ 'deleteRole' , [ 'legacy-role' ] ] ,
                [ 'deleteUser' , [ 'legacy-role' ] ] ,
                [ 'deleteRole' , [ 'arr-role' ] ] ,
                [ 'deleteUser' , [ 'arr-role' ] ] ,
                [ 'deleteRole' , [ 'n_12345' ] ] ,
                [ 'deleteUser' , [ 'n_12345' ] ] ,
            ] ,
            $enforcer->calls
        ) ;
    }

    public function testOnRoleDeleteIsNoOpOnNullData() :void
    {
        $enforcer = new SpyEnforcer() ;

        $sync = new MockCasbinPolicySync([ 'enforcer' => $enforcer ]) ;

        $sync->invoke( 'onRoleDelete' , new Payload( type: 'afterDelete' , data: null ) ) ;

        $this->assertSame( [] , $enforcer->calls ) ;
    }
}
