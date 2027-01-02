# Déclarer un modèle — `Documents` et `Edges`

Un modèle dit à la bibliothèque ce qu'elle a le droit de faire avec une collection : quels champs rendre, lesquels filtrer, trier ou chercher, et à quels autres documents elle mène. Vous le décrivez une fois, dans un tableau de clés `AQL::*` et `Arango::*`. Les méthodes de [lecture](reading.md) et d'[écriture](writing.md) s'y conforment ensuite.

Cette page construit un premier modèle pas à pas, puis donne la liste de toutes les clés, et dit ce qui se passe quand l'une d'elles manque ou est mal écrite.

Tous les exemples partent des mêmes données, inventées. La collection `users` contient trois utilisateurs, Alice, Bob et Zoé :

| Clé (`_key`) | `name` | `city` | `visits` |
|---|---|---|---|
| `alice` | Alice | Lyon | `12` |
| `bob` | Bob | Lyon | `3` |
| `zoe` | Zoé | Nantes | `0` |

Chaque document porte aussi deux dates, `created` et `modified`. Zoé est la dernière créée. Une autre collection, `roles`, contient deux rôles, `admin` et `editor`. Les liens de `user_has_roles` disent quel utilisateur a quel rôle : Alice a les deux, Bob est `admin`, Zoé n'en a aucun.

## Un premier modèle, pas à pas

### 1. La collection et la base

**La situation.** On veut lire la collection `users`, sans rien de plus.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Documents ;

$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::DATABASE   => 'arango' , // le nom de la base dans votre conteneur, ou l'objet ArangoDB lui-même
]) ;
```

`$container` est votre conteneur d'injection de dépendances. Le modèle y cherche ce que vous nommez par un identifiant, comme la base. Les deux clés sont nécessaires. Les autres pages de ce dossier n'écrivent pas `AQL::DATABASE`, pour garder des exemples courts.

À ce stade, `list()` rend les documents entiers, avec tous leurs attributs. Un client ne peut ni filtrer, ni trier, ni chercher : rien n'est déclaré.

⚠ **Si la collection n'existe pas, elle est créée**, vide, dès que le modèle est construit. Une faute de frappe dans `AQL::COLLECTION` ne lève donc aucune erreur : elle crée une deuxième collection, et la liste est vide. Pour que le modèle ne crée rien, déclarez `AQL::LAZY => false`.

### 2. Les champs à rendre

**La situation.** L'application affiche le nom, la ville et la date de création. Le nombre de visites ne regarde pas le client.

```php
AQL::FIELDS =>
[
    '_key'    => Filter::DEFAULT ,  // la valeur telle qu'elle est dans la base
    'name'    => Filter::DEFAULT ,
    'city'    => Filter::DEFAULT ,
    'created' => Filter::DATETIME , // une date mise en forme
] ,
```

Dès que `AQL::FIELDS` existe, seuls ses champs sont rendus : `visits` n'arrive plus jamais au client.

Chaque champ s'écrit « nom => traitement ». Une simple liste de noms, `[ 'name' , 'city' ]`, donne une requête fausse, que le serveur refuse. Les traitements possibles, les permissions et les skins sont dans [La projection des champs](../projection.md).

### 3. La classe des documents

**La situation.** Votre code veut des objets `User`, pas des objets sans type.

```php
AQL::SCHEMA => User::class ,
```

Sans cette clé, chaque document est un `stdClass`. Avec elle, c'est un objet de votre classe.

⚠ **Une propriété que la classe ne déclare pas disparaît de la réponse**, même si `AQL::FIELDS` la demande.

### 4. Les filtres

**La situation.** Un client demande les utilisateurs de Lyon.

```php
AQL::FILTERS => [ 'city' => FilterType::STRING ] ,
```

| Ce que demande le client | Sans `AQL::FILTERS` | Avec |
|---|---|---|
| `?filter={"key":"city","val":"Lyon"}` | refusé, erreur 400 | Alice et Bob |
| `?filter={"key":"visits","val":3}` | refusé, erreur 400 | refusé, erreur 400 : `visits` n'est pas déclaré |

### 5. Le tri

**La situation.** Un client choisit l'ordre de la liste. S'il ne demande rien, les derniers créés viennent en premier.

```php
AQL::SORTABLE      => [ 'name' , 'created' , '_key' ] ,
AQL::SORT_DEFAULT  => '-created' , // le signe « - » inverse l'ordre
AQL::SORT_TIEBREAK => '_key' ,     // départage les documents à égalité
```

| Ce que demande le client | Ce qui est trié |
|---|---|
| rien | par `created`, du plus récent au plus ancien, puis par `_key` |
| `?sort=name` | par `name`, puis par `_key` |
| `?sort=-visits` | `visits` n'est pas déclaré : la demande est ignorée, l'ordre par défaut s'applique |

⚠ **Le tri par défaut doit lui aussi être dans `AQL::SORTABLE`**, tout comme le départage. Sinon, il est ignoré sans erreur, et la base choisit l'ordre.

### 6. La recherche

**La situation.** Un client tape quelques lettres, et cherche dans le nom et la ville.

```php
AQL::SEARCHABLE => [ 'name' , 'city' ] ,
```

`?search=zo` trouve Zoé. ⚠ Sans cette clé, `?search=` est ignoré : le client reçoit **tous** les documents, pas une liste vide.

### 7. Les comptes et les bornes

**La situation.** L'écran propose un choix par ville, avec le nombre d'utilisateurs de chacune, et un sélecteur de dates.

```php
AQL::FACETS => [ 'city' => [ Facet::TYPE => Facet::FIELD ] ] ,
AQL::BOUNDS => [ 'created' ] ,
```

`facetCounts()` compte alors deux utilisateurs à Lyon et un à Nantes. `bounds()` donne la première et la dernière date de création.

### Le modèle complet

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterType ;

$users = new Documents( $container ,
[
    AQL::COLLECTION    => 'users' ,
    AQL::DATABASE      => 'arango' ,
    AQL::SCHEMA        => User::class ,
    AQL::FIELDS        =>
    [
        '_key'    => Filter::DEFAULT ,
        'name'    => Filter::DEFAULT ,
        'city'    => Filter::DEFAULT ,
        'created' => Filter::DATETIME ,
    ] ,
    AQL::FILTERS       => [ 'city' => FilterType::STRING ] ,
    AQL::SORTABLE      => [ 'name' , 'created' , '_key' ] ,
    AQL::SORT_DEFAULT  => '-created' ,
    AQL::SORT_TIEBREAK => '_key' ,
    AQL::SEARCHABLE    => [ 'name' , 'city' ] ,
    AQL::FACETS        => [ 'city' => [ Facet::TYPE => Facet::FIELD ] ] ,
    AQL::BOUNDS        => [ 'created' ] ,
]) ;
```

## Ranger le modèle dans le conteneur

**La situation.** Un contrôleur, une commande et un autre modèle ont besoin des utilisateurs. On déclare le modèle une fois, sous un identifiant, et chacun le demande par ce nom.

```php
// definitions/models/users.php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Documents ;
use Psr\Container\ContainerInterface ;

return
[
    'users' => fn( ContainerInterface $container ) => new Documents( $container ,
    [
        AQL::COLLECTION => 'users' ,
        AQL::DATABASE   => 'arango' ,
        // …
    ]) ,
] ;
```

```php
$users = $container->get( 'users' ) ;
$list  = $users->list( [ Arango::LIMIT => 50 ] ) ;
```

Le modèle n'est construit qu'à la première demande. Gardez un fichier par modèle. Un modèle en désigne un autre par son identifiant, dans `AQL::EDGES`, `AQL::JOINS`, `AQL::FROM` ou `AQL::TO`.

## Toutes les clés, par usage

Seules `AQL::COLLECTION` et `AQL::DATABASE` sont nécessaires. Toutes les clés `AQL::*` existent aussi sous le nom `Arango::*` : `AQL::FIELDS` et `Arango::FIELDS` sont la même clé. L'inverse n'est pas vrai, et les clés écrites `Arango::*` ci-dessous n'existent que sous ce nom.

### La collection

| Clé | Ce qu'elle attend | À quoi elle sert |
|---|---|---|
| `AQL::COLLECTION` | un nom | La collection à lire et à écrire. |
| `AQL::DATABASE` | un identifiant du conteneur, ou un objet [`ArangoDB`](../db/quickstart.md) | La base de la collection. |
| `AQL::LAZY` | `true` ou `false` | `true`, par défaut : crée la collection, ses index et sa View quand ils n'existent pas. Une entrée `lazy` dans le conteneur passe avant, pour tous les modèles. |
| `AQL::INDEXES` | une liste d'index | Les index à créer **avec** la collection : voir [Indexes](../indexes.md#pattern-recommandé--déclaration-lazy-via-aqlindexes). |
| `AQL::OPTIONS` | un tableau | Les options de création de la collection, comme `waitForSync` ou `numberOfShards`. |
| `AQL::TYPE` | `2` ou `3` | Le type de la collection à créer : documents ou liens. Chaque classe donne déjà le bon : `Documents` crée une collection de documents, `Edges` une collection de liens. |

⚠ `AQL::INDEXES` et `AQL::OPTIONS` ne servent qu'à la création. Un index ajouté plus tard à une collection qui existe n'est pas créé : la commande [`doctor`](../commands/arangodb.md#doctor--bilan-de-santé-de-la-structure) le signale, et `doctor --apply` le crée.

### Ce que rendent les lectures

| Clé | Ce qu'elle attend | À quoi elle sert |
|---|---|---|
| `AQL::FIELDS` | nom => traitement | Les champs rendus : voir [La projection des champs](../projection.md). |
| `AQL::SKIN_FIELDS` | skin => champs | D'autres champs pour certains skins : voir [Projection alternative selon le skin](../projection.md#projection-alternative-selon-le-skin--aqlskin_fields). |
| `AQL::RAW_SKINS` | une liste de skins | Les skins servis sans classe ni transformation, pour les très longues listes : voir [Un skin servi brut](../projection.md#un-skin-servi-brut--aqlraw_skins). |
| `AQL::EDGES` | nom => définition | Les documents reliés par des liens, à montrer dans la réponse : voir [Projection des edges et joins](../edges-joins-projection.md). |
| `AQL::JOINS` | nom => définition | Les documents désignés par un attribut qui contient leur clé : même page. |
| `AQL::SCHEMA` | une classe, une fonction ou un `SchemaResolver` | La classe de chaque document : voir [Une classe par type de document](#une-classe-par-type-de-document--schemaresolver). |
| `AQL::HYDRATION` | `Hydration::CONSTRUCTOR` ou `Hydration::REFLECTION` | La façon de construire l'objet : voir [Des objets jusque dans les sous-documents](#des-objets-jusque-dans-les-sous-documents--aqlhydration). |
| `AQL::ALTERS` | nom => transformation | Les valeurs à transformer en PHP après la lecture ou l'écriture : voir [Transformer une valeur en PHP](#transformer-une-valeur-en-php--aqlalters). |

### Ce qu'une requête peut demander

| Clé | Ce qu'elle attend | À quoi elle sert |
|---|---|---|
| `AQL::FILTERS` | nom => type | Les champs que `?filter=` accepte : voir [Filtres](../db/filter.md#déclaration-côté-di-aqlfilters). |
| `AQL::FACETS` | nom => définition | Les facettes de `?facets=` et de `?facetCounts=` : voir [Facettes](../db/facets.md#déclaration-côté-modèle). |
| `AQL::SORTABLE` | une liste, ou nom => attribut | Les champs que `?sort=` accepte : voir [Tri](../db/sort.md#déclarer-les-champs-triables--aqlsortable). |
| `AQL::SORT_DEFAULT` | un tri, comme `-created` | L'ordre quand la requête n'en demande pas. |
| `AQL::SORT_TIEBREAK` | un tri, comme `_key` | L'ordre ajouté à la fin de tous les autres, pour départager les égalités : voir [L'ordre total](../db/sort.md#lordre-total--aqlsort_tiebreak). |
| `Arango::DEFAULT_LANG` | un code de langue, comme `fr` | La langue de repli d'un tri sur un champ traduit : voir [La langue de repli](../db/sort.md#la-langue-de-repli-et-qui-la-déclare). Un code qui n'existe pas lève une erreur dès la construction. |
| `AQL::SEARCHABLE` | une liste de champs | Les champs où cherche `?search=` : voir [Recherche](../db/search/README.md#déclaration-côté-modèle). |
| `Search::OPERATOR` | `Logic::AND` ou `Logic::OR` | Exiger tous les mots cherchés : voir [Exiger tous les mots](../db/search/README.md#exiger-tous-les-mots-dun-terme-searchoperator). |
| `Search::SEPARATORS` | une chaîne ou une liste | Les signes qui séparent deux mots, en plus de l'espace : même section. |
| `Search::ACROSS`, `Search::ACCENT` | `true` ou `false` | Chercher chaque mot dans n'importe quel champ, et ne pas tenir compte des accents : voir [Chercher sans les accents](../db/search/README.md#chercher-un-mot-dans-chaque-champ-sans-les-accents-searchacross-searchaccent). |
| `AQL::VIEW` | un tableau | Une View ArangoSearch, pour classer les résultats par pertinence : voir [Recherche View](../db/search/overview.md#déclaration-du-modèle). |
| `AQL::BOUNDS` | une liste, ou nom => définition | Les champs dont `bounds()` donne la plus petite et la plus grande valeur : voir [Bornes](../db/bounds.md#déclaration-côté-modèle). |
| `AQL::GROUPABLE` | une liste, ou nom => attribut | Les champs de `?groupBy=` : voir [Regroupement](../db/grouping.md#restreindre-les-champs-groupables). |
| `AQL::AGGREGATABLE` | une liste, ou nom => attribut | Les champs qu'un groupe peut additionner ou comparer : voir [Les champs agrégeables](../db/grouping.md#restreindre-les-champs-agrégeables). |
| `AQL::AGGREGATABLE_POLICY` | une valeur d'`AggregatablePolicy` | Ce qui arrive à un champ non déclaré : accepté, écarté (par défaut) ou refusé. Même section. |
| `Arango::ACTIVABLE` | `true` ou `false` | Autorise l'option `Arango::ACTIVE`, qui ne garde que les documents actifs, ou que les inactifs : voir [Les documents actifs](reading.md#les-documents-actifs--arangoactive). |

### Ce que le serveur impose

| Clé | Ce qu'elle attend | À quoi elle sert |
|---|---|---|
| `AQL::CONDITIONS` | une liste de conditions AQL | Des conditions ajoutées à toutes les **lectures** du modèle : voir [Filtrage interne](../db/filter-internal.md#aqlconditions--aqlbinds--conditions-serveur-uniquement). |
| `AQL::BINDS` | nom => valeur | Les valeurs de ces conditions. Une valeur donnée à l'appel la remplace. |
| `AQL::INDEX_HINT` | un nom d'index, ou une liste | L'index conseillé à la base pour la liste, le compte, les facettes et les bornes : voir [Imposer un index](../indexes.md#imposer-un-index-aux-listes-dun-modèle--aqlindex_hint). |
| `AQL::FORCE_INDEX_HINT` | `true` ou `false` | Rend cet index obligatoire, pour la liste seulement. |

⚠ **Les écritures ne lisent pas `AQL::CONDITIONS`.** Un modèle limité aux utilisateurs de Nantes modifie et supprime aussi ceux de Lyon. Pour une écriture, donnez la condition à l'appel : voir [Écrire des documents](writing.md).

### Les écritures et les caches

| Clé | Ce qu'elle attend | À quoi elle sert |
|---|---|---|
| `AQL::ARRAYS` | nom => mode | Les listes rangées dans un document, et leur façon d'accepter un nouvel élément : voir [Champs-tableaux embarqués](../db/arrays.md#déclaration-aqlarrays). |
| `Arango::INVALIDATES` | une liste d'identifiants du conteneur | Les caches à vider après une écriture : voir [Invalider les caches](../lifecycle-signals-cascade.md#invalider-les-caches-dépendants-arangoinvalidates). |

### Le journal

| Clé | Ce qu'elle attend | À quoi elle sert |
|---|---|---|
| `'logger'` | un identifiant du conteneur | Le journal du modèle. Par défaut, le service `Psr\Log\LoggerInterface` du conteneur. |
| `Arango::DEBUG` | `true` ou `false` | Écrit dans le journal la requête de chaque lecture, avec ses variables. |

### Les clés qui vont dans une autre

Deux clés se déclarent **à l'intérieur** d'une définition. À la racine du modèle, elles ne font rien :

| Clé | Où l'écrire | À quoi elle sert |
|---|---|---|
| `AQL::REQUIRES` | dans une définition de `AQL::EDGES` ou `AQL::JOINS` | La permission qu'il faut pour voir ces documents : voir [Restreindre à une permission](../projection.md#restreindre-la-projection-dun-edge-ou-dun-join-à-une-permission--aqlrequires). Pour un champ, c'est `Field::REQUIRES`, dans `AQL::FIELDS`. |
| `AQL::RESOLVE` | dans `AQL::EDGES` | Les modèles de liens à charger avant une suppression, sans les montrer dans la réponse : voir [Charger le modèle des liens avant de supprimer](../lifecycle-signals-cascade.md#charger-le-modèle-des-liens-avant-de-supprimer). |

## Une classe par type de document — `SchemaResolver`

**La situation.** La collection `works` contient des livres et des films. Chaque document dit ce qu'il est, dans son attribut `additionalType`.

Un `SchemaResolver` (`oihana/php-schema`) lit cet attribut et donne la classe :

```php
AQL::SCHEMA => new SchemaResolver
(
    key     : 'additionalType' ,
    map     : [ Book::getSchemaType() => Book::class , Movie::getSchemaType() => Movie::class ] ,
    default : CreativeWork::class // pour un document d'un autre type
) ,
```

⚠ **La classe est choisie sur le document lu.** Une lecture qui ne demande pas `additionalType` reçoit la classe par défaut. Celle-ci doit donc déclarer toutes les propriétés que ces lectures attendent.

## Des objets jusque dans les sous-documents — `AQL::HYDRATION`

**La situation.** Alice a des réglages, rangés dans un sous-document : `settings : { language : "fr" , theme : "dark" }`. On veut un objet `Settings`, pas un tableau.

```php
use oihana\reflect\attributes\HydrateWith ;
use org\schema\Thing ;

class User extends Thing
{
    public ?string $city = null ;

    #[HydrateWith( Settings::class )]
    public mixed $settings = null ;
}
```

La réponse dépend de la classe, puis de la clé :

| La classe du modèle | `AQL::HYDRATION` | `$alice->settings` |
|---|---|---|
| étend `Thing` (`oihana/php-schema`) | `Hydration::CONSTRUCTOR`, par défaut | un tableau : la classe reçoit le document dans son constructeur, et range chaque valeur telle quelle |
| étend `Thing` | `Hydration::REFLECTION` | un objet `Settings` : les attributs `#[HydrateWith]` et `#[HydrateAs]` sont suivis, à tous les niveaux |
| n'étend pas `Thing` | n'importe laquelle | un objet `Settings` : la clé ne change rien |

⚠ Avec `Hydration::REFLECTION`, un sous-document perd les attributs que sa classe ne déclare pas. Si `Settings` n'a pas de propriété `theme`, le thème d'Alice disparaît de la réponse. Toute autre valeur de la clé, même mal écrite, vaut `Hydration::CONSTRUCTOR`.

## Transformer une valeur en PHP — `AQL::ALTERS`

**La situation.** On veut rendre le nom en majuscules, et un libellé qui réunit le nom et la ville.

```php
use oihana\models\enums\Alter ;

AQL::FIELDS =>
[
    'name'  => Filter::DEFAULT ,
    'city'  => Filter::DEFAULT ,
    'label' => Filter::DEFAULT , // aucun document ne le contient : la requête rend null
] ,
AQL::ALTERS =>
[
    'label' => [ Alter::MAP , fn( $user ) => $user->name . ' (' . $user->city . ')' ] ,
    'name'  => [ Alter::CALL , 'strtoupper' ] ,
] ,
```

Pour Alice, la réponse est `{ name : "ALICE" , city : "Lyon" , label : "Alice (Lyon)" }`. Les transformations se suivent dans l'ordre où vous les écrivez : le libellé est fait avant que le nom passe en majuscules.

⚠ **Une transformation ne crée pas un champ.** Elle ne s'applique qu'à un champ présent dans le document lu. C'est pourquoi `label` est aussi dans `AQL::FIELDS`.

Les documents que rendent les écritures sont transformés aussi, mais pas ce qui est écrit dans la base. La liste des transformations est dans la documentation d'`oihana/php-models`, [Alters](https://github.com/BcommeBois/oihana-php-models/blob/main/wiki/fr/alters.md). Pour transformer la valeur dans la requête elle-même, voir [`Field::ALTERS`](../projection.md#transformer-la-valeur-projetée--fieldalters).

## Les clés d'un modèle `Edges`

Un modèle `Edges` range les liens entre deux collections. Il accepte toutes les clés ci-dessus, et trois de plus :

| Clé | Ce qu'elle attend | À quoi elle sert |
|---|---|---|
| `AQL::FROM` | un identifiant du conteneur, ou un modèle | Le modèle des documents de départ. |
| `AQL::TO` | un identifiant du conteneur, ou un modèle | Le modèle des documents d'arrivée. |
| `AQL::PURGE` | `Purge::OUTBOUND`, `Purge::INBOUND` ou `Purge::BOTH` | Supprime aussi les documents de l'autre bout : voir [Purge dirigée](../lifecycle-signals-cascade.md#couche-2--purge-dirigée-des-documents-liés-purge). |

**La situation.** On déclare les liens entre les utilisateurs et leurs rôles.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Edges ;

$userHasRoles = new Edges( $container ,
[
    AQL::COLLECTION => 'user_has_roles' ,
    AQL::DATABASE   => 'arango' ,
    AQL::FROM       => 'users' , // l'identifiant du modèle dans le conteneur, pas le nom de la collection
    AQL::TO         => 'roles' ,
]) ;
```

`AQL::FROM` et `AQL::TO` servent à trois choses :

- écrire `insertEdge( 'zoe' , 'editor' )` avec de simples clés, au lieu de `users/zoe` et `roles/editor` ;
- lire les documents reliés avec le schéma et les transformations de leur modèle ;
- supprimer les liens d'un document quand il est supprimé.

⚠ **Un identifiant que le conteneur ne connaît pas ne lève aucune erreur.** Le modèle fait comme si la clé n'existait pas : `insertEdge( 'zoe' , 'editor' )` est refusé, et les liens d'un utilisateur supprimé restent. De même, une valeur d'`AQL::PURGE` mal écrite ne supprime rien. La commande [`doctor`](../commands/arangodb.md#les-notes) signale ces deux fautes : lancez-la après chaque changement.

Chaque méthode est expliquée dans [Les liens entre documents](edges.md).

## Écrire les liens d'un document en même temps que lui — `Arango::RELATIONS`

**La situation.** On crée Paul, et on lui donne le rôle `editor`, dans le même appel.

Le modèle `users` nomme d'abord ses liens, dans `AQL::EDGES` :

```php
AQL::EDGES => [ 'roles' => [ AQL::MODEL => 'user_has_roles' ] ] ,
```

L'appel donne ensuite l'autre bout du lien, sous le même nom :

```php
use oihana\arango\controllers\enums\AQLType ;
use oihana\arango\enums\Arango ;

$paul = $users->insert
([
    Arango::DOC       => [ '_key' => 'paul' , 'name' => 'Paul' ] ,
    Arango::RELATIONS =>
    [
        'roles' => [ Arango::TYPE => AQLType::EDGE , Arango::VALUE => 'editor' ] ,
    ] ,
]) ;
```

Le document est écrit, puis le lien `users/paul` → `roles/editor`. Les contrôleurs se servent de cette option pour les champs de type [`AQLType::EDGE`](../controllers/payloads.md#type-edge--relations-en-sortie-séparée).

### Ce que devient le lien

Par défaut, un document n'a qu'**un** lien sous ce nom : le nouveau remplace tous les anciens. Alice a les rôles `admin` et `editor`, Bob a le rôle `admin` :

| `update()` avec… | Les rôles après l'appel |
|---|---|
| Alice, `Arango::VALUE => 'editor'` | `editor` seulement : `admin` est retiré |
| Alice, `Arango::VALUE => null` ou `''` | aucun |
| Alice, sans `Arango::VALUE` | aucun |
| Alice, sans `Arango::RELATIONS` | `admin` et `editor` : rien ne change |
| Bob, `Arango::VALUE => 'editor'` et `Arango::UNIQUE => false` | `admin` et `editor` : le lien est ajouté |

Un lien qui existe déjà est gardé tel quel, avec ses attributs et ses dates : les écouteurs du modèle des liens ne sont pas prévenus. Dans la première ligne, le lien d'Alice vers `editor` n'est ni supprimé ni recréé.

### Quand un lien ne peut pas être remplacé

**La situation.** Zoé a le rôle `editor`. On veut lui donner le rôle `admin` à la place, mais un écouteur refuse ce rôle :

```php
use oihana\arango\enums\Arango ;

$userHasRoles->beforeInsert->connect( fn() => throw new DomainException( 'Ce rôle est refusé.' ) ) ;

$users->update
([
    Arango::VALUE     => 'zoe' ,
    Arango::DOC       => [ 'city' => 'Lyon' ] ,
    Arango::RELATIONS => [ 'roles' => [ Arango::VALUE => 'admin' ] ] ,
]) ; // DomainException : Ce rôle est refusé.
```

**Zoé garde son rôle `editor`.** Le nouveau lien est créé d'abord, et l'ancien n'est supprimé qu'ensuite. L'erreur remonte toujours jusqu'à vous :

| Ce qui échoue | Le rôle de Zoé après l'appel |
|---|---|
| la création du lien vers `admin` est refusée | `editor` |
| la suppression du lien vers `editor` est refusée | `editor` : le lien vers `admin` est retiré |
| un écouteur d'`afterInsert`, une fois le lien vers `admin` créé | `admin` |
| un écouteur d'`afterDelete`, une fois le lien vers `editor` supprimé | `admin` |

Sa ville, elle, est changée dans tous les cas : le document est écrit avant ses liens.

**Si un index unique n'autorise qu'un seul lien par document**, la base refuse le nouveau lien tant que l'ancien est là. L'ancien est alors supprimé d'abord, puis le nouveau est créé. S'il échoue encore, l'ancien est remis, avec sa clé, ses attributs et ses dates. Trois choses changent dans ce cas :

- les écouteurs de `beforeInsert` sont prévenus deux fois du nouveau lien, une fois par essai ;
- un ancien lien remis est une création : les écouteurs d'`afterDelete`, puis ceux d'`afterInsert`, sont prévenus ;
- si un écouteur d'`afterDelete` échoue, Zoé garde `editor`.

### Les options d'une relation

| Option | Ce qu'elle fait |
|---|---|
| `Arango::TYPE` | `AQLType::EDGE`, que l'on peut omettre. Un autre type est permis, mais le modèle n'en fait rien : voir [Une relation d'un autre type](#une-relation-dun-autre-type). |
| `Arango::VALUE` | La clé de l'autre document, ou son `_id` complet. |
| `Arango::UNIQUE` | `true` par défaut : remplace les liens existants. `false` : en ajoute un. |
| `Arango::DIRECTION` | `Traversal::OUTBOUND` par défaut : le lien part du document écrit. `Traversal::INBOUND` : il y arrive. |
| `Arango::EDGES` ou `Arango::MODEL` | Le modèle des liens, quand `AQL::EDGES` ne le donne pas. |
| `Arango::KEY` | L'attribut du document qui sert de bout au lien, `_key` par défaut. |

### Une relation d'un autre type

**La situation.** On modifie Alice, avec un rôle et une photo. Le rôle est un lien : le modèle l'écrit. La photo est rangée par votre application, à sa façon. On donne les deux dans le même appel :

```php
use oihana\arango\controllers\enums\AQLType ;
use oihana\arango\enums\Arango ;
use oihana\models\notices\AfterUpdate ;

// Votre code s'occupe de la photo, une fois Alice écrite.
$users->afterUpdate->connect( function( AfterUpdate $notice ) use ( $album )
{
    $photo = $notice->context[ Arango::RELATIONS ][ 'photo' ] ?? null ;

    if( $photo !== null )
    {
        $album->attach( $notice->data->_key , $photo[ Arango::VALUE ] ) ;
    }
}) ;

$users->update
([
    Arango::VALUE     => 'alice' ,
    Arango::DOC       => [ 'name' => 'Alice' ] ,
    Arango::RELATIONS =>
    [
        'roles' => [ Arango::TYPE => AQLType::EDGE , Arango::VALUE => 'editor' ] ,
        'photo' => [ Arango::TYPE => 'picture'     , Arango::VALUE => '42'     ] ,
    ] ,
]) ;
```

| La relation | Ce que fait le modèle | Qui s'en occupe |
|---|---|---|
| `roles`, de type `AQLType::EDGE` | Il écrit le lien `users/alice` → `roles/editor`. | Le modèle |
| `photo`, de type `'picture'` | **Rien** : ni lien, ni attribut dans le document, ni erreur. | Votre code |

Dans un contrôleur, `afterModelCall()` convient aussi : il reçoit les mêmes options dans `$init`.

- **C'est voulu, et sans danger pour vos données.** Une bibliothèque peut ainsi transporter ses propres relations avec l'écriture, sans que le modèle les connaisse.
- ⚠ **Si personne ne s'en occupe, la relation est perdue en silence.** C'est aussi ce qui arrive à un type mal écrit, comme `'egde'`. Employez la constante `AQLType::EDGE`, ou ne donnez pas de type.
- **La règle vaut pour toutes les méthodes**, `updateMany()` comprise : elle ne refuse que les liens. Mais elle ne prévient aucun écouteur.

### Les pièges

- **`updateMany()` refuse les liens d'`Arango::RELATIONS`.** Elle lève une `InvalidArgumentException` avant d'écrire quoi que ce soit. `insert()`, `update()`, `replace()`, `upsert()` et `repsert()` écrivent les liens.
- **Le document est écrit avant ses liens.** Si un lien échoue, l'appel lève une erreur, mais le document reste écrit. Ses anciens liens, eux, [ne sont pas perdus](#quand-un-lien-ne-peut-pas-être-remplacé).
- **Ce n'est pas une transaction.** Si le serveur s'arrête entre deux requêtes, le document peut garder l'ancien lien et le nouveau. Avec un index unique qui n'autorise qu'un lien, il peut n'en garder aucun.
- **Un écouteur de `beforeDelete` qui refuse toute suppression laisse les deux liens.** Le nouveau est créé, l'ancien ne peut pas partir, et le nouveau ne peut plus être retiré.
- **Un seul lien par nom et par appel.** Une liste, comme `Arango::VALUE => [ 'admin' , 'editor' ]`, lève une erreur, et les liens existants restent. Pour plusieurs liens, appelez [`insertEdge()`](edges.md#insertedge--créer-un-lien) pour chacun.
- **Ajouter un lien qui existe déjà lève une erreur 409**, avec `Arango::UNIQUE => false`.
- **Depuis l'autre côté, le remplacement touche d'autres documents.** Modifier le rôle `editor` avec `Traversal::INBOUND` et `Arango::VALUE => 'zoe'` retire ce rôle à Alice : `editor` n'a plus qu'un seul utilisateur.
- **L'autre document n'est pas vérifié.** Un lien vers un rôle qui n'existe pas est accepté.

## Quand une clé manque

Ce qui n'est pas déclaré est fermé, mais le refus ne se voit pas toujours :

| Ce qui manque | Ce qui se passe |
|---|---|
| `AQL::DATABASE`, ou un identifiant inconnu | La construction réussit. La première requête échoue, et le message nomme la cause : [voir ci-dessous](#sans-base-la-première-requête-échoue). |
| `AQL::COLLECTION` | La construction réussit. La première requête est refusée par le serveur, erreur 400. |
| `AQL::FIELDS` | Le document entier est rendu, **avec tous ses attributs**. |
| `AQL::SCHEMA` | Chaque document est un `stdClass`. |
| `AQL::FILTERS`, `AQL::FACETS`, `AQL::GROUPABLE` | La demande du client est refusée, erreur 400. |
| `AQL::SORTABLE` | La demande est ignorée : la liste ordinaire est rendue. |
| `AQL::SEARCHABLE` | La recherche est ignorée : **tous** les documents sont rendus. |
| `AQL::BOUNDS` | `bounds()` rend un tableau vide, sans interroger la base. |
| `AQL::AGGREGATABLE` | Le groupe est rendu sans la somme demandée. |
| la relation d'un champ `Filter::EDGES` ou `Filter::JOIN` | La lecture échoue : le serveur répond que la collection n'existe pas, erreur 404. |

⚠ **Sans `AQL::FIELDS`, rien n'est caché.** Un attribut ajouté plus tard à la base arrive aussitôt chez le client. Déclarez toujours vos champs quand le modèle est servi à l'extérieur.

### Sans base, la première requête échoue

**La situation.** Une lettre manque dans le nom de la base.

```php
$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::DATABASE   => 'arngo' , // au lieu de 'arango'
]) ;

$users->list() ;
// Error : The model of the collection "users" has no database : "arngo" is not in the container.
```

La fin du message dit ce qui manque :

| Ce qui est écrit | La fin du message |
|---|---|
| rien, ou un texte vide | `AQL::DATABASE is not declared.` |
| un nom que le conteneur ne connaît pas | `"arngo" is not in the container.` |
| le nom d'un autre service | `"logger" is not an ArangoDB object in the container.` |
| un autre objet | `AQL::DATABASE is neither an identifier nor an ArangoDB object.` |

- **L'erreur est une `Error` de PHP, pas une `Exception`.** La déclaration est en cause, pas la demande du client : les contrôleurs ne l'attrapent pas et ne montrent pas ce message.
- **Avec `AQL::INDEXES`, l'erreur arrive dès la construction.** Le modèle cherche alors à créer la collection et ses index. Avec `AQL::LAZY => false`, il ne crée rien, et l'erreur attend la première requête.
- **Quelques méthodes répondent sans erreur.** `collectionExists()`, `collectionCreate()` et `truncate()` rendent `false`, et `diagnose()` signale `no database available`.

## Quand une clé est mal écrite

**La situation.** On écrit `'filterss'` au lieu de `AQL::FILTERS`, ou `'requirs'` au lieu de `Field::REQUIRES`. Une clé que rien ne lit ne lève aucune erreur. ⚠ Sur une permission, le champ est alors servi à tout le monde.

Deux habitudes l'évitent. Employez les constantes, et non les chaînes : PHP refuse une constante qui n'existe pas. Puis lancez la commande [`doctor`](../commands/arangodb.md#doctor--bilan-de-santé-de-la-structure), qui lit vos déclarations :

```
note the model has the key "filterss", which nothing reads
note fields.city has the key "requirs", which nothing reads
note filters.city has the type "strin", which does not exist
```

Ses [notes](../commands/arangodb.md#les-notes) signalent aussi un traitement qui n'existe pas, un champ que la classe ne déclare pas, et une relation dont le modèle est introuvable.

### Une vraie clé, au mauvais endroit

**La situation.** On oublie le `S` d'`AQL::FILTERS`. La constante `AQL::FILTER` existe : PHP ne dit rien. Mais c'est l'option d'un appel, et un modèle ne la lit pas.

```php
$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::DATABASE   => 'arango' ,
    AQL::FILTER     => [ 'name' => FilterType::STRING ] , // il fallait AQL::FILTERS
]) ;
```

Aucun filtre n'est donc déclaré, et la demande d'un client est refusée, erreur 400. `doctor` nomme la clé :

```
note the model has the key "filter", which it does not read
```

| Ce qu'on écrit sur le modèle | Ce qu'il fallait |
|---|---|
| `AQL::FILTER` | `AQL::FILTERS` pour les filtres permis, `AQL::CONDITIONS` pour une condition toujours appliquée |
| `AQL::SORT` | `AQL::SORT_DEFAULT` pour le tri par défaut, `AQL::SORTABLE` pour les tris permis |
| `AQL::REQUIRES` | `Field::REQUIRES` sur chaque champ à protéger, `AQL::REQUIRES` dans la définition d'une relation |

- ⚠ **`AQL::REQUIRES` posé sur le modèle ne protège rien.** Tous les champs sont servis à tout le monde.
- **Seules les options du modèle sont contrôlées ainsi.** Une vraie clé mal placée dans un champ, une relation ou une facette n'est pas signalée, sauf [`Field::ALTERS` à côté d'un traitement](../commands/arangodb.md#les-notes).
- **Une classe à vous n'est pas contrôlée.** Une classe qui étend `Documents` ou `Edges` peut lire ses propres options.

### La bonne clé, avec une valeur de la mauvaise forme

| Ce qu'on écrit | Ce qui se passe |
|---|---|
| `AQL::FIELDS => [ 'name' ]` | Requête fausse, refusée par le serveur : il faut « nom => traitement ». |
| `AQL::FILTERS => [ 'city' ]` | `city` n'est pas reconnu, le filtre est refusé, erreur 400 : il faut « nom => type ». |
| `AQL::FACETS => [ 'city' ]` | La facette n'est pas reconnue, erreur 400 : il faut « nom => définition ». |
| `AQL::FILTERS => 'city'`, une chaîne au lieu d'un tableau | Erreur PHP dès la construction. De même pour `AQL::SORTABLE` et `AQL::CONDITIONS`. |
| `AQL::SCHEMA` avec une classe qui n'existe pas | Chaque document est un `stdClass`. `doctor` le signale, et échoue. |

`AQL::SORTABLE`, `AQL::GROUPABLE`, `AQL::SEARCHABLE`, `AQL::BOUNDS` et `AQL::AGGREGATABLE` acceptent, elles, une simple liste de noms.

## Voir aussi

- [Modèles `Documents` et `Edges`](../models.md) — la page d'entrée, et la liste des méthodes.
- [Comment un modèle est construit](traits.md) — les traits qui lisent ces clés, et comment ajouter une méthode.
- [Lire des documents](reading.md) — ce que chaque lecture fait de ces déclarations.
- [Écrire des documents](writing.md) — créer, modifier et supprimer des documents.
- [Les liens entre documents](edges.md) — chaque méthode d'un modèle `Edges`.
- [La projection des champs](../projection.md) — les traitements, les skins et les permissions d'un champ.
- [Projection des edges et joins](../edges-joins-projection.md) — montrer les documents reliés dans une réponse.
- [Contrôleurs Slim](../controllers/README.md) — servir un modèle par HTTP.
