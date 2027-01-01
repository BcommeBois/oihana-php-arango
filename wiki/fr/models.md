# Modèles `Documents` et `Edges`

Le dossier [`src/oihana/arango/models/`](../../src/oihana/arango/models/) fournit la **couche haut-niveau** du framework : deux classes pivots (`Documents` et `Edges`) qui exposent un CRUD complet, le filtrage, la pagination, le tri, la recherche, les facettes, la projection par *skin*, les *edges* et les *joins* — toute la richesse d'une ressource REST en une seule définition.

Les classes sont composées par agrégation de **~50 traits à responsabilité unique**. Chaque modèle est instancié avec un conteneur PSR-11 et un tableau de configuration aux clés [`AQL::*`](enums.md#aql), qui paramètre la collection cible, la projection, les filtres, les *edges*, etc.

## Vue d'ensemble

| Classe | Rôle | Étend |
|---|---|---|
| `Documents` | Modèle générique pour une collection ArangoDB de **documents**. | — |
| `Edges` | Spécialisation pour une collection d'**arêtes** (vertex `_from` → vertex `_to`). | `Documents` |

Les deux classes consomment massivement les traits du sous-dossier `traits/`, qui couvrent chacun une responsabilité (`DocumentsGetTrait`, `FilterTrait`, `SortTrait`, ...). On peut consommer un trait isolé pour une *use case* spécifique sans hériter de tout `Documents` — voir [Composition fine](#composition-fine--réutiliser-un-trait-isolé).

## La classe `Documents`

### Déclarer un modèle

Un modèle se construit avec le conteneur et un tableau de clés `AQL::*`, qui disent quels champs rendre, filtrer, trier ou chercher :

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;

$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::DATABASE   => 'arango' ,
    AQL::FIELDS     => [ '_key' => Filter::DEFAULT , 'email' => Filter::DEFAULT , 'created' => Filter::DATETIME ] ,
    AQL::SORTABLE   => [ 'email' , 'created' ] ,
]) ;
```

[Déclarer un modèle](models/declaration.md) construit un modèle pas à pas, puis donne [toutes les clés, rangées par usage](models/declaration.md#toutes-les-clés-par-usage). La page explique aussi comment [ranger le modèle dans le conteneur](models/declaration.md#ranger-le-modèle-dans-le-conteneur), donner [une classe à chaque type de document](models/declaration.md#une-classe-par-type-de-document--schemaresolver), et [écrire les liens d'un document en même temps que lui](models/declaration.md#écrire-les-liens-dun-document-en-même-temps-que-lui--arangorelations). Elle dit enfin ce qui se passe [quand une clé manque](models/declaration.md#quand-une-clé-manque) ou [est mal écrite](models/declaration.md#quand-une-clé-est-mal-écrite).

### Un sommet se lit avec son propre modèle

Sur un modèle `Edges`, `AQL::SCHEMA`, `AQL::HYDRATION` et `AQL::ALTERS` décrivent **l'arête**. Un sommet lu par `getVertices()` et ses variantes est un document du modèle de l'autre bout — `AQL::TO` en sortie, `AQL::FROM` en entrée, ou l'`AQL::TARGET` de l'appel — et c'est ce modèle qui dit comment le lire : son schéma, son mode d'hydratation, ses *alters*, comme le ferait son propre `get()`. Les *alters* reçoivent l'`$init` de l'appel comme contexte.

- L'`AQL::SCHEMA` donné à l'appel passe avant celui du modèle.
- Sans modèle connu (`Traversal::ANY` sans `AQL::TARGET`) ou en lecture brute (`AQL::RAW`), le sommet est servi tel que lu : un objet simple, sans *alter*, sauf si l'appel donne un schéma.
- ⚠ Une traversée ne choisit pas de *skin* : elle projette **tous** les champs du modèle. Un *alter* qui relit la base pour chaque document le fait donc aussi pour chaque sommet.

### Tri — `AQL::SORTABLE` / `AQL::SORT_DEFAULT` / `AQL::SORT_TIEBREAK`

Le tri (`?sort=` et `?near=`) a sa **page dédiée** : [Tri](db/sort.md). L'essentiel :

- **Fail-closed** — `AQL::SORTABLE` résout chaque clé de `?sort=` vers un champ AQL (3 notations mélangeables : raccourci indexé, alias, associatif). Une clé hors *whitelist* est **silencieusement ignorée** ; **`null` (pas de *whitelist*) = rien n'est triable** (jamais « tout »). `AQL::SORT_DEFAULT` traverse la même *whitelist* et doit donc nommer des clés déclarées.
- **Ordre total** — `AQL::SORT_TIEBREAK` ajoute en dernier le critère qui **ferme** l'ordre, à tout tri, y compris un `?sort=` explicite (sauf s'il y figure déjà). Sans lui, une pagination sur une clé non unique peut servir deux fois le même document et n'en servir jamais un autre. `null` par défaut : le mécanisme s'active modèle par modèle.
- **Permission** — une clé de tri peut être **soumise à un contrôle d'autorisation** (`Field::REQUIRES`), hérité du champ lu ou déclaré explicitement, pour qu'un champ caché à la lecture ne soit pas triable (pas d'oracle de tri).

Détail des trois notations, du contrôle d'autorisation et du tri par distance `?near=` dans [Tri](db/sort.md).

### Méthodes principales

| Méthode | Retour | Description |
|---|---|---|
| [`list( $init )`](models/reading.md#list--lire-plusieurs-documents) | `array` | Liste paginée, filtrée, triée. |
| [`get( $init )`](models/reading.md#get--lire-un-document) | `?object` | Document unique par clé. |
| [`last( $init )`](models/reading.md#last--lire-le-dernier-document) | `?object` | Le dernier document modifié (ou selon `Arango::PROPERTY`) parmi ceux que `list()` lit pour le même `$init`. |
| [`count( $init )`](models/reading.md#count--compter-des-documents) | `int` | Nombre de documents matchant les filtres. |
| [`exist( $init )`](models/reading.md#exist--savoir-si-un-document-existe) | `bool` | Existence d'une ou de plusieurs valeurs de `_key`, ou de l'attribut `Arango::KEY`. Toutes doivent être trouvées ; une seule suffit avec `Arango::MATCH => ArrayComparator::ANY`. |
| [`existIn( $values , $match , $init )`](models/reading.md#exist--savoir-si-un-document-existe) | `bool` | Existence de plusieurs `_key` : toutes par défaut, une seule avec `ArrayComparator::ANY`. |
| [`existByKey( $key , $init )`](models/reading.md#exist--savoir-si-un-document-existe) | `bool` | Existence du document de ce `_key`. |
| [`insert( $init )`](models/writing.md#insert--créer-un-document) | `?object` | Insertion d'un nouveau document. |
| [`update( $init )`](models/writing.md#update--modifier-un-document) | `?object` | Mise à jour partielle. |
| [`updateMany( $init )`](models/writing.md#updatemany--modifier-plusieurs-documents-tous-ou-aucun) | `array` | Mise à jour de plusieurs documents, tout ou rien. |
| [`replace( $init )`](models/writing.md#replace--remplacer-un-document) | `?object` | Remplacement complet. |
| [`upsert( $init )`](models/writing.md#upsert--créer-ou-modifier) | `?object` | Insert ou update selon présence. |
| [`repsert( $init )`](models/writing.md#repsert--créer-ou-remplacer) | `?object` | Insert ou replace selon présence. |
| [`delete( $init )`](models/writing.md#delete--supprimer-des-documents) | `null\|array\|object` | Suppression d'un ou de plusieurs documents (cascade *edges* si déclarés). Ce qui est rendu dépend de ce qui est supprimé. |
| [`truncate()`](models/writing.md#truncate--vider-la-collection) | `bool` | Vide la collection. Rend `false` si elle n'a pas été vidée. |
| [`stream( $init )`](models/reading.md#stream--lire-les-documents-un-par-un) | `Generator` | Itération paresseuse (utile pour gros volumes). |
| [`foundRows()`](models/reading.md#foundrows--le-total-dune-liste-en-pages) | `int` | *Full count* après une `list` paginée : le total de la dernière lecture **de ce modèle**. Les requêtes que lancent ses transformations (`Alter::MAP`, `Alter::GET`…) par d'autres modèles ne le changent pas. |
| [`bounds( $init )`](models/reading.md#bounds--la-plus-petite-et-la-plus-grande-valeur) | `array` | La plus petite et la plus grande valeur des attributs demandés. |
| [`facetCounts( $init )`](models/reading.md#facetcounts--compter-par-valeur) | `array` | Nombre de documents par valeur, pour chaque facette demandée. |
| [`facetCount( $dimension , $init )`](models/reading.md#facetcounts--compter-par-valeur) | `array` | La même chose pour une seule facette, sous la forme « valeur => compte ». |

Chaque méthode accepte un tableau `$init` aux clés `Arango::*` (différentes des `AQL::*` de la définition) qui surcharge le comportement par appel : `Arango::VALUE`, `Arango::LIMIT`, `Arango::OFFSET`, `Arango::SKIN`, `Arango::SORT`, `Arango::FILTER`, etc.

```php
$users->list([
    Arango::LIMIT  => 50              ,
    Arango::OFFSET => 0               ,
    Arango::SORT   => '-created,email' ,
]) ;

$users->get( [ Arango::VALUE => 'abc' , Arango::SKIN => Skin::FULL ] ) ;

$total = $users->count( [ Arango::FILTER => [ 'key' => 'active' , 'val' => true ] ] ) ;
```

### Lire, compter et résumer des documents

[Lire des documents](models/reading.md) explique chaque méthode de lecture, avec sa requête, ce qu'elle rend, ses options et ses pièges : `list()`, `foundRows()`, `stream()`, `get()`, `last()`, `count()`, `exist()`, `bounds()` et `facetCounts()`. La page explique aussi comment lancer votre propre requête, quelles options chaque méthode lit, et les [options de curseur](models/reading.md#les-options-de-curseur--arangocursor_options) (`Arango::CURSOR_OPTIONS`) : la taille des lots, la mémoire et la durée d'une lecture.

### Créer, modifier et supprimer des documents

[Écrire des documents](models/writing.md) explique chaque méthode d'écriture, avec sa requête, ce qu'elle rend, ce que reçoivent les écouteurs et ses pièges : `insert()`, `update()`, `updateDate()`, `updateMany()`, `replace()`, `upsert()`, `repsert()`, `delete()` et `truncate()`. La page explique aussi leurs réglages communs : les dates `created` et `modified`, les valeurs vides, et les expressions AQL.

Le contrat d'`updateMany()` est `UpdateManyModel` (`oihana/php-models`), qu'étend `ArangoDocumentsModel`.

## La classe `Edges`

Étend `Documents` avec quatre spécificités :

1. **`AQL::FROM` et `AQL::TO`** déclarent les modèles des vertex de chaque côté de l'arête. Une insertion ne vérifie pas que les deux documents existent.
2. **Traits dédiés** : `EdgesGetTrait`, `EdgesCountTrait`, `EdgesInsertTrait`, `EdgesDeleteTrait`, `EdgesPurgeTrait`, `EdgesExistTrait`, plus `EdgesFromTrait` et `EdgesToTrait` qui exposent la cascade automatique.
3. **Cascade par signal** : un `Documents::delete()` sur un vertex émet un signal `afterDelete` capturé par `EdgesFromTrait`/`EdgesToTrait`, qui suppriment les arêtes du vertex supprimé. Le modèle des arêtes doit être chargé à ce moment-là : voir [Purge automatique des arêtes](lifecycle-signals-cascade.md#couche-1--purge-automatique-des-arêtes).
4. **`AQL::PURGE`** : supprime aussi les documents de l'autre bout des arêtes (voir [Purge dirigée](lifecycle-signals-cascade.md#couche-2--purge-dirigée-des-documents-liés-purge)). Pour vider une collection d'arêtes, appelez `truncate()`.

```php
use oihana\arango\models\Edges ;

$userHasRoles = new Edges( $container ,
[
    AQL::COLLECTION => 'user_has_roles'   ,
    AQL::DATABASE   => Databases::ARANGO  ,
    AQL::FROM       => Models::USERS      ,
    AQL::TO         => Models::ROLES      ,
]) ;
```

### Créer, lire, compter et supprimer des liens

Les clés `AQL::FROM`, `AQL::TO` et `AQL::PURGE` sont expliquées dans [Déclarer un modèle](models/declaration.md#les-clés-dun-modèle-edges).

[Les liens entre documents](models/edges.md) explique chaque méthode de `Edges`, avec sa requête et ce qu'elle rend : `insertEdge()`, `existEdge()`, `countEdges()`, `deleteEdge()`, `deleteEdges()`, `getVertices()`, `countVertices()`, `hasOutboundVertex()` et `countBrokenEdges()`.

## Architecture des traits

Le cœur du framework. Les ~50 traits sont regroupés en quatre familles, chacune sous un sous-dossier de `traits/`.

### Traits CRUD `documents/` (15 traits)

Un trait par opération. `DocumentsMethodsTrait` est une *umbrella* qui agrège tout, consommée par la classe `Documents`.

| Trait | Méthode exposée |
|---|---|
| `DocumentsListTrait` | `list()` |
| `DocumentsGetTrait` | `get()` |
| `DocumentsLastTrait` | `last()` |
| `DocumentsCountTrait` | `count()` |
| `DocumentsExistTrait` | `exist()` |
| `DocumentsInsertTrait` | `insert()` |
| `DocumentsUpdateTrait` | `update()` |
| `DocumentsUpdateManyTrait` | `updateMany()` |
| `DocumentsReplaceTrait` | `replace()` |
| `DocumentsUpsertTrait` | `upsert()` |
| `DocumentsRepsertTrait` | `repsert()` |
| `DocumentsDeleteTrait` | `delete()` (avec cascade *edges*) |
| `DocumentsTruncateTrait` | `truncate()` |
| `DocumentsStreamTrait` | `stream()` |
| `DocumentsMethodsTrait` | *Agrège les précédents* |

### Traits CRUD `edges/` (9 traits)

Ciblent les particularités d'une collection d'arêtes (vertex `_from`/`_to`).

| Trait | Méthode exposée |
|---|---|
| `EdgesGetTrait` | `getVertices()`, `getOutboundVertices()`, `getInboundVertices()`, `getAnyVertices()`, et leurs variantes `getFirst…Vertex()` |
| `EdgesCountTrait` | `countEdges()` ; `countVertices()` et ses variantes ; `countBrokenEdges()`, les arêtes vers un document supprimé |
| `EdgesExistTrait` | `existEdge()`, `existEdgeFrom()`, `existEdgeTo()`, et `has…Vertex()` |
| `EdgesInsertTrait` | `insertEdge()` |
| `EdgesDeleteTrait` | `deleteEdge()`, `deleteEdgeFrom()`, `deleteEdgeTo()`, `deleteEdges()` |
| `EdgesPurgeTrait` | Aucune : il lit la déclaration `AQL::PURGE` |
| `EdgesFromTrait` | Hook `afterDelete` du vertex source |
| `EdgesToTrait` | Hook `afterDelete` du vertex cible |
| `EdgesTrait` | Aucune : il lit la déclaration `AQL::EDGES`, celle de `Documents` |

### Traits *query builders* `queries/` (6 traits)

Génèrent le texte AQL d'une opération de lecture. Indépendants du modèle haut-niveau : on peut les consommer dans un service ou un contrôleur custom pour produire de l'AQL sans passer par `Documents`.

| Trait | Produit |
|---|---|
| `ListQueryTrait` | Requête `FOR ... [FILTER ...] [SORT ...] [LIMIT ...] RETURN ...` |
| `GetQueryTrait` | Requête de récupération unique |
| `LastQueryTrait` | Variante avec tri inverse + `LIMIT 1` |
| `CountQueryTrait` | Compte les documents trouvés (`RETURN LENGTH(FOR ... RETURN 1)`) |
| `ExistQueryTrait` | Compte les valeurs trouvées, chacune une fois (`RETURN DISTINCT doc._key`) |
| `UpsertQueryTrait` | Requête `UPSERT` paramétrée |

### Traits composition AQL `aql/` (10 + 22 sous-traits)

Le grand bloc fonctionnel : chaque trait apporte une capacité (filtrage, tri, recherche, projection, *binds*, ...).

| Trait                  | Apport                                                                                                                                  |
|------------------------|-----------------------------------------------------------------------------------------------------------------------------------------|
| `FieldsTrait`          | Construction du `RETURN { ... }` en routant chaque champ vers son [*field builder*](db/helpers.md#field-builders--sous-dossier-fields). |
| `FilterTrait`          | Conversion de `?filter=` JSON en `FILTER ...` AQL avec *binds*.                                                                         |
| `SortTrait`            | Conversion de `?sort=` grammaire textuelle en `SORT ...`.                                                                               |
| `SearchTrait`          | Conversion de `?search=` en filtre `LIKE` multi-champs (insensible à la casse) sur les champs `AQL::SEARCHABLE`.                         |
| `LimitTrait`           | Pagination `LIMIT offset, count`.                                                                                                       |
| `BindTrait`            | Accumulation centralisée des *bind variables*.                                                                                          |
| `FacetTrait`           | Génération des facettes (agrégations sur champs).                                                                                       |
| `PrepareDocumentTrait` | Validation et normalisation du document avant insertion/mise à jour.                                                                    |
| `ActiveTrait`          | Helper pour filtrer sur le champ `active`.                                                                                              |

**Sous-traits `aql/filters/`** (8 traits) : routent les filtres par type — `HasFilterString`, `HasFilterNumber`, `HasFilterDate`, `HasFilterBoolean`, `HasFilterArray`, `HasFilterDocumentation`, `HasFilterConditions`, `HasHierarchicalFilter`.

**Sous-traits `aql/facets/`** (7 traits) et **`aql/fields/`** (7 traits) : spécialisations pour la richesse de facettes et de projection.

## Composition fine — réutiliser un trait isolé

L'intérêt de la composition fine : on peut hériter d'un trait sans consommer toute la machinerie `Documents`. Exemple — un service de *batch* qui a juste besoin de produire une requête `LIST` :

```php
use oihana\arango\enums\Arango ;
use oihana\arango\models\traits\queries\ListQueryTrait ;

class UserStatsBatch
{
    use ListQueryTrait ;

    public function __construct()
    {
        $this->collection = 'users' ;
        $this->initializeQueryID( 'user_stats' ) ; // le préfixe des variables de la requête
    }

    public function build( array $conditions , array &$binds = [] ) : string
    {
        return $this->buildListQuery( [ Arango::CONDITIONS => $conditions ] , $binds ) ;
    }
}

$binds = [] ;
$query = new UserStatsBatch()->build( [ 'doc.active == true' ] , $binds ) ;
// $query : FOR doc IN @@collection FILTER doc.active == true RETURN doc
// $binds : [ '@collection' => 'users' ]
```

Ni `Documents`, ni conteneur, ni connexion à ArangoDB : le trait écrit la requête et remplit `$binds`, à vous de les exécuter.

## Cycle de vie et hooks

Les opérations CRUD passent par des hooks de cycle de vie consommables par sous-classement ou *traits* de contrôleur :

| Hook | Phase | Usage typique |
|---|---|---|
| `beforeModelCall( $request , array &$init )` | Avant chaque opération CRUD du contrôleur. | Injection de filtres, *authorizer* custom (le défaut est déjà posé par la base), validation transverse. |
| `afterModelCall( $request , array &$init , mixed &$result )` | Après chaque opération. | Enrichissement de la réponse, *logging*, *audit*. |
| `afterDelete` (*signal*) | Après une `delete()` de vertex. | Cascade des *edges* (`EdgesFromTrait`/`EdgesToTrait`). |

Les hooks `beforeModelCall`/`afterModelCall` viennent du trait `ModelCallTrait` côté contrôleur (cf. [Contrôleurs Slim](controllers/README.md)). Le signal `afterDelete` vient du *bus* [`oihana/php-signals`](getting-started/dependencies.md#oihanaphp-signals).

> Le tableau ci-dessus ne montre que `afterDelete` ; les modèles exposent en réalité **6 paires** de signaux (`before*`/`after*` pour insert, update, replace, upsert, delete, truncate) et une **cascade de suppression dirigée** (purge des arêtes + purge des documents liés `Purge::INBOUND`/`OUTBOUND`/`BOTH`). Tout est détaillé dans [Signaux & cascade](lifecycle-signals-cascade.md) : [ce que reçoit un écouteur](lifecycle-signals-cascade.md#ce-que-reçoit-un-écouteur), comment [refuser une écriture](lifecycle-signals-cascade.md#refuser-une-écriture), et les [écritures qui ne préviennent personne](lifecycle-signals-cascade.md#les-écritures-qui-ne-préviennent-personne).

## Voir aussi

- [Déclarer un modèle](models/declaration.md) — un modèle pas à pas, et toutes les clés par usage.
- [La projection des champs](projection.md) — `Field::SKINS` (honoré aussi sur les sous-champs imbriqués), `AQL::SKIN_FIELDS`, `AQL::REQUIRES`, `Field::ALTERS`.
- [Projection des edges et joins](edges-joins-projection.md) — `AQL::EDGES`, `AQL::JOINS`, `Field::SCOPE`, `Filter::WRAP`, traversées hiérarchiques.
- [Recherche & filtrage](db/search-and-filtering.md) — vue d'ensemble des 3 leviers (`?search` / `?filter` / `?facets`).
- [Recherche HTTP `?search=`](db/search/README.md) — recherche multi-champs `LIKE`.
- [Filtres HTTP `?filter=`](db/filter.md) — syntaxe URL des filtres, transformations `alt`, opérateurs.
- [Facettes HTTP `?facets=`](db/facets.md) — multi-sélection et existentiels/agrégats sur relations.
- [Champs-tableaux embarqués](db/arrays.md) — `AQL::ARRAYS`, mutation atomique d'un tableau dans un document.
- [Filtrage interne](db/filter-internal.md) — `AQL::CONDITIONS` + `AQL::BINDS` pour les conditions serveur-only.
- [Contrôleurs Slim](controllers/README.md) — exposition HTTP du modèle.
- [Référence des enums](enums.md#aql) — `AQL`, `Filter`, `Skin`, `Traversal` consommés ici.
- [Quickstart `ArangoDB`](db/quickstart.md) — la couche bas niveau sous-jacente.
- [CRUD côté client](clients/documents.md) — la couche bas niveau sur laquelle ce modèle est bâti.
- [AQL côté client](clients/aql.md) — helper `aql()` et sémantique paresseuse du `Cursor` sous `prepare/execute`.
