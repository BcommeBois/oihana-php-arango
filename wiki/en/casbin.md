# Casbin RBAC adapter

The [`src/oihana/arango/casbin/`](../../src/oihana/arango/casbin/) folder contains a single class: `ArangoCasbinAdapter`. It adapts the [Casbin](https://casbin.org/) engine (RBAC / ABAC) to an ArangoDB collection by going through a standard framework [`Documents`](models.md) model.

## Why a dedicated adapter

Casbin handles the **logic** of authorization (RBAC / ABAC models, *enforcer*, *matcher* policies). It knows nothing about storage: it consumes an *adapter* to persist, read, update *policies*. The default official adapter is file-based (CSV); for a multi-tenant, multi-user application, or one that dynamically modifies its policies, a database *adapter* is needed.

`ArangoCasbinAdapter` plays this role:

- **Persistence** of *policies* in an ArangoDB collection (typically `rbac`).
- **Loading** at *enforcer* startup or on demand (filtered mode).
- **Consistency** with the rest of the framework — `bind variables`, `_key` handling, DI integration.
- **Full Casbin compatibility**: implements the four standard interfaces.

## Casbin interfaces implemented

The adapter implements **all the Casbin persistence interfaces**:

| Interface | Brings |
|---|---|
| `Casbin\Persist\Adapter` | Base API: `loadPolicy`, `savePolicy`, `addPolicy`, `removePolicy`, `removeFilteredPolicy`. |
| `Casbin\Persist\BatchAdapter` | `addPolicies`, `removePolicies` in batch (bulk insert / delete). |
| `Casbin\Persist\FilteredAdapter` | `loadFilteredPolicy` — loads a *policy* subset through a filter (useful in multi-tenant). |
| `Casbin\Persist\UpdatableAdapter` | `updatePolicy`, `updatePolicies`, `updateFilteredPolicies` — replacement of existing rules. |

Concretely, any standard Casbin `Enforcer` can use this adapter without modification.

### A removal that fails throws

`removePolicy()`, `removePolicies()` and `removeFilteredPolicy()` throw a `CasbinException` when the database refuses or
does not answer. Casbin then keeps the rule in memory, as the collection does: the right still applies, and the caller
knows it. `removePolicies()` tries every rule before it throws the first error.

### A rule is read as it is written

A comma, a quote or an empty field stays in its place. A field missing at the end of a rule counts as an empty one.

## Composition

The adapter doesn't contain its own data access layer. It **consumes a `Documents` model** configured on the RBAC collection. This guarantees:

- A **single source of truth** for ArangoDB access conventions (bind, validation, hooks).
- **Consistency** between *policies* written by Casbin and the read queries done by the rest of the application (a manual *dump* of a *policy* uses the same tools).
- **Portability**: if you change the target collection or the fields, you modify the model definition, not the adapter.

```php
public function __construct
(
    Documents|DocumentsModel $model  ,
    ?LoggerInterface         $logger = null
)
```

## Structure of a Casbin *policy* in ArangoDB

Casbin uses a key/value structure with seven possible slots per *policy*:

```php
public const array KEYS = [ 'ptype' , 'v0' , 'v1' , 'v2' , 'v3' , 'v4' , 'v5' ] ;
```

| Key | Role |
|---|---|
| `ptype` | Policy type (`p` for permission, `g` for group, etc.). |
| `v0` | First element (subject — user or role). |
| `v1` | Second element (object — resource). |
| `v2` | Third element (action — HTTP verb, business operation). |
| `v3` to `v5` | Optional elements — multi-tenant domain, context, conditions. |

A Casbin document in the `rbac` collection looks like:

```json
{
    "_key": "p:alice:users:read",
    "ptype": "p",
    "v0":    "alice",
    "v1":    "users",
    "v2":    "read"
}
```

The adapter maps between this structure and the Casbin API. The `_key` format is defined by convention — typically `<ptype>:<v0>:<v1>:<v2>`.

## DI definition

```php
use DI\Container ;
use Casbin\Enforcer ;
use oihana\arango\casbin\ArangoCasbinAdapter ;
use Psr\Log\LoggerInterface ;

return
[
    // Documents model on the rbac collection
    Models::RBAC => fn( Container $c ) => new Documents( $c ,
    [
        AQL::COLLECTION => 'rbac'             ,
        AQL::DATABASE   => Databases::ARANGO  ,
        AQL::FIELDS     =>
        [
            Prop::_KEY => Filter::DEFAULT ,
            'ptype'    => Filter::DEFAULT ,
            'v0'       => Filter::DEFAULT ,
            'v1'       => Filter::DEFAULT ,
            'v2'       => Filter::DEFAULT ,
            'v3'       => Filter::DEFAULT ,
            'v4'       => Filter::DEFAULT ,
            'v5'       => Filter::DEFAULT ,
        ] ,
    ]) ,

    // Casbin adapter plugged into the model
    Services::CASBIN_ADAPTER => fn( Container $c ) => new ArangoCasbinAdapter
    (
        $c->get( Models::RBAC )                ,
        $c->get( LoggerInterface::class )
    ) ,

    // Standard Casbin Enforcer that consumes the adapter
    Services::CASBIN_ENFORCER => fn( Container $c ) => new Enforcer
    (
        '/path/to/rbac_model.conf'             ,
        $c->get( Services::CASBIN_ADAPTER )
    ) ,
] ;
```

The Casbin `Enforcer` is then consumed throughout the application via:

```php
$enforcer = $container->get( Services::CASBIN_ENFORCER ) ;

if ( $enforcer->enforce( $userKey , 'users' , 'read' ) )
{
    // authorized
}
```

## *Policy* synchronization from *edges*

A typical convention: Casbin *policies* are **derived** from a canonical state stored in *edges* (relations between `users` ↔ `roles`, `roles` ↔ `permissions`, etc.). A dedicated command materializes the *edges* into *policies*:

```bash
php bin/console.php auth:sync:policies
```

The flow:

1. Read the canonical *edges* (`user_has_roles`, `role_has_permissions`, `policy_has_permissions`).
2. Compute the set of equivalent Casbin tuples.
3. Wipe the `rbac` collection.
4. Insert the new tuples in batch via `BatchAdapter::addPolicies()`.

Advantage: a single *source of truth* (the *edges*), a denormalized view (the Casbin *policies*) regenerable on demand.

### Live sync: a removal checks the other paths

`CasbinPolicySync` keeps the view up to date at each *edge* insertion or removal, without a full rebuild. Casbin keeps
**one** *policy* per `(subject, domain, object, action, effect)`, whatever path grants it. Yet a role can hold the same
permission directly (`role_has_permissions`) and through one or more policies (`role_has_policies` →
`policy_has_permissions`); so can a service (`service_has_permissions`, `service_has_policies`). A user can hold
two permissions that write the same rule.

A removal therefore removes the *policy* only when **no other path** still grants it to the subject
(`CasbinPolicySyncGrantTrait`): detaching a policy from a role that also holds its permissions directly leaves the role
its rights. Deleting a policy ignores the deleted policy, whose *edges* are still there when the signal runs. Deleting a
**permission** removes it from every subject, except those that hold the same rule through another permission. The
permissions deleted by the same call do not count.

A permission or a policy may be named by its `_key`, by another attribute (`Arango::KEY`) or with conditions: the rules
removed are those of the documents really deleted.

When the graph cannot be read during the check, the *policy* is removed anyway and a warning is logged: a lost right
comes back at the next rebuild, while a right kept by mistake would stay granted.

When the removal itself fails, the exception goes up to the caller, once every other rule was tried:

| What is deleted | What is left | What to do |
|---|---|---|
| A permission, a policy | Nothing is deleted: the rules are removed first | Try again |
| An *edge*, a role, a user, a service | It is deleted, but some rules still apply | Rebuild the rules from the graph |

These removals run after the other listeners of the signal (`CasbinPolicySync::REMOVAL_PRIORITY`): an error prevents
neither the purge of the *edges* nor the invalidation of the caches.

### A base role, every other role inherits from

`CasbinPolicySync::BASE_ROLE` names a role **every other role inherits from** — the role every account must hold, for
instance `guest`. The inheritance is one grouping row per role, `g, <role>, <base role>, <domain>` : Casbin follows
groupings step by step, and every permission of the base role — given now or later — is a permission of the role,
without being copied onto it. The model must declare a grouping with a domain, `g = _, _, _`.

```php
$sync = new CasbinPolicySync
([
    CasbinPolicySync::BASE_ROLE => 'guest' ,
    CasbinPolicySync::DOMAIN    => 'my-api' ,
    // …
]) ;

$sync->inheritBaseRole( '74150077' ) ; // g, role_74150077, guest, my-api
```

`inheritBaseRole()` is called **once the role is created and its identifier pinned** — not on the `afterInsert` signal,
which fires before. It writes nothing without a base role, for the base role itself, nor for a missing role ; when no
role bears the name of the base role, it says so in the log. A role deleted loses its row with the
others. The rebuild must write the same row for every role.

## The level of a user — `UserMaxLevelResolver`

`UserMaxLevelResolver` stores on each user the highest `level` of its roles, in `maxLevel`. A route then compares two users without reading their roles again.

```php
use oihana\arango\auth\UserMaxLevelResolver ;

$resolver = new UserMaxLevelResolver( $users , $userHasRoles , $roles , $logger ) ;

$resolver->register()    ; // computes again when a role is given, taken away, or changes its level
$resolver->backfillAll() ; // once, for the users that already exist
```

A user without a role has the level `0`. `recompute( $userKeys )` computes a few users again.

## Known pitfalls

### `savePolicy()` resets everything

`Adapter::savePolicy()` is designed to **write all** *policies* at once. If you call it accidentally (e.g. by wiring `Enforcer::savePolicy()` at the end of an operation), you lose all *policies* in DB and only write those currently in the *enforcer*'s memory.

Golden rule: **never call `savePolicy()` on the application side**. Use `addPolicy()` / `removePolicy()` / `updatePolicy()` which are incremental.

### `loadFilteredPolicy()` and `filtered` state

When `loadFilteredPolicy()` is called, the internal `$filtered` attribute switches to `true`. From this point, the *enforcer* knows it only has a partial view of the database and **refuses** `savePolicy()` (which prevents the overwrite described above).

To switch back to full mode: call `loadPolicy()` (without filter).

### `_key` conflicts

A *policy*'s `_key` must be unique by `<ptype>:<v0>:<v1>:<v2>` convention. Trying to add two identical *policies* throws `Error409` (ArangoDB conflict). The adapter doesn't deduplicate internally — it's the business layer (typically the `auth:sync:policies` command) that must guarantee uniqueness.

### `safeSubject` for identifiers

Any subject (`v0`) passed to the *enforcer* (read or write) must go through `casbinSafeSubject()` to avoid Casbin's silent coercion on some characters. See [Authentication tips](https://github.com/BcommeBois/oihana-php-auth/blob/main/wiki/en/tips.md) in `oihana/php-auth`.

## See also

- [`Documents` and `Edges` models](models.md) — the business layer consumed by the adapter.
- [Field projection](projection.md) — `AQL::REQUIRES` exploited by the Casbin authorization pattern.
- [Slim controllers — `InjectAuthorizerTrait`](controllers/README.md#injectauthorizertrait) — injection of a `Closure(string $subject): bool` *callable* based on the *enforcer*.
- [Official Casbin documentation](https://casbin.org/docs/overview).
- [Official Casbin PHP documentation](https://github.com/php-casbin/php-casbin).
