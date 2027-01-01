# Indexes et gestion des collections

Cette page couvre la **gestion des collections et des index** côté framework : comment créer, supprimer, inspecter ; quel type d'index choisir selon le besoin ; et le pattern recommandé de déclaration *lazy* via `AQL::INDEXES` sur un modèle.

Le détail des **propriétés** de chaque classe `*IndexOptions` est dans la [Référence des options AQL](options.md#options-dindex--optionsindexes). Le détail des **méthodes** `collection*` et `*Index` est dans le [Quickstart `ArangoDB`](db/quickstart.md#gérer-les-collections). Cette page se concentre sur le **comment choisir** et le **comment déployer**.

## Choisir un type d'index

ArangoDB expose six types d'index utilisables par le framework. Le bon choix dépend du pattern d'accès, du volume, et des contraintes d'unicité.

| Type | Quand l'utiliser | Champs typés | Caveat |
|---|---|---|---|
| `persistent` | Lookups par égalité ou range sur un champ. Contraintes d'unicité (email, identifiant métier). | scalaires, dates | Bloque les écritures pendant la création (sauf `inBackground: true`). |
| `ttl` | Expiration automatique d'un document (sessions, tokens, caches). | un champ date ou timestamp | Le document est supprimé dès que `field < now - expireAfter`. |
| `geo` | Requêtes géospatiales (distance, *within bounding box*). | coordonnées `[lat, lng]` ou GeoJSON | Différent de `geo_legacy` ; utiliser `geoJson: true` pour le format standard. |
| `mdi` | Lookups multi-dimensionnels (timestamp + status + region simultanément). | plusieurs champs | Complexe à dimensionner ; mesurer avant d'adopter. |
| `vector` | Recherche par similarité (*embeddings*, *cosine*). ArangoDB 3.12+. | champ tableau de floats | Requiert édition Enterprise pour certaines features Faiss. |
| `fulltext` *(deprecated)* | Recherche textuelle simple. | un champ chaîne | Remplacé par les vues ArangoSearch — éviter pour les nouvelles fonctionnalités. |

Pour la recherche textuelle avancée (analyseurs linguistiques, BM25, facettes), préférer les **vues ArangoSearch** plutôt qu'un index `fulltext`. La couche client wrappe analyzers et views — voir [clients/arangosearch.md](clients/arangosearch.md). Pour du full-text sur **une seule** collection, la couche client expose aussi un `InvertedIndex` ([clients/indexes.md](clients/indexes.md#invertedindex--full-text-moderne-310)) qu'un modèle peut aussi déclarer dans `AQL::INDEXES` (voir plus bas).

## Méthodes de gestion

`ArangoDB` expose quatre méthodes pour les index, via [`CollectionManagementTrait`](../../src/oihana/arango/db/traits/CollectionManagementTrait.php).

| Méthode | Description |
|---|---|
| `createIndex( $collection , $options )` | Crée un index. Accepte un tableau brut, une instance d'`IndexOptions` (sérialisée auto) ou une définition du client (`InvertedIndex`, `GeoIndex`…). Retourne la définition serveur ou `null` en cas d'erreur. |
| `dropIndex( $collection , $indexHandle )` | Supprime un index par son *handle* (de la forme `collection/index-id`). |
| `getIndex( $collection , $indexId )` | Renvoie la définition d'un index. |
| `getIndexes( $collection )` | Liste tous les index d'une collection. |

```php
use oihana\arango\db\options\indexes\PersistentIndexOptions ;

$index           = new PersistentIndexOptions() ;
$index->fields   = [ 'email' ] ;
$index->unique   = true        ;
$index->sparse   = true        ;
$index->name     = 'idx_users_email_unique' ; // optionnel mais recommandé pour le debug

$db->createIndex( 'users' , $index ) ;
```

> Toujours nommer un index (`name`) — sinon ArangoDB en génère un automatiquement et il devient difficile à identifier dans les *logs* et les outils d'admin.

## Pattern recommandé — déclaration *lazy* via `AQL::INDEXES`

Plutôt que d'appeler manuellement `createIndex()` dans un script de migration, déclarer les index dans `AQL::INDEXES` du modèle. Ils sont créés automatiquement **à la première instanciation** du modèle (et donc au premier appel API en production), uniquement s'ils n'existent pas déjà.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\db\options\indexes\IndexOptions ;
use oihana\arango\db\options\indexes\PersistentIndexOptions ;
use oihana\arango\db\options\indexes\TTLIndexOptions ;

return
[
    Models::SESSIONS => fn( Container $container ) => new Documents( $container ,
    [
        AQL::COLLECTION => 'sessions'        ,
        AQL::DATABASE   => Databases::ARANGO ,
        AQL::INDEXES    =>
        [
            // Lookup unique par tokenHash
            new PersistentIndexOptions
            ([
                IndexOptions::NAME   => 'idx_sessions_tokenHash' ,
                IndexOptions::FIELDS => [ 'tokenHash' ] ,
                IndexOptions::UNIQUE => true ,
                IndexOptions::SPARSE => true ,
            ]) ,

            // Expiration automatique
            new TTLIndexOptions
            ([
                IndexOptions::NAME         => 'idx_sessions_ttl' ,
                IndexOptions::FIELDS       => [ 'expiresAt' ] ,
                IndexOptions::EXPIRE_AFTER => 0 ,
            ]) ,
        ] ,
    ]) ,
] ;
```

> Le constructeur des `*IndexOptions` accepte un **tableau associatif** (clés = constantes `IndexOptions::*`), appliqué par réflexion. Inutile donc d'instancier puis d'affecter les propriétés une à une.

`AQL::INDEXES` attend une **liste** (`IndexOptions[]`, définitions du client comme `InvertedIndex`, ou définitions brutes). Par commodité, un `IndexOptions` ou une définition **seule** est acceptée à la place d'une liste à un élément (un tableau brut reste, lui, toujours la liste) — la normalisation est centralisée dans `ArangoTrait::initializeIndexes()`, donc tous les consommateurs (provisioning lazy, `doctor`) voient toujours une liste. Un index inversé n'a pas de classe d'options : il se déclare par sa définition du client, `new InvertedIndex( fields : [ 'title' ] , name : 'byTitle' )`.

Avantages :

- **Pas de script de migration séparé** — les index suivent le modèle.
- **Idempotent** — si l'index existe déjà avec le même nom, `createIndex()` est *no-op*.
- **Versionné avec le code** — la définition d'index vit dans la même *definition* DI que la collection.

Limite : la création d'index `persistent` lourd peut **bloquer les écritures** pendant plusieurs minutes sur une grosse collection. Pour ce cas, passer `inBackground: true` dans les options.

> ⚠️ **Le provisioning lazy ne crée les index qu'à la création de la collection.** Un index ajouté à `AQL::INDEXES` d'une collection **déjà existante** n'est **jamais** créé par le lazy (aucune erreur — les requêtes retombent silencieusement en *full scan*). C'est la commande [`arangodb doctor`](commands/arangodb.md#doctor--bilan-de-santé-de-la-structure) qui réconcilie l'écart : `doctor` le signale, `doctor --apply` le crée (`--force` pour reconstruire un index dérivé). Pour déclarer des index **par collection**, indépendamment des modèles (plusieurs modèles sur une même collection), voir le [registre d'index par collection](commands/arangodb.md#index-déclarés-par-collection-registre-autonome).

> 🚨 **Un index que le serveur refuse est nommé.** `createIndex()` rend `null` et laisse un avertissement qui dit ce que le serveur a répondu ; le provisioning lazy ajoute une erreur du journal qui nomme l'index et sa collection — `The index "byOwner" of the collection "tasks" could not be created`. Sans elle, la collection naissait sans l'un de ses index, et rien n'y menait avant le prochain `doctor`.

## Valeurs stockées — `storedValues`

Un index `persistent` peut garder, à côté de ses champs, d'autres attributs du document : ils ne servent ni à chercher ni à trier, mais une requête qui n'a besoin que d'eux est servie **sans relire un seul document**. C'est ce qui fait d'un index qui filtre un index qui répond aussi au tri ou au départage d'une page.

```php
new PersistentIndexOptions
([
    IndexOptions::NAME          => 'byOwner' ,
    IndexOptions::FIELDS        => [ 'owner' ] ,
    IndexOptions::STORED_VALUES => [ 'due' , '_key' ] , // lus dans l'index, jamais dans le document
]) ;
```

> 🚨 La clé s'écrit `IndexOptions::STORED_VALUES` (`'storedValues'`). L'ancienne constante `STORED_VALUE` (`'storedValue'`, au singulier) ne remplissait rien : le constructeur ignore une clé inconnue, et l'index naissait sans ses valeurs stockées.

> ⚠️ ArangoDB **ne tient pas compte** des `storedValues` pour décider si un index existe déjà : redemander un index de mêmes champs avec d'autres valeurs stockées rend l'index existant, inchangé. C'est `doctor` qui le dit (« drop + recreate required »), et `doctor --apply --force` qui le reconstruit.

### Quand la base ne prend pas l'index qui stocke les bonnes valeurs

🚨 **Les `storedValues` ne comptent pas quand l'optimiseur choisit un index.** Il estime le coût du filtre et du tri, puis retire 2 % par champ de l'index au-delà du premier. Entre deux index qui servent aussi bien le même filtre, il prend donc celui qui a le plus de **champs**, même si l'autre évite d'ouvrir les documents.

```php
AQL::INDEXES =>
[
    new PersistentIndexOptions
    ([
        IndexOptions::NAME   => 'byOwner' ,
        IndexOptions::FIELDS => [ 'kind' , 'owner' , 'due' , '_key' ] , // 4 champs
    ]) ,
    new PersistentIndexOptions
    ([
        IndexOptions::NAME          => 'byDue' ,
        IndexOptions::FIELDS        => [ 'kind' , 'due' , '_key' ] ,    // 3 champs
        IndexOptions::STORED_VALUES => [ 'priority' , 'state' ] ,
    ]) ,
]
```

La liste des tâches d'un `kind`, triée par `priority`, trouve tout ce qu'il lui faut pour trier dans `byDue`. L'optimiseur prend pourtant `byOwner`, et ouvre chaque tâche pour lire sa priorité. Il suffit de déplacer les deux valeurs stockées à la fin des champs :

```php
IndexOptions::FIELDS => [ 'kind' , 'due' , '_key' , 'priority' , 'state' ] , // 5 champs : choisi
```

- L'index garde les mêmes informations et le même ordre : après `_key`, qui est unique, un champ ne départage plus rien.
- La liste d'un seul `owner` prend toujours `byOwner` : son index sert deux conditions au lieu d'une, un écart bien plus grand que 2 %.
- ⚠️ Déplacer, pas copier : ArangoDB refuse un attribut à la fois dans `fields` et dans `storedValues`.
- ⚠️ C'est une règle interne d'ArangoDB, lue dans le code des versions 3.11.0, 3.12.4 et 3.12.9 : elle peut changer. Elle ne touche que le temps de réponse, jamais la réponse. L'`EXPLAIN` dit quel index une requête prend ([explain-and-profiling.md](db/explain-and-profiling.md)).
- Un index déjà créé se reconstruit avec `doctor --apply --force`.

## Imposer un index aux listes d'un modèle — `AQL::INDEX_HINT`

L'optimiseur choisit un index sur des estimations, et une estimation peut se tromper dans le sens qui coûte : une liste restreinte à une valeur très sélective et triée sur un autre champ peut être lue par l'index du tri, en parcourant tous les documents pour en garder une poignée. L'`EXPLAIN` dit quel index une requête prend ([explain-and-profiling.md](db/explain-and-profiling.md)) ; quand il prend le mauvais, le modèle peut imposer le bon :

```php
new Documents( $container ,
[
    AQL::COLLECTION       => 'tasks' ,
    AQL::INDEX_HINT       => 'byOwnerDue' ,   // un nom, ou une liste de noms par ordre de préférence
    AQL::FORCE_INDEX_HINT => true ,           // facultatif : une erreur plutôt qu'un autre index
]) ;
```

| Requête | Ce que reçoit sa boucle `FOR` |
|---|---|
| la liste | `OPTIONS {"forceIndexHint":true,"indexHint":"byOwnerDue"}` |
| le compte, les facettes, les bornes | `OPTIONS {"indexHint":"byOwnerDue"}` — une préférence, jamais forcée |
| une recherche par la vue (`?search=`) | rien : une vue ne connaît pas `indexHint` |

- 🔑 **Rien de déclaré, rien de changé** : la requête est celle d'avant, au caractère près.
- 🔑 **Le même index pour les quatre requêtes**, parce qu'elles partagent leur boucle : une liste et son compte lisent le même ensemble.
- 🚨 **Mais la liste seule le force.** Un index peut servir la liste par son **tri** seulement (`[ due ]` pour « les tâches d'un propriétaire, par échéance ») ; le compte, les facettes et les bornes ne trient rien, et un tel index leur est inutilisable : forcé, le serveur refuse la requête (« could not use index hint to serve query », mesuré). Ils le reçoivent comme une préférence, que l'optimiseur prend dès que l'index sert leur filtre.
- ⚠️ **`forceIndexHint` fait échouer la liste si l'index n'existe pas** ou ne la sert pas. Déclarer l'index dans `AQL::INDEXES` avant de l'imposer. Sans `forceIndexHint`, un index absent est une préférence que l'optimiseur écarte.
- Imposer un index **change le chemin, jamais la réponse** : les mêmes documents, dans le même ordre, le même compte — c'est ce que vérifie l'essai en direct `IndexHintIntegrationTest`.

## Ce que `doctor` compare

`doctor` (et `indexesDiff()`) compare chaque clé **déclarée** à ce que le serveur renvoie ; une clé que le serveur ajoute sans qu'on l'ait déclarée n'est pas lue. Deux règles en découlent :

- une classe d'options n'envoie, pour ses clés à risque, **que ce qui est déclaré** (voir la [référence des options](options.md#options-dindex--optionsindexes)) — sinon la comparaison lit un écart que personne n'a voulu ;
- **un nombre est comparé par sa valeur**, pas par son type PHP : une durée déclarée `315361825.0` revient du serveur en entier `315361825`, et une comparaison stricte annonçait un « drop + recreate » pour un index conforme (mesuré).

L'essai en direct `IndexDeclarationsIntegrationTest` crée chaque type d'index par sa classe d'options et vérifie que la comparaison ne lit **aucun** écart juste après.

## Catalogue des classes par type

Détaillé dans [Référence des options AQL — Options d'index](options.md#options-dindex--optionsindexes). Résumé des classes disponibles :

| Classe | Type d'index produit |
|---|---|
| `IndexOptions` | Base abstraite (ne pas instancier directement) |
| `PersistentIndexOptions` | `persistent` |
| `TTLIndexOptions` | `ttl` |
| `GeoIndexOptions` | `geo` |
| `MDIIndexOptions` | `mdi`, `mdi-prefixed` (par `type`) |
| `VectorIndexOptions` | `vector` |

Toutes ces classes :

- Héritent de `IndexOptions` (et donc des propriétés communes `fields`, `name`, `type`).
- Implémentent `JsonSerializable` — `json_encode($options)` produit le JSON consommé par le moteur ArangoDB.
- Ajoutent des propriétés spécifiques au type (`expireAfter` pour TTL, `geoJson` pour Geo, `params` pour Vector...).

## Cas d'usage par type

### Lookup unique — `persistent` + `unique`

```php
$idx           = new PersistentIndexOptions() ;
$idx->fields   = [ 'email' ] ;
$idx->unique   = true        ;
$idx->sparse   = true        ;

$db->createIndex( 'users' , $idx ) ;
```

L'option `sparse: true` exclut les documents où `email` est absent — utile pour ne pas bloquer l'insertion de comptes en cours d'invitation où l'email n'est pas encore défini.

### Composé — `persistent` multi-champs

```php
$idx           = new PersistentIndexOptions() ;
$idx->fields   = [ 'status' , 'createdAt' ] ; // ordre important
$idx->name     = 'idx_orders_status_created' ;

$db->createIndex( 'orders' , $idx ) ;
```

L'ordre des champs détermine quelles requêtes bénéficient de l'index. Un index sur `[status, createdAt]` accélère `FILTER status == @s AND createdAt > @d` mais pas `FILTER createdAt > @d` seul (lookups par préfixe uniquement).

### Expiration automatique — `ttl`

```php
$ttl              = new TTLIndexOptions() ;
$ttl->fields      = [ 'expiresAt' ] ;
$ttl->expireAfter = 0               ; // expire dès que expiresAt < now
$ttl->name        = 'idx_sessions_ttl' ;

$db->createIndex( 'sessions' , $ttl ) ;
```

Le champ doit être un timestamp Unix (en secondes) ou une date ISO 8601. Le scan d'expiration tourne périodiquement côté serveur (env. toutes les 30 secondes par défaut).

### Géospatial — `geo` + GeoJSON

```php
$geo          = new GeoIndexOptions() ;
$geo->fields  = [ 'location' ] ;
$geo->geoJson = true            ;
$geo->name    = 'idx_places_geo' ;

$db->createIndex( 'places' , $geo ) ;
```

Documents :

```json
{ "name": "Eiffel Tower", "location": { "type": "Point", "coordinates": [2.2945, 48.8584] } }
```

Requête typique :

```aql
FOR p IN places
  FILTER GEO_DISTANCE([2.3522, 48.8566], p.location) < 5000  // < 5 km de Paris
  RETURN p
```

### Recherche par similarité — `vector`

```php
$vec          = new VectorIndexOptions() ;
$vec->fields  = [ 'embedding' ] ;
$vec->params  =
[
    'dimension'    => 768          ,
    'metric'       => 'cosine'     ,
    FaithParam::N_LISTS => 1000     ,
] ;
$vec->name = 'idx_documents_vector' ;

$db->createIndex( 'documents' , $vec ) ;
```

La dimension doit matcher exactement la taille du vecteur. La métrique (`cosine`, `l2`, `innerProduct` — depuis ArangoDB 3.12.6) dépend du modèle d'*embedding* utilisé pour générer le vecteur. Le serveur doit tourner avec `--experimental-vector-index`, sinon il refuse de créer l'index.

## Inspection à l'exécution

```php
// Liste tous les index d'une collection
$indexes = $db->getIndexes( 'users' ) ;

foreach ( $indexes as $idx )
{
    echo $idx[ 'id' ] . ' (' . $idx[ 'type' ] . ')' . PHP_EOL ;
}
```

Utile pour les commandes de *doctor* ou les rapports d'admin. La liste inclut systématiquement les index implicites (`primary` sur `_key`, `edge` sur `_from`/`_to` pour les *edge collections*).

## Bonnes pratiques

- **Toujours nommer les index** (`name`) pour le debug et le suivi.
- **`inBackground: true`** sur les collections en production avec écritures fréquentes.
- **Sparse quand pertinent** — `sparse: true` réduit la taille de l'index si beaucoup de documents n'ont pas le champ.
- **`unique: true` avec parcimonie** — augmente le coût en écriture (vérification).
- **Surveiller la sélectivité** via `getIndexes()` + `estimates` (option à activer sur `PersistentIndexOptions`).
- **Pas d'index sur des champs jamais filtrés** — chaque index coûte en espace et en performance d'écriture.

## Voir aussi

- [Quickstart `ArangoDB`](db/quickstart.md#gérer-les-index) — méthodes `createIndex` / `dropIndex` / `getIndex` / `getIndexes`.
- [Référence des options AQL — Options d'index](options.md#options-dindex--optionsindexes) — détail des propriétés par classe.
- [Déclarer un modèle](models/declaration.md#la-collection) — la clé `AQL::INDEXES`, et les autres clés de la collection.
- [Indexes côté client](clients/indexes.md) — les classes d'index typées `readonly` (`PersistentIndex`, `GeoIndex`, `TtlIndex`, `MDIIndex`, `VectorIndex`, `InvertedIndex`, `FulltextIndex`) utilisées directement contre `/_api/index`.
- [Documentation officielle ArangoDB — Working with indexes](https://docs.arangodb.com/stable/index-and-search/indexing/working-with-indexes/).
