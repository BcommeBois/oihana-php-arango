# Signaux & cascade (cycle de vie des modèles)

Chaque écriture d'un modèle `Documents` ou `Edges` — `insert`, `update`, `replace`, `upsert`, `repsert`, `delete`, `truncate` — émet une paire de **signaux** *avant* / *après* l'opération. Quelques écritures [n'en émettent aucun](#les-écritures-qui-ne-préviennent-personne). Un observateur connecté à ces signaux peut **inspecter** les données entrantes, **réagir** au résultat, ou déclencher un **effet de bord**.

Le plus puissant de ces effets de bord est intégré au framework : la **cascade de suppression**. Supprimer un document-sommet (*vertex*) retire automatiquement ses arêtes (*edges*), et — si vous l'avez déclaré — **purge les documents liés à l'autre bout** dans le sens que vous choisissez (`INBOUND` / `OUTBOUND` / `BOTH`). C'est ainsi qu'on vide d'autres collections en supprimant un seul document, sans écrire une ligne de code applicatif.

Le second est plus discret mais tout aussi utile : l'**invalidation des caches dépendants**. Un service qui garde en mémoire un état dérivé d'une collection doit l'oublier dès que la collection bouge ; `Arango::INVALIDATES` le déclare sur le modèle plutôt que de le recoder autour de chaque écriture.

```
            émission                  émission
   ┌──────────────────┐      ┌──────────────────┐
   │   beforeDelete   │      │   afterDelete    │
   └────────┬─────────┘      └────────┬─────────┘
            │                         │
   ─────────▼─────────  delete()  ────▼──────────────►  temps
            │                         │
   (inspecter / refuser)     (réagir / CASCADE des edges)
```

> **Le mécanisme générique** (les primitives `Signal` / `Payload`, l'ajout de signaux à un modèle quelconque) est documenté en amont dans `oihana/php-models` → [Signals & notices](https://github.com/BcommeBois/oihana-php-models/blob/main/wiki/fr/signals-notices.md). Cette page se concentre sur **ce que les modèles `Documents`/`Edges` d'`oihana/php-arango` en font** : les signaux qu'ils émettent et la cascade de suppression.

## Sommaire

1. [Les six signaux du cycle de vie](#les-six-signaux-du-cycle-de-vie)
   - [Ce que reçoit un écouteur](#ce-que-reçoit-un-écouteur)
   - [Quand un signal ne part pas](#quand-un-signal-ne-part-pas)
   - [Les écritures qui ne préviennent personne](#les-écritures-qui-ne-préviennent-personne)
2. [Connecter un écouteur](#connecter-un-écouteur)
   - [Refuser une écriture](#refuser-une-écriture)
   - [Quand un écouteur échoue](#quand-un-écouteur-échoue)
3. [La cascade de suppression](#la-cascade-de-suppression)
   - [Couche 1 — purge automatique des arêtes](#couche-1--purge-automatique-des-arêtes)
   - [Couche 2 — purge dirigée des documents liés (`Purge`)](#couche-2--purge-dirigée-des-documents-liés-purge)
4. [Exemple de bout en bout](#exemple-de-bout-en-bout)
5. [Invalider les caches dépendants (`Arango::INVALIDATES`)](#invalider-les-caches-dépendants-arangoinvalidates)
   - [Le contrat `Invalidable`](#le-contrat-invalidable)
   - [`DocumentFieldSetResolver` — un ensemble de valeurs caché](#documentfieldsetresolver--un-ensemble-de-valeurs-caché)
   - [`InheritedFieldSetResolver` — quand l'appartenance descend](#inheritedfieldsetresolver--quand-lappartenance-descend)
   - [Ce qui est ignoré en silence](#ce-qui-est-ignoré-en-silence)
6. [Pièges & garanties](#pièges--garanties)
7. [Voir aussi](#voir-aussi)

## Les six signaux du cycle de vie

Un modèle annonce chaque écriture deux fois : par un signal `before…`, juste avant, et par un signal `after…`, juste après. Chaque signal est une propriété publique du modèle :

| Opération | Signal *avant* → notice | Signal *après* → notice |
|---|---|---|
| `insert()`   | `$beforeInsert` → `BeforeInsert`     | `$afterInsert` → `AfterInsert`     |
| `update()`   | `$beforeUpdate` → `BeforeUpdate`     | `$afterUpdate` → `AfterUpdate`     |
| `replace()`  | `$beforeReplace` → `BeforeReplace`   | `$afterReplace` → `AfterReplace`   |
| `upsert()`, `repsert()` | `$beforeUpsert` → `BeforeUpsert` | `$afterUpsert` → `AfterUpsert` |
| `delete()`   | `$beforeDelete` → `BeforeDelete`     | `$afterDelete` → `AfterDelete`     |
| `truncate()` | `$beforeTruncate` → `BeforeTruncate` | `$afterTruncate` → `AfterTruncate` |

Un écouteur reçoit une **notice** : un petit objet, dont la classe se trouve dans `oihana\models\notices`. Elle a quatre propriétés :

| Propriété | Ce qu'elle contient |
|---|---|
| `data` | Le résultat de l'écriture. Avant l'écriture, c'est toujours `null`. |
| `context` | Le tableau d'options passé à la méthode. |
| `target` | Le modèle qui a émis le signal. |
| `type` | Le nom du signal, par exemple `NoticeType::AFTER_DELETE`, qui vaut `'afterDelete'`. |

Les modèles `Documents` et `Edges` créent leurs signaux à la construction. Vous pouvez donc brancher un écouteur tout de suite, sans étape préalable.

### Ce que reçoit un écouteur

Les exemples partent des mêmes données, inventées. La collection `users` contient Alice et Bob, qui sont à Lyon, et Zoé, qui est à Nantes. Alice a les rôles `admin` et `editor`, Bob a le rôle `admin`, et Zoé n'en a aucun.

**Avant l'écriture**, `data` vaut `null` pour toutes les méthodes. Pour savoir ce qui va être écrit ou supprimé, lisez `context`.

**Après l'écriture**, `data` contient ce que la méthode rend, sauf pour `deleteEdge()`, ses deux raccourcis et `truncate()` :

| Ce que j'écris | Signal | Ce que contient `data` |
|---|---|---|
| `insert()` | `afterInsert` | le document créé |
| `update()` ou `replace()`, avec une clé connue | `afterUpdate` ou `afterReplace` | le document modifié ; avec `Arango::RETURN => Clause::OLD`, le document tel qu'il était avant |
| `update()` ou `replace()`, avec une clé inconnue | `afterUpdate` ou `afterReplace` | `null` |
| `update()` ou `replace()`, avec `KEY => 'city'` , `VALUE => 'Lyon'` | `afterUpdate` ou `afterReplace` | la liste d'Alice et de Bob ; le document s'il n'y en a qu'un ; `null` s'il n'y en a aucun |
| `upsert()` ou `repsert()` | `afterUpsert` | le document écrit ; avec `Clause::WITH_STATUS`, un objet qui contient `doc` et `type` |
| `arrayInsert()`, `arrayRemove()`, `arrayMove()`, `arrayReorder()`, `arrayUpdate()` (voir [Champs-tableaux](db/arrays.md#signaux)) | `afterUpdate` | le document modifié ; `null` s'il n'existe pas ; la liste des documents quand plusieurs portent la valeur cherchée |
| `delete()` avec `VALUE => 'alice'` | `afterDelete` | le document supprimé |
| `delete()` avec `VALUE => 'inconnu'`, ou sans valeur | `afterDelete` | `null` |
| `delete()` avec `VALUE => [ 'alice' , 'bob' ]` | `afterDelete` | la liste des documents supprimés, même s'il n'y en a qu'un ; une liste vide s'il n'y en a aucun |
| `delete()` avec `KEY => 'city'` , `VALUE => 'Lyon'` | `afterDelete` | la liste d'Alice et de Bob ; le document s'il n'y en a qu'un ; `null` s'il n'y en a aucun |
| `truncate()` | `afterTruncate` | `null` : le signal ne dit pas quels documents ont disparu |
| `insertEdge()` | `afterInsert` | le lien créé |
| `deleteEdge()`, `deleteEdgeFrom()`, `deleteEdgeTo()`, `deleteEdges()` | `afterDelete` | **toujours une liste**, même vide, même quand la méthode ne rend qu'un lien |

Les deux signaux partent aussi quand l'écriture n'a rien changé, par exemple avec une clé inconnue.

### Quand un signal ne part pas

Une écriture qui échoue n'émet pas de signal `after…`. Le signal `before…`, lui, est parfois déjà parti :

| Ce qui arrive | `before…` | `after…` |
|---|---|---|
| L'écriture passe, même sans rien changer | émis | émis |
| La base refuse l'écriture : une clé déjà prise, par exemple | émis | non |
| `truncate()` rend `false` : la collection n'a pas été vidée | émis | non |
| `insert()`, `update()` ou `replace()` est appelée sans document | non | non |
| `upsert()` ou `repsert()` est appelée sans ce qu'on cherche, sans le document à créer ou sans le changement à écrire | non | non |
| `insertEdge()` trouve un lien qui existe déjà | non | non |
| `deleteEdge()` est appelée sans document ni condition, ou `deleteEdges()` avec une liste vide | non | non |

Ne comptez donc pas sur `before…` pour savoir qu'une écriture a eu lieu : seul `after…` le dit.

### Les écritures qui ne préviennent personne

Quelques écritures n'émettent **aucun** signal :

| Écriture | Ce qu'elle fait |
|---|---|
| `updateMany()` | modifie plusieurs documents, tous ou aucun |
| `updateDate()` | met une date à jour |
| `arrayPurgeRef()` | retire une valeur des listes de toute la collection |
| votre propre requête AQL | tout ce que vous écrivez avec `getDocuments()` ou ses voisines |

Après l'une d'elles, c'est à vous de faire ce que l'écouteur aurait fait. Une requête AQL qui supprime Alice laisse ses liens en place, et un service déclaré dans [`Arango::INVALIDATES`](#invalider-les-caches-dépendants-arangoinvalidates) garde ses anciennes valeurs.

Un signal ne sort pas non plus du modèle qui l'émet. Un autre programme, ou un second modèle créé sur la même collection, n'entend rien.

## Connecter un écouteur

Un écouteur est une fonction branchée sur un signal avec `connect()`. Elle reçoit la notice.

**La situation.** On veut garder une trace de chaque utilisateur supprimé.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\models\notices\AfterDelete ;

$users = new Documents( $container , [ AQL::COLLECTION => 'users' ] ) ;

$users->afterDelete?->connect( function( AfterDelete $notice ) use ( $logger )
{
    // un document, une liste ou null : on en fait toujours une liste
    $deleted = is_array( $notice->data ) ? $notice->data : array_filter( [ $notice->data ] ) ;

    foreach ( $deleted as $user )
    {
        $logger->info( 'Utilisateur supprimé : ' . $user->_key ) ;
    }
} ) ;

$users->delete( [ Arango::VALUE => 'alice' ] ) ; // « Utilisateur supprimé : alice »
```

Les écouteurs sont appelés dans l'ordre où ils ont été branchés. Deux réglages de `connect()` changent cela :

| Réglage | Ce qu'il fait |
|---|---|
| `priority: 10` | L'écouteur passe avant ceux dont la priorité est plus petite. Elle vaut `0` par défaut. |
| `autoDisconnect: true` | L'écouteur est appelé une seule fois, puis retiré. |

À la suppression d'un document, [les liens](#couche-1--purge-automatique-des-arêtes) passent avant vos écouteurs habituels : leur priorité est `50`, dans la constante `Edges::DELETE_VERTEX_PRIORITY`.

| La priorité de votre écouteur de `afterDelete` | Quand il est appelé |
|---|---|
| plus de `50` | avant la suppression des liens |
| `0`, ou rien | après la suppression des liens |

Le détail de ces réglages est dans la documentation d'`oihana/php-models`, [Signals & notices](https://github.com/BcommeBois/oihana-php-models/blob/main/wiki/fr/signals-notices.md#priorités-écouteurs-uniques-et-nettoyage).

### Refuser une écriture

Un écouteur `before…` empêche l'écriture en levant une exception. Rien n'est écrit, et l'appelant reçoit l'exception.

**La situation.** Le compte d'Alice ne doit jamais être supprimé.

```php
use oihana\models\notices\BeforeDelete ;

$users->beforeDelete?->connect( function( BeforeDelete $notice )
{
    if ( in_array( 'alice' , (array) ( $notice->context[ Arango::VALUE ] ?? [] ) , true ) )
    {
        throw new DomainException( 'Ce compte ne peut pas être supprimé.' ) ;
    }
} ) ;

$users->delete( [ Arango::VALUE => 'alice' ] ) ;             // DomainException : Alice est toujours là
$users->delete( [ Arango::VALUE => [ 'alice' , 'bob' ] ] ) ; // DomainException : Bob aussi
```

⚠ L'écouteur ne voit que la **demande**, pas les documents qu'elle vise. Avec `Arango::KEY => 'city'` et `Arango::VALUE => 'Lyon'`, rien ne dit qu'Alice est concernée, et elle serait supprimée. Pour une règle qui doit toujours tenir, ajoutez une [condition](models/writing.md#delete--supprimer-des-documents) à la suppression, ici `doc._key != "alice"`.

### Quand un écouteur échoue

**La situation.** Un écouteur de `afterDelete` envoie un courriel, et le serveur de courriel est en panne.

| Ce qui arrive | Conséquence |
|---|---|
| Alice est déjà supprimée, et ses liens aussi | L'écriture n'est pas annulée. |
| L'exception remonte jusqu'à l'appelant | `delete()` ne rend rien, et l'appelant croit que la suppression a échoué. |
| Les écouteurs suivants ne sont pas appelés | Un cache à vider ne l'est pas, par exemple. |

Attrapez donc l'erreur dans l'écouteur quand l'écriture ne dépend pas de lui :

```php
$users->afterDelete?->connect( function( AfterDelete $notice ) use ( $mailer , $logger )
{
    try
    {
        $mailer->send( 'Un compte a été supprimé.' ) ;
    }
    catch ( Throwable $error )
    {
        $logger->error( $error->getMessage() ) ;
    }
} ) ;
```

### Les pièges

- **Un signal ne retient pas un objet.** Avec `connect( [ $service , 'onDelete' ] )`, le signal n'empêche pas PHP de détruire `$service`. Si plus rien d'autre ne le garde, il n'entend plus rien, sans erreur. Une fonction anonyme, elle, est gardée.
- **Le document de `data` est celui que la méthode rend.** Si l'écouteur y change un attribut, l'appelant reçoit ce changement, mais la base ne l'a pas.
- **Changer `context` ne change pas l'écriture.** L'écouteur reçoit une copie du tableau. Un document passé sous forme d'objet fait exception : le modifier change ce qui est écrit.
- **Un écouteur de priorité supérieure à `50` qui échoue laisse les liens en place, cassés.** Il est appelé avant leur suppression. Un écouteur branché sur le modèle **des liens** arrête aussi la cascade s'il échoue : les autres modèles de liens ne sont pas appelés, et la [purge](#couche-2--purge-dirigée-des-documents-liés-purge) n'a pas lieu.
- **Pour lire les liens d'un document supprimé, écoutez `beforeDelete`.** Dans un écouteur habituel de `afterDelete`, ils n'existent plus.
- **Écoutez le bon modèle.** Deux modèles créés sur la même collection ont chacun leurs signaux. Demandez toujours le modèle au conteneur, qui rend le même à chaque fois.

## La cascade de suppression

C'est la réponse à la question « comment supprimer aussi ce qui dépend d'un document ? ».

Un modèle `Edges` range les liens entre deux collections : voir [Les liens entre documents](models/edges.md). Il écoute le signal `afterDelete` des modèles de ses deux côtés. Quand un document disparaît, il agit en **deux couches** : il supprime ses liens, puis, si vous le demandez, les documents qui se trouvaient à l'autre bout.

### Couche 1 — purge automatique des arêtes

**La situation.** Alice a deux rôles. On la supprime, et aucun lien ne doit continuer à la désigner.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Edges ;

$userHasRoles = new Edges( $container ,
[
    AQL::COLLECTION => 'user_has_roles' ,
    AQL::FROM       => $users , // le modèle des documents de départ
    AQL::TO         => $roles , // le modèle des documents d'arrivée
]) ;

$users->delete( [ Arango::VALUE => 'alice' ] ) ;
// Alice et ses deux liens sont supprimés. Les rôles admin et editor restent.
```

1. À sa construction, `$userHasRoles` se branche sur le signal `afterDelete` de `$users` et de `$roles`.
2. `$users` supprime Alice, puis émet `afterDelete`.
3. `$userHasRoles` reçoit la notice, et appelle [`deleteEdges()`](models/edges.md#deleteedges--supprimer-tous-les-liens-dun-document) : tous les liens qui partent d'Alice, ou qui arrivent à elle, sont supprimés en une requête.
4. `$userHasRoles` émet à son tour `beforeDelete` et `afterDelete`, avec la liste des liens supprimés.

La cascade suit tous les documents supprimés. `delete()` avec `Arango::KEY => 'city'` et `Arango::VALUE => 'Lyon'` supprime Alice, Bob, et leurs trois liens.

#### Charger le modèle des liens avant de supprimer

Un conteneur ne crée un modèle que lorsqu'on le lui demande. Tant que personne n'a demandé `user_has_roles`, ce modèle n'existe pas, et il n'écoute rien.

| Ce que déclare le modèle `users` | `user_has_roles` est déjà créé | Les liens d'Alice |
|---|---|---|
| rien | oui | supprimés |
| rien | non | **ils restent, cassés** |
| `AQL::EDGES => [ AQL::RESOLVE => [ 'user_has_roles' ] ]` | oui ou non | supprimés |
| `AQL::EDGES => [ 'roles' => [ AQL::MODEL => 'user_has_roles' ] ]` | oui ou non | supprimés |

Dans les deux derniers cas, le modèle `users` nomme ses liens. `delete()` demande alors leur modèle au conteneur avant de supprimer :

```php
$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::EDGES      => [ AQL::RESOLVE => [ 'user_has_roles' ] ] , // l'identifiant du modèle dans le conteneur
]) ;
```

`AQL::RESOLVE` sert aux liens que le document n'affiche pas. Une relation que le document affiche est déjà dans `AQL::EDGES`, avec son `AQL::MODEL` : il n'y a rien à ajouter.

#### Les pièges

- **Déclarez les liens des deux côtés.** `users` nomme ses liens pour la suppression d'un utilisateur. Pour la suppression d'un rôle, c'est le modèle `roles` qui doit les nommer.
- **`AQL::RESOLVE` attend une liste.** Un texte seul est ignoré, sans erreur : les liens restent.
- **Un identifiant mal écrit est ignoré, sans erreur.** Les liens restent aussi. La commande [`doctor`](commands/arangodb.md#les-notes) signale ces deux fautes. [`countBrokenEdges()`](models/edges.md#countbrokenedges--compter-les-liens-cassés) compte les liens déjà restés.
- **La classe du modèle doit garder `_key`.** La cascade lit la clé dans le document supprimé. Si la classe donnée dans `AQL::SCHEMA` n'a pas cet attribut, les liens restent.
- **`truncate()` ne cascade pas**, ni les [écritures qui ne préviennent personne](#les-écritures-qui-ne-préviennent-personne).

### Couche 2 — purge dirigée des documents liés (`Purge`)

**Optionnelle, déclarée par sommet.** En plus de retirer l'arête, on peut supprimer le **document à l'autre bout**. C'est exactement « supprimer X vide la collection Y ». On l'active avec la clé `AQL::PURGE` à la construction de l'`Edges`, alimentée par l'énumération [`Purge`](../../src/oihana/arango/models/enums/Purge.php) :

| `AQL::PURGE` | Sens | Effet |
|---|---|---|
| `Purge::OUTBOUND` | on supprime le **`from`** | purge aussi les **`to`** liés |
| `Purge::INBOUND`  | on supprime le **`to`**   | purge aussi les **`from`** liés |
| `Purge::BOTH`     | l'un **ou** l'autre        | purge l'autre bout dans les deux cas |
| *(absente / `null`)* | — | **aucune** purge de sommet : seules les arêtes partent (couche 1) |

Schéma, sur l'exemple d'un `WebAPI` relié à des `Permission` par des arêtes :

```
[FROM: WebAPI] ──edge──> [TO: Permission]

OUTBOUND   delete WebAPI      → supprime aussi les Permission liées
INBOUND    delete Permission  → supprime aussi les WebAPI liés
BOTH       delete WebAPI      → supprime les Permission
           delete Permission  → supprime les WebAPI
null       delete WebAPI      → ne supprime QUE les arêtes ; Permission intactes
```

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Edges ;
use oihana\arango\models\enums\Purge ;

$apiHasPermissions = new Edges( $container ,
[
    AQL::COLLECTION => 'api_has_permissions' ,
    AQL::FROM       => $webAPI ,
    AQL::TO         => $permissions ,
    AQL::PURGE      => Purge::OUTBOUND ,   // supprimer un WebAPI purge ses Permission
]) ;

$webAPI->delete( [ AQL::VALUE => 'documents-api' ] ) ;
// 1) les arêtes api_has_permissions de 'documents-api' sont supprimées (couche 1)
// 2) les Permission ciblées par ces arêtes sont supprimées (couche 2, OUTBOUND)
```

> **Le sens est résolu au moment de la suppression.** `onDeleteVertex()` compare le `target` du signal (le sommet réellement supprimé) à `from` / `to`, puis n'applique la purge que dans le sens autorisé. Un `Purge::OUTBOUND` ne purge donc *jamais* les `from` quand c'est un `to` qui est supprimé.

> **La purge des sommets est récursive par construction.** Elle s'effectue via un `delete()` sur le modèle de l'autre bout — qui émet à son tour son propre `afterDelete`. Si ce modèle est lui-même la source d'autres arêtes en cascade, la suppression se propage de proche en proche.

> ⚠️ **La purge ne regarde pas si le document sert encore.** Avec `Purge::OUTBOUND` sur les liens entre utilisateurs et rôles, supprimer Bob supprime le rôle `admin`, et Alice le perd aussi. N'employez la purge que pour des documents qui appartiennent à un seul autre, comme les sessions d'un compte.

> **Supprimer un lien ne purge rien.** La purge suit la suppression d'un **document**. `deleteEdge()` et `deleteEdges()` retirent des liens, et laissent les documents des deux bouts.

## Exemple de bout en bout

Un compte (`accounts`) relié à des sessions (`sessions`) par des arêtes `account_has_session`, avec purge `OUTBOUND` : supprimer un compte doit effacer ses sessions.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Documents ;
use oihana\arango\models\Edges ;
use oihana\arango\models\enums\Purge ;
use oihana\models\notices\AfterDelete ;

$accounts = new Documents( $container , [ AQL::COLLECTION => 'accounts' , /* … */ ] ) ;
$sessions = new Documents( $container , [ AQL::COLLECTION => 'sessions' , /* … */ ] ) ;

$accountHasSession = new Edges( $container ,
[
    AQL::COLLECTION => 'account_has_session' ,
    AQL::FROM       => $accounts ,
    AQL::TO         => $sessions ,
    AQL::PURGE      => Purge::OUTBOUND ,
]) ;

// Observateur facultatif : auditer ce qui part.
$sessions->afterDelete?->connect(
    fn( AfterDelete $n ) => $logger->info( 'Sessions purgées : ' . json_encode( $n->data ) )
) ;

$accounts->delete( [ AQL::VALUE => 'acc-42' ] ) ;
// Effet :
//   • arêtes account_has_session de 'acc-42' supprimées      (couche 1)
//   • documents 'sessions' ciblés supprimés                  (couche 2, OUTBOUND)
//   • afterDelete de $sessions émis → l'observateur logge     (cascade observable)
```

## Invalider les caches dépendants (`Arango::INVALIDATES`)

Certains services gardent en mémoire un état **dérivé** d'une collection. Un thésaurus expose la liste de ses termes désactivés, que chaque listing doit exclure ; un annuaire expose les clés des locataires suspendus. Cet ensemble est petit, il bouge rarement, et une requête chaude en a besoin à chaque appel — le relire à chaque fois coûte une requête de plus par requête. On le résout donc **une fois** et on le garde.

Reste la question qui décide de tout : **qui prévient le cache quand la collection change ?** Sans réponse, un terme réactivé ce matin reste filtré jusqu'à l'expiration du TTL, et personne ne voit rien — la panne est silencieuse, ce qui est le pire genre.

La réponse habituelle consiste à décorer la fabrique du modèle, à la main, pour rebrancher `invalidate()` sur chaque écriture. C'est du copier-coller, et son unique mode de défaillance est précisément l'oubli. `Arango::INVALIDATES` le remplace par une **déclaration** sur le modèle : la liste des identifiants de conteneur des services que cette collection alimente.

La situation. Un modèle `terms` alimente le cache des termes désactivés. La déclaration se pose dans le `$init`, à côté des autres clés du modèle — il n'y a **rien d'autre à écrire** :

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

$terms = new Documents( $container ,
[
    AQL::COLLECTION     => 'terms' ,
    Arango::INVALIDATES => [ 'thesaurus.disabledTerms' ] , // une chaîne seule est acceptée
]) ;

$terms->update( [ Arango::DOC => [ 'disabled' => false ] , Arango::VALUE => 'term-42' ] ) ;
// → afterUpdate émis → le conteneur résout 'thesaurus.disabledTerms' → invalidate()
//   La prochaine lecture du service reconstruit l'ensemble.
```

Le câblage est **automatique** : `Documents` compose `InvalidatesOnWriteTrait` et appelle `initializeInvalidations()` en dernier dans son constructeur — après `initializeDocumentsMethods()`, qui crée les signaux auxquels il se branche. `Edges` en hérite. Aucune sous-classe, aucun appel à placer.

Les **six** signaux `after*` d'écriture sont branchés sur la même closure : `afterDelete`, `afterInsert`, `afterReplace`, `afterTruncate`, `afterUpdate` et `afterUpsert`. Toutes ces écritures comptent comme « la collection a bougé » : un ensemble dérivé n'a aucune raison de survivre à l'une plus qu'à l'autre.

> ⚠️ **Les [écritures qui ne préviennent personne](#les-écritures-qui-ne-préviennent-personne) ne vident pas le cache, c'est à vous de le faire.** Appelez alors `invalidate()` sur le service après l'écriture.

> ⚠️ **Dans une transaction, videz le cache une seconde fois, après la validation.** Le signal part dès l'écriture, avant que les autres la voient : une lecture faite entre-temps remet en cache les anciennes données.

> **Le conteneur n'est interrogé qu'à l'émission, jamais au câblage.** C'est délibéré, et ce n'est pas un détail de performance : le service invalidé dépend en général du modèle qui l'invalide — `thesaurus.disabledTerms` lit la collection `terms`. Le résoudre dans le constructeur du modèle refermerait la boucle et ferait exploser le conteneur. Quand une écriture émet enfin le signal, le modèle est entièrement construit et la résolution est sûre.

### Le contrat `Invalidable`

Un service invalidable implémente [`oihana\interfaces\Invalidable`](https://github.com/BcommeBois/oihana-php-core/blob/main/src/oihana/interfaces/Invalidable.php), une seule méthode :

```php
interface Invalidable
{
    public function invalidate() : void ;
}
```

C'est tout le couplage. Le modèle qui invalide ne sait **pas** ce que le service cache, ni où, ni comment — seulement qu'il faut le lui faire oublier. Memcached, un tableau en mémoire ou un fichier : le producteur du changement n'a pas à en connaître un mot.

### `DocumentFieldSetResolver` — un ensemble de valeurs caché

La lib fournit l'implémentation la plus courante : [`DocumentFieldSetResolver`](../../src/oihana/arango/cache/DocumentFieldSetResolver.php) résout — et cache dans Memcached — **l'ensemble des valeurs prises par un champ** sur les documents d'une collection filtrée.

```php
use oihana\arango\cache\DocumentFieldSetResolver ;

$disabledTerms = new DocumentFieldSetResolver
(
    model    : $terms ,
    cache    : $memcached ,
    cacheKey : 'thesaurus.disabledTerms' ,  // requis, unique par résolveur
    filter   : [ 'key' => 'disabled' , 'op' => 'eq' , 'val' => true ] ,
    field    : 'id' ,                       // défaut : DocumentFieldSetResolver::DEFAULT_FIELD
    ttl      : 3600                         // défaut : 1 heure
) ;

$disabledTerms->values() ; // ['t-12', 't-40'] — dédoublonné, réindexé
```

Trois décisions de conception méritent d'être connues, parce qu'elles se retournent contre vous si vous les prenez à l'envers dans un résolveur maison.

**Le type natif de chaque valeur est préservé, jamais normalisé.** AQL ne convertit pas d'un type à l'autre : `5 NOT IN ["5"]` vaut **vrai**. Un ensemble dont on aurait « proprement » casté toutes les valeurs en chaînes ne filtrerait donc plus rien du tout — sans erreur, sans log, sans le moindre signe. Un `id` numérique reste un entier, et un code à zéro initial (`'0608'`) reste une chaîne.

**Une lecture qui échoue rend un ensemble vide.** Une base injoignable ne doit pas se traduire par « tout est exclu ». Un ensemble vide veut dire « rien ne correspond », et l'appelant doit alors ne poser **aucun** prédicat plutôt qu'un `NOT IN []` toujours vrai. L'échec est journalisé si un logger a été fourni, mais il ne remonte pas : une panne de cache ne fait pas tomber la requête. **Cet ensemble vide n'est pas mis en cache** : l'appel suivant relit la collection. Seule une lecture réussie est gardée, même quand elle ne trouve rien.

**La clé de cache est requise, et unique par résolveur.** Deux résolveurs derrière une même clé se serviraient l'ensemble l'un de l'autre. Il n'y a pas de valeur par défaut, précisément pour qu'on ne puisse pas en hériter une par mégarde.

Le TTL, lui, n'est pas le mécanisme de rafraîchissement — c'est un **filet**. Le chemin normal reste l'invalidation par signal, immédiate ; le TTL borne la fraîcheur au cas où un point d'invalidation aurait été oublié. Un `ttl: 0` n'écrit plus rien dans le cache et relit donc à chaque appel : pratique pour déboguer, ruineux en production. Une valeur déjà en cache est encore servie : appelez `invalidate()` avant.

> **Memcached est partagé par tous les workers**, donc une seule invalidation atteint toute la flotte — pas seulement le processus qui a reçu l'écriture.

### `InheritedFieldSetResolver` — quand l'appartenance descend

Certains arbres portent leur hiérarchie dans leurs identifiants eux-mêmes : `410` est une branche, `41006` en descend, `4100604` descend de `41006`. Le parent se **calcule**, il ne se lit pas. Sur un tel arbre, éteindre `410` doit éteindre toute sa descendance — un terme disparaît si lui-même **ou l'un de ses ancêtres** est éteint. L'inverse n'est pas vrai : un descendant éteint ne masque rien vers le haut.

Le résolveur précédent ne sait pas faire cela, et pour deux raisons qui n'ont rien à voir l'une avec l'autre. Il ne lit que les documents filtrés, alors qu'il faut voir **tous** les termes pour savoir lesquels héritent ; et il ne connaît pas la règle de parenté, qui appartient au consommateur et n'a rien à faire dans la lib. D'où la découpe : [`InheritedFieldSetResolver`](../../src/oihana/arango/cache/InheritedFieldSetResolver.php) fournit la mécanique de remontée, vous fournissez la fonction qui calcule le parent.

**La situation.** Un thésaurus dont les codes vont par paliers de deux caractères, et où seul `410` est marqué éteint.

```php
use oihana\arango\cache\InheritedFieldSetResolver ;

$hiddenTerms = new InheritedFieldSetResolver
(
    model    : $terms ,
    cache    : $memcached ,
    cacheKey : 'thesaurus.hiddenTerms' ,     // requis, unique par résolveur
    filter   : [ 'key' => 'disabled' , 'op' => 'eq' , 'val' => true ] ,
    parent   : fn( int|string $id ) => strlen( (string) $id ) > 3
             ? substr( (string) $id , 0 , -2 )
             : null ,                        // null = c'est une racine
    field    : 'id' ,                        // défaut : DEFAULT_FIELD
    ttl      : 3600                          // défaut : 1 heure
) ;

$hiddenTerms->values() ; // ['410', '41006', '41007', '4100604'] — toute la descente
```

`$filter` sélectionne l'ensemble d'**amorçage** : les documents dont l'extinction est déclarée. Tout le reste s'en déduit. Notez qu'il n'a plus de valeur par défaut, contrairement au frère : `parent` est requis et le suit, et PHP interdit un paramètre requis derrière un paramètre optionnel.

**Deux lectures au maximum, et la seconde est conditionnelle.** Le cas nominal — personne n'est éteint — coûte exactement une requête et s'arrête là : un amorçage vide ne peut rien faire hériter, il est donc inutile de relire la collection pour s'en convaincre. Ce n'est que lorsque l'amorçage contient quelque chose que la collection entière est lue, chaque valeur remontant ses ancêtres jusqu'à en croiser un qui appartient à l'amorçage.

La remontée **traverse les paliers absents**. Si `41006` n'existe pas comme document, `4100604` hérite quand même de `410` : les identifiants sont calculés, la marche ne s'arrête pas sur un trou.

> ⚠️ **La closure doit rendre le type que portent vos documents.** C'est la même règle que chez le frère, mais elle mord deux fois plus fort ici. AQL ne convertit pas d'un type à l'autre — `5 NOT IN ["5"]` vaut **vrai** — et l'appartenance est testée strictement. Une closure qui rend `'410'` alors que vos `id` sont des entiers ne fera correspondre aucun ancêtre : l'ensemble se réduira silencieusement à l'amorçage, sans erreur ni log. Des identifiants entiers appellent une closure qui calcule en entiers ; des codes à zéro initial (`'0410'`) appellent une closure qui travaille en chaînes.

**La marche est bornée.** Une closure fautive peut boucler — elle rend son entrée, ou deux identifiants se pointent l'un l'autre. La remontée s'arrête net si un identifiant réapparaît sur le même chemin, et de toute façon au bout de `InheritedFieldSetResolver::MAX_DEPTH` paliers (32). Les deux cas sont journalisés en `warning` et abandonnent ce document ; aucun ne lève d'exception, aucun ne bloque un worker.

**Le fail-open est gradué**, parce qu'une lecture qui échoue ne doit jamais **élargir** l'ensemble masqué :

| Ce qui casse | Ce qui est rendu | Journal |
|---|---|---|
| La lecture d'amorçage | `[]` — comme le frère : une base injoignable ne veut pas dire « tout est exclu » | `error` |
| La lecture d'expansion, ou la closure qui lève | l'**amorçage seul** — les extinctions déclarées restent honorées, seul l'héritage manque à l'appel | `error` distinct |
| Une closure cyclique, ou la profondeur maximale | ce document ne rejoint pas l'ensemble | `warning` |

Dans les deux premiers cas, rien n'est mis en cache : l'appel suivant refait les lectures.

Enfin, les deux lectures sont **restreintes au seul champ collecté**. L'expansion lit la collection entière : sans cela, elle ramènerait chaque document en entier, et avec lui la sous-requête de chaque jointure et de chaque arête déclarée sur le modèle.

Cette restriction demande **deux clés**, et la paire n'est pas redondante — c'est le piège de la mécanique de projection, et il vaut bien au-delà de ce résolveur :

| Clé | La question à laquelle elle répond |
|---|---|
| `Arango::QUERY_FIELDS` | « **quelle** déclaration de champs ? » — elle **remplace** celle du modèle |
| `Arango::IN` | « **quelles lignes** de la déclaration retenue ? » — elle la **filtre**, sans rien remplacer |
| `Arango::FIELDS` | « et **s'il ne reste aucune** déclaration ? » — liste de noms lus bruts (`doc.<nom>`) |

Le résolveur passe donc `Arango::IN` **et** `Arango::FIELDS`. `IN` conserve la déclaration du modèle et n'en garde que la clé collectée : si le modèle déclare cette clé contre un autre attribut — `[ 'termCode' => [ Field::NAME => 'id' ] ]` — la lecture émet bien `RETURN { termCode : doc.id }`. Un `Arango::QUERY_FIELDS` vide donnerait au contraire `RETURN { termCode : doc.termCode }`, un attribut qui n'existe pas : toutes les valeurs sortiraient `null`, l'ensemble serait vide, et **rien ne serait masqué, sans la moindre erreur**. `Arango::FIELDS` couvre le cas inverse, celui où la clé n'est **pas** déclarée : l'intersection est alors vide, plus aucune déclaration ne survit, et l'attribut est lu tel qu'il est stocké.

> ⚠️ Le corollaire vaut pour tout appel de la lib : **`Arango::FIELDS` seul est ignoré en silence** dès que le modèle déclare ses champs. `returnFields()` retombe sur la déclaration du modèle, prend cette branche, et ne relit jamais `FIELDS`. Ça marche en test sur un modèle nu, et ça ne fait plus rien en production sur un modèle déclaré.

Un champ pointé (`code.value`) est laissé sans restriction — il produirait une clé d'objet `a.b` non quotée, invalide en AQL ; la lecture large est plus lente, jamais fausse. Le tout vit dans une méthode `listInit()` protégée : un modèle dont l'`alter()` exige d'autres champs la neutralise en la surchargeant, sans paramètre supplémentaire à porter.

Pour le reste — clé de cache requise, TTL en filet, `ttl: 0` qui n'écrit plus en cache, `invalidate()` câblable par `Arango::INVALIDATES` — la classe se comporte exactement comme celle dont elle hérite.

### Ce qui est ignoré en silence

Le câblage est **tolérant** : une déclaration douteuse est sautée, jamais fatale. Une invalidation qui explose transformerait une écriture parfaitement valide en erreur 500.

| Déclaration | Effet |
|---|---|
| `Arango::INVALIDATES` absent, `null`, `[]` | aucun signal connecté — le modèle est intact |
| Valeur ni tableau ni chaîne (`42`, un objet…) | traitée comme absente |
| Chaîne seule (`'a.service'`) | acceptée, normalisée en `['a.service']` |
| Identifiant non-string dans le tableau | sauté ; le reste de la liste s'applique |
| Identifiant inconnu du conteneur | sauté ; le reste de la liste s'applique |
| Service résolu n'implémentant pas `Invalidable` | sauté ; le reste de la liste s'applique |

## Pièges & garanties

| Point | À retenir |
|---|---|
| **Purge `null` par défaut** | Sans `AQL::PURGE`, seules les arêtes sont retirées ; les sommets de l'autre bout restent. C'est le comportement sûr (fail-safe). |
| **La cascade part sur `delete()` d'un sommet** | Elle est branchée sur `afterDelete`. Un `update()` / `replace()` n'enclenche **aucune** cascade d'arêtes. |
| **Câblage = `from` / `to` fournis** | L'abonnement n'existe que si l'`Edges` connaît ses sommets (`AQL::FROM` / `AQL::TO`). Un `Edges` sans sommets ne purge rien automatiquement. |
| **Le `target` distingue le sens** | La purge dirigée s'appuie sur le sommet réellement supprimé. `OUTBOUND`/`INBOUND` sont donc respectés même si `from` et `to` pointent vers la même collection. |
| **La purge se propage** | Une purge déclenche un `delete()` qui ré-émet `afterDelete`. Avec `Purge::BOTH`, elle repart de chaque document supprimé : tous les documents reliés de proche en proche disparaissent, pas seulement les voisins directs. |
| **`truncate()` ne cascade pas** | Vider la collection d'un sommet laisse ses arêtes en place. |
| **Gardez le modèle `Edges`** | Un signal ne retient pas ses écouteurs. Un modèle `Edges` que plus rien ne garde — ni le conteneur, ni une variable — n'écoute plus. |
| **Performance** | La purge supprime en **masse** via une requête AQL `REMOVE` (pas de boucle PHP document par document). |
| **`?->` sur les signaux** | Les modèles initialisent leurs signaux, mais émettent toujours en `?->emit()` : si un signal était libéré (`release*Signals()`), l'émission est simplement ignorée, jamais une erreur. |
| **L'invalidation est câblée d'office** | `Documents` appelle `initializeInvalidations()` en fin de constructeur ; sans `Arango::INVALIDATES` déclaré, rien n'est connecté et le modèle est inchangé. |
| **L'invalidation ne suit pas la cascade** | Elle est branchée sur les écritures **du modèle qui la déclare**. Une purge de couche 2 émet l'`afterDelete` du modèle purgé : c'est *ce* modèle qui doit déclarer son propre `Arango::INVALIDATES`. |
| **Une invalidation ne fait jamais échouer l'écriture** | Identifiant inconnu, service non `Invalidable`, déclaration malformée : tout est sauté en silence. L'écriture, elle, était valide. |

## Voir aussi

- [Modèles `Documents` et `Edges`](models.md) — la page d'entrée, et la liste des méthodes.
- [Écrire des documents](models/writing.md) — ce que les écouteurs reçoivent de chaque méthode.
- [Projection des edges et joins](edges-joins-projection.md) — `AQL::EDGES`, `AQL::JOINS`, traversées de lecture.
- [Champs-tableaux embarqués](db/arrays.md) — mutations atomiques et leurs signaux `*Update`.
- [Glossaire](getting-started/glossary.md#cascade) — entrées *Cascade* et *Signal*.
- [`DocumentFieldSetResolver`](../../src/oihana/arango/cache/DocumentFieldSetResolver.php), [`InheritedFieldSetResolver`](../../src/oihana/arango/cache/InheritedFieldSetResolver.php) et [`InvalidatesOnWriteTrait`](../../src/oihana/arango/cache/InvalidatesOnWriteTrait.php) — les briques du namespace `oihana\arango\cache`.
- [Dépendances](getting-started/dependencies.md#oihanaphp-signals) — le rôle de `oihana/php-signals`.
- Amont : [Signals & notices (`oihana/php-models`)](https://github.com/BcommeBois/oihana-php-models/blob/main/wiki/fr/signals-notices.md) — primitives `Signal` / `Payload`, ajout de signaux à un modèle.
