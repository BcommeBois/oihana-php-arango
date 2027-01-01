# Recherche `?search=`

Le paramètre `?search=` est la **recherche plein texte simple** d'un modèle : un (ou plusieurs) terme(s) comparés en `LIKE` sur un ensemble de champs déclarés `searchable`. C'est l'un des trois leviers de [recherche & filtrage](../search-and-filtering.md), le plus large et le plus simple à utiliser côté client.

## Toute la recherche en un coup d'œil

Le même paramètre `?search=` couvre toute une gamme, de la barre simple au moteur fédéré — **sans changement d'URL** côté client. Choisissez selon le besoin :

| Niveau | Page | Pour quoi |
|---|---|---|
| **Défaut** | recherche simple (cette page, ci-dessous) | `LIKE` multi-champs, insensible à la casse, zéro config. Suffisant au quotidien. |
| Pertinence | [Recherche View (ArangoSearch)](overview.md) | Index inversé + score `BM25`, boosts, phrase, fuzzy. **Le full-text.** |
| Par champ | [Options par champ](per-field-options.md) | Boost, fuzzy, Analyzer, autocomplétion, langue, phrase, mot exact, permissions — champ par champ. |
| Tableaux | [Champs de tableaux d'objets](array-fields.md) | Sous-champ d'un tableau d'objets (`contactPoints[*].email`). |
| Multi-collections | [Recherche fédérée](federated.md) | Une barre unique sur plusieurs collections, classée par pertinence. |
| Préparation texte | [Analyzers](../analyzers.md) | Tokenisation, stemming, accents, n-grammes — la brique sous la View. |

La suite de cette page documente le **niveau par défaut** (le balayage `LIKE`).

## En bref

```
?search=marc
```
balaie chaque champ déclaré `searchable` et garde les documents dont **au moins un** champ **contient** `marc` :

```aql
(LIKE(doc.name,@search_0,true) || LIKE(doc.firstName,@search_0,true))
```

- **Insensible à la casse** (le 3ᵉ argument `true` de `LIKE` est le mode *case-insensitive* d'ArangoDB) : `marc` matche `Marc`, `MARC`, `Marco`…
- **`contient`** : le terme est entouré de `%` (`%marc%`), donc il matche n'importe où dans la valeur.
- **Comme il est écrit** : `%`, `_` et `\` sont des caractères ordinaires, `plan_a` ne trouve pas `planXa`. Les espaces autour d'un terme sont retirées.
- **OR partout** : un document matche dès qu'un terme apparaît dans un champ.

## Plusieurs termes

Les termes sont **séparés par des virgules**. Chaque terme est lié séparément et testé sur chaque champ ; le tout est combiné en `OR` :

```
?search=marc,marco
```
```aql
(LIKE(doc.name,@search_0,true) || LIKE(doc.firstName,@search_0,true)
 || LIKE(doc.name,@search_1,true) || LIKE(doc.firstName,@search_1,true))
// @search_0 = "%marc%" , @search_1 = "%marco%"
```

> La sémantique par défaut est un **OU** entre les termes (« contient marc OU marco »). Pour exiger que **tous les mots** d'un terme soient présents dans un même champ (ET), voir [`Search::OPERATOR`](#exiger-tous-les-mots-dun-terme-searchoperator) juste en dessous ; pour combiner des conditions sur **des champs différents**, utilisez [`?filter=`](../filter.md).

## L'apostrophe droite et l'apostrophe courbe

L'apostrophe a deux signes : la droite (`'`), celle du clavier d'un ordinateur, et la courbe (`’`), que mettent les traitements de texte et beaucoup de téléphones. Un terme qui en contient une est cherché **avec les deux** : « l’atelier » trouve « l'atelier », et inversement.

```
?search=l’atelier
```
```aql
(LIKE(doc.name,@search_0,true) || LIKE(doc.firstName,@search_0,true)
 || LIKE(doc.name,@search_1,true) || LIKE(doc.firstName,@search_1,true))
// @search_0 = "%l'atelier%" , @search_1 = "%l’atelier%"
```

- Il n'y a rien à déclarer, et rien à créer dans la base. La règle vaut aussi pour la [recherche par une View](overview.md).
- La forme droite vient toujours en premier : les deux signes donnent la même requête, donc le même ordre.
- Un terme sans apostrophe donne la même requête qu'avant. Un terme qui en contient une compte pour deux dans la taille de la requête.
- L'opérateur `like` de [`?filter=`](../filter.md) et la [recherche fédérée](federated.md) continuent de distinguer les deux signes.

Le découpage est fait par `searchTerms()` (`oihana\arango\models\helpers`).

## Exiger tous les mots d'un terme (`Search::OPERATOR`)

Par défaut, un terme à plusieurs mots est cherché **en bloc** : `?search=fourcade marc` lie `%fourcade marc%` et exige la suite exacte « fourcade marc » (adjacents, dans l'ordre). Pour exiger plutôt que **chaque mot** se retrouve dans le champ, **quel que soit l'ordre**, déclarez `Search::OPERATOR => Logic::AND` sur le modèle :

```php
use oihana\arango\db\enums\Logic ;
use oihana\arango\models\enums\Search ;

AQL::SEARCHABLE  => [ 'name' , 'firstName' ] ,
Search::OPERATOR => Logic::AND , // chaque mot doit se retrouver dans le même champ
```

`?search=fourcade marc` génère alors, par champ, une conjonction de sous-chaînes (un bind par mot) :

```aql
( (LIKE(doc.name,@search_0_0,true) && LIKE(doc.name,@search_0_1,true))
  || (LIKE(doc.firstName,@search_0_0,true) && LIKE(doc.firstName,@search_0_1,true)) )
// @search_0_0 = "%fourcade%" , @search_0_1 = "%marc%"
```

- Le découpage se fait sur les **espaces** : « fourcade marc » et « marc fourcade » retiennent la même fiche (ordre libre), là où le `%terme entier%` par défaut ne matcherait que l'ordre exact.
- Les **champs** restent en OU (chaque mot dans le *même* champ), et les **termes séparés par virgule** restent en OU (`fourcade marc,dupont` = les deux mots OU « dupont »).
- Défaut `Logic::OR` : la sous-chaîne du terme entier d'aujourd'hui, sortie AQL **inchangée** (rétro-compatible).

C'est le pendant, côté balayage `LIKE`, du [`Search::OPERATOR` de la recherche View](per-field-options.md#combiner-les-mots-dun-terme-searchoperator) — même intention (resserrer les mots d'un terme dans un champ), mécanisme adapté (sous-chaîne `LIKE` au lieu de `IN TOKENS`). Ici l'opérateur est **global au modèle** (le balayage `LIKE` n'a pas de déclaration par champ).

Le découpage en mots se fait sur l'**espace** et, **par défaut, le trait d'union** — « Jean-Marc » se comporte comme « Jean Marc ». `Search::SEPARATORS` (clé d'init du modèle) déclare les caractères séparateurs en plus de l'espace, sous forme de **chaîne** (`"-./"`) ou de **liste** (`["-", ".", "/"]`) ; une valeur **vide** (`""`) découpe sur l'espace seul (pour garder un code `REF-2024` entier). N'agit qu'en mode `AND`.

## Chercher un mot dans chaque champ, sans les accents (`Search::ACROSS`, `Search::ACCENT`)

Deux options du modèle complètent `Search::OPERATOR` :

```php
AQL::SEARCHABLE  => [ 'name' , 'firstName' ] ,
Search::OPERATOR => Logic::AND , // tous les mots, dans n'importe quel ordre
Search::ACROSS   => true ,       // chaque mot dans n'importe quel champ
Search::ACCENT   => false ,      // les accents ne comptent pas
```

| `?search=` | Fiche | Sans les options | Avec |
|---|---|---|---|
| `chene` | « Chêne massif rustique » | non | oui |
| `rustique chene` | « Chêne massif rustique » | non | oui |
| `marie dupont` | prénom « Marie », nom « Dupont » | non | oui |
| `chene landes` | « Chêne massif rustique » | non | non : il manque « landes » |

- **`Search::ACROSS`** (`false` par défaut) n'agit qu'avec `Logic::AND`, sur un terme de plusieurs mots et un modèle de plusieurs champs. Les champs sont lus comme un seul texte, et chaque mot y est cherché. Un mot ne commence jamais dans un champ pour finir dans le suivant. Un [champ gardé](#permissions--champs-gardés) refusé n'entre pas dans ce texte.
- **`Search::ACCENT`** (`true` par défaut) : avec `false`, « chene » trouve « chêne », « boeuf » trouve « bœuf », et inversement. `LIKE` laisse la place à `REGEX_TEST`, et le mot lié à un motif écrit par [`accentPattern()`](../helpers.md#texte-cherché--escapelike-et-accentpattern). Les signes (`c++`, `100%`) restent cherchés comme ils sont écrits. Il n'y a rien à créer dans la base.
- Seul un booléen est lu. Sans ces options, la requête ne change pas.

Avec les trois options, `?search=marie dupont` génère :

```aql
((REGEX_TEST(CONCAT_SEPARATOR('\n',doc.name,doc.firstName),@search_0_0,true)
  && REGEX_TEST(CONCAT_SEPARATOR('\n',doc.name,doc.firstName),@search_0_1,true)))
```

Dans un bloc `AQL::VIEW`, `Search::ACROSS` a [sa propre déclaration](per-field-options.md#des-mots-dans-des-champs-différents-searchacross), et l'Analyzer décide des accents.

## Déclaration côté modèle

Les champs balayés sont déclarés dans la liste **`AQL::SEARCHABLE`** (= `'searchable'`) à la construction du modèle :

```php
use oihana\arango\models\Documents ;
use oihana\arango\db\enums\AQL ;

$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::SEARCHABLE => [ 'name' , 'firstName' , 'email' ] , // champs balayés par ?search
]) ;
```

- Sans liste `searchable` (ou vide), `?search` ne produit rien (`null`) — la recherche est inopérante tant qu'aucun champ n'est déclaré.
- Les champs sont des **chemins relatifs au document** (`name`, `address.city`…), interpolés tels quels — ils proviennent de la **déclaration du modèle**, pas de l'URL (aucune injection possible côté `?search`).

## Permissions — champs gardés

Un champ cherchable peut être **gardé par permission** : la liste reste homogène, et une entrée tableau porte son nom sous `Search::KEY` plus le(s) sujet(s) requis sous `Search::REQUIRES` (une chaîne ou une liste, OR) :

```php
use oihana\arango\models\enums\Search ;

AQL::SEARCHABLE =>
[
    'name' ,                                                          // public
    [ Search::KEY => 'salary' , Search::REQUIRES => 'hr.salary:search' ] , // gardé
] ,
```

Le champ gardé n'est balayé que si l'**autorizer** de la requête (closure `Arango::AUTHORIZER`, injecté par le contrôleur, consulté par `isAuthorized()`) accorde un sujet — exactement comme le [gating de projection](../../projection.md) (`Field::REQUIRES`) et la [recherche View](per-field-options.md#permissions-de-recherche). Sans autorizer, la couche est désactivée (fail-open). **Si tous les champs cherchables sont refusés**, la recherche ne ramène **rien** (`FILTER false`) — elle n'est jamais silencieusement ignorée (ce qui renverrait tout).

**Une liste montrée en partie.** Quand la projection ne montre que certains éléments d'une liste (`Field::WHERE`), la recherche simple ne lit que ceux-là — voir [Ce que lit une requête](../conditional-fields.md#ce-que-lit-une-requête).

## Cas limites

| Entrée | Résultat |
|---|---|
| `?search=` (vide) | aucun fragment (`null`) — la recherche est ignorée |
| `?search` absent | aucun fragment (`null`) |
| `?search=,` ou seulement des espaces | aucun fragment (`null`) — sans mot, pas de recherche. Avec une [View](overview.md), la liste lit alors la **collection** : la View n'a pas les documents sans aucun des champs cherchés |
| `?search=-` ou `?search=...`, uniquement des séparateurs (mode `AND`) | `false` (0 résultat) — on a demandé quelque chose, et rien ne le contient |
| `?search=marc,` | comme `?search=marc` — un terme vide ne demande rien |
| modèle sans `searchable` | aucun fragment (`null`) |
| `?search=marc` | `(LIKE(doc.<f1>,@search_0,true) || LIKE(doc.<f2>,@search_0,true) || …)` |
| `?search=marc`, tous les champs gardés refusés | `false` (0 résultat) — voir [Permissions](#permissions--champs-gardés) |

Comme les autres leviers, un `?search` inopérant ne casse jamais la requête : il n'ajoute simplement aucune condition.

## Combiner avec les filtres et les facettes

`?search` se cumule (logique **ET**) avec `?filter` et `?facets` dans la même requête — il forme son propre groupe `OR` interne, ANDé au reste :

```
?search=marc&filter={"key":"active","val":true}&facets={"role":"admin"}
// → (… LIKE …) && doc.active == @v && (… role facet …)
```

Voir [Recherche & filtrage](../search-and-filtering.md) pour le tableau comparatif complet.

## Limites — quand passer à ArangoSearch

`?search` est un **`LIKE` multi-champs** : pas de pertinence/scoring, pas de tokenisation, pas de stemming, pas de tolérance aux fautes de frappe, pas de recherche par préfixe optimisée par index. C'est volontaire — c'est la recherche « suffisante » du quotidien.

Pour du **vrai full-text** (analyseurs, scoring `BM25`/`TFIDF`, tokenisation, fuzzy), déclarez une **View ArangoSearch sur le modèle** (le bloc `AQL::VIEW`) : le même paramètre `?search=` bascule alors vers une recherche accélérée par index et classée par pertinence — voir [Recherche View (ArangoSearch)](overview.md). Les deux sont complémentaires : `?search` sur `searchable` pour une barre de recherche simple, la déclaration View pour un moteur de recherche à part entière — sans changement d'URL entre les deux.

## Voir aussi

- [Recherche & filtrage](../search-and-filtering.md) — vue d'ensemble des 3 leviers.
- [Filtres `?filter=`](../filter.md) — pour des conditions précises (ET/OU/NON, comparateurs, dates).
- [Facettes `?facets=`](../facets.md) — pour la multi-sélection et les relations.
- [ArangoSearch (vues)](../../clients/arangosearch.md) — full-text avancé.
