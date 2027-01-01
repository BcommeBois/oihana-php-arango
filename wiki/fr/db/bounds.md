# Bornes HTTP `?bounds=`

Le framework expose, à côté des [compteurs de facettes `?facetCounts=`](facets.md#compteurs-de-facettes-facetcounts), un système de **bornes** sur les routes `GET` adossées à un modèle [`Documents`](../models.md).

Une **borne** est l'étendue d'un champ numérique : les deux valeurs qui l'encadrent, sa plus petite (`min`) et sa plus grande (`max`) sur l'ensemble affiché. Là où un compteur de facette renvoie une **ventilation par valeur** (« Cuisine (42), Voyage (17) ») — utile pour une dimension discrète —, une borne renvoie **deux scalaires** — ce qu'il faut pour dimensionner un **curseur d'intervalle** (min/max) sur une mesure continue comme une largeur, un poids ou un prix.

Le client nomme les champs à borner dans le paramètre URL `?bounds=`, le framework agrège leur `MIN` / `MAX` sur **le même ensemble filtré** que la liste, et joint le résultat à la réponse, à côté des documents.

Cette page documente :

1. [Bornes vs compteurs de facettes](#bornes-vs-compteurs-de-facettes) — laquelle utiliser.
2. L'[appel en PHP](#en-php), puis la [syntaxe URL](#syntaxe-url) `?bounds=`.
3. La [déclaration côté modèle](#déclaration-côté-modèle) (`AQL::BOUNDS`).
4. L'[AQL généré](#aql-généré) (champs plats fusionnés, mesures imbriquées).
5. La [permission `REQUIRES`](#permission-requires) (anti-oracle).
6. Les [bornes sans les documents](#les-bornes-sans-les-documents-metaonly) (`?metaOnly=`).

## Bornes vs compteurs de facettes

Les deux se calculent à côté de la liste, sur le **même ensemble filtré**, et **ne la restreignent jamais** — ils décrivent ce que la liste affiche déjà. Ils diffèrent par la **forme de sortie** :

| | Compteur de facette (`?facetCounts=`) | Borne (`?bounds=`) |
|---|---|---|
| Sortie | une **ventilation** `[ {valeur, compte}, … ]` | **deux scalaires** `{ min, max }` |
| Champ visé | **discret** (catégorie, statut, mot-clé) | **continu** (largeur, poids, prix) |
| Usage UI | une liste de cases à cocher | un curseur d'intervalle min/max |

Demander une répartition sur un prix continu donnerait des milliers de lignes `{valeur, compte}` — inexploitable. La borne répond à la vraie question : « entre quelles valeurs mon curseur doit-il s'étendre ? ». Les deux se **combinent** dans le même appel (facettes discrètes + bornes numériques, un seul aller-retour).

## En PHP

Dans une adresse, les bornes arrivent à côté de la liste. En PHP, elles ont leur propre méthode, `bounds()`.

**La situation.** La collection `users` contient Alice (12 visites), Bob (3 visites) et Zoé (aucune visite). On affiche un curseur « nombre de visites », puis on garde l'intervalle que l'utilisateur a choisi. Le modèle `$users` déclare `visits` dans `AQL::BOUNDS` et dans `AQL::FILTERS`.

Dans l'adresse :

```
?bounds=visits
```

Dans votre code :

```php
use oihana\arango\enums\Arango ;

$bounds = $users->bounds( [ Arango::BOUNDS => [ 'visits' ] ] ) ;

$bounds[ 'visits' ] ; // [ 'min' => 0 , 'max' => 12 , 'count' => 3 ]
```

L'utilisateur place le curseur entre 1 et 5. L'intervalle se donne avec un [filtre `between`](filter.md#opérateur-between-plage) :

```php
$users->list
([
    Arango::FILTER => [ 'key' => 'visits' , 'op' => 'between' , 'min' => 1 , 'max' => 5 ] ,
]) ; // Bob
```

**Le piège.** `bounds()` lit les mêmes critères que `list()`. Avec ce filtre, elle rendrait `3` et `3` : le curseur se refermerait sur le choix de l'utilisateur. Mesurez sans le filtre du curseur, et gardez les autres.

La requête et les autres cas sont dans [Lire des documents](../models/reading.md#bounds--la-plus-petite-et-la-plus-grande-valeur). Votre code appelle le modèle sans passer par le contrôleur : voir [ce qui est alors à sa charge](search-and-filtering.md#appeler-le-modèle-depuis-votre-code).

## Syntaxe URL

Le paramètre `?bounds=` est une **liste de noms de champs séparés par des virgules** ; chaque nom doit être une **borne déclarée** sur le modèle :

```
GET /products?bounds=width,height,weight
```

- Une clé **absente de la déclaration** est silencieusement ignorée (aucune borne non whitelistée n'est calculable).
- Les bornes héritent des **mêmes filtres** que la liste (`?filter=` / `?facets=` / `?search=`) : ajouter un filtre resserre les bornes sur ce sous-ensemble.

Les bornes sont renvoyées sous la clé `bounds` de l'enveloppe de succès standard, à côté de `total`, **sans modifier** la liste de documents :

```json
{
  "status": "success",
  "url": "https://api.example.org/products?bounds=width,height",
  "count": 50,
  "total": 120,
  "bounds": {
    "width":  { "min": 5,  "max": 240, "count": 8123 },
    "height": { "min": 10, "max": 300, "count": 7960 }
  },
  "result": [ /* …documents filtrés… */ ]
}
```

Chaque borne porte aussi un **`count`** : le nombre de valeurs qui ont encadré l'étendue (jamais une valeur nulle, quelles que soient les exclusions) — l'UI sait ainsi si un curseur a lieu d'être (`count` à 0 → aucune valeur, pas de curseur).

`MIN` / `MAX` **ignorent les valeurs nulles** : un champ absent d'un document ne fausse pas son étendue ; un champ sans aucune valeur non nulle dans l'ensemble renvoie `{ "min": null, "max": null, "count": 0 }`.

## Déclaration côté modèle

Chaque champ bornable est déclaré sous la clé **`AQL::BOUNDS`** (= `'bounds'`) à la construction du modèle. La liste blanche est **fermée par défaut** (*fail-closed*) : un `$bounds` nul ne rend **rien** bornable, exactement comme `$sortable` / `$groupable`.

Deux formes d'entrée :

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\enums\Bound ;

$products = new Documents( $container ,
[
    AQL::BOUNDS =>
    [
        'width'  => [ Bound::POSITIVE => true ] ,              // champ plat, ignore les <= 0
        'height' => [ Bound::POSITIVE => true ] ,
        'density' ,                                            // champ plat nu (aucune exclusion)
        'weight' => [ Bound::PROPERTY => 'grossWeight' ] ,     // propriété renommée
        'price'  => [ Bound::PROPERTY => 'offers[*].price' ] , // mesure imbriquée dans un tableau d'objets
    ]
]) ;
```

- Un **nom nu** (`'density'`) borne le champ scalaire homonyme de premier niveau, sans exclusion.
- Une **définition** (tableau) vise une propriété au nom différent ou imbriquée (`Bound::PROPERTY`), et/ou pose des [options d'exclusion](#options-dexclusion).

Clés de configuration :

| Clé | Rôle | Défaut |
|---|---|---|
| `Bound::PROPERTY` | La propriété document visée (alias du nom d'URL, chemin `[*]` accepté). | le nom de la borne |
| `Bound::POSITIVE` | `true` → ne garder que les valeurs `> 0`. | `false` |
| `Bound::MIN` | Borne basse du **domaine accepté** : exclut les valeurs `< MIN`. | *aucune* |
| `Bound::MAX` | Borne haute du **domaine accepté** : exclut les valeurs `> MAX`. | *aucune* |
| `Bound::IGNORE` | Valeur(s) sentinelle(s) à exclure — scalaire ou liste. | *aucune* |
| `Bound::REQUIRES` | Le(s) sujet(s) de permission gardant la borne. | *hérité de `AQL::FIELDS`* |

### Options d'exclusion

`MIN` / `MAX` ignorent les `null`, mais **pas** les valeurs *sentinelles* : si `0` encode « non renseigné » dans vos données, il écrase le minimum observé à 0. Les options d'exclusion mappent une valeur écartée sur `null` (que `MIN` / `MAX` ignorent), **par champ** — un document exclu d'une borne encadre quand même les autres. Elles se **cumulent** (ET logique).

| Besoin | Déclaration | AQL du garde |
|---|---|---|
| Ignorer les `<= 0` (« 0 = non rempli ») | `[ Bound::POSITIVE => true ]` | `doc.x > 0 ? doc.x : null` |
| Domaine accepté `[-50, 200]` (ex. température) | `[ Bound::MIN => -50 , Bound::MAX => 200 ]` | `doc.x >= -50 && doc.x <= 200 ? doc.x : null` |
| Exclure des sentinelles | `[ Bound::IGNORE => [ 0, 5, 15 ] ]` | `doc.x NOT IN [0,5,15] ? doc.x : null` |

> ⚠️ **`Bound::MIN` / `MAX` (déclaration) ≠ `min` / `max` (sortie).** En déclaration, ils bornent le **domaine d'entrée accepté** (un filtre) ; en sortie, `min` / `max` sont les **valeurs observées**. Mots identiques, rôles distincts.

## AQL généré

**Les champs plats partagent un seul `COLLECT AGGREGATE`** : une seule passe sur l'ensemble filtré encadre toutes les mesures plates d'un coup.

```aql
FOR doc IN @@products FILTER <mêmes filtres>
COLLECT AGGREGATE width_min = MIN(doc.width), width_max = MAX(doc.width), width_count = SUM(doc.width != null ? 1 : 0),
                  height_min = MIN(doc.height), height_max = MAX(doc.height), height_count = SUM(doc.height != null ? 1 : 0)
RETURN { width: { min: width_min, max: width_max, count: width_count }, height: { min: height_min, max: height_max, count: height_count } }
```

Une **mesure imbriquée** `[*]` doit déplier son tableau, donc elle ne peut pas partager la boucle `FOR` racine : elle reçoit sa propre sous-requête `LET`, fusionnée au bloc plat par `MERGE` :

```aql
LET __bounds = FIRST(( FOR doc IN @@products FILTER <mêmes filtres> COLLECT AGGREGATE … RETURN { … } ))
LET price    = FIRST(( FOR doc IN @@products FILTER <mêmes filtres> FOR item IN (IS_ARRAY(doc.offers) ? doc.offers : []) COLLECT AGGREGATE lo = MIN(item.price), hi = MAX(item.price), cnt = SUM(item.price != null ? 1 : 0) RETURN { min: lo, max: hi, count: cnt } ))
RETURN MERGE( __bounds, { price: price } )
```

- Les comptes sont **conjonctifs** : calculés sur l'ensemble **déjà filtré** (mêmes `?filter` / `?facets` / `?search` que la liste). Avec une [recherche View](search/overview.md) active, la sous-requête itère la View avec le **même `SEARCH`** que la liste, donc les bornes reflètent exactement l'ensemble affiché.
- **Chaque `[*]` est une boucle `FOR`** ; les tableaux imbriqués se déplient d'un cran par marqueur (`offers[*].tiers[*].amount`).
- Si la projection ne montre qu'une partie de la liste (`Field::WHERE`), **seuls les éléments montrés sont mesurés** — voir [Ce que lisent les filtres, les facettes et les bornes](conditional-fields.md#ce-que-lisent-les-filtres-les-facettes-et-les-bornes).
- Le conteneur et le sous-champ sont gardés par [`assertAttributeName`](helpers.md#garde-anti-injection--isattributename--assertattributename) : un chemin dangereux fait échouer la borne, sans jamais atteindre l'AQL.

> C'est l'optimum atteignable par `COLLECT` : borner six champs plats coûte **une** passe, pas six. Pour transformer la liste elle-même en agrégation, voir le [Regroupement `?groupBy=`](grouping.md).

## Mesurer à travers une relation (arête / jointure)

La situation. La **note** d'un produit n'est pas un de ses champs : elle vit sur
les avis qui le référencent. Le curseur d'intervalle a quand même besoin de
l'étendue — et elle doit encadrer les avis des produits que la liste affiche, pas
tous les avis de la base.

Soit cinq avis répartis sur quatre produits, dont un `0` qui encode
« pas encore noté » :

```json
[ { "_key": "r1", "productId": "p1", "score": 12 },
  { "_key": "r2", "productId": "p1", "score": 19 },
  { "_key": "r3", "productId": "p2", "score": 7  },
  { "_key": "r4", "productId": "p3", "score": 0  },
  { "_key": "r5", "productId": "p4", "score": 15 } ]
```

Le `0` de `r4` est la sentinelle : le produit existe, personne ne l'a noté.

**1. Déclarer la borne.** Une borne atteint une relation en la nommant, comme le
fait une facette. `AQL::COLLECTION` donne une jointure par clé (`AQL::EDGE` une
traversée, `INBOUND` sauf si `AQL::DIRECTION` dit autre chose), et `Bound::VALUE` nomme le champ du document **lié** à
mesurer. Ici la même relation est déclarée deux fois, une fois brute et une fois
en excluant la sentinelle :

```php
public ?array $bounds =
[
    'score' => [
        AQL::COLLECTION => 'reviews' ,
        AQL::KEY        => 'productId' , // côté joint : l'avis porte la clé
        Bound::PROPERTY => '_key' ,      // côté principal (la jointure, pas la mesure)
        Bound::VALUE    => 'score' ,     // le champ mesuré, sur l'avis
    ] ,
    'scoreNet' => [
        AQL::COLLECTION => 'reviews' ,
        AQL::KEY        => 'productId' ,
        Bound::PROPERTY => '_key' ,
        Bound::VALUE    => 'score' ,
        Bound::POSITIVE => true ,        // écarte le 0 « pas noté »
    ] ,
] ;
```

**2. La demander.** Rien de neuf côté URL — une borne liée se demande par son
nom, comme n'importe quelle autre :

```
GET /products?bounds=score,scoreNet
```

**3. Lire l'étendue.** `score` couvre tous les avis ; `scoreNet` écarte le `0`,
donc son plancher est la vraie note la plus basse, et son `count` dit combien de
valeurs ont encadré l'étendue :

```json
"bounds": {
  "score":    { "min": 0, "max": 19, "count": 5 },
  "scoreNet": { "min": 7, "max": 19, "count": 4 }
}
```

**Avec un filtre**, l'étendue suit la liste. `GET
/products?filter={"key":"kind","val":"outil"}&bounds=score` n'encadre que les
avis des outils — s'il ne reste que `r1`, `r2` et `r3`, la réponse devient
`{ "min": 7, "max": 19, "count": 3 }`.

Sous le capot, une mesure liée ne peut pas partager le `COLLECT` racine — il lui
faut sa propre itération d'abord — donc, comme une mesure imbriquée `[*]`, elle
obtient son propre `LET` :

```aql
LET scoreNet = FIRST(( FOR doc IN @@products FILTER <mêmes filtres>
                       FOR doc_scoreNet IN reviews FILTER doc_scoreNet.productId == doc._key
                       COLLECT AGGREGATE lo = MIN(doc_scoreNet.score > 0 ? doc_scoreNet.score : null), … 
                       RETURN { min: lo, max: hi, count: cnt } ))
```

Une relation par **arête** ne diffère que par cette itération — `FOR doc_rating
IN INBOUND doc product_reviews` — et n'a besoin d'aucun prédicat de jointure, la
traversée visant déjà les bons sommets :

```php
'rating' => [ AQL::EDGE => 'product_reviews' , Bound::VALUE => 'score' ] ,
```

Quand les arêtes partent du document, `AQL::DIRECTION => Traversal::OUTBOUND` les suit dans ce sens, comme dans une
[facette](facets.md#sens-de-traversée-aqldirection).

- **`Bound::VALUE` est obligatoire, et sans défaut.** Contrairement au bucket
  d'une facette, qui se rabat sur `_key`, aucun champ ne peut être deviné pour y
  mesurer une étendue numérique. `Bound::PROPERTY` ne peut pas le porter non
  plus : sur une jointure, il nomme déjà le **côté principal** du prédicat.
- **L'ancrage de jointure est celui des facettes**, donc `AQL::KEY` (le
  un-à-plusieurs inversé) et `AQL::ARRAY => true` (un côté principal portant un
  tableau de clés, apparié par `IN`) se comportent à l'identique — une relation se
  mesure là où elle se filtre.
- **Les options d'exclusion s'appliquent sans changement** (`POSITIVE`,
  `MIN` / `MAX`, `IGNORE`), parce que la fin de requête agrégeante est partagée
  avec le cas imbriqué.
- **L'étendue encadre l'ensemble filtré** : la traversée s'accroche aux mêmes
  `FOR` et `FILTER` que la liste, donc restreindre la liste restreint le curseur.
- ⚠ **Deux relations sur une même borne sont refusées**, tout comme une relation
  sans `Bound::VALUE` — une déclaration qui ne peut pas être honorée se voit,
  plutôt que de compiler en quelque chose qui dit moins qu'elle. Les noms
  déclarés sont gardés par [`assertAttributeName`](helpers.md#garde-anti-injection--isattributename--assertattributename).
- ⚠ **Permission** : la collection ne permet pas de retrouver le modèle lié. Une
  borne liée suit donc le `Bound::REQUIRES` déclaré **sur la borne elle-même**, et
  les verrous du modèle lié quand elle le nomme (`AQL::MODEL`) — voir ci-dessous.

## Permission (`REQUIRES`)

Une borne sur un champ **caché à la lecture** (`Field::REQUIRES`) fuit **plus fort** qu'un compteur : un `{ min, max }` **est** une valeur réelle du champ (le prix le plus bas, la dimension d'un produit confidentiel), pas seulement un dénombrement. La garde n'est donc **pas optionnelle**.

La permission est **héritée** de l'attribut que la borne lit, quel que soit le nom sous lequel la projection le sert ([le champ lu, sous tous ses noms](../projection.md#ce-quun-verrou-ferme--le-champ-lu-sous-tous-ses-noms)), **ou** par un `Bound::REQUIRES` posé directement sur la définition de borne :

```php
public array $fields = [ 'price' => [ Field::REQUIRES => 'sales:read' ] ] ; // projection
public ?array $bounds = [ 'price' ] ; // hérite de $fields
// ou explicite : 'price' => [ Bound::PROPERTY => 'offers[*].price' , Bound::REQUIRES => 'sales:read' ]
```

Une borne refusée est **écartée** de la requête (elle retire une sortie, n'assouplit rien). La résolution marche **au sous-champ exact** : un `dimensions.width` verrouillé profondément est attrapé, pas seulement sa racine.

> **Fail-open** identique aux facettes : aucun `REQUIRES` ou aucun *authorizer* injecté → borne normale. Voir [La projection des champs](../projection.md), [Permission des facettes](facets.md#permission-requires) et [Permission de tri](sort.md#permission-de-tri).

## Les bornes sans les documents (`?metaOnly=`)

Une barre latérale de recherche n'a souvent besoin **que des métadonnées** — bornes, compteurs, `total` — les documents étant chargés par un appel paginé séparé. Ajoutez `?metaOnly=true` pour **sauter entièrement la requête documents** : le tableau `result` revient vide, tandis que les bornes, les compteurs de facettes et un **`total` exact** sont quand même calculés.

```
GET /products?facetCounts=category&bounds=width,height&metaOnly=true
```

```json
{
  "status": "success",
  "count": 0,
  "total": 120,
  "facets": { "category": [ {"value":"tools","count":80}, {"value":"garden","count":40} ] },
  "bounds": { "width": {"min":5,"max":240,"count":8123}, "height": {"min":10,"max":300,"count":7960} },
  "result": []
}
```

- `?metaOnly=` est le signal **générique** « la barre latérale, pas les documents » : il couvre les facettes **et** les bornes en un seul aller-retour sans documents.
- Il **supplante** l'ancien `?facetsOnly=` (limité aux compteurs), conservé comme **alias** vrai (déprécié) — le contrôleur combine les deux drapeaux, donc les appels existants ne changent pas.
- Accepte toute forme booléenne : `true`, `1`, `yes`, `on`.
- **La [permission `REQUIRES`](#permission-requires) s'applique à l'identique.** Les bornes, les compteurs et le `total` de ce mode passent par les **mêmes contrôles d'autorisation** que le mode normal : un champ caché à la lecture ne livre pas plus son `{ min, max }` (ni ses comptes) via `?metaOnly=` (ou son alias déprécié `?facetsOnly=`) qu'via la liste. Le mode « métadonnées seules » n'est pas une porte dérobée.

## Voir aussi

- [Facettes HTTP `?facets=`](facets.md) — filtrage relationnel/multi-valeurs et compteurs `?facetCounts=`.
- [Filtres HTTP `?filter=`](filter.md) — appliquer l'intervalle choisi (`{"key":"width","op":"between","min":100,"max":500}`).
- [Regroupement HTTP `?groupBy=`](grouping.md) — transformer la liste en agrégation.
- [Déclarer un modèle](../models/declaration.md) — toutes les clés d'un modèle, rangées par usage.
