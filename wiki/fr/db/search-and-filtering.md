# Recherche & filtrage

Trois paramètres d'URL permettent de **restreindre** la liste renvoyée par un modèle `Documents` : `?search=`, `?filter=` et `?facets=`. Cette page est le point d'entrée : elle explique **quand utiliser lequel**, ce qu'ils ont **en commun**, et comment ils se **combinent**. Chacun a ensuite sa page dédiée.

| Paramètre | Pour quoi | Page |
|---|---|---|
| [`?search=`](search/README.md) | Recherche « plein texte » simple : un terme `LIKE` sur plusieurs champs déclarés | [search/README.md](search/README.md) |
| [`?filter=`](filter.md) | Interrogation **précise** d'un champ : comparateurs riches, ET/OU/NON | [filter.md](filter.md) |
| [`?facets=`](facets.md) | **Facettes** déclarées : multi-sélection compacte, existence/agrégat sur relations | [facets.md](facets.md) |

## Le modèle mental

> **`?search`** = « contient ce mot quelque part » (large, flou).
> **`?filter`** = « ce champ vaut exactement / est ≥ / matche … » (précis, logique booléenne).
> **`?facets`** = « coche ces cases déclarées » (multi-sélection d'UI + relations edge/join que les filtres n'expriment pas).

## Comment ils se combinent

Les trois alimentent **le même `FILTER`** d'une requête `list()`, sur le document courant `doc`, joints par `&&` :

```aql
FOR doc IN articles
    FILTER (LIKE(doc.name,@search_0,true) || …)   // ?search  → un groupe OR
        && doc.price >= @f0                        // ?filter
        && (doc.withStatus =~ @c0)                 // ?facets
    SORT  …                                         // ?sort        (voir sort.md)
    LIMIT …                                         // pagination   (voir models/reading.md)
    RETURN { … }                                    // projection   (Field::*, voir projection.md)
```

On peut donc envoyer les trois dans la même requête — ils se cumulent (logique ET entre eux). `?search` forme son propre groupe `OR` interne, puis est ANDé au reste.

> **Au-delà du filtrage.** Une requête de liste comprend aussi le **tri** ([`?sort=` / `?near=`](sort.md)), la **pagination** (`?limit`/`?offset`) et la **projection** de sortie (skins, `Field::*`). Ils ne *filtrent* pas et ne sont pas couverts ici — voir [Tri](sort.md) et [La projection des champs](../projection.md).

## Appeler le modèle depuis votre code

Une adresse passe par le contrôleur, qui prépare la demande avant d'appeler le modèle. Votre code, lui, peut appeler le modèle directement.

**La situation.** La collection `users` contient Alice (Lyon, 12 visites), Bob (Lyon, 3 visites) et Zoé (Nantes, aucune visite). Dans une tâche, sans aucune adresse, on cherche les habitants de Lyon venus au moins trois fois et dont le nom contient « bo ».

```php
use oihana\arango\enums\Arango ;

$users->list
([
    Arango::SEARCH => 'bo' ,
    Arango::FILTER => [ 'key' => 'visits' , 'op' => 'ge' , 'val' => 3 ] ,
    Arango::FACETS => [ 'city' => 'Lyon' ] ,
    Arango::SORT   => '-visits' ,
    Arango::LIMIT  => 10 ,
]) ; // Bob
```

Chaque paramètre d'adresse a sa clé :

| Dans l'adresse | En PHP | Détails |
|---|---|---|
| `?filter={"key":"city","val":"Lyon"}` | `Arango::FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ]` | [Filtres](filter.md#en-php) |
| `?facets={"city":"Lyon,Nantes"}` | `Arango::FACETS => [ 'city' => [ 'Lyon' , 'Nantes' ] ]` | [Facettes](facets.md#en-php) |
| `?search=bo` | `Arango::SEARCH => 'bo'` | [Recherche](search/README.md) |
| `?sort=-visits` | `Arango::SORT => '-visits'` | [Tri](sort.md#en-php) |
| `?near={"key":"geo","latitude":47.2184,"longitude":-1.5536}` | `Arango::NEAR => [ 'key' => 'geo' , 'latitude' => 47.2184 , 'longitude' => -1.5536 ]` | [Tri par distance](sort.md#le-tri-par-distance-en-php) |
| `?limit=10&offset=20` | `Arango::LIMIT => 10 , Arango::OFFSET => 20` | [Lire des documents](../models/reading.md#les-options) |
| `?bounds=visits` | `bounds( [ Arango::BOUNDS => [ 'visits' ] ] )` | [Bornes](bounds.md#en-php) |
| `?facetCounts=city` | `facetCounts( [ Arango::FACET_COUNTS => [ 'city' ] ] )` | [Lire des documents](../models/reading.md#facetcounts--compter-par-valeur) |

### Ce que le contrôleur ne fait plus pour vous

| Le contrôleur… | Votre code… |
|---|---|
| décode le JSON de l'adresse, et répond `400` s'il est illisible | donne des tableaux PHP |
| ne demande que les documents actifs, sauf avec `?active=0` | passe `Arango::ACTIVE => true` si le modèle est `Arango::ACTIVABLE` ; sinon, les documents inactifs sont rendus aussi |
| applique sa limite par défaut, et un maximum | passe `Arango::LIMIT` ; sinon, toute la collection est lue |
| choisit le skin et la langue | passe `Arango::SKIN` et `Arango::LANG` |
| donne au modèle de quoi vérifier les permissions de l'utilisateur | passe `Arango::AUTHORIZER` si le résultat est destiné à un utilisateur |
| répond `400` quand le modèle refuse la demande | reçoit une `RequestValidationException`, de code `400` |

⚠ **Sans `Arango::AUTHORIZER`, aucune permission n'est vérifiée.** Un attribut réservé par `Field::REQUIRES` est rendu, et peut servir de filtre, de tri ou de borne. C'est voulu pour une tâche interne. Avant de montrer le résultat à quelqu'un, donnez une fonction qui dit ce qu'il a le droit de lire :

```php
$users->list
([
    Arango::AUTHORIZER => fn( string $permission ) :bool => in_array( $permission , $permissions , true ) ,
]) ;
```

`$permissions` est ici la liste des permissions de cet utilisateur. Voir [Comportement quand l'authorizer est absent](../projection.md#comportement-quand-lauthorizer-est-absent).

## Tableau comparatif

| Critère | `?search=` | `?filter=` | `?facets=` |
|---|---|---|---|
| **But** | « contient » multi-champs | interrogation fine d'un champ | facettes d'UI + relations |
| **Cible** | plusieurs champs déclarés (`searchable`) | un champ scalaire `doc.x` (+ chemins `a.b`, expansion `champ[*].sub`, `match`) | FIELD, IN (tableau), EDGE/JOIN, complexes, AGGREGATE |
| **Syntaxe** | `?search=marc,marco` (CSV de termes) | explicite `{ "key","op","val","alt" }` | compacte par clé `{ "<facette>": <valeur> }` |
| **Opérateur** | toujours `LIKE %terme%` (insensible à la casse) | tout `FilterComparator`/`FilterArrayComparator` | les mêmes (réutilisés) |
| **Combinaison interne** | OR sur (chaque terme × chaque champ) | ET/OU/NON imbriquables (`["and"/"or"/"not", …]`) | aucune — chaque facette est indépendante, toutes ANDées |
| **Déclaration modèle** | liste `searchable` | `AQL::FILTERS` → un `FilterType` par champ | `Arango::FACETS` → un `Facet::TYPE` par facette |
| **Whitelist** | champs `searchable` fixés | champs `FILTERS` typés | **clé non déclarée = refusée (`400`)** |
| **Relations (edge/join)** | non | **oui**, via un [chemin de relation](filter.md#filtrer-à-travers-les-relations-edges--joins--documents-imbriqués) (existence « a au moins un lié qui matche ») | **first-class** (existence, agrégats, facettes d'UI) |
| **Spécifiques** | — | dates (`now`/`tz`), `between`, `AT LEAST (n)`, alters `pluck`/`coalesce` | `between` (FIELD), `*_AGGREGATE`, alias `LIST*`, `Facet::PROPERTY` |

## Le socle commun

Au-delà des différences de surface, les trois reposent sur **les mêmes briques** — c'est ce qui rend l'API cohérente :

- **Même cible AQL.** Chacun produit un fragment du `FILTER` de `buildListQuery`, évalué sur `doc`, combiné par `&&`.
- **Même vocabulaire `op`** (pour filtres & facettes) : [`FilterComparator`](filter.md#opérateurs) (`eq/ne/gt/ge/lt/le/like/nlike/match/nmatch`) et `FilterArrayComparator` (`any.in/all.in/none.in…`). Aucun code maison ; un `op` inconnu d'une facette est refusé.
- **Même moteur `alt`** (filtres & facettes) : les helpers `alterExpression()` / `resolveAltSides()` enveloppent le champ comparé (`key`) et/ou la valeur (`val`, `val:true` = miroir) avec des fonctions AQL (`lower`, `trim`, `abs`, `dateDay`…). Le pendant *sortie* est [`Field::ALTERS`](../projection.md#transformer-la-valeur-projetée--fieldalters).
- **Mêmes binds.** Seules les **valeurs** sont liées (`@bind`) ; les valeurs utilisateur ne touchent jamais le texte AQL directement.
- **Même contrat de sécurité.** Seuls les `@bind` sont user-controlled ; l'`op` est whitelisté ; les clés/sous-champs venant de l'URL sont validés (`assertAttributeName`) ou whitelistés par déclaration.
- **Une facette qui ne se lit pas est refusée.** Une facette ou un sous-champ non déclaré, un opérateur inconnu, une valeur de la mauvaise forme répondent `400` — voir [Une facette qui ne se lit pas](facets.md#une-facette-qui-ne-se-lit-pas).

## Quand utiliser quoi

- **`?search`** — une **barre de recherche** unique « tape un mot » qui balaie quelques champs textuels (`name`, `firstName`, `email`…). Simple, large, sans configuration par requête.
- **`?filter`** — une **recherche avancée** : logique booléenne (ET/OU/NON), plages de dates avec fuseau, comparateurs fins sur un champ précis — **y compris à travers une relation** (`location.name`, `employee[*].salary` : « a au moins un lié qui matche »).
- **`?facets`** — des **facettes d'UI** (cases à cocher multi-valeurs) et les **agrégats** sur relations (« moyenne des reliés ≥ … », comptages) ; pour une simple condition booléenne sur un document lié, préfère `?filter`.

### La même intention, exprimée de plusieurs façons

```
# « contient "marc" dans un champ textuel »          → ?search
?search=marc
# → (LIKE(doc.name,@s,true) || LIKE(doc.firstName,@s,true) || …)

# « le nom vaut exactement "marc" »                   → ?filter
?filter={"key":"name","op":"eq","val":"marc"}
# → doc.name == @v

# « mot-clé cuisine OU jardin » (multi-sélection)     → ?facets
?facets={"keywords":"cuisine,jardin"}
# → (@k0 IN doc.keywords || @k1 IN doc.keywords)

# « lié à l'org 1234 » (facette d'UI, multi-valeurs)  → ?facets
?facets={"location":1234}
# → LENGTH(FOR v IN INBOUND doc orgs_places FILTER v._key==@v RETURN 1) > 0

# « dont l'org liée s'appelle "Acme" » (relation)     → ?filter (chemin de relation)
?filter={"key":"location.name","val":"Acme"}
# → LENGTH(FOR v IN INBOUND doc orgs_places FILTER v.name==@v LIMIT 1 RETURN 1) > 0
```

## Classer par distance

Aucun des trois ne met la liste dans l'ordre. Pour classer les documents du plus proche au plus loin d'un point, voir [Tri par distance](sort.md#tri-par-distance-near).

## Voir aussi

- [Recherche `?search=`](search/README.md) — la recherche multi-champs `LIKE`.
- [Recherche View (ArangoSearch)](search/overview.md) — le `?search=` classé par pertinence (View déclarée au modèle).
- [Filtres `?filter=`](filter.md) — comparateurs, `alt`, ET/OU/NON, dates, `between`, `AT LEAST`, `distance`.
- [Facettes `?facets=`](facets.md) — catalogue des types (FIELD/IN/EDGE/JOIN/complexes/agrégats).
- [Filtrage interne `AQL::CONDITIONS`](filter-internal.md) — conditions serveur-only (jamais exposées à l'URL).
- [Tri `?sort=` / `?near=`](sort.md) — *whitelist* `SORTABLE`, permission de tri, tri par distance.
- [ArangoSearch (vues)](../clients/arangosearch.md) — full-text avancé (analyseurs, scoring) ; à distinguer du `?search` simple.
- [Lire des documents](../models/reading.md) — la requête de liste, ses options et ses pages.
