# Regroupement HTTP `?groupBy=` / `?group=`

Le regroupement transforme une requête `list` en **agrégation** : au lieu de renvoyer les documents, ArangoDB les **regroupe** par une ou plusieurs clés et renvoie une ligne par groupe (compte, somme, moyenne…). C'est l'équivalent du `GROUP BY` SQL, bâti sur la clause AQL [`COLLECT`](../aql/aql-operations.md#aqlcollect).

C'est le levier idéal pour les **tableaux de bord** et les **compteurs** : « combien d'articles par catégorie », « chiffre d'affaires par année », « note moyenne par auteur ».

## Regroupement vs facettes vs filtres

| Levier | Effet | Renvoie |
|---|---|---|
| `?filter=` / `?search=` | restreint l'ensemble | les **documents** |
| `?facets=` | restreint via relations/agrégats | les **documents** |
| `?groupBy=` / `?group=` | **regroupe et agrège** | une **ligne par groupe** |

> ⚠️ Sous `COLLECT`, la variable `doc` disparaît : la projection (`fields`, `skin`) et le tri document (`?sort=`) ne s'appliquent plus. Le tri des groupes se fait via `Group::SORT` (voir plus bas).

## Syntaxe URL

Deux paramètres, combinables :

### `?groupBy=` — le raccourci

CSV de champs ; **implique un comptage par groupe** (le cas « facettes » courant) :

```
GET /sales?groupBy=category
// COLLECT category = doc.category WITH COUNT INTO count
// → [ {"category":"A","count":3}, {"category":"B","count":2} ]
```

### `?group=` — la spec JSON complète

Objet JSON (URL-encodé) avec des clés courtes :

| Clé | Rôle | Exemple |
|---|---|---|
| `by` | champ(s) de regroupement | `"category"` · `"category,status"` · `"year"` |
| `agg` | agrégats | `{"total":"sum:amount","moy":"avg:amount"}` |
| `count` | comptage par groupe | `true` ou `"n"` (nom de variable) |
| `sort` | tri sur les variables de groupe/agrégat | `"-count"` · `"category,-total"` |
| `alt` | transformations de clé | `{"year":"dateYear"}` |

> ⚠ Un paramètre de transformation venu de l'URL est **lié**, pas écrit dans la requête — et ne peut donc plus désigner un autre champ. Voir [Un paramètre venu d'une requête est une valeur](filter.md#-un-paramètre-venu-dune-requête-est-une-valeur).

> ⚠ Un `alt` nommant une fonction que le catalogue ne porte pas est **refusé** (`400`), et non appliqué en silence sur la clé brute. Voir [Un nom que le catalogue ne porte pas est refusé](filter.md#un-nom-que-le-catalogue-ne-porte-pas-est-refusé).

> ⚠ Le nom d'un agrégat et celui du compteur sont écrits dans la requête : ce sont des **identifiants**. Une lettre ou un tiret bas, puis des lettres sans accent, des chiffres ou des tirets bas : `total_ht`, pas `total-ht`. Tout autre nom est **refusé** (`400`), même quand l'agrégat aurait été écarté.


```
GET /sales?group={"by":"year","alt":{"year":"dateYear"},"agg":{"total":"sum:amount"},"sort":"-total"}
// COLLECT year = DATE_YEAR(doc.created) AGGREGATE total = SUM(doc.amount) SORT total DESC RETURN {year, total}
```

Les fonctions d'agrégat disponibles (`agg`) sont `sum`, `avg`, `min`, `max` (catalogue `FacetAggregator`, partagé avec les facettes). La forme `"func:field"` est équivalente à `["func","field"]`.

Les **champs** qu'un client peut agréger se déclarent dans [`Arango::AGGREGATABLE`](#restreindre-les-champs-agrégeables). ⚠ **Sans cette liste, aucun champ n'est agrégeable** : les exemples de cette page supposent que le modèle déclare `amount` et `speed.value`, comme il déclare ses dimensions dans `Arango::GROUPABLE`. `year` y est le nom donné à la date de création : `[ 'category' => 'category' , 'status' => 'status' , 'year' => 'created' ]`.

## Côté modèle

Sans HTTP, on passe la même spec via la clé `Arango::GROUP`, en utilisant le vocabulaire [`Group`](../../../src/oihana/arango/models/enums/Group.php) :

```php
use oihana\arango\enums\Arango;
use oihana\arango\models\enums\Group;

$model->list
([
    Arango::GROUP =>
    [
        Group::BY    => 'category' ,
        Group::AGG   => [ 'total' => 'sum:amount' ] ,
        Group::COUNT => 'n' ,
        Group::SORT  => '-total' ,
    ] ,
]) ;
// COLLECT category = doc.category AGGREGATE total = SUM(doc.amount), n = LENGTH(1) SORT total DESC RETURN {category, total, n}
```

## Les trois usages

### 1. Valeurs distinctes

```php
$model->list([ Arango::GROUP => [ Group::BY => 'status' ] ]) ;
// COLLECT status = doc.status RETURN { status }
```

### 2. Comptage par groupe (compteurs de facettes)

```php
$model->list([ Arango::GROUP => [ Group::BY => 'category' , Group::COUNT => true , Group::SORT => '-count' ] ]) ;
// COLLECT category = doc.category WITH COUNT INTO count SORT count DESC RETURN { category, count }
```

### 3. Agrégation / reporting

```php
$model->list
([
    Arango::GROUP =>
    [
        Group::BY  => 'year' ,
        Group::ALT => [ 'year' => 'dateYear' ] ,
        Group::AGG => [ 'total' => 'sum:amount' , 'moy' => 'avg:amount' ] ,
    ] ,
]) ;
// COLLECT year = DATE_YEAR(doc.created) AGGREGATE total = SUM(doc.amount), moy = AVERAGE(doc.amount) RETURN { year, total, moy }
```

Un agrégat s'écrit de trois façons, qui donnent la même requête : `'sum:amount'` , `[ 'sum' , 'amount' ]` ou
`[ Group::FUNC => 'sum' , Group::FIELD => 'amount' ]`.

> **Comptage + agrégats.** `AGGREGATE` et `WITH COUNT INTO` sont mutuellement exclusifs en AQL. Quand un `count` accompagne des agrégats, il est émis comme `n = LENGTH(1)` (et non `WITH COUNT`).

## Ce que rend une requête groupée

Un `COLLECT` remplace les documents par des lignes que la requête a inventées : les dimensions, les agrégats, le compteur. **Une ligne groupée n'est donc pas un document**, et ni le schéma du modèle ni ses `alters` ne s'y appliquent — leurs noms sont ceux de la collection, ceux de la ligne sont ceux que le client a demandés.

`list()` et `stream()` lisent ces lignes **telles quelles**. Elles reviennent en objets simples portant exactement les variables que le `COLLECT` a émises :

```php
$model->list([ Arango::GROUP => [ Group::BY => 'year' , Group::AGG => [ 'total' => 'sum:speed.value' ] ] ]) ;
// [ { "year": 2023, "total": 150.5 } , { "year": 2024, "total": 20.5 } ]
```

Une liste **sans** regroupement ne change pas d'un caractère : ses documents traversent le schéma et les `alters` comme avant.

### ⚠ Pourquoi ce n'est pas un détail

Tant que ces lignes traversaient le schéma, elles y perdaient tout ce que la requête avait inventé. Le constructeur d'un `Thing` ne recopie que les clés correspondant à une **propriété publique déclarée** — et une classe de collection ne déclare ni `year`, ni `total`. Mesuré, avec un schéma qui n'en déclare aucun :

| ce que le serveur a calculé | ce qui arrivait au lecteur |
|---|---|
| `{ "year": 2023, "total": 150.5 }` | `{ "@type": "Thing" }` |

Pas « l'agrégat manque » : **tout manque**, la dimension comprise. Et la réponse revenait en `200`, bien formée, avec un `@type` que la classe portait alors que la ligne n'était plus un document.

🚨 **Le cas le plus dangereux est celui où le nom *correspond*.** Ces propriétés sont typées, et PHP convertit :

| agrégat demandé | calculé | propriété heurtée | ce qui arrivait |
|---|---|---|---|
| `"name": "sum:speed.value"` | `150.5` | `name` (`string\|int\|null`) | **`150`** |
| `"active": "sum:amount"` | `10` | `active` (`?bool`) | **`true`** |

Une somme de `10` rendue `true`. Une valeur fausse ne se voit pas, là où une clé absente se remarque.

### La bascule suit le `COLLECT` émis, pas le `?group=` demandé

Une demande dont **toutes** les dimensions sont fermées par la garde de permission, et qui ne porte ni agrégat ni compteur, n'émet aucun `COLLECT` : la requête rend toujours des documents, et ils sont toujours hydratés.

```php
// 'salary' est verrouillé pour ce client, et il n'y a ni agrégat ni compteur :
$model->list([ Arango::GROUP => [ Group::BY => 'salary' ] , Arango::AUTHORIZER => $authorizer ]) ;
// aucun COLLECT → des documents, hydratés comme d'habitude
```

La [spec brute `Arango::COLLECT`](#spec-brute-arangocollect) est l'autre porte vers la même clause : elle bascule la lecture de la même façon.

### Les sommes reviennent sans le bruit des flottants

`SUM` et `AVERAGE` additionnent des flottants binaires, et le moteur rend le résultat tel quel : une somme de documents qui portent des centimes revient en `1380913.4299999992`. Une ligne groupée ne traversant rien, ce bruit arrivait au lecteur.

`list()` et `stream()` nettoient donc les **agrégats qui additionnent** — les `sum` et les `avg` du spec `?group=`, nommés par `summedAggregates()` — avec `oihana\core\maths\shedFloatNoise()` : douze chiffres significatifs, une échelle qui suit la taille du chiffre, et jamais un arrondi métier (les centimes et les décimales d'une quantité survivent).

```php
$model->list([ Arango::GROUP => [ Group::BY => 'year' , Group::AGG => [ 'total' => 'sum:amount' , 'biggest' => 'max:amount' ] ] ]) ;
// [ { "year": 2025, "total": 1380913.43, "biggest": 202799.4000000001 } ]
//                    ▲ nettoyée            ▲ intacte : une valeur qu'un document porte
```

🔑 **Seul ce qui a été calculé est touché.** Un `min` et un `max` rendent une valeur qu'un document porte, un `count` un entier, une dimension une valeur stockée : aucun ne porte de bruit, et une valeur stockée à treize chiffres significatifs serait altérée par un passage aveugle. Une somme entière reste entière, un `null` reste `null`.

🔑 **La porte `?group=` seulement.** Une [spec brute `Arango::COLLECT`](#spec-brute-arangocollect) est du code écrit à la main : son auteur décide de ce qu'elle sert, et rien n'y est nettoyé à sa place.

## Champs à points et nommage

Un champ imbriqué devient une variable à underscore (identifiant AQL valide). C'est ce nom que `Arango::GROUPABLE` déclare, ici `[ 'address_city' => 'address.city' ]`, ou simplement `[ 'address.city' ]` :

```php
$model->list([ Arango::GROUP => [ Group::BY => 'address.city' ] ]) ;
// COLLECT address_city = doc.address.city RETURN { address_city }
```

Pour donner un autre nom à la variable, déclarez-le dans le modèle : avec `Arango::GROUPABLE => [ 'city' => 'address.city' ]`, `Group::BY => 'city'` donne `COLLECT city = doc.address.city`. La requête ne choisit que parmi les noms déclarés : elle ne peut ni en inventer un, ni l'associer à un autre champ.

## Tri des groupes

Le tri document (`?sort=`) ne fonctionne pas sous `COLLECT`. On trie sur les **variables de groupe/agrégat** via `Group::SORT` (ou `sort` en JSON), CSV avec `-` pour décroissant :

```
?group={"by":"category","count":true,"sort":"-count"}   // SORT count DESC
```

## Surcharge du `RETURN`

La projection est dérivée automatiquement (clés de groupe + agrégats + comptage). Pour un `RETURN` sur-mesure, fournir `Arango::RETURN` :

```php
$model->list
([
    Arango::GROUP  => [ Group::BY => 'year' , Group::ALT => [ 'year' => 'dateYear' ] , Group::AGG => [ 't' => 'sum:amount' ] ] ,
    Arango::RETURN => '{ period: year, revenue: t }' ,
]) ;
```

## Spec brute `Arango::COLLECT`

Pour un contrôle total (expressions AQL libres, `INTO`, `KEEP`, projection), on court-circuite le vocabulaire `Group` avec la spec brute consommée par [`aqlCollect()`](../aql/aql-operations.md#aqlcollect) :

```php
$model->list
([
    Arango::COLLECT =>
    [
        AQL::ASSIGN => [ 'author' => 'doc.authorId' ] ,
        AQL::INTO   => 'docs' ,
    ] ,
    Arango::RETURN => '{ author, count: LENGTH(docs), articles: docs }' ,
]) ;
```

> La spec brute est une **expression AQL de confiance** : elle n'est pas validée. Ne jamais y injecter d'entrée utilisateur non assainie.

## Sécurité et injection AQL

Un champ de regroupement devient `doc.<champ>` *littéralement*. Tous les champs de la couche `Group` (`by` et `agg`) sont donc validés par [`assertAttributeName()`](helpers.md) : une valeur non conforme (`category) RETURN doc //`) lève une `ValidationException`.

### Restreindre les champs groupables

**La situation.** Un client peut regrouper les articles par catégorie, par ville et par auteur, et par rien d'autre. Le modèle déclare ces champs :

```php
$articles = new Documents( $container ,
[
    Arango::COLLECTION => 'articles' ,
    Arango::GROUPABLE  => [ 'category' , 'address.city' , 'author' => 'createdBy' ] ,
]) ;
// ?groupBy=category      → COLLECT category = doc.category ...
// ?groupBy=address.city  → COLLECT address_city = doc.address.city ...
// ?groupBy=author        → COLLECT author = doc.createdBy ...
// ?groupBy=secret        → refusé, erreur 400
```

Une entrée s'écrit de trois façons, que l'on peut mélanger :

| Ce qu'on écrit | Le nom dans la requête | Le champ lu |
|---|---|---|
| `'category'` | `category` | `category` |
| `'address.city'` | `address.city` ou `address_city` | `address.city` |
| `'author' => 'createdBy'`, ou `[ 'author' => 'createdBy' ]` dans une liste | `author` | `createdBy` |

- **Un champ seul garde son nom.** `[ 'category' ]` et `[ 'category' => 'category' ]` disent la même chose.
- **Un chemin seul échange ses points contre des `_`.** Le résultat porte donc la clé `address_city`.
- **Le nom cache le champ.** Avec `'author' => 'createdBy'`, le client demande `author` et ne voit jamais `createdBy`.
- **Un [champ d'un document relié](#grouper-à-travers-une-relation) demande un nom** : il ne s'écrit pas seul dans une liste.

Sans `Arango::GROUPABLE`, rien n'est groupable, et toute demande de regroupement par un champ est refusée (voir *Permission* ci-dessous).

#### Un champ non déclaré est refusé

**La situation.** Une boutique a trois produits. Le modèle déclare `category` comme champ de regroupement, et pas `color`.

| Produit | `category` | `color` | `price` |
|---|---|---|---|
| 1 | shoe | red | 10 |
| 2 | shoe | blue | 20 |
| 3 | hat | blue | 30 |

```
?groupBy=category           → [ {"category":"hat","count":1}, {"category":"shoe","count":2} ]
?groupBy=color              → erreur 400 : The group key "color" is not groupable.
?groupBy=category,color     → la même erreur
```

- **Un seul champ non déclaré suffit** à refuser toute la demande. Rendre le compte par `category` seul laisserait croire que la couleur a été prise en compte.
- **Une faute de frappe se voit tout de suite** : `?groupBy=categorie` répond la même erreur.
- **Le nom cité est celui qu'il faut déclarer.** Pour `address.city`, c'est `address_city`.
- **En PHP**, `list()` et `stream()` lèvent une `RequestValidationException`, de code `400`.
- **Un champ déclaré mais verrouillé** par une permission n'est pas refusé : il est écarté sans erreur, et les autres champs du regroupement restent. Voir [Permission](#permission-requires).

### Restreindre les champs agrégeables

Les deux moitiés de `?group=` suivent la même règle : rien n'est groupable sans `Arango::GROUPABLE`, **rien n'est agrégeable sans `Arango::AGGREGATABLE`**. Deux raisons :

- **un agrégat lit le champ.** Un `max` rend une valeur entière, telle qu'un document la porte. Il servirait donc un champ que la projection ne montre pas ;
- **un agrégat faux ne se voit pas.** Sur un sous-champ qu'aucun document ne porte, il ne lève ni erreur ni avertissement : en AQL, `SUM` sur des `null` vaut `0`.

```
?group={"by":"sensor","agg":{"total":"sum:pressure.value"}}
→ [ {"sensor":"A","total":0}, {"sensor":"B","total":0} ]
```

La réponse serait bien formée, en `200`, et **fausse** : rien ne distingue « la somme vaut zéro » de « ce champ n'a pas de total ».

⚠ La liste s'indexe sur le **jeton de champ**, pas sur le nom de sortie — celui-ci (`total`) est choisi librement par le client, le whitelister n'aurait aucun sens :

```php
use oihana\arango\models\enums\AggregatablePolicy;

$measures = new Documents( $container ,
[
    Arango::COLLECTION          => 'measures' ,
    Arango::AGGREGATABLE        => [ [ 'speed' => 'speed.value' ] , 'weight' ] ,
    Arango::AGGREGATABLE_POLICY => AggregatablePolicy::STRICT ,
]) ;
// ?group={"agg":{"t":"sum:speed"}}           → AGGREGATE t = SUM(doc.speed.value)
// ?group={"agg":{"t":"sum:pressure.value"}}  → selon la politique (ci-dessous)
```

Les trois notations de [`AQL::SORTABLE`](sort.md) sont acceptées et mélangeables : le raccourci indexé (`'weight'`, jeton = champ), l'alias indexé (`[ 'speed' => 'speed.value' ]`) et l'associatif historique.

#### La politique

| `Arango::AGGREGATABLE_POLICY` | Un agrégat non déclaré | Pour qui |
|---|---|---|
| `AggregatablePolicy::OPEN` | **passe** sur son chemin brut (un alias déclaré résout quand même) | un modèle qui n'a **rien à cacher** : le parent d'un champ verrouillé et un champ non projeté passent aussi |
| `AggregatablePolicy::DROP` *(défaut)* | **écarté**, sans erreur | une API publique, où une colonne absente se voit tout de suite |
| `AggregatablePolicy::STRICT` | `ValidationException` **nommant le jeton refusé** | une API interne, où l'on préfère un refus franc |

Un agrégat écarté n'emporte rien avec lui : la dimension, le compteur et le tri des groupes restent intacts (le tri ne nomme jamais une variable que le `COLLECT` n'a pas émise).

> **Migration.** Un modèle sans `AGGREGATABLE` acceptait tout agrégat ; il n'en accepte plus aucun. Déclarer les champs que les clients agrègent, ou `AggregatablePolicy::OPEN` pour garder l'ancienne règle. Un code de politique inconnu ferme aussi, pour qu'une faute de frappe ne rouvre rien.

> ⚠ **Un agrégat écarté peut ne rien laisser.** Sans dimension ni compteur à côté, la requête n'a plus de regroupement : elle rend la liste ordinaire des documents.

> 🚨 **`STRICT` s'arrête à la whitelist, jamais à la permission.** Un champ déclaré mais refusé par `Field::REQUIRES` reste écarté **en silence**, même sous `STRICT` : une erreur nommant un champ protégé dirait au client que ce champ existe — l'oracle même que le portail de permission est là pour fermer.


#### Un agrégat calculé : `AggregateExpression`

**La situation.** Un agrégat compile `FONCTION(doc.chemin)` — une fonction, un chemin, rien entre
les deux. Il ne peut donc lire qu'**un seul endroit** du document. Tout ce qui demande une lecture
composée est hors d'atteinte : additionner trois relevés parmi les douze rangés dans
`pressure.values`, ou sommer la différence entre deux tableaux — une mesure dérivée que la source
ne stocke pas.

Une entrée de `Arango::AGGREGATABLE` peut donc valoir une **expression déclarée** au lieu d'un
chemin. La bibliothèque apprend qu'un agrégat peut se calculer ; **ce qu'il calcule** reste
l'affaire du modèle qui le déclare.

```php
use oihana\arango\models\interfaces\AggregateExpression;

final class PressureWindow implements AggregateExpression
{
    public function paths() : array
    {
        return [ 'pressure.values' ] ; // ce que l'expression LIT
    }

    public function compile( string $docRef , array $init ) : ?string
    {
        $binder = $init[ Arango::BINDER ] ?? null ;
        $offset = is_callable( $binder ) ? $binder( 3 ) : 3 ; // une valeur se LIE

        return sprintf( 'SUM(SLICE(%s.pressure.values,%s,3))' , $docRef , $offset ) ;
    }
}

Arango::AGGREGATABLE => [ 'pressureWindow' => new PressureWindow() ] ,
```

```
?group={"by":"sensor","agg":{"total":"sum:pressureWindow"}}
→ COLLECT sensor = doc.sensor AGGREGATE total = SUM(SUM(SLICE(doc.pressure.values,@q_0,3)))
```

🔑 **L'expression est par document, l'agrégation reste au moteur.** `compile()` rend un scalaire, et
le moteur l'enveloppe dans la fonction demandée — exactement comme il enveloppe un chemin. `sum`,
`avg`, `min` et `max` gardent le sens qu'ils avaient.

⚠ Une expression se déclare en forme **associative** (`'clé' => new Expression()`). Les deux
notations indexées n'acceptent qu'une chaîne ou un tableau.

##### Les deux gardes, et pourquoi `paths()` existe

**1. La garde de nom ne s'applique plus.** `assertAttributeName()` protège un chemin contre
l'injection ; une expression n'est pas un nom d'attribut, par construction. Ce qui la remplace n'est
pas de la confiance, c'est l'**origine** : une expression est **toujours** une déclaration de ton
code, jamais une valeur de requête. L'appelant ne fournit qu'une **clé publique déjà en liste
blanche** — la liste blanche reste la seule porte — et tout ce qui vient du réseau entre par
`Arango::BINDER`, jamais par concaténation. C'est la distinction que
[`AltChain`](filter.md#-un-paramètre-venu-dune-requête-est-une-valeur) trace déjà entre une chaîne
signée et une chaîne de requête.

**2. 🚨 La garde de permission doit interroger *tous* les chemins lus — c'est la raison d'être de
`paths()`.** Un agrégat sur un chemin n'en a qu'un à vérifier ; une expression en lit plusieurs,
c'est même son intérêt. N'en vérifier aucun, ou seulement le premier, ferait d'une expression
dérivée le **chemin de contournement de `Field::REQUIRES`** : un champ fermé à la projection
ressortirait sous forme de somme, en silence, sans qu'un seul essai ne rougisse. Le moteur les passe
donc **tous** à la garde, et **un seul refus écarte l'agrégat entier**, sans un mot — nommer le
champ protégé dirait au client qu'il existe.

⚠ **Un `paths()` vide écarte l'agrégat.** Une expression qui ne déclare aucun chemin déclare qu'elle
ne lit rien. Lu comme « rien à garder », ce serait exactement le trou ci-dessus ; lu comme un refus,
une mauvaise déclaration coûte l'agrégat et **se voit**. Déclare ce que tu lis.

##### `compile()` doit être pure

`compile()` tourne **plus d'une fois par requête** : la spec du `COLLECT` est résolue une première
fois pour décider si la requête groupe (voir [la bascule](#la-bascule-suit-le-collect-émis-pas-le-group-demandé)),
puis une seconde fois pour la construire — et les variables liées du premier passage sont jetées.
Une implémentation qui compterait ses appels, incrémenterait un compteur ou mettrait en cache sa
première réponse produirait une requête qui ne dit pas ce qu'elle veut dire.

##### Se retirer

`compile()` peut rendre `null` : l'agrégat est écarté et **rien d'autre** — la dimension, le
compteur et le tri survivent. C'est la règle déjà en place pour un chemin non agrégeable, héritée
plutôt que réinventée. Le compteur repasse alors de `LENGTH(1)` à `WITH COUNT INTO`, qui est le même
compte par une autre clause.

> **Rétrocompatibilité.** Une entrée de type chaîne compile **au caractère près** l'AQL
> d'aujourd'hui, épinglé par un essai. La politique `OPEN`/`DROP`/`STRICT` ne bouge pas : elle
> répond pour la liste blanche, et une expression y **est** — une clé déclarée résout quel que soit
> le code de politique.

## Grouper à travers une relation

**La situation.** « Combien d'articles par auteur » — où l'auteur n'est pas un
champ de l'article, mais un document au bout d'une arête. On déclare la relation
comme dimension, et l'étiquette du groupe est lue sur le document lié :

```php
AQL::FIELDS =>
[
    'author' => [ Field::FILTER => Filter::EDGE ] ,   // ⚠ relation singulière
] ,

AQL::EDGES =>
[
    'author' => [ AQL::MODEL => $articlesAuthors , AQL::DIRECTION => Traversal::OUTBOUND ] ,
] ,

AQL::GROUPABLE =>
[
    'title' => 'title' ,
    'author' => [ AQL::EDGE => 'author' , Field::PATH => 'name' ] ,
] ,
AQL::AGGREGATABLE => [ 'amount' => 'amount' ] ,
```

```
?group={"by":"author","agg":{"total":"sum:amount"},"count":true}
```
```aql
FOR doc IN @@articles
  COLLECT author = FIRST( FOR author_v IN OUTBOUND doc articles_authors OPTIONS { … } RETURN author_v.name )
  AGGREGATE total = SUM( doc.amount ), count = LENGTH(1)
  RETURN { author, total, count }
```

**Pourquoi la dimension porte sa propre traversée**, là où un
[tri relationnel](sort.md#trier-à-travers-une-relation) se contente d'en nommer
une : une requête groupée ne projette jamais. `doc` est consommé par le
`COLLECT`, donc `returnFields()` n'est pas appelé et aucune relation n'est
projetée — il n'y a aucun `LET` à atteindre. La dimension est donc une
sous-requête écrite directement dans le `COLLECT`.

> **C'est la composition que les [compteurs de facettes](facets.md#compter-des-documents-liés-facetedge--facetjoin)
> ne savent pas donner.** Ils répondent déjà « combien par valeur liée » ; ce
> qu'ils ne savent pas faire, c'est tenir à côté d'un `SUM` dans la même passe.

- **`AQL::EDGE` nomme le champ**, dont la traversée est déclarée dans
  `AQL::EDGES` — la même déclaration que la liste projette, lue par les mêmes
  portes (plage de profondeur, `AQL::WHERE` / `AQL::PRUNE`, `AQL::EDGE_WHERE`, options de traversée).
- **`Field::PATH` nomme le champ du document lié**, et accepte un chemin imbriqué.
- **La permission** suit la relation : un `Field::REQUIRES` explicite sur la
  dimension l'emporte sur celui du champ de la relation. Le verrou de sa définition
  (`AQL::REQUIRES`) et ceux du modèle lié comptent toujours. Grouper sur un champ
  caché renverrait ses valeurs distinctes en clair.

### Seulement une relation singulière, et la raison est arithmétique

Une relation **plurielle** est refusée, parce qu'aucune des deux façons de
grouper dessus n'est saine. Mesuré sur trois articles valant 10, 20 et 30 — dont
un relié à deux auteurs :

| Approche | Résultat |
|---|---|
| Garder la sous-requête en **tableau** | seaux `["Alice"]`, `["Alice","Zoe"]`, `["Zoe"]` — trois seaux pour deux auteurs, on groupe par la *combinaison* |
| **Déplier** la relation avant le `COLLECT` | `Alice : 30`, `Zoe : 40` — une **somme de 70** là où la vérité est **60**, l'article à deux auteurs compté deux fois |

La seconde est la dangereuse : elle gonfle en silence **tous les autres agrégats
du même `COLLECT`**, pas seulement le compte. Une relation plurielle est donc
refusée plutôt que devinée.

> ⚠ La garde lit la **déclaration**, pas les données. Une relation déclarée
> singulière dont les données portent plusieurs sommets est résolue par
> `FIRST()`, qui en choisit un arbitrairement — le contrat qu'a déjà une
> projection `Filter::EDGE` singulière.

### Ce qui est refusé, et à quel volume

| Situation | Réaction |
|---|---|
| La relation n'est pas déclarée dans `AQL::EDGES` | **refus** (`500`) — aucune traversée à compiler |
| Elle est plurielle, ou n'est pas une relation | **refus** (`500`) — voir ci-dessus |
| Pas de `Field::PATH` sur la dimension | **refus** (`500`) — rien n'étiquette le groupe |
| `?group=` nomme une clé non déclarée | **refus** (`400`) — la demande est fausse, pas le modèle |
| La permission refuse la dimension | **jetée**, en silence — pas d'oracle de groupement |

## Permission (`REQUIRES`)

`?groupBy=` est **fail-closed** : sans `AQL::GROUPABLE` déclaré, **rien n'est groupable**, et la demande est refusée. Et une dimension whitelistée sur un champ **caché à la lecture** (`Field::REQUIRES`) reste un **oracle** : `COLLECT` révèle ses valeurs distinctes et leurs comptes ; un agrégat (`MAX/MIN/AVG/SUM`) fuit une **borne**.

La permission est **héritée** de l'attribut lu, quel que soit le nom sous lequel `$fields` le sert ([le champ lu, sous tous ses noms](../projection.md#ce-quun-verrou-ferme--le-champ-lu-sous-tous-ses-noms)) ; refusée, la **dimension ou l'agrégat est écarté** (retire une sortie, n'assouplit rien).

```php
public array  $fields       = [ 'category' => true , 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
public ?array $groupable    = [ 'category' => 'category' , 'salary' => 'salary' ] ;
public ?array $aggregatable = [ 'salary' => 'salary' ] ;
```

| Utilisateur **avec** `hr:read` | Utilisateur **sans** `hr:read` |
|---|---|
| `?group[group_by]=salary` → `COLLECT salary = doc.salary` | dimension **écartée** |
| `?group[group_agg][m]=max:salary` → `MAX(doc.salary)` | agrégat **écarté** |

> **Migration (BC).** `groupable = null` ne signifie plus « tout groupable » mais **rien** : déclare `AQL::GROUPABLE` avec les clés que le client peut grouper (celles du `SORT_DEFAULT` incluses). **Fail-open** : sans `REQUIRES`/*authorizer*, un champ whitelisté se groupe normalement. **Profondeur** : un chemin profond (`address.city`) est **contrôlé au sous-champ exact**, pas seulement à la racine ; et un objet entier (`address`) est refusé quand il contient un champ réservé. Voir [La projection des champs](../projection.md) et [Tri](sort.md#permission-de-tri).

**Une liste montrée en partie.** Quand la projection ne montre que certains éléments d'une liste (`Field::WHERE`), un groupe ou un agrégat ne lit que ceux-là — voir [Ce que lit une requête](conditional-fields.md#ce-que-lit-une-requête).

## Voir aussi

- [Helpers : `aqlCollect()` / `aqlCollectReturn()`](../aql/aql-operations.md#agrégation) — les briques AQL bas niveau.
- [Facettes HTTP `?facets=`](facets.md) — filtrer via relations/agrégats (renvoie les documents).
- [Recherche & filtrage](search-and-filtering.md) — vue d'ensemble des leviers.
