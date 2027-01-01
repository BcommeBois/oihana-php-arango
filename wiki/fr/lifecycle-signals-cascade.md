# Signaux & cascade (cycle de vie des modèles)

Chaque écriture d'un modèle `Documents` ou `Edges` — `insert`, `update`, `replace`, `upsert`, `delete`, `truncate` — émet une paire de **signaux** *avant* / *après* l'opération. Un observateur connecté à ces signaux peut **inspecter** les données entrantes, **réagir** au résultat, ou déclencher un **effet de bord**.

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
2. [Connecter un écouteur](#connecter-un-écouteur)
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

Chaque opération CRUD expose deux propriétés publiques `oihana\signals\Signal` — une `before*` et une `after*` — et transporte une **notice** fortement typée (`oihana\models\notices\Before*` / `After*`) qui regroupe :

- `data` — le ou les documents concernés / le résultat ;
- `target` — le modèle qui a émis le signal ;
- `context` — le tableau `$init` de l'appel (skin, locale, filtres… selon l'opération) ;
- `type` — le discriminant textuel issu de `oihana\models\enums\NoticeType` (p. ex. `'afterDelete'`).

| Opération | Signal *avant* → notice | Signal *après* → notice |
|---|---|---|
| `insert()`   | `$beforeInsert` → `BeforeInsert`     | `$afterInsert` → `AfterInsert`     |
| `update()`   | `$beforeUpdate` → `BeforeUpdate`     | `$afterUpdate` → `AfterUpdate`     |
| `replace()`  | `$beforeReplace` → `BeforeReplace`   | `$afterReplace` → `AfterReplace`   |
| `upsert()`, `repsert()` | `$beforeUpsert` → `BeforeUpsert` | `$afterUpsert` → `AfterUpsert` |
| `delete()`   | `$beforeDelete` → `BeforeDelete`     | `$afterDelete` → `AfterDelete`     |
| `truncate()` | `$beforeTruncate` → `BeforeTruncate` | `$afterTruncate` → `AfterTruncate` |

> **Les notices `truncate` ne portent pas de `data`.** Un `truncate()` vide une collection entière : il n'y a pas de document unique concerné. Le constructeur n'accepte que `target` et `context`. `afterTruncate` n'est émis que si la collection a été vidée : un `truncate()` qui rend `false` n'a rien changé.

> **Initialisation automatique.** Contrairement à la lib amont (où il faut appeler `initialize*Signals()` à la main), les modèles `Documents`/`Edges` **initialisent leurs six signaux dans le constructeur** (via `initializeDocumentsMethods()`). Vous pouvez donc `connect()` directement après l'instanciation, sans étape préalable.

> **Les écritures de tableaux émettent `*Update`.** `arrayInsert` / `arrayRemove` / `arrayMove` / `arrayReorder` / `arrayUpdate` émettent `beforeUpdate` / `afterUpdate`, exactement comme `update()` (voir [Champs-tableaux](db/arrays.md#signaux)). `arrayContains` est une lecture : aucun signal. `arrayPurgeRef` n'en émet pas non plus — c'est une opération à l'échelle de la collection, qui ne rentre pas dans le contrat « un document mis à jour ».

## Connecter un écouteur

Un écouteur est n'importe quel *callable* connecté via `connect()`. Il reçoit la notice et lit ses propriétés publiques.

```php
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;
use oihana\models\notices\AfterDelete ;

$users = new Documents( $container , [ AQL::COLLECTION => 'users' , /* … */ ] ) ;

// Aucun initialize*Signals() à appeler : le modèle l'a déjà fait.
$users->afterDelete?->connect( function( AfterDelete $notice )
{
    // $notice->data    : ce que delete() rend — un document, une liste, ou null (voir plus bas)
    // $notice->target  : le modèle émetteur ($users)
    // $notice->context : le tableau $init passé à delete()
    // $notice->type    : NoticeType::AFTER_DELETE ('afterDelete')

    $this->logger?->info( 'Utilisateurs supprimés : ' . json_encode( $notice->data ) ) ;
} ) ;

$users->delete( [ Arango::KEY => Schema::_KEY , Arango::VALUE => 'alice' ] ) ;
```

L'écouteur reçoit dans `$notice->data` exactement ce que `delete()` rend. Un écouteur doit donc accepter un document **et** une liste :

| Ce que j'écris | Ce qui est supprimé | Ce que l'écouteur reçoit |
|---|---|---|
| `Arango::VALUE => 'alice'` | un utilisateur | le document |
| `Arango::VALUE => 'inconnu'` | rien | `null` |
| `Arango::VALUE => [ 'alice' , 'bob' ]` | deux utilisateurs | la liste des deux |
| `Arango::VALUE => [ 'inconnu' , 'absent' ]` | rien | une liste vide |
| `Arango::KEY => 'city' , Arango::VALUE => 'Lyon'` | tous les utilisateurs de Lyon | le document s'il n'y en a qu'un, leur liste s'il y en a plusieurs, `null` s'il n'y en a aucun |

> **Priorités, écouteur unique, nettoyage.** `connect()` accepte une `priority` (la plus haute s'exécute en premier) et un indicateur `autoDisconnect` (retiré après le premier appel). Pour tout démonter, `release*Signals()`. Détails dans l'amont [Signals & notices](https://github.com/BcommeBois/oihana-php-models/blob/main/wiki/fr/signals-notices.md#priorités-écouteurs-uniques-et-nettoyage).

## La cascade de suppression

C'est l'effet de bord clé du framework, et la réponse à *« comment vider d'autres collections/edges automatiquement quand je supprime un document ? »*.

Quand on `delete()` un **sommet** (un `Documents` qui sert de vertex), son signal `afterDelete` est intercepté par les modèles `Edges` qui le référencent. La cascade procède en **deux couches** :

### Couche 1 — purge automatique des arêtes

**Active dès que le modèle `Edges` est chargé.** Un modèle `Edges` reçoit ses sommets `from` (source, `_from`) et `to` (cible, `_to`) à la construction. Au câblage (`initializeFrom()` / `initializeTo()`), l'`Edges` **s'abonne** au signal `afterDelete` de chaque sommet :

```php
// EdgesFromTrait::registerFrom() — abonnement automatique
$this->from->afterDelete->connect( [ $this , 'onDeleteVertex' ] ) ;
```

Quand le sommet est supprimé, `onDeleteVertex()` appelle [`deleteEdges()`](models/edges.md#deleteedges--supprimer-tous-les-liens-dun-document), qui retire **toutes les arêtes touchant ce sommet** — côté `_from` **et** côté `_to`. Résultat : aucune arête ne pointe plus vers un document supprimé.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Edges ;

$userHasRoles = new Edges( $container ,
[
    AQL::COLLECTION => 'user_has_roles' ,
    AQL::FROM       => $users ,   // sommet source
    AQL::TO         => $roles ,   // sommet cible
]) ;

$users->delete( [ AQL::VALUE => 'alice' ] ) ;
// → toutes les arêtes user_has_roles partant de (ou pointant vers) 'alice' sont supprimées.
//   Les documents 'roles' liés, eux, restent intacts (voir couche 2).
```

**Charger le modèle des arêtes avant de supprimer.** Un conteneur ne crée un modèle que lorsqu'on le lui demande. Si personne n'a encore demandé `user_has_roles`, ce modèle n'écoute rien : Alice est supprimée et ses arêtes restent. Pour l'éviter, le modèle du sommet nomme ses arêtes dans `AQL::EDGES` ; `delete()` les charge avant de supprimer :

```php
$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::EDGES      => [ AQL::RESOLVE => [ 'user_has_roles' ] ] , // l'identifiant du modèle dans le conteneur
]) ;
```

`AQL::RESOLVE` sert aux arêtes que le document n'affiche pas. Une relation déjà déclarée dans `AQL::EDGES`, avec son `AQL::MODEL`, est chargée de la même façon.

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

> **La purge des sommets est récursive par construction.** Elle s'effectue via un `delete()` sur le modèle de l'autre bout — qui émet à son tour son propre `afterDelete`. Si ce modèle est lui-même la source d'autres arêtes en cascade, la suppression se propage. Attention aux **cycles** de purge (voir pièges).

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

> ⚠️ **Quatre écritures ne vident pas le cache, c'est à vous de le faire.** `updateMany()`, `updateDate()` et `arrayPurgeRef()` n'émettent aucun signal, et une requête AQL lancée à la main non plus. Appelez alors `invalidate()` sur le service après l'écriture.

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

- [Modèles `Documents` et `Edges`](models.md) — architecture des traits, clés `AQL::*`, section *Cycle de vie et hooks*.
- [Écrire des documents](models/writing.md) — ce que les écouteurs reçoivent de chaque méthode.
- [Projection des edges et joins](edges-joins-projection.md) — `AQL::EDGES`, `AQL::JOINS`, traversées de lecture.
- [Champs-tableaux embarqués](db/arrays.md) — mutations atomiques et leurs signaux `*Update`.
- [Glossaire](getting-started/glossary.md#cascade) — entrées *Cascade* et *Signal*.
- [`DocumentFieldSetResolver`](../../src/oihana/arango/cache/DocumentFieldSetResolver.php), [`InheritedFieldSetResolver`](../../src/oihana/arango/cache/InheritedFieldSetResolver.php) et [`InvalidatesOnWriteTrait`](../../src/oihana/arango/cache/InvalidatesOnWriteTrait.php) — les briques du namespace `oihana\arango\cache`.
- [Dépendances](getting-started/dependencies.md#oihanaphp-signals) — le rôle de `oihana/php-signals`.
- Amont : [Signals & notices (`oihana/php-models`)](https://github.com/BcommeBois/oihana-php-models/blob/main/wiki/fr/signals-notices.md) — primitives `Signal` / `Payload`, ajout de signaux à un modèle.
