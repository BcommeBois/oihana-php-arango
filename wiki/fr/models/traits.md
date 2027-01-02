# Comment un modèle est construit — les traits

Vous n'avez pas besoin de cette page pour employer un modèle : [Déclarer un modèle](declaration.md) suffit. Elle s'adresse à vous si vous lisez le code de la bibliothèque, si vous ajoutez une méthode à un modèle, ou si vous voulez réutiliser un seul de ses morceaux.

La classe `Documents` ne contient presque que son constructeur. Tout le reste vient de **traits**. En PHP, un trait est un groupe de méthodes et de propriétés qu'une classe reprend avec `use`, comme si elles étaient écrites chez elle. Chaque trait fait une seule chose : lire un document, écrire la partie `FILTER` d'une requête, lancer une requête.

Les exemples emploient la collection `users` de [Lire des documents](reading.md), avec trois utilisateurs inventés : Alice a fait 12 visites, Bob 3, et Zoé aucune.

## Le chemin d'un appel

**La situation.** On appelle `$users->list()`. Voici les traits qui travaillent, dans l'ordre.

| Étape | Ce qui se passe | Trait |
|---|---|---|
| 1 | La méthode `list()` reçoit les options de l'appel. | `DocumentsListTrait` |
| 2 | Elle fait écrire la requête, avec ses valeurs à part. | `ListQueryTrait` |
| 3 | `FOR` et `FILTER` : la collection, puis les conditions du modèle, celles du client et celles de l'appel. | `FilteredScopeTrait`, qui emploie `FilterTrait`, `FacetTrait`, `SearchTrait` et `ActiveTrait` |
| 4 | `SORT` : l'ordre. | `SortTrait` |
| 5 | `RETURN` : les champs à rendre. | `FieldsTrait` |
| 6 | La requête part vers ArangoDB. | `ArangoTrait` |
| 7 | Chaque ligne reçue devient un objet de la classe du modèle, puis passe par ses transformations. | `ArangoTrait`, avec `HydrationTrait` |

Toutes les lectures de `Documents` suivent ce chemin en trois temps : **une méthode**, **une requête**, **un envoi**. Les dossiers du code sont rangés de la même façon.

| Dossier de [`models/traits/`](../../../src/oihana/arango/models/traits/) | Ce qu'il contient |
|---|---|
| `documents/` | Les méthodes de `Documents`. |
| `edges/` | Les méthodes de `Edges`, et la lecture de ses clés. |
| `joins/` | La lecture de la clé `AQL::JOINS`. |
| `queries/` | L'écriture d'une requête entière. |
| `aql/` | L'écriture d'une partie de requête. |
| à la racine | Ce qui sert partout : l'envoi des requêtes, les tableaux d'un document, le diagnostic. |

## Ce que fait le constructeur

`new Documents( $container , $init )` lit les clés de la déclaration l'une après l'autre. Chaque trait lit les siennes, dans une méthode dont le nom commence par `initialize`.

L'ordre compte :

1. **La base d'abord.** La collection en a besoin.
2. **La collection ensuite.** Elle est créée à ce moment-là si elle n'existe pas : voir [La collection](declaration.md#la-collection).
3. **La *View* après la collection et les champs de recherche**, qu'elle indexe.
4. **Les signaux, puis les caches à invalider**, qui écoutent ces signaux.

`Edges` fait de même, avec une étape de plus : il trouve les modèles d'`AQL::FROM` et d'`AQL::TO`, et se met à l'écoute de leurs suppressions. C'est ce qui permet de [supprimer les liens d'un document supprimé](../lifecycle-signals-cascade.md#couche-1--purge-automatique-des-arêtes).

La propriété `$declaredKeys` garde la liste des clés que vous avez données. `doctor` s'en sert pour signaler une [clé mal écrite](declaration.md#quand-une-clé-est-mal-écrite).

## Ajouter une méthode à un modèle

**La situation.** Plusieurs endroits du code ont besoin des utilisateurs qui viennent souvent. On donne un nom à cette lecture, au lieu de répéter ses conditions.

```php
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

class Users extends Documents
{
    public function regulars( int $min = 1 ) :array
    {
        return $this->list
        ([
            Arango::CONDITIONS => [ 'doc.visits > @min' ] ,
            Arango::BINDS      => [ 'min' => $min ] ,
        ]) ;
    }
}
```

La classe se déclare comme `Documents`, avec les mêmes clés :

```php
$users = new Users( $container , [ AQL::COLLECTION => 'users' , /* … */ ] ) ;

$users->regulars()    ; // Alice et Bob
$users->regulars( 5 ) ; // Alice
```

Vous pouvez aussi remplacer une méthode, et appeler celle d'origine avec `parent::`.

- ⚠ **Une méthode remplacée n'agit que sur ses propres appels.** `upsert()` crée un document sans passer par `insert()` : ce que vous ajoutez à `insert()` n'y sera pas.
- **Pour réagir à une écriture, préférez un signal** : il ne demande pas de nouvelle classe. Voir [Connecter un écouteur](../lifecycle-signals-cascade.md#connecter-un-écouteur).

### Demander un modèle sans nommer sa classe

Une fonction qui reçoit un modèle peut demander l'interface `ArangoDocumentsModel`, que `Documents` respecte. Elle réunit `DocumentsModel` et `UpdateManyModel`, de `oihana/php-models`, et y ajoute `bounds()`, `facetCounts()` et `foundRows()`. Un essai peut alors donner un faux modèle à la place du vrai.

## Réutiliser un seul trait

Une classe à vous peut reprendre un trait, sans être un modèle.

**La situation.** Un traitement de nuit a seulement besoin du texte d'une requête de liste. Il l'enverra lui-même.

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

    public function build( array $conditions , array &$binds = [] ) :string
    {
        return $this->buildListQuery( [ Arango::CONDITIONS => $conditions ] , $binds ) ;
    }
}

$binds = [] ;
$query = new UserStatsBatch()->build( [ 'doc.active == true' ] , $binds ) ;
// $query : FOR doc IN @@collection FILTER doc.active == true RETURN doc
// $binds : [ '@collection' => 'users' ]
```

Il n'y a ici ni modèle, ni conteneur, ni connexion à ArangoDB : le trait écrit la requête et remplit `$binds`.

### Lui donner des champs, des filtres et un tri

**La situation.** La même classe doit accepter un filtre et un tri, avec les mêmes règles qu'un modèle. Elle appelle alors les méthodes `initialize…` des clés dont elle a besoin.

```php
use DI\Container ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\enums\filters\FilterParam ;
use oihana\arango\models\enums\filters\FilterType ;
use oihana\arango\models\traits\queries\ListQueryTrait ;

class UsersQuery
{
    use ListQueryTrait ;

    public function __construct( Container $container , array $init )
    {
        $this->container  = $container ;
        $this->collection = 'users' ;
        $this->initializeQueryID ( 'users' )
             ->initializeFields  ( $init )
             ->initializeFilters ( $init )
             ->initializeSortable( $init ) ;
    }
}

$users = new UsersQuery( $container ,
[
    AQL::FIELDS   => [ 'name' => Filter::DEFAULT , 'city' => Filter::DEFAULT ] ,
    AQL::FILTERS  => [ 'city' => FilterType::STRING ] ,
    AQL::SORTABLE => [ 'name' ] ,
]) ;

$binds = [] ;
$query = $users->buildListQuery
([
    Arango::FILTER => [ FilterParam::KEY => 'city' , FilterParam::VAL => 'Lyon' ] ,
    Arango::SORT   => '-name' ,
    Arango::LIMIT  => 10 ,
] , $binds ) ;
```

```aql
FOR doc IN @@collection
  FILTER doc.city == @users_144396
  SORT doc.name DESC
  LIMIT 10
  RETURN { name: doc.name , city: doc.city }
```

Le nom de la variable commence par l'identifiant donné, et finit par un nombre tiré au hasard. `$binds` contient sa valeur, « Lyon ».

### Les pièges

- **Sans `initializeQueryID()`, PHP lève une erreur** : la propriété `$queryId` n'a pas de valeur.
- **Avec `AQL::FIELDS`, la classe a besoin du conteneur**, dans `$this->container`. Sans champs déclarés, elle s'en passe.
- **Le trait n'envoie rien.** Pour lancer la requête, donnez-la à un modèle : voir [Lancer votre propre requête](reading.md#lancer-votre-propre-requête).
- ⚠ **Tous les traits ne se suffisent pas.** `BoundsQueryTrait` et `FacetCountsQueryTrait` attendent que la classe reprenne aussi `AQLQueryTrait` et `ConditionsTrait`, pour leurs filtres et leurs conditions. `ListQueryTrait`, `GetQueryTrait`, `LastQueryTrait`, `CountQueryTrait`, `ExistQueryTrait` et `UpsertQueryTrait` s'emploient seuls.
- **`CountQueryTrait` et `ExistQueryTrait` ne déclarent pas `$collection`.** Ajoutez la propriété à votre classe.

## Tous les traits, par dossier

### À la racine — ce qui sert partout

| Trait | Ce qu'il apporte |
|---|---|
| `ArangoTrait` | Crée la collection, et envoie les requêtes : `getDocuments()`, `getObject()`, `getFirstResult()`, `streamDocuments()`, `foundRows()`, `explain()`… |
| `AQLQueryTrait` | Rassemble les traits de `aql/` qui écrivent une lecture : conditions, recherche, facettes, groupes, tri, limite. |
| `DoctorTrait` | `diagnose()` et `repair()` : compare la base à la déclaration. |
| `DocumentsArrayTrait` | Les méthodes des tableaux rangés dans un document : `arrayInsert()`, `arrayRemove()`, `arrayMove()`… Voir [Champs-tableaux embarqués](../db/arrays.md). |
| `HydrationTrait` | Lit `AQL::HYDRATION` : comment une ligne devient un objet. |
| `VerticesTrait` | Garde les deux modèles d'un `Edges`, `AQL::FROM` et `AQL::TO`. |

### `documents/` — les méthodes de `Documents`

| Trait | Les méthodes |
|---|---|
| `DocumentsListTrait` | `list()`, `explainList()` |
| `DocumentsStreamTrait` | `stream()` |
| `DocumentsGetTrait` | `get()` |
| `DocumentsLastTrait` | `last()` |
| `DocumentsCountTrait` | `count()` |
| `DocumentsExistTrait` | `exist()`, `existIn()`, `existByKey()` |
| `DocumentsBoundsTrait` | `bounds()` |
| `DocumentsFacetCountsTrait` | `facetCounts()`, `facetCount()` |
| `DocumentsInsertTrait` | `insert()` |
| `DocumentsUpdateTrait` | `update()`, `updateDate()` |
| `DocumentsUpdateManyTrait` | `updateMany()` |
| `DocumentsReplaceTrait` | `replace()` |
| `DocumentsUpsertTrait` | `upsert()` |
| `DocumentsRepsertTrait` | `repsert()` |
| `DocumentsDeleteTrait` | `delete()` |
| `DocumentsTruncateTrait` | `truncate()` |
| `DocumentsMethodsTrait` | Rassemble tous les précédents, et prépare les signaux. |
| `OnUpdateRelations` | Écrit les liens d'un document après `insert()`, `update()`, `replace()`, `upsert()` et `repsert()` : voir [`Arango::RELATIONS`](declaration.md#écrire-les-liens-dun-document-en-même-temps-que-lui--arangorelations). |

### `edges/` et `joins/` — les liens

| Trait | Ce qu'il apporte |
|---|---|
| `EdgesInsertTrait` | `insertEdge()` |
| `EdgesExistTrait` | `existEdge()`, `existEdgeFrom()`, `existEdgeTo()`, `hasOutboundVertex()`, `hasInboundVertex()`, `hasAnyVertex()` |
| `EdgesCountTrait` | `countEdges()`, `countVertices()` et ses trois raccourcis, `countBrokenEdges()` |
| `EdgesDeleteTrait` | `deleteEdge()`, `deleteEdgeFrom()`, `deleteEdgeTo()`, `deleteEdges()` |
| `EdgesGetTrait` | `getVertices()` et ses six raccourcis |
| `PrepareTraversalTrait` | Prépare le point de départ et le sens d'un parcours. |
| `EdgesFromTrait`, `EdgesToTrait` | Lisent `AQL::FROM` et `AQL::TO`, et écoutent les suppressions de ces modèles. |
| `OnDeleteVertex` | Supprime les liens d'un document supprimé, et les documents de l'autre bout si `AQL::PURGE` le demande. |
| `EdgesPurgeTrait` | Lit `AQL::PURGE`. |
| `EdgesTrait` | Lit `AQL::EDGES`, la clé par laquelle un modèle `Documents` déclare ses liens. |
| `JoinsTrait` | Lit `AQL::JOINS`. |

### `queries/` — une requête entière

| Trait | La requête |
|---|---|
| `ListQueryTrait` | Une liste, ou des lignes groupées. |
| `GetQueryTrait` | Un document. |
| `LastQueryTrait` | Le dernier document. |
| `CountQueryTrait` | Le nombre de documents. |
| `ExistQueryTrait` | Le nombre de valeurs trouvées, chacune comptée une fois. |
| `BoundsQueryTrait` | La plus petite et la plus grande valeur. |
| `FacetCountsQueryTrait` | Le nombre de documents par valeur. |
| `UpsertQueryTrait` | L'écriture d'`upsert()` et de `repsert()`. |
| `FilteredScopeTrait` | Le début commun à la liste, au compte, aux facettes et aux bornes. C'est grâce à lui qu'ils portent sur les mêmes documents. |

### `aql/` — une partie de requête

| Trait | Ce qu'il écrit ou lit |
|---|---|
| `FieldsTrait` | `RETURN` : les champs d'`AQL::FIELDS`, selon le skin et les permissions. Voir [La projection des champs](../projection.md). |
| `FilterTrait` | Les conditions de `?filter=`. Voir [Filtres](../db/filter.md). |
| `FacetTrait` | Les conditions de `?facets=`. Voir [Facettes](../db/facets.md). |
| `SearchTrait` | La recherche de `?search=`, et la *View*. Voir [Recherche](../db/search/README.md). |
| `SortTrait` | `SORT` : l'ordre demandé, l'ordre par défaut, la distance. Voir [Tri](../db/sort.md). |
| `GroupTrait` | `COLLECT` : les groupes et leurs calculs. |
| `LimitTrait` | `LIMIT` : combien de documents, et à partir duquel. |
| `BoundTrait` | Lit `AQL::BOUNDS`. Voir [Bornes](../db/bounds.md). |
| `ActiveTrait` | La condition sur l'attribut `active`, si le modèle déclare `Arango::ACTIVABLE`. |
| `AqlConditionsTrait` | Les conditions ajoutées à une écriture par `Arango::CONDITIONS`. |
| `IndexHintTrait` | L'index conseillé ou imposé à une liste. Voir [Indexes](../indexes.md). |
| `PrepareDocumentTrait` | Le document à écrire : ses dates, ses valeurs vides, ses clés à retirer. |
| `BindTrait` | Range une valeur à part de la requête, et rend le nom de sa variable. |

### `aql/filters/` — un trait par type de filtre

| Trait | Ce qu'il traite |
|---|---|
| `HasFilterString`, `HasFilterNumber`, `HasFilterBoolean`, `HasFilterDate`, `HasFilterGeo`, `HasFilterArray` | Un attribut déclaré `FilterType::STRING`, `FilterType::NUMBER`, `FilterType::BOOL`, `FilterType::DATE`, `FilterType::GEO` ou `FilterType::ARRAY`. |
| `HasFilterConditions` | Plusieurs filtres réunis par « et », « ou », « non ». |
| `HasHierarchicalFilter` | Une clé à points, comme `address.city`, qui traverse un objet, un tableau ou un lien. |
| `HasFilterDocumentation` | `documentFilterPaths()` : la liste des clés que le modèle permet de filtrer. |

### `aql/facets/` — un trait par type de facette

| Trait | Ce qu'il traite |
|---|---|
| `HasFacetField` | `Facet::FIELD` |
| `HasFacetIn` | `Facet::IN` |
| `HasFacetList` | `Facet::LIST` |
| `HasFacetListField` | `Facet::LIST_FIELD` et `Facet::LIST_FIELD_SORTED` |
| `HasFacetArrayComplex` | `Facet::ARRAY_COMPLEX` |
| `HasFacetEdge`, `HasFacetEdgeAggregate`, `HasFacetEdgeComplex` | `Facet::EDGE`, `Facet::EDGE_AGGREGATE`, `Facet::EDGE_COMPLEX` |
| `HasFacetJoin`, `HasFacetJoinAggregate`, `HasFacetJoinComplex` | `Facet::JOIN`, `Facet::JOIN_AGGREGATE`, `Facet::JOIN_COMPLEX` |
| `HasFacetSimpleConditions`, `HasFacetAggregateConditions`, `HasFacetComplexConditions` | Les conditions que plusieurs des traits ci-dessus écrivent de la même façon. |

### Ceux qui viennent d'ailleurs

Un modèle reprend aussi des traits d'autres bibliothèques `oihana`, et un du dossier `cache/` :

| Trait | D'où il vient | Ce qu'il apporte |
|---|---|---|
| `HasInsertSignals`, `HasUpdateSignals`, `HasReplaceSignals`, `HasUpsertSignals`, `HasDeleteSignals`, `HasTruncateSignals` | `oihana/php-models` | Les [six paires de signaux](../lifecycle-signals-cascade.md#les-six-signaux-du-cycle-de-vie). |
| `SchemaTrait`, `AlterDocumentTrait` | `oihana/php-models` | La classe des documents, et leurs transformations. |
| `BindsTrait`, `ConditionsTrait` | `oihana/php-models` | Les valeurs et les conditions que le modèle impose. |
| `ContainerTrait`, `ConfigTrait`, `LazyTrait`, `QueryIDTrait`, `SortDefaultTrait`, `ToStringTrait` | `oihana/php-traits` | Le conteneur, la configuration, et de petits réglages. |
| `DebugTrait` | `oihana/php-logging` | Le journal. |
| `DefaultLangTrait` | `oihana/php-controllers` | La langue par défaut, pour trier un texte traduit. |
| `InvalidatesOnWriteTrait` | dossier [`cache/`](../../../src/oihana/arango/cache/) | Lit [`Arango::INVALIDATES`](../lifecycle-signals-cascade.md#invalider-les-caches-dépendants-arangoinvalidates). |

## Voir aussi

- [Modèles `Documents` et `Edges`](../models.md) — la page d'entrée, et la liste des méthodes.
- [Déclarer un modèle](declaration.md) — toutes les clés que ces traits lisent.
- [Helpers AQL](../db/helpers.md) — les fonctions qui écrivent chaque morceau d'AQL.
- [Construire une requête AQL pas à pas](../aql/aql-building-queries.md) — écrire une requête sans modèle.
