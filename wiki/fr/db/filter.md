# Filtres HTTP `?filter=`

> `?filter=` est l'un des trois leviers de filtrage d'un modèle. Pour la vue d'ensemble (différences et socle commun avec [`?search=`](search/README.md) et [`?facets=`](facets.md), « quand utiliser quoi »), voir [**Recherche & filtrage**](search-and-filtering.md).

Le framework expose un système de filtrage déclaratif sur les routes `GET` adossées à un modèle [`Documents`](../models.md). Le client envoie son intention sous forme de JSON dans le paramètre URL `?filter=`, le framework la convertit en une clause `FILTER` AQL avec *bind variables*, et l'exécute sur la collection cible.

Cette page documente :

1. L'[appel en PHP](#en-php), puis la **syntaxe URL** du paramètre `?filter=`.
2. Les **opérateurs** et **types de filtres** disponibles.
3. Les **transformations `alt`** appliquées à la valeur avant comparaison (catalogue complet par type).
4. Les **conditions complexes** (tableau, AND/OR, imbrication).
5. La **déclaration côté DI** (`AQL::FILTERS` sur un modèle).
6. Les **bonnes pratiques** et pièges (index, performance).

Pour le filtrage **serveur-only** (jamais exposé à l'URL — champs sensibles, conditions internes), voir [Filtrage interne `AQL::CONDITIONS` + `AQL::BINDS`](filter-internal.md).

> Chaque parcours d'arêtes écarte aussi les documents supprimés (`FILTER <sommet> != null`) ; les exemples de cette page l'omettent. Voir [Une arête vers un document supprimé](../edges-joins-projection.md#une-arête-vers-un-document-supprimé).

## En PHP

Un filtre ne vient pas toujours d'une adresse : votre code peut le donner lui-même au modèle.

**La situation.** La collection `users` contient Alice (Lyon, 12 visites), Bob (Lyon, 3 visites) et Zoé (Nantes, aucune visite). Le modèle `$users` déclare `city` et `visits` dans `AQL::FILTERS`. On cherche les utilisateurs de Lyon.

Dans l'adresse :

```
?filter={"key":"city","val":"Lyon"}
```

Dans votre code :

```php
use oihana\arango\enums\Arango ;

$users->list( [ Arango::FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ] ] ) ; // Alice et Bob
```

Les deux produisent le même filtre :

```aql
FILTER doc.city == @value
```

**Le tableau PHP est le JSON de l'adresse, une fois décodé.** Tous les exemples JSON de cette page s'écrivent donc de la même façon en PHP, avec les mêmes règles et les mêmes refus. Pour en combiner plusieurs, voir [Plusieurs conditions en PHP](#plusieurs-conditions-en-php).

- **Donnez un tableau, pas un texte JSON.** Un texte lève une `RequestValidationException`, de code `400`.
- **Respectez le type de l'attribut.** `'val' => '12'` ne trouve pas Alice, dont les visites valent le nombre `12`. Convertissez d'abord une valeur lue dans un formulaire.
- **Une date se donne en texte ou avec un objet `DateTime`** : voir [Une date en PHP](#une-date-en-php).
- **`get()` et `exist()` ne lisent pas `Arango::FILTER`.** Le tableau des [réglages communs](../models/reading.md#les-réglages-communs) dit quelle méthode lit quelle option.

Votre code appelle le modèle sans passer par le contrôleur : voir [ce qui est alors à sa charge](search-and-filtering.md#appeler-le-modèle-depuis-votre-code).

### Une date en PHP

**La situation.** Les mêmes utilisateurs ont une date d'inscription, `created`, que la bibliothèque écrit en entier, et une date de naissance, `birthDate`, rangée en **jour seul**. Le modèle déclare les deux avec `FilterType::DATE`. On cherche les inscrits depuis le 1er juin.

| Nom | `created` | `birthDate` |
|---|---|---|
| Alice | `2026-05-20T10:00:00.000Z` | `1990-03-12` |
| Bob | `2026-06-01T00:00:00.000Z` | `1995-06-01` |
| Zoé | `2026-07-10T10:00:00.000Z` | `2001-09-30` |

Une date se donne en texte, ou avec un objet `DateTime` ou `DateTimeImmutable` :

```php
$since = new DateTimeImmutable( '2026-06-01' , new DateTimeZone( 'UTC' ) ) ;

$users->list( [ Arango::FILTER => [ 'key' => 'created' , 'op' => 'ge' , 'val' => $since ] ] ) ; // Bob et Zoé
```

L'objet est converti en texte, sous la forme des dates que la bibliothèque enregistre : en UTC, avec les millisecondes.

```aql
FILTER doc.created >= @value // "2026-06-01T00:00:00.000Z"
```

L'objet est accepté partout où une valeur l'est : `val`, `min`, `max`, une liste, un `match`, un paramètre de `alt`. Une [facette](facets.md#en-php) l'accepte aussi.

- ⚠ **Sur un jour seul, donnez le texte.** La base compare des textes, et `1995-06-01` passe avant `1995-06-01T00:00:00.000Z`. Pour les personnes nées depuis le 1er juin 1995, un objet ne trouve que Zoé, sans erreur. `$date->format( 'Y-m-d' )` trouve bien Bob et Zoé.
- **Précisez le fuseau de l'objet.** `new DateTime( '2026-06-01' )` prend celui de PHP. À Paris, c'est minuit heure de Paris, donc `2026-05-31T22:00:00.000Z`.
- **`tz` ne change pas un objet**, qui porte déjà son fuseau. Ce réglage ne sert qu'aux dates écrites en texte.
- **Ailleurs, écrivez le texte** : une valeur de `Arango::BINDS` ou le `Arango::VALUE` de `get()` ne sont pas convertis.

## Syntaxe URL

### Format de base

Chaque condition est un objet JSON aux quatre clés suivantes :

| Clé | Obligatoire | Description |
|---|---|---|
| `key` | oui | Nom du champ à filtrer (doit être présent dans `AQL::FILTERS` du modèle). |
| `val` | oui | Valeur de comparaison (scalaire ou tableau selon l'opérateur). |
| `op` | non | Opérateur (`eq` par défaut). |
| `alt` | non | Transformation appliquée à `doc.<key>` avant comparaison ; la forme objet `{key,val}` l'applique aussi à la valeur (voir plus bas). |

```
?filter={"key":"email","val":"john@example.com"}
```

Une seule condition est suffisante. Pour combiner plusieurs conditions, voir [Conditions complexes](#conditions-complexes).

### URL encoding

Le JSON doit être URL-encodé. La plupart des clients HTTP le font automatiquement :

```bash
# Exemple cURL
curl 'https://api.example.com/users?filter=%7B%22key%22%3A%22email%22%2C%22val%22%3A%22john%40example.com%22%7D'
```

En PHP :

```php
$filter = [ 'key' => 'email' , 'val' => 'john@example.com' ] ;
$url    = '/users?filter=' . urlencode( json_encode( $filter ) ) ;
```

### Le pipeline

```
URL ?filter={"key":"email","val":"john"}
  → décodage JSON
  → validation contre AQL::FILTERS (whitelist par clé)
  → résolution du FilterType pour la clé
  → application de l'alt si présent
  → génération du prédicat AQL : FILTER LOWER(doc.email) == @email
  → ajout du bind : { email: 'john' }
  → exécution
```

Toute clé absente de `AQL::FILTERS` est **refusée** : `400`, `The filter key "pays" is not filterable.` — la clé n'atteint jamais l'AQL (aucune injection possible sur un champ non whitelisté), et le client l'apprend à la première requête. Elle était autrefois ignorée en silence, voir [Ce qui est refusé](#ce-qui-est-refusé-et-ce-qui-rend-null).

## Opérateurs

Les valeurs de `op` sont définies par l'enum `FilterComparator`.

| `op` | Sémantique | Sortie AQL équivalente |
|---|---|---|
| `eq` (défaut) | Égal à | `doc.x == @val` |
| `ne` | Différent de | `doc.x != @val` |
| `gt` | Supérieur à | `doc.x > @val` |
| `ge` | Supérieur ou égal | `doc.x >= @val` |
| `lt` | Inférieur à ([une valeur absente ne répond pas](#une-valeur-absente-nest-sous-aucun-maximum)) | `(doc.x > null && doc.x < @val)` |
| `le` | Inférieur ou égal (idem) | `(doc.x > null && doc.x <= @val)` |
| `like` | Correspondance avec *wildcards* (`%`, `_`) | `LIKE(doc.x, @val, false)` |
| `sw` | Commence par (préfixe **littéral**, sans wildcard) | `STARTS_WITH(doc.x, @val)` |
| `nsw` | Ne commence pas par | `!(STARTS_WITH(doc.x, @val))` |
| `ew` | Finit par (suffixe **littéral**, sans wildcard) | `RIGHT(doc.x, CHAR_LENGTH(@val)) == @val` |
| `new` | Ne finit pas par | `!(RIGHT(doc.x, CHAR_LENGTH(@val)) == @val)` |
| `contains` | Contient la sous-chaîne (littérale) | `CONTAINS(doc.x, @val)` |
| `ncontains` | Ne contient pas | `!(CONTAINS(doc.x, @val))` |
| `regex` | Correspond à l'expression régulière | `REGEX_TEST(doc.x, @val)` |
| `nregex` | Ne correspond pas à l'expression régulière | `!(REGEX_TEST(doc.x, @val))` |
| `in` | Dans la liste fournie | `doc.x IN @val` |
| `nin` | Pas dans la liste | `doc.x NOT IN @val` |
| `between` | Plage inclusive (clés `min`/`max` au lieu de `val`) | `(doc.x >= @min && doc.x <= @max)` |
| `distance` | Rayon géo (type `geo` ; `val` = point, `min`/`max` = rayon en mètres) | `(DISTANCE(doc.geo.latitude, doc.geo.longitude, @lat, @lng) >= 0 && DISTANCE(…) <= @max)` |

> **Deux façons d'écrire une comparaison.** La plupart des opérateurs s'écrivent **entre** le champ et la valeur, comme en maths : `doc.price > @val`. Quelques-uns ne le peuvent pas — AQL les écrit comme des fonctions, le nom devant et les deux opérandes à l'intérieur : `STARTS_WITH(doc.name, @val)`. Ce sont `sw`, `ew`, `contains`, `regex` et leurs négations.
>
> **Elles comparent au pied de la lettre.** Avec `like`, le caractère `%` veut dire « n'importe quoi » : `"AC%"` trouve tout ce qui commence par `AC`. Avec `sw`, `%` n'est qu'un pourcent ordinaire. Rien à échapper, donc — mais rien à joker non plus.
>
> **`ew` est fabriqué**, parce qu'AQL n'a pas de fonction « finit par » : on prend les N derniers caractères du champ, N étant la longueur de la valeur cherchée, et on les compare — `RIGHT(doc.x, CHAR_LENGTH(@val)) == @val`.
>
> **Pour ignorer les majuscules**, applique `lower` des deux côtés à la fois grâce au *miroir* `alt` : `{"op":"sw","alt":{"key":"lower","val":true}}` → `STARTS_WITH(LOWER(doc.x), LOWER(@val))`. Vaut pour `sw`, `ew` et `contains` — mais **pas** pour `regex`, voir juste en dessous.
>
> ⚠️ **Un opérateur ne s'applique pas à tous les types de champ.** « Commence par » ne veut
> rien dire pour un nombre : les formes fonction (`sw`, `nsw`, `ew`, `new`, `contains`,
> `ncontains`, `regex`, `nregex`) ne valent que sur un filtre `string`. `between` vaut pour
> `string`, `number` et `date` ; `distance` pour `geo`. **Les douze autres** (`eq`, `ne`,
> `gt`, `ge`, `lt`, `le`, `in`, `nin`, `like`, `nlike`, `match`, `nmatch`) valent partout.
> Employé hors de son terrain, un opérateur est **refusé** — voir
> [ci-dessous](#ce-que-reçoit-un-client-qui-se-trompe).

> `regex` teste une **expression régulière** (ICU). La valeur est **bindée** (`@val`) : aucune injection AQL possible. Pour l'insensibilité à la casse, préfixe ton motif d'un flag *inline* `(?i)` (ex. `"(?i)^eka.*on$"`) — ne passe **pas** par le miroir `alt`, qui abaisserait aussi les classes de caractères (`[A-Z]`). ⚠️ Un motif fourni par le client peut être coûteux (*ReDoS*) : valide/limite-le côté application si l'entrée n'est pas de confiance.
>
> **Formes négatives** : chaque opérateur fonction a sa négation préfixée `n` qui enveloppe la forme positive dans `!( … )` : `nsw` (ne commence pas par), `new` (ne finit pas par), `ncontains` (ne contient pas), `nregex` (ne correspond pas). Ex. `{"op":"ncontains","val":"mele"}` → `!(CONTAINS(doc.x, @val))`.

Exemples :

```
?filter={"key":"status","val":"closed","op":"ne"}
?filter={"key":"price","val":100,"op":"gt"}
?filter={"key":"name","val":"%john%","op":"like"}
?filter={"key":"name","val":"eka","op":"sw"}            // STARTS_WITH(doc.name, "eka")
?filter={"key":"name","val":"leon","op":"ew"}           // RIGHT(doc.name, CHAR_LENGTH("leon")) == "leon"
?filter={"key":"name","val":"mele","op":"contains"}     // CONTAINS(doc.name, "mele")
?filter={"key":"name","val":"(?i)^eka.*on$","op":"regex"} // REGEX_TEST(doc.name, "(?i)^eka.*on$")
?filter={"key":"role","val":["admin","owner"],"op":"in"}
```

### Une valeur absente n'est sous aucun maximum

Pour ArangoDB, `null` est plus petit que tout : `doc.width <= 1000` est vrai d'un document sans largeur. Un filtre qui ne donne qu'un **maximum** — `lt`, `le`, un `between` sans `min` — demande donc aussi une valeur :

```jsonc
{"key":"width","op":"le","val":1000}
// FILTER (doc.width > null && doc.width <= @val)
```

| Document | `le 1000` | `not` de `le 1000` | `eq null` |
|---|---|---|---|
| `{ "width": 800 }` | ✓ | ✗ | ✗ |
| `{ "width": 4000 }` | ✗ | ✓ | ✗ |
| `{ "width": null }`, `{ }` | ✗ | ✓ | ✓ |

- **Partout où une comparaison est écrite** : un nombre, une date, un texte, un sous-document, une relation, une jointure, et les [facettes](facets.md#opérateurs-op).
- **Dans une liste, élément par élément** : `any.lt`, `all.le`, `none.lt`, leur forme `quant` et les conditions d'un `match` comptent un élément sans valeur comme un élément qui **n'est pas** sous le maximum. `all.le` écarte donc une liste qui en contient un, et `none.lt` la garde.
- **La négation garde les documents sans valeur** : la condition est fausse pour eux, son contraire est vrai. Pour les écarter aussi, préférer `gt` ou `ge`.
- **`{"op":"le","val":null}` ne rend rien** : rien n'est au plus « rien ». Les documents sans valeur se demandent avec `{"key":"width","val":null}`.
- **`ne` et `nin` ne changent pas** : un document sans valeur est bien « différent de 800 ».

**Avec un `alt`, c'est la valeur transformée qui compte.** `["coalesce",0]` donne `0` à un document sans largeur : il répond à `le 1000`, comme demandé. Attention, plusieurs fonctions d'AQL transforment d'elles-mêmes une valeur absente : `lower`, `upper` et `trim` en rendent un texte vide, `round`, `floor`, `abs` et `count` rendent `0`. Un document sans nom répond donc à `{"key":"name","op":"lt","val":"m","alt":"lower"}`. Pour l'écarter, ajouter `{"key":"name","op":"ne","val":null}`.

La condition s'écrit `> null` plutôt que `!= null` : un index la lit comme le début de la plage, et ne parcourt pas les documents sans valeur.

### Opérateur `between` (plage)

`between` compare un champ à une **plage inclusive** via les clés **`min`** et **`max`** (pas de `val`). Disponible pour les types **number**, **string** et **date** :

```jsonc
{"key":"price","op":"between","min":10,"max":50}
// FILTER (doc.price >= @min && doc.price <= @max)
```

**Omission de borne — la sémantique dépend du type :**
- **number / string** : la borne omise est **abandonnée** → comparaison unilatérale.
  ```jsonc
  {"key":"price","op":"between","max":50}   // FILTER (doc.price > null && doc.price <= @max)
  {"key":"price","op":"between","min":10}   // FILTER doc.price >= @min
  ```
- **date** : la borne omise vaut **la date courante** (`now`) → la plage reste bilatérale.
  ```jsonc
  {"key":"created","op":"between","min":"2024-01-01"}
  // FILTER (doc.created >= @min && doc.created <= DATE_ISO8601(DATE_NOW()))
  ```

**Fuseau (`tz`)** : pour une date, le `tz` du JSON s'applique **aux deux bornes** :
```jsonc
{"key":"created","op":"between","min":"2024-01-01","max":"2024-12-31","tz":"Europe/Paris"}
// FILTER (doc.created >= DATE_LOCALTOUTC(@min,@tz) && doc.created <= DATE_LOCALTOUTC(@max,@tz))
```

Un fuseau inconnu répond `400`, avec son nom dans le message ; un fuseau vide (`null`, `""`) n'est pas un fuseau.

**Aucune borne — aucune contrainte.** Un widget de plage laissé vide n'exprime rien, donc `between` n'émet **aucune clause** et le filtre est simplement retiré :

```jsonc
{"key":"price","op":"between"}                     // aucune clause
{"key":"price","op":"between","min":null,"max":null} // aucune clause — identique
```

> ⚠ **Une borne est une VALEUR, pas une clé.** Les deux écritures ci-dessus veulent dire la même chose : ne rien remplir. `{"min":null}` n'est pas une borne, et une borne `null` à côté d'une vraie n'en ajoute pas une seconde — `{"min":10,"max":null}` reste une comparaison unilatérale.
>
> Sur une **date**, le défaut « jusqu'à maintenant » ne s'applique que si **au moins une** vraie borne est donnée : sans aucune, il n'y a rien à compléter.

Le champ comparé reste compatible `alt` (ex. `"alt":"abs"` → `(ABS(doc.price) >= @min && …)`).

### Opérateur `distance` (géolocalisation)

Réservé au type [`FilterType::GEO`](#types-de-filtres). Il filtre les documents par leur **distance** (en mètres) à un point de référence. La valeur `val` porte le **point** au format Schema.org `GeoCoordinates` (`{ latitude, longitude }`, alias courts `lat`/`lng`/`lon` acceptés) ; le **rayon** réutilise les clés **`min`/`max`** — exactement comme `between` :

```jsonc
// dans un rayon de 5 km
{"key":"geo","op":"distance","val":{"latitude":48.8566,"longitude":2.3522},"max":5000}
// FILTER (DISTANCE(doc.geo.latitude, doc.geo.longitude, @lat, @lng) >= 0 && DISTANCE(…) <= @max)
```
```jsonc
// anneau entre 1 km et 5 km
{"key":"geo","op":"distance","val":{"latitude":48.8566,"longitude":2.3522},"min":1000,"max":5000}
// FILTER (DISTANCE(...) >= @min && DISTANCE(...) <= @max)
```

`op` peut être omis (le type `geo` implique `distance`). **Un rayon est requis** : sans `min` ni `max` — ou avec des bornes nulles — la requête répond `400`, comme pour un autre opérateur, un point incomplet, ou une coordonnée ou un rayon qui n'est pas un nombre (`"5000"` est un texte). Un document **sans coordonnées ne répond jamais** : sa distance vaut `null`, qu'AQL classe sous tous les nombres ; la borne basse vaut donc `0` quand la requête n'en donne pas. Les sous-attributs lus sont `<key>.latitude` / `<key>.longitude` (Schema.org) ; `DISTANCE` opère sur deux scalaires, donc le prédicat est **index-accéléré** dès qu'un [`GeoIndex`](../clients/indexes.md) à deux champs couvre ces attributs. Voir le catalogue des [fonctions géospatiales](../aql/aql-functions-geo.md).

**À toute profondeur.** Un `geo` déclaré dans une sous-fiche se filtre avec la clé pointée, et compile la même chose sur la référence atteinte :

```jsonc
{"key":"address.geo","op":"distance","val":{"latitude":48.8566,"longitude":2.3522},"max":5000}
// FILTER (DISTANCE(doc.address.geo.latitude, doc.address.geo.longitude, @lat, @lng) >= 0 && DISTANCE(…) <= @max)
```

> **Filtrer ≠ trier.** `distance` garde les documents d'un rayon, sans les ordonner. Pour les classer du plus proche au plus loin, voir [Tri par distance](sort.md#tri-par-distance-near).

## Types de filtres

Chaque champ filtrable est typé via `FilterType::*` dans la déclaration `AQL::FILTERS` du modèle. Le type **détermine** comment la valeur est validée et quel sous-ensemble des `alt` est compatible.

| Type | Validation côté serveur | Opérateurs utiles | Exemples d'`alt` compatibles |
|---|---|---|---|
| `FilterType::STRING` | Chaîne non vide | `eq`, `ne`, `like`, `in`, `nin` | `lower`, `upper`, `trim`, `substring`, `length`, `md5` |
| `FilterType::NUMBER` | Entier ou réel | `eq`, `ne`, `gt`, `ge`, `lt`, `le`, `in`, `nin` | `abs`, `rnd`, `ceil`, `floor` |
| `FilterType::DATE` | ISO 8601 ou timestamp Unix ms | `eq`, `ne`, `gt`, `ge`, `lt`, `le` | `dateYear`, `dateMonth`, `dateDayOfWeek`, `dateFormat` |
| `FilterType::BOOL` | `true` / `false` ; `null` = les documents sans valeur. Tout le reste, `"true"` et `1` compris : `400` | `eq`, `ne` | Aucun (booléen non transformable) |
| `FilterType::ARRAY` | Tableau JSON | `eq`, `in`, `nin` ; opérateurs quantifiés | `count`, `length`, `first`, `last`, `sum`, `avg` |
| `FilterType::GEO` | Objet `{ latitude, longitude }` (Schema.org) | `distance` (`val` = point, `min`/`max` = rayon m) | Aucun (voir [opérateur `distance`](#opérateur-distance-géolocalisation)) |
| `FilterType::VIRTUAL` | Aucune clause AQL émise | — | Cas spécial : voir [filter-internal.md](filter-internal.md) |

```php
// Déclaration côté DI
AQL::FILTERS =>
[
    Prop::ACTIVE     => FilterType::BOOL   ,
    Prop::CLIENT_ID  => FilterType::STRING ,
    Prop::CREATED    => FilterType::DATE   ,
    Prop::IDENTIFIER => FilterType::STRING ,
    Prop::PRICE      => FilterType::NUMBER ,
    Prop::VALUES     => FilterType::ARRAY  ,
]
```

## Transformations `alt`

La clé `alt` applique une fonction AQL à `doc.<key>` **avant** la comparaison. C'est l'équivalent HTTP des [fonctions AQL côté PHP](../aql/aql-functions-strings.md) — mais exposé sous forme de chaîne courte.

### Syntaxes supportées

```jsonc
// Fonction simple sans paramètre
{"key":"name","val":"john","alt":"lower"}
// FILTER LOWER(doc.name) == "john"

// Fonction avec paramètres
{"key":"code","val":"ABC","alt":["substring", 0, 3]}
// FILTER SUBSTRING(doc.code, 0, 3) == "ABC"

// Chaîne de fonctions (de gauche à droite, inner to outer)
{"key":"email","val":"john","alt":["trim","lower"]}
// FILTER LOWER(TRIM(doc.email)) == "john"

// Chaîne mixte (fonctions paramétrées + fonctions simples)
{"key":"code","val":"ABC","alt":["trim",["substring",0,3],"upper"]}
// FILTER UPPER(SUBSTRING(TRIM(doc.code), 0, 3)) == "ABC"
```

L'ordre d'évaluation est **inner-to-outer** : le premier élément du tableau est appliqué en premier, le dernier en dernier.

### ⚠ Un paramètre venu d'une requête est une **valeur**

**La situation.** Le paramètre d'une transformation partait directement dans le texte de la requête. Un client pouvait donc y refermer l'appel et écrire la suite lui-même :

```
?filter={"key":"name","alt":["split","a) RETURN doc //"]}
```

Depuis la **1.6.0**, un paramètre venu d'une requête n'est plus écrit dans la requête : il est **lié**, comme la valeur comparée l'a toujours été.

| | Ce qui part au serveur |
|---|---|
| le texte | `SPLIT(doc.name,@q_482913,0)` |
| les valeurs | `{ "q_482913" : "a) RETURN doc //" }` |

Le serveur lit d'abord la phrase — la grammaire est figée à ce moment-là — **puis** remplit le trou. Le contenu du trou ne peut plus en faire partie.

**Première conséquence : plus besoin de quoter.**

```jsonc
// avant — le paramètre partait brut, il fallait le quoter soi-même
{"key":"name","alt":["like","\"jean%\""]}

// maintenant — une valeur est une valeur
{"key":"name","alt":["like","jean%"]}
```

**Seconde conséquence : un paramètre ne peut plus désigner un champ.**

| Demandé depuis une URL | Résultat |
|---|---|
| `alt:["like","doc.pattern"]` | cherche le **texte** `doc.pattern`, pas le champ |

Comparer un champ à un autre champ reste possible — c'est une décision de modèle, pas de requête. Côté code, on signe la chaîne avec `trustedAlt()`.

**La situation.** Chaque fiche range un nom et le modèle qu'il doit suivre. On ne veut que les fiches dont le nom suit son modèle.

| `_key` | `name` | `pattern` |
|---|---|---|
| `p1` | `Alice` | `A%` |
| `p2` | `Bob` | `A%` |

```php
use function oihana\arango\db\helpers\trustedAlt;

$this->injectFilter( $init , 'name' , true , alt: trustedAlt( [ 'like' , 'doc.pattern' ] ) ) ;
// FILTER LIKE(doc.name,doc.pattern) == @value   → p1
```

`like` répond `true` ou `false` : la valeur à comparer est donc `true`. Avec `false`, on obtient `p2`.

`alt` accepte ici toutes les formes de cette page : `'lower'`, `[ 'left' , 3 ]`, une liste de fonctions, ou un objet pour les deux côtés. Sans signature, leurs paramètres sont liés comme ceux d'une requête.

- ⚠ **Ne signez jamais une chaîne reçue d'un client.** Ses paramètres seraient écrits tels quels dans la requête.

Une **liste** et un **objet** sont liés comme un texte, en entier : `["push",["a","b"]]` donne `PUSH(doc.tags,@q_482913)`.

**Ce qui n'est pas lié, et pourquoi.** Deux entrées contrôlent leur paramètre, puis l'écrivent elles-mêmes :

| Entrée | Ce qu'elle accepte |
|---|---|
| `percentile` | une position, et l'un de deux noms de méthode |
| `pluck` | un nom d'attribut |

Les nombres, les booléens et `null` ne sont pas liés non plus : ils ne peuvent pas porter d'AQL.

**Où s'applique la règle.** Partout où une requête peut fournir une chaîne : `?filter=` (des deux côtés, plus les filtres de date et l'expansion `[*]`), `?group={"alt":…}`, et l'objet `{op,val,alt}` de [`?facets=`](facets.md) — y compris quand il **remplace** un `alt` déclaré sur la facette. Une chaîne déclarée dans ton code (`Field::ALTERS`, `Facet::ALT`) garde l'interpolation.

### Appliquer `alt` à la valeur (comparaison symétrique)

Par défaut, `alt` n'enveloppe que le **champ** (côté gauche) : `LOWER(doc.email) == @v`. La valeur reste brute — ce qui empêche, par exemple, une égalité insensible à la casse. La **forme objet** applique la transformation des **deux côtés** :

```jsonc
// Forme objet : une chaîne par côté
{"key":"email","val":"JEAN@X.COM","alt":{"key":"lower","val":"lower"}}
// FILTER LOWER(doc.email) == LOWER(@v)

// val:true → miroir : applique au côté valeur la même chaîne que le champ
{"key":"email","val":"JEAN@X.COM","alt":{"key":"lower","val":true}}
// FILTER LOWER(doc.email) == LOWER(@v)

// le miroir fonctionne aussi sur une chaîne de fonctions
{"key":"name","val":" John ","alt":{"key":["trim","lower"],"val":true}}
// FILTER LOWER(TRIM(doc.name)) == LOWER(TRIM(@v))

// chaque côté est indépendant : ici, seule la valeur est transformée
{"key":"email","val":"JEAN@X.COM","alt":{"val":"lower"}}
// FILTER doc.email == LOWER(@v)
```

Quand la **valeur est un tableau** (ex. `op:in`), la chaîne est appliquée à **chaque élément** via une projection inline, sans modifier le *bind* (qui reste le tableau complet) :

```jsonc
{"key":"category","op":"in","val":["TECH","NEWS"],"alt":{"key":"lower","val":true}}
// FILTER LOWER(doc.category) IN @v[* RETURN LOWER(CURRENT)]
```

> ⚠️ **Extracteurs vs normaliseurs.** Pour un **extracteur** (`dateYear`, `count`, `length`…), la valeur fournie est *déjà* la cible (`val:2024`) : gardez la forme chaîne `alt:"dateYear"` (côté champ seul). Pour un **normaliseur symétrique** (`lower`, `trim`, `abs`, `dateDay`…), utilisez la forme objet ou `val:true`. C'est **vous** qui décidez via la forme — aucune classification automatique.

100 % rétrocompatible : les formes chaîne et tableau (`"lower"`, `["trim","lower"]`) continuent de n'agir que sur le champ.

### Sur les filtres imbriqués (expansion `[*]` et `match`)

> 🚨 **Un sous-champ que la liste ne déclare pas est refusé**, dans la forme directe comme dans le `match` : `400`, `The filter key "zzz" is not filterable at "attachments[*]".` La forme directe (`attachments[*].zzz`) compilait autrefois `CURRENT.zzz == @v` sans rien vérifier et répondait une page vide en `200`. **Une liste déclarée sans sous-filtres reste libre** : il n'y a rien à vérifier, dans les deux formes.

`alt` s'applique aussi **à l'intérieur** des expansions de tableau. Pour une clé `champ[*].sousChamp`, il enveloppe la condition inline `CURRENT.<sousChamp>` (et sa valeur) :

```
?filter={"key":"contactPoint[*].email","val":"ADMIN@ACME.COM","alt":{"key":"lower","val":true}}
// LENGTH(doc.contactPoint[* FILTER LOWER(CURRENT.email) == LOWER(@v)]) > 0
```

Pour une condition `match` (plusieurs sous-champs sur le même élément), `alt` s'applique **globalement à tous les sous-champs** (même règle que les facettes complexes) :

```
?filter={"key":"additionalProperty[*]","match":{"propertyID":"X","value":"Y"},"alt":{"key":"lower","val":true}}
// LENGTH(doc.additionalProperty[* FILTER LOWER(CURRENT.propertyID) == LOWER(@0) && LOWER(CURRENT.value) == LOWER(@1)]) > 0
```

Les feuilles des traversées **edge / join / document** (`vendeur.nom`, etc.) héritent déjà de `alt` via le filtre plat sous-jacent. La **clé de jointure structurelle** (`j.id == doc.x`) reste, elle, **brute**.

### Catalogue par catégorie

> Pour la signature et la sémantique détaillée de chaque fonction, voir les pages [Fonctions de chaînes](../aql/aql-functions-strings.md), [Fonctions de dates](../aql/aql-functions-dates.md), [Fonctions numériques](../aql/aql-functions-numerics.md), [Fonctions de tableaux](../aql/aql-functions-arrays.md). Cette page liste leurs versions exposées côté URL.

La plupart des paramètres sont optionnels et retombent sur un défaut. Quatre ne le sont pas,
signalés **(requis)** dans les tables ci-dessous.

Trois attendent un second opérande qu'AQL ne peut pas inventer — il n'existe ni « position de
rien », ni « similarité avec rien », ni « distance à rien ». Omis, `position`, `cosSimilarity` et
`levenshtein` **refusent** par une `ValidationException` nommant la fonction et l'opérande :

```
?filter={"key":"name","alt":["levenshtein"],"op":"le","val":2}
→ The "levenshtein" function requires a comparison value.
```

C'est délibérément bruyant. Se taire reviendrait à laisser la transformation disparaître et la
comparaison changer de sens sans le dire : `LEVENSHTEIN_DISTANCE(doc.name,"Doe") <= 2` devient
`doc.name <= 2`, une réponse bien formée, en `200`, qui ne matche rien.

Le quatrième, `pluck`, refuse lui aussi par une `ValidationException`, mais par son garde-fou de
nom d'attribut — son paramètre est un **nom de champ**, pas une valeur, et la chaîne vide n'en est
pas un : `Invalid AQL attribute name: ""`.

#### Un nom que le catalogue ne porte pas est **refusé**

Un nom de fonction est un identifiant fermé : il figure dans les tables ci-dessous, ou il n'existe
pas. Un nom inconnu ne demandait rien d'utile — il **disparaissait**, et la comparaison se faisait
sur le champ brut.

La situation : le client veut les rendez-vous de la semaine ISO 34, et se trompe de nom
(`dateIsoWeek` s'écrit en entier).

```
?filter={"key":"startDate","val":34,"alt":"iw"}
```

| | Réponse |
|---|---|
| Avant | `doc.startDate == @v` — **aucune date n'est jamais égale à `34`** : page vide, `200`, aucun indice |
| Maintenant | `400` — `The alt function "iw" is not supported.` |

**Chaque maillon** d'une chaîne est vérifié, pas seulement le premier :
`["trim",["substring",0,3],"lowr"]` est refusé sur `lowr`. Les formes qui ne nomment aucune
fonction le sont aussi : `"alt":[]`, `"alt":""`, `"alt":42`.

Selon qui a écrit la chaîne, ce n'est pas la même faute — et ce n'est donc pas la même réponse :

| Origine de la chaîne | Réponse |
|---|---|
| Une requête (`?filter=`, `?group=`, `?facets=`) | `400` — le client corrige son URL |
| Une déclaration de modèle (`Field::ALTERS`, `Field::WHEN`, `Facet::ALT`, une entrée de `AQL::FILTERS`) | `500` — c'est le code qui est faux, aucune URL ne le corrigera |

> ⚠️ **Une position échappe à la vérification.** Dans `["trim","lowr","lower"]`, le deuxième
> élément est lu comme un **paramètre** de `trim` — exactement comme dans le `["trim","-"]`
> légitime, qui veut dire « enlève les tirets ». Les deux écritures sont rigoureusement
> identiques, donc une faute de frappe à cette place reste silencieuse : elle devient un
> paramètre, et la fin de la chaîne est jetée. Écris la chaîne avec ses maillons imbriqués —
> `["trim",["substring",0,3],"lower"]` — et chaque maillon redevient vérifiable.

Une **clé** inconnue suit la même règle : `400`, la clé nommée, et le chemin sous lequel elle a été
cherchée quand elle est imbriquée. Elle était ignorée en silence, au motif qu'elle renvoyait « *plus*
de résultats, jamais un résultat faux » — faux dès qu'un `limit` tronque : la page qui revient alors
est la première du fichier, pas celle qu'on a demandée.

#### Chaînes

| `alt` | Effet | Paramètres |
|---|---|---|
| `lower` | Minuscules | — |
| `upper` | Majuscules | — |
| `trim` | Supprime les espaces des deux côtés | `type` optionnel (0=both, 1=left, 2=right) |
| `ltrim` | Supprime à gauche | `chars` optionnel |
| `rtrim` | Supprime à droite | `chars` optionnel |
| `substring` | Sous-chaîne | `start`, `length` (optionnel) |
| `left` | N caractères de gauche | `length` |
| `right` | N caractères de droite | `length` |
| `concat` | Concatène | `...strings` |
| `concatSeparator` | Concatène avec séparateur | `separator`, `...strings` |
| `length` | Longueur de la chaîne | — |
| `charLength` | Nombre de caractères (UTF-8) | — |
| `contains` | Contient la sous-chaîne | `search`, `caseInsensitive` |
| `startsWith` | Commence par | `prefix` |
| `findFirst` | Position de la première occurrence (`-1` si absente) | `search`, `start`, `end` — tout le texte par défaut |
| `findLast` | Position de la dernière occurrence (`-1` si absente) | `search`, `start`, `end` — tout le texte par défaut |
| `split` | Découpe en tableau | `separator`, `limit` |
| `md5` / `sha1` / `sha256` / `sha512` | *Hash* hexadécimal | — |
| `fnv64` | Empreinte hexadécimale | — |
| `toBase64` | Encode en Base64 | — |
| `toHex` | Encode en hexadécimal | — |
| `encodeURIComponent` | Encode pour URL | — |
| `soundex` | Empreinte phonétique anglais | — |
| `levenshtein` | Distance de Levenshtein | `compare` **(requis)** |

Le `limit` de `split` est optionnel, et l'omettre découpe la valeur entière :
`["split", ","]` sur `"a,b,c"` rend `["a","b","c"]`. Une limite explicite est transmise telle
quelle — y compris `0`, qu'AQL lit comme « ne garde rien » : `["split", ",", 0]` rend `[]`.

#### Numériques

| `alt` | Effet | Paramètres |
|---|---|---|
| `abs` | Valeur absolue | — |
| `ceil` | Arrondi supérieur | — |
| `floor` | Arrondi inférieur | — |
| `rnd` | Arrondi | — |
| `sqrt` | Racine carrée | — |
| `pow` | Puissance | `exponent` |
| `exp` / `exp2` | Exponentielle | — |
| `log` / `log10` / `log2` | Logarithmes | — |
| `sin` / `cos` / `tan` | Trigonométrie | — |
| `asin` / `acos` / `atan` | Trigonométrie inverse | — |
| `atan2` | Arc tangente à 2 arguments | `x` |
| `cosSimilarity` | Similarité cosinus entre deux tableaux | `y` **(requis)**, une liste de nombres |
| `deg` | Convertit radians → degrés | — |
| `rad` | Convertit degrés → radians | — |

#### Tableaux

| `alt` | Effet | Paramètres |
|---|---|---|
| `count` / `length` | Nombre d'éléments | — |
| `countDistinct` | Nombre d'éléments uniques | — |
| `sum` | Somme | — |
| `avg` | Moyenne | — |
| `min` / `max` | Min / Max | — |
| `median` | Médiane | — |
| `percentile` | Percentile | `position` (0-100, `50` par défaut), `method` (`rank` par défaut, ou `interpolation`) |
| `product` | Produit | — |
| `first` / `last` | Premier / dernier élément | — |
| `nth` | Élément à la position N | `position` |
| `pluck` | Projette un tableau d'objets sur un seul sous-champ | `champ` **(requis)** |
| `position` | Position d'une valeur | `search` **(requis)**, `returnIndex` |
| `reverse` | Inverse l'ordre | — |
| `sorted` | Trie | — |
| `sortedUnique` | Trie et déduplique | — |
| `unique` | Déduplique sans trier | — |
| `slice` | Extrait une portion | `start`, `length` |

##### `pluck` — agréger un champ d'un tableau d'objets

Les agrégats (`avg`, `sum`, `min`, `max`, `count`…) opèrent sur un tableau de **scalaires**. Mais une propriété est souvent un tableau d'**objets** (lignes de commande, mesures…). `pluck` projette ce tableau d'objets sur **un seul sous-champ** avant l'agrégat. Il s'appuie sur la projection inline native d'AQL `tableau[* RETURN CURRENT.<champ>]` — la cousine en lecture du filtre inline `[* FILTER …]`.

Chaîné à un agrégat, il permet par exemple de filtrer sur le **panier moyen** d'une commande dont les lignes sont des objets `{price, quantity}` :

```jsonc
// "commandes dont le prix moyen des lignes ≥ 100"
{"key":"items","op":"ge","val":100,"alt":[["pluck","price"],"avg"]}
// FILTER AVERAGE(doc.items[* RETURN CURRENT.price]) >= @v
```

Quelques variations, pour montrer la souplesse (on combine `pluck` avec n'importe quel agrégat) :

```jsonc
{"key":"items","op":"gt","val":1000,"alt":[["pluck","price"],"sum"]}    // CA total de la commande > 1000
{"key":"items","op":"le","val":5,"alt":[["pluck","quantity"],"max"]}    // aucune ligne de plus de 5 unités
{"key":"readings","op":"ge","val":18,"alt":[["pluck","temp"],"median"]} // température médiane des relevés ≥ 18
```

Le sous-champ peut être un **chemin d'objets imbriqués** (notation pointée), par ex. quand chaque ligne porte un sous-objet `offer` :

```jsonc
{"key":"items","op":"ge","val":100,"alt":[["pluck","offer.price"],"avg"]}
// FILTER AVERAGE(doc.items[* RETURN CURRENT.offer.price]) >= @v
```

> 🔒 Le nom du sous-champ (`price`, `offer.price`…) vient de l'URL : il est validé par [`assertAttributeName`](helpers.md#garde-anti-injection--isattributename--assertattributename) avant interpolation — un nom dangereux fait échouer le filtre, rien n'atteint l'AQL. *(Un sous-champ qui est lui-même un tableau — `offers[*].price` — n'est pas encore géré.)*

#### Dates

| `alt` | Effet | Paramètres |
|---|---|---|
| `dateYear` / `dateMonth` / `dateDay` | Composant de date | — |
| `dateHour` / `dateMinute` / `dateSecond` / `dateMillisecond` | Composant de temps | — |
| `dateDayOfWeek` | Jour de la semaine (0-6, dimanche=0) | — |
| `dateDayOfYear` | Jour de l'année (1-366) | — |
| `dateDaysInMonth` | Nombre de jours dans le mois | — |
| `dateIsoWeek` | Semaine ISO (1-53) | — |
| `dateIsoWeekYear` | Année de la semaine ISO | — |
| `dateQuarter` | Trimestre (1-4) | — |
| `dateLeapYear` | Année bissextile | — |
| `dateAdd` | Ajoute une durée | `amount`, `unit` |
| `dateSubtract` | Soustrait une durée | `amount`, `unit` |
| `dateDiff` | Différence entre deux dates | `date2`, `unit` |
| `dateTrunc` | Tronque à l'unité | `unit` |
| `dateFormat` | Formate la date | `format`, `useUTC` |
| `dateISO8601` | Format ISO 8601 | — |
| `dateTimeStamp` | Timestamp Unix (ms) | — |
| `dateLocalToUTC` / `dateUTCToLocal` | Conversion de fuseau | `timezone` |
| `yesterday` / `tomorrow` | Date relative | — |

Unités acceptées par `dateAdd`, `dateSubtract`, `dateDiff`, `dateTrunc` : `year`, `month`, `week`, `day`, `hour`, `minute`, `second`, `millisecond` (correspondent à l'enum `DateUnit`).

Appelées sans paramètre, ces trois-là retombent sur un défaut : `dateFormat` sur l'ISO 8601
(`%z`), `dateLocalToUTC` sur `UTC`, `dateUTCToLocal` sur `Europe/Paris`. Un fuseau **déclaré dans
le modèle** s'écrit entre guillemets AQL (`'"Europe/Berlin"'`) : sans eux, ArangoDB y lit un nom
de collection et refuse la requête. Un fuseau **venu d'une requête** est lié, donc rien à quoter ; un fuseau inconnu
répond `400`.

#### Conditionnelles

| `alt` | Effet | Paramètres |
|---|---|---|
| `coalesce` / `notNull` | Première valeur non `null` (= `COALESCE` SQL) | `...valeurs par défaut` |

`coalesce` (alias `notNull`) enveloppe le champ d'un `NOT_NULL(...)` AQL pour **substituer une valeur par défaut quand le champ est absent ou `null`**, avant la comparaison :

```jsonc
// "remise == 0" en traitant un champ absent comme 0
{"key":"discount","op":"eq","val":0,"alt":[["coalesce",0]]}
// FILTER NOT_NULL(doc.discount, 0) == @v   →  les documents sans `discount` matchent 0
```

On peut fournir **plusieurs** valeurs de repli (la première non-`null` gagne) : `alt:[["coalesce", "doc.fallback", "N/A"]]`… mais attention :

> 🔒 Les valeurs par défaut viennent de l'URL : ce sont **toujours des données littérales** — un texte, une liste ou un objet est lié, un nombre, un booléen ou `null` est écrit tel quel. Une valeur par défaut **ne peut donc pas** référencer un autre champ (`doc.autre`) ni une fonction : c'est volontaire.

## Conditions complexes

### Tableau de conditions (AND par défaut)

```jsonc
?filter=[
    {"key":"active","val":true},
    {"key":"role","val":"admin"},
    {"key":"created","val":"2026-01-01","op":"ge"}
]
// FILTER doc.active == @active && doc.role == @role && doc.created >= @created
```

Toutes les conditions du tableau sont jointes par `&&`. C'est la forme la plus courante.

### Logique OR — un groupe `["or", …]`

Pour combiner avec `||`, écrire un **groupe** : une liste dont le premier élément est l'opérateur.

```jsonc
?filter=[
    "or",
    {"key":"role","val":"admin"},
    {"key":"role","val":"owner"}
]
// FILTER (doc.role == @role_1 || doc.role == @role_2)
```

Les opérateurs acceptés sont ceux de l'enum `FilterLogic` : `and` (celui d'une liste sans opérateur), `or` et `not`. `not` prend **une seule** condition — pour en nier plusieurs, nier un groupe : `["not", ["or", a, b]]`.

> ⚠️ **La forme `{"logic":"or","conditions":[…]}` n'existe pas.** Elle figurait ici, avec l'AQL qu'elle était censée produire, mais la bibliothèque ne l'a jamais compilée : le filtre était **jeté**, et toute la collection repartait en `200`. Elle est aujourd'hui **refusée** (`400`), avec une phrase qui rappelle la forme du groupe.

### Imbrication

Les groupes s'imbriquent récursivement :

```jsonc
?filter=[
    {"key":"active","val":true},
    ["or", {"key":"role","val":"admin"}, {"key":"role","val":"owner"}]
]
// FILTER doc.active == @active && (doc.role == @role_1 || doc.role == @role_2)
```

### Plusieurs conditions en PHP

Un groupe s'écrit comme en JSON : une liste, dont le premier élément peut être l'opérateur.

**La situation.** On cherche les utilisateurs de Nantes, et ceux qui sont venus au moins dix fois.

```php
use oihana\arango\enums\Arango ;
use oihana\arango\models\enums\filters\FilterLogic ;

$users->list
([
    Arango::FILTER =>
    [
        FilterLogic::OR ,
        [ 'key' => 'city'   , 'val' => 'Nantes' ] ,
        [ 'key' => 'visits' , 'op' => 'ge' , 'val' => 10 ] ,
    ] ,
]) ; // Alice et Zoé
```

**La situation.** Un formulaire propose deux critères, et l'utilisateur peut laisser l'un ou l'autre vide. On ajoute une condition pour chaque critère rempli :

```php
$filter = [] ;

if ( $city !== null )
{
    $filter[] = [ 'key' => 'city' , 'val' => $city ] ;
}

if ( $minimum !== null )
{
    $filter[] = [ 'key' => 'visits' , 'op' => 'ge' , 'val' => $minimum ] ;
}

$users->list( [ Arango::FILTER => $filter ] ) ;
```

| `$city` | `$minimum` | Ce que j'obtiens |
|---|---|---|
| `'Lyon'` | `10` | Alice : les deux conditions sont exigées |
| `'Lyon'` | `null` | Alice et Bob |
| `null` | `null` | les trois : une liste vide n'est pas un filtre |

**Le piège.** Une liste qui commence par `FilterLogic::OR` et ne contient aucune condition est refusée (`400`). Ajoutez l'opérateur seulement quand il y a des conditions à relier.

## Déclaration côté DI (`AQL::FILTERS`)

Chaque modèle `Documents` déclare les clés filtrables dans `AQL::FILTERS`. Une clé absente de cette liste est **refusée** côté URL (`400`, la clé nommée) — c'est la garantie qu'un client ne peut pas filtrer sur un champ que le développeur n'a pas explicitement exposé, et qu'il le sait.

### Ce qui est refusé, et ce qui rend `null`

| La requête dit | Réponse |
|---|---|
| une clé que le niveau ne déclare pas — `{"key":"pays"}`, `{"key":"address.pays"}` | `400` — `The filter key "pays" is not filterable at "address".` |
| un segment qui parle la grammaire sans nommer de clé — `{"val":"x"}` | `400` — `A filter segment names no key.` |
| le marqueur `[*]` à contre-type — `employee.name` pour un `EDGES`, `company[*].name` pour un `JOIN` | `400` — `The filter key "employee" is a list : write it "employee[*]".` |
| un chemin qui continue sous une **feuille** — `code.id` où `code` est une chaîne | `400` — `The filter key "code" is not an object : write it "code".` |
| un sous-champ qu'une **liste** ne déclare pas — `attachments[*].zzz`, ou `zzz` dans son `match` | `400` — `The filter key "zzz" is not filterable at "attachments[*]".` (le `match` répondait `500`) |
| un filtre sur un modèle qui ne déclare aucun `AQL::FILTERS` | `400` — la clé nommée, ou `No filter is accepted here : the model declares no filterable key.` |
| un opérateur ou une fonction `alt` inconnus | `400` — voir plus haut |
| un filtre qui ne parle aucune grammaire — `{"agee":1}`, `{"age":{"$gte":30}}`, `{"logic":"or","conditions":[…]}` | `400` — `The filter {"agee"} speaks no filter grammar : name the field with "key" — … — or write a group as a list — ["and"\|"or"\|"not", …].` |
| un filtre ou un membre de groupe qui n'est ni un objet ni une liste — une chaîne JSON, `42`, `null` | `400` — `A filter is a segment {"key":…} or a group ["and"\|"or"\|"not", …] : string given.` |
| un groupe sans condition — `["or"]`, `["not"]` | `400` — `The filter group "or" holds no condition.` |
| un opérateur de groupe inconnu — `["xor", …]` | `400` — `Unknown filter group operator "xor" — expected one of: and, not, or.` |
| un `not` de plusieurs conditions — `["not", a, b]` | `400` — `The filter group "not" takes a single condition : …` (il produisait de l'AQL que le serveur refusait) |
| une borne sans `min` ni `max` | `null` — aucune contrainte exprimée, ce n'est pas une faute |
| l'init d'une liste **sans** filtre (`limit`, `offset`…), `?filter=[]`, `?filter={}` | `null` — ce n'est pas un filtre |

Une clé **déclarée** sous une forme que la bibliothèque ne sait pas compiler — ni constante `FilterType`, ni fonction, ni tableau portant `AQL::TYPE` — est la faute du **modèle**, pas du client : `ValidationException`, `500`, le message nomme la déclaration. Dans un `and` / `or`, un enfant refusé refuse tout le groupe — qu'il nomme une clé inconnue ou qu'il ne parle aucune grammaire : il ne disparaît plus en desserrant les autres.

```php
use oihana\arango\models\enums\filters\FilterType ;

AQL::FILTERS =>
[
    Prop::ACTIVE     => FilterType::BOOL   ,
    Prop::CLIENT_ID  => FilterType::STRING ,
    Prop::CREATED    => FilterType::DATE   ,
    Prop::IDENTIFIER => FilterType::STRING ,
    Prop::PRICE      => FilterType::NUMBER ,
    Prop::VALUES     => FilterType::ARRAY  ,
]
```

Une fonction rend la condition entière. La bibliothèque la met entre parenthèses : un `||` ne peut ni échapper aux autres conditions de la liste, ni à un `not`. `null` ne pose aucune condition.

```php
'listed' => fn( array $init , ?array &$binds , string $docRef ) :string
    => "$docRef.open == true || $docRef.pinned == true"
```

Convention : `AQL::FILTERS` est un sous-ensemble de `AQL::FIELDS` — on ne filtre que sur des champs réellement exposés. Une asymétrie (`FIELDS` sans `FILTERS`) est légale : un champ retourné mais non filtrable.

## Filtrer à travers les relations (edges / joins / documents imbriqués)

`?filter=` ne se limite pas aux champs scalaires du document racine. Une **clé hiérarchique** (segments séparés par des `.`) permet de descendre dans un **sous-document**, ou de **traverser une relation** — `edge` de graphe ou `join` par clé — pour ne garder que les documents racine dont **au moins un** document lié satisfait la condition.

> **Portée — à lire avant tout.** Le filtre porte sur le **document au bout de la relation** (le *vertex* cible pour un edge, le document référencé pour un join), **jamais** sur les **métadonnées de l'arête** elle-même. On peut filtrer sur `employee[*].salary` (un attribut de l'employé), mais **pas** sur un attribut stocké dans la collection d'edges (`role`, `weight`, `since`…).

### Le modèle mental

| Forme de clé | Type déclaré | Sens | AQL généré (simplifié) |
|---|---|---|---|
| `address.city` | `Filter::DOCUMENT` | descend dans un objet imbriqué | `doc.address.city == @v` |
| `company.name` | `Filter::JOIN` | suit une référence par clé | `LENGTH(FOR j IN companies FILTER j._key == doc.company && j.name == @v LIMIT 1 RETURN 1) > 0` |
| `employee[*].name` | `Filter::EDGES` | traverse une arête de graphe | `LENGTH(FOR v IN OUTBOUND doc employee_edges FILTER v.name == @v LIMIT 1 RETURN 1) > 0` |

Un edge/join est une **vérification d'existence** : « garde `doc` s'il existe au moins un lié qui matche » (`LIMIT 1 … RETURN 1 … > 0`). Un document imbriqué reste, lui, une simple condition plate sur `doc`.

### Déclaration côté DI

Au lieu d'un simple `FilterType`, une clé filtrable peut recevoir une **configuration imbriquée** : `AQL::TYPE` dit comment traverser, `AQL::FILTERS` **déclare et whiteliste** les sous-champs filtrables au niveau suivant. Les cartes de relations du modèle (`AQL::EDGES` / `AQL::JOINS`) fournissent, elles, le modèle cible et la direction (edge) ou la clé (join).

```php
use oihana\arango\db\enums\Traversal ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\enums\filters\FilterType ;
use org\schema\constants\Schema ;
```

#### Document imbriqué — `Filter::DOCUMENT`

```php
AQL::FILTERS =>
[
    'name'    => FilterType::STRING ,
    'address' =>
    [
        AQL::TYPE    => Filter::DOCUMENT ,        // objet imbriqué dans le même document
        AQL::FILTERS =>
        [
            'city'       => FilterType::STRING ,
            'postalCode' => FilterType::STRING ,
        ],
    ],
]
```

```jsonc
{"key":"address.city","val":"Paris"}
// FILTER doc.address.city == @v

// op et alt fonctionnent normalement sur la feuille :
{"key":"address.city","op":"like","val":"Paris%"}
// FILTER doc.address.city LIKE @v
```

La descente est récursive — `company.headquarters.address.country` est valide tant que chaque niveau est déclaré en `Filter::DOCUMENT` avec ses `AQL::FILTERS`.

#### Join (référence par clé) — `Filter::JOIN` / `Filter::JOINS`

```php
// Modèle « customers » (chaque customer porte doc.company = _key d'une société)
AQL::FILTERS =>
[
    'company' =>
    [
        AQL::TYPE    => Filter::JOIN ,            // 1 référence  → pas de [*]
        AQL::FILTERS => [ 'name' => FilterType::STRING ] ,
    ],
],
AQL::JOINS =>
[
    'company' => [ AQL::MODEL => CompanyModel::class , AQL::KEY => Schema::_KEY ] ,
],
```

```jsonc
{"key":"company.name","val":"Acme"}
// LENGTH(FOR j IN companies FILTER j._key == doc.company && j.name == @v LIMIT 1 RETURN 1) > 0
```

- `AQL::KEY` (défaut `_key`) = le champ comparé **dans la collection cible** ; `doc.company` (= le nom du segment, ou `Arango::SOURCE` s'il est déclaré, suivi de `Arango::PROPERTY`) = le champ portant la référence **sur le document racine** — voir [Le filtre lit la relation comme la projection la lit](#le-filtre-lit-la-relation-comme-la-projection-la-lit).
- `AQL::MODEL` est **obligatoire** : son absence lève une `RuntimeException` (erreur de configuration, pas une entrée client).
- Variante **N références** : `Filter::JOINS` + notation `[*]` (voir la cardinalité ci-dessous).

#### Edge (arête de graphe) — `Filter::EDGE` / `Filter::EDGES`

```php
// Modèle « companies » relié à ses employés par une collection d'edges
AQL::FILTERS =>
[
    'employee' =>
    [
        AQL::TYPE    => Filter::EDGES ,           // N liés → notation [*]
        AQL::FILTERS =>
        [
            'name'   => FilterType::STRING ,
            'salary' => FilterType::NUMBER ,
        ],
    ],
],
AQL::EDGES =>
[
    'employee' => [ AQL::MODEL => EmployeeEdge::class , AQL::DIRECTION => Traversal::OUTBOUND ] ,
],
```

```jsonc
{"key":"employee[*].salary","op":"ge","val":50000}
// LENGTH(FOR v IN OUTBOUND doc employee_edges FILTER v.salary >= @v LIMIT 1 RETURN 1) > 0
```

- `AQL::DIRECTION` (défaut `Traversal::OUTBOUND`) choisit le sens ; `Traversal::INBOUND` traverse vers le sommet d'origine (`from`) au lieu du sommet d'arrivée (`to`).
- La condition s'applique au **vertex** traversé (`v.salary`), pas à l'arête.

### Le filtre lit la relation comme la projection la lit

🚨 **Un filtre à travers une relation relit la définition de cette relation**, par les mêmes fonctions que la
projection et le compte. Sinon il retient un document par un lié que la réponse ne montre pas — ou ne retient
rien, sans erreur.

| Déclaré sur la relation | Ce que le filtre en fait |
|---|---|
| `Filter::JOINS` (une liste de clés) | la clé du lié est cherchée **dans** la liste : `j._key IN doc.tracks` |
| `Arango::PROPERTY` | ajouté au champ, comme dans la projection ; sur une **liste d'objets**, `'[*]._key'` compare `doc.refs[*]._key` |
| `Arango::SOURCE` | ancre la clé (join) ou le départ du parcours (edge) : `doc.selector.trackId` |
| `Arango::CONDITIONS` (join) | rejoint la comparaison de la clé : un document masqué ne fait pas retenir son parent |
| `AQL::WHERE` / `AQL::PRUNE` (edge) | la portée de la projection : un sommet hors portée ne fait pas retenir son parent, et le parcours s'arrête où celui de la projection s'arrête |
| `AQL::EDGE_WHERE` (edge) | les arêtes de la projection : un lié rattaché par une arête d'une autre sorte ne fait pas retenir son parent |
| `AQL::MIN_DEPTH` / `AQL::MAX_DEPTH` (edge) | le filtre descend aussi loin que la projection |

```jsonc
// tracks : Filter::JOINS, CONDITIONS kind == "audio"
{"key":"tracks[*].name","val":"Intro"}
// LENGTH(FOR j IN tracks FILTER j._key IN doc.tracks && j.kind == "audio" && j.name == @v LIMIT 1 RETURN 1) > 0

// employee : Filter::EDGES, MAX_DEPTH 3, WHERE active == true
{"key":"employee[*].name","val":"Leo"}
// LENGTH(FOR v IN 1..3 OUTBOUND doc employs OPTIONS {…} FILTER v.active == true && v.name == @v LIMIT 1 RETURN 1) > 0
```

- 🔑 **La portée reste positive sous tout quantificateur.** `CONDITIONS` et `AQL::WHERE` disent quels liés la
  relation **contient** ; seule la condition de la requête est niée sous `quant: all` (« tous les liés **de la
  portée** satisfont la condition »).
- **Deux arêtes à profondeur dans un même filtre** gardent chacune la leur : la seconde profondeur prend un nom de
  valeur liée à elle (`@maxDepth_123456`).
- ⚠️ **Le parcours prend les options de la projection** (`order: bfs`, `uniqueVertices: global`) : un sommet atteint
  par deux arêtes n'est compté qu'une fois, comme la projection ne le montre qu'une fois — ce qui compte sous
  `quant: atleast`. Une relation qui garde les arêtes d'une sorte (`AQL::EDGE_WHERE`) parcourt avec
  `uniqueVertices: path`, comme sa projection : une arête d'une autre sorte vers le même sommet ne la cache pas.
- **Hors du filtre** : une jointure polymorphe (`Arango::MAP`) ne se traverse pas par un filtre.

### Cardinalité & notation `[*]`

| Type | Cardinalité | Notation de clé |
|---|---|---|
| `Filter::DOCUMENT` | 1 (objet imbriqué) | `address.city` — **sans** `[*]` |
| `Filter::JOIN` | 1 référence | `company.name` — **sans** `[*]` |
| `Filter::JOINS` | N références | `companies[*].name` — **avec** `[*]` |
| `Filter::EDGE` | 1 lié | `manager.name` — **sans** `[*]` |
| `Filter::EDGES` | N liés | `employee[*].name` — **avec** `[*]` |

> **Règle stricte.** La présence du `[*]` doit correspondre au type pluriel (`EDGES`, `JOINS`, expansion de tableau). Un décalage — `employee.name` pour un `EDGES`, ou `company[*].name` pour un `JOIN` — est **refusé** en `400`, et le message donne la bonne écriture : `The filter key "employee" is a list : write it "employee[*]".` / `The filter key "company" is not a list : write it "company", without "[*]".` La clé existe, c'est l'écriture qui cloche, et le refus le dit.

### Nommer un objet en dernier : tester sa présence

**La situation.** Une fiche `tickets` garde sa résolution dans un sous-objet facultatif : `resolution: { closedAt, by }`. Filtrer **à l'intérieur** a toujours marché — `resolution.closedAt` désigne un champ. Mais « quels billets n'ont **pas encore** de résolution ? » ne désignait aucun champ, et n'avait donc aucune écriture possible.

Un objet **nommé en dernier**, sans sous-champ derrière, teste désormais la présence de l'emplacement lui-même :

```jsonc
{"key":"resolution","val":null}              // les billets sans résolution
// doc.resolution == @value

{"key":"resolution","val":null,"op":"ne"}    // les billets qui en ont une
// doc.resolution != @value
```

C'est la même phrase que les relations savent déjà dire avec [`quant`](#quantificateurs-sur-edgesjoins--clé-quant) — « y a-t-il quelque chose au bout ? » — appliquée à un simple sous-document.

**Ce que « présent » veut dire exactement.** AQL lit un attribut absent comme `null`, donc les deux formes de l'absence répondent ensemble, et un objet **vide** compte comme présent :

| Document stocké | `resolution == null` | `resolution != null` |
|---|---|---|
| `{ resolution: { closedAt: … } }` | ✗ | ✓ |
| `{ }` — attribut absent | ✓ | ✗ |
| `{ resolution: null }` — null explicite | ✓ | ✗ |
| `{ resolution: {} }` — **objet vide** | ✗ | ✓ |

> La dernière ligne est celle qui compte : le test porte sur **l'emplacement**, pas sur son contenu. Un `{}` est là, donc il est présent — même s'il ne dit rien.

**Ce qui ne change pas.** Filtrer à l'intérieur de l'objet continue exactement comme avant : le correctif ne touche que le cas terminal. Les deux usages cohabitent sur la même déclaration.

```jsonc
{"key":"resolution.closedAt","op":"ge","val":"2026-01-01"}   // inchangé
{"key":"resolution.audit.by","val":"grace"}                  // inchangé, à toute profondeur
```

**Les opérateurs.** Les douze comparateurs infixes s'appliquent (`eq`, `ne`, `in`, `nin`, …). Les formes fonctionnelles n'ont pas de sens sur un objet et sont **refusées avec un `400`**, comme partout ailleurs :

```jsonc
{"key":"resolution","val":null,"op":"ne"}   // ✅ accordé
{"key":"resolution","val":"x","op":"sw"}    // ⛔ 400 — « starts with » ne veut rien dire ici
```

**`quant` est inerte ici.** Un objet n'a pas d'éléments à quantifier ; la clé est ignorée et la comparaison reste la même — le comportement qu'elle a déjà sur une clé scalaire.

> Le pendant pour une **liste** d'objets se trouve juste en dessous.

### Nommer une liste en dernier : compter ses éléments

**La situation.** Une fiche `tickets` garde ses pièces jointes dans une liste d'objets : `attachments: [{name:"a.pdf"}, …]`. Filtrer **les éléments** a toujours marché — `attachments[*].name` désigne un champ dans chacun d'eux. Mais « quels billets n'ont **aucune** pièce jointe ? » ne parle d'aucun élément en particulier : elle parle de leur **nombre**.

Une liste **nommée en dernier**, sans sous-champ derrière, répond désormais à cette question — avec la clé [`quant`](#quantificateurs-sur-edgesjoins--clé-quant), **le vocabulaire que les relations utilisent déjà** :

```jsonc
{"key":"attachments[*]"}                  // au moins une   -> LENGTH(doc.attachments[*]) > 0
{"key":"attachments[*]","quant":"none"}   // aucune         -> LENGTH(doc.attachments[*]) == 0
{"key":"attachments[*]","quant":3}        // au moins trois -> LENGTH(doc.attachments[*]) >= 3
{"key":"attachments[*]","quant":"all"}    // ⛔ 400 — rien à satisfaire
```

Ni `val`, ni `op` : une cardinalité ne se compare pas à une valeur envoyée. C'est exactement la forme qu'une relation nommée en dernier emploie déjà (`{"key":"members[*]","quant":"none"}`), sur une liste rangée dans le document au lieu d'être au bout d'une arête.

**« Aucune » veut dire aucune, quelle que soit la façon dont c'est stocké.** C'est le point : l'appelant pose une question, il n'a jamais à savoir laquelle des quatre formes ci-dessous se trouve dans la fiche.

| Document stocké | `quant:"none"` | par défaut |
|---|---|---|
| `attachments: [{…},{…}]` | ✗ | ✓ |
| `attachments: []` — **liste vide** | ✓ | ✗ |
| attribut **absent** | ✓ | ✗ |
| `attachments: null` | ✓ | ✗ |
| `attachments: "oops"` — **pas une liste** | ✓ | ✗ |

> ⚠ **La dernière ligne n'est pas un détail.** Le compte est pris sur l'**expansion**, `doc.attachments[*]`, jamais sur l'attribut nu. `LENGTH()` d'une chaîne, c'est son nombre de **caractères** : une fiche stockant `"oops"` répondrait `4` à `LENGTH(doc.attachments)` et serait retenue par « au moins 3 éléments ». À travers `[*]`, une non-liste vaut une liste vide et compte `0` — la réponse honnête. Mesuré sur serveur, dans les deux sens.

**Ce qui ne change pas.** Filtrer les éléments continue exactement comme avant, à toute profondeur :

```jsonc
{"key":"attachments[*].name","val":"a.pdf"}          // inchangé
{"key":"resolution.steps[*].dueAt","op":"lt","val":"2026-01-01"}  // inchangé
```

**⚠ Deux écritures restent volontairement en dehors.**

- **Sans le `[*]`** — `{"key":"attachments"}` — le filtre est **refusé** en `400` : `The filter key "attachments" is a list : write it "attachments[*]".` C'est la [règle stricte de notation](#cardinalité--notation-) qui l'attrape, et c'est elle qui rattrape l'appelant ayant simplement oublié le marqueur. Lui donner un sens propre transformerait une faute de frappe rattrapée en page plausible répondant à autre chose.
- **Avec un `match`** — `{"key":"attachments[*]","match":{…}}` — ce n'est pas une question de nombre mais un test **multi-champs sur les éléments** ; il garde son comportement et ses gardes de permission par sous-champ. **À toute profondeur** : `{"key":"resolution.steps[*]","match":{…}}` compile la même chose, sur la référence que la traversée d'objet a atteinte.


### Multi-niveaux

Les **cartes de relations** des modèles d'arrivée sont résolues automatiquement : si le modèle cible déclare lui-même ses `AQL::EDGES` / `AQL::JOINS`, on peut enchaîner les traversées (`employee[*].department.name`). Il suffit de déclarer l'**arbre des `AQL::FILTERS`** à chaque niveau traversé — les cartes `AQL::EDGES`/`AQL::JOINS` profondes, elles, sont héritées du modèle cible et **n'ont pas à être redéclarées**.

### Combiner avec AND / OR

Les conditions hiérarchiques se combinent comme les autres — tableau (AND par défaut) ou clé `logic` (OR) :

```jsonc
// customers chez « Acme » AYANT au moins un employé payé ≥ 50000
[{"key":"company.name","val":"Acme"},{"key":"employee[*].salary","op":"ge","val":50000}]
```

### Quantificateurs sur edges/joins — clé `quant`

Par défaut, un filtre de relation teste l'**existence** : « garde le document s'il existe **au moins un** lié (satisfaisant la feuille) » (`LENGTH(...) > 0`). La clé [`quant`](#quantificateurs-sur-tableaux--clé-quant) — le **même vocabulaire que sur les tableaux** — étend cette logique à la **cardinalité** de la relation :

| `quant` | Sens | AQL généré |
|---|---|---|
| *(absent)* / `any` | au moins un lié | `LENGTH(FOR v IN … doc … [FILTER <feuille>] LIMIT 1 RETURN 1) > 0` |
| `none` | aucun lié | `… LIMIT 1 RETURN 1) == 0` |
| `n` (entier ≥ 1) | au moins n liés | `LENGTH(FOR v IN … doc … [FILTER <feuille>] RETURN 1) >= n` |
| `all` | tous les liés satisfont | `LENGTH(FOR v IN … doc … FILTER !(<feuille>) LIMIT 1 RETURN 1) == 0` |

**Rien à configurer en plus.** `quant` est une clé **purement URL** : la relation se déclare exactement comme dans [Edge](#edge-arête-de-graphe--filteredge--filteredges) / [Join](#join-référence-par-clé--filterjoin--filterjoins) ci-dessus — `quant` ne touche **pas** la déclaration DI. Rappel de la déclaration utilisée par les exemples qui suivent :

```php
AQL::FILTERS =>
[
    'members' =>
    [
        AQL::TYPE    => Filter::EDGES ,
        AQL::FILTERS => [ 'active' => FilterType::BOOL ] ,
    ] ,
],
AQL::EDGES =>
[
    'members' => [ AQL::MODEL => MemberEdge::class , AQL::DIRECTION => Traversal::OUTBOUND ] ,
],
```

```jsonc
// organisations SANS aucun membre (absence pure — pas de feuille)
{"key":"members[*]","quant":"none"}
// LENGTH(FOR v IN OUTBOUND doc member_edges LIMIT 1 RETURN 1) == 0

// organisations sans aucun membre actif
{"key":"members[*].active","val":true,"quant":"none"}
// LENGTH(FOR v IN OUTBOUND doc member_edges FILTER v.active == @v LIMIT 1 RETURN 1) == 0

// organisations ayant au moins 3 membres actifs
{"key":"members[*].active","val":true,"quant":3}
// LENGTH(FOR v IN OUTBOUND doc member_edges FILTER v.active == @v RETURN 1) >= 3

// organisations dont TOUS les membres sont actifs
{"key":"members[*].active","val":true,"quant":"all"}
// LENGTH(FOR v IN OUTBOUND doc member_edges FILTER !(v.active == @v) LIMIT 1 RETURN 1) == 0
```

> **`all` est vrai par défaut sans relation.** Une organisation **sans aucun** membre satisfait `all` (rien ne contredit « tous actifs ») — cohérent avec `[] ALL …` en AQL. Pour « tous actifs **et** au moins un membre », combine `all` + `any` : `[{"key":"members[*].active","val":true,"quant":"all"},{"key":"members[*]"}]`.

**Sémantique & garde-fous :**

- `any` / `none` / `all` gardent le court-circuit `LIMIT 1` ; `n` **compte** les liés (pas de `LIMIT`).
- `n` signifie « **au moins** n » et doit être **≥ 1** — « au moins 0 » est toujours vrai ; pour « aucun », utilise `none`. Un `n < 1` est **rejeté** (`ValidationException`).
- `all` exige une **condition de feuille** (sinon « tous satisfont *quoi* ? ») — sans feuille, il est **rejeté** (`ValidationException`).
- Un `quant` inconnu est **rejeté**.
- Côté **join**, la clé de jointure structurelle (`j._key == doc.x`) reste toujours positive ; seule la feuille est niée pour `all`.

> Pour des **agrégats** sur une relation (« moyenne des reliés ≥ … », comptages d'UI), c'est le rôle de [`?facets=`](facets.md), pas de `quant`.

### `alt` sur les feuilles

Les transformations [`alt`](#transformations-alt) s'appliquent normalement à la **feuille** comparée ; la **clé de jointure structurelle** (`j._key == doc.x`) reste, elle, **brute**.

```jsonc
{"key":"company.name","val":"acme","alt":{"key":"lower","val":true}}
// … FILTER j._key == doc.company && LOWER(j.name) == LOWER(@v) …
```

### Performance & tolérance

- Chaque edge/join génère une **sous-requête par document racine évalué**. À réserver aux relations indexées (`_key` pour un join, l'index d'arête pour un edge) et à combiner avec des filtres scalaires sélectifs **en amont** pour réduire l'ensemble parcouru.
- Mêmes garde-fous que partout : un sous-champ absent des `AQL::FILTERS` du niveau est **refusé** en `400`, le chemin nommé (`The filter key "zzz" is not filterable at "company".`) ; seules les **valeurs** sont bindées.
- Besoin de **facettes d'UI** sur une relation (cases à cocher « lié à X », agrégats « moyenne des reliés ≥ … ») ? C'est le rôle de [`?facets=`](facets.md) — voir [Recherche & filtrage](search-and-filtering.md#quand-utiliser-quoi).

## Cas pratiques

### Recherche insensible à la casse

```jsonc
{"key":"email","val":"john.doe@example.com","alt":["trim","lower"]}
// FILTER LOWER(TRIM(doc.email)) == @email
```

### Validation de format

```jsonc
{"key":"postalCode","val":5,"alt":"length"}
// FILTER LENGTH(doc.postalCode) == 5

{"key":"sku","val":"PRD","alt":["substring",0,3]}
// FILTER SUBSTRING(doc.sku, 0, 3) == "PRD"
```

### Filtres temporels

```jsonc
// Documents créés en 2026
{"key":"created","val":2026,"alt":"dateYear"}

// Documents créés le lundi
{"key":"created","val":1,"alt":"dateDayOfWeek"}

// Le 17 avril 2026 : documents créés dans les 30 derniers jours
{"key":"created","val":"2026-04-17","op":"ge","alt":["dateAdd",30,"day"]}
```

### Filtres sur tableau

```jsonc
// Documents ayant au moins 3 tags
{"key":"tags","val":3,"op":"ge","alt":"count"}

// Documents dont la première étiquette est "featured"
{"key":"tags","val":"featured","alt":"first"}

// Documents dont la somme des scores dépasse 100
{"key":"scores","val":100,"op":"gt","alt":"sum"}

// Documents SANS aucune étiquette
{"key":"tags","val":0,"op":"eq","alt":"count"}
```

**Une chaîne `alt` sur une clé déclarée liste lit cette clé comme une liste.** Elle est compilée sur une forme *liste-ou-rien*, pas sur l'attribut nu :

```
{"key":"tags","val":3,"op":"ge","alt":"count"}
  ->  COUNT((IS_ARRAY(doc.tags) ? doc.tags : [])) >= @value
```

> ⚠ **Ce n'est pas cosmétique.** `COUNT()` et `LENGTH()` sont les deux seules fonctions du catalogue définies **aussi sur les chaînes** — toutes les autres (`first`, `sum`, `min`, `unique`…) rendent `null` sur une valeur qui n'est pas une liste, la réponse honnête. Ces deux-là répondent le **nombre de caractères** : une fiche stockant `"backend"` sous `tags` annonçait **7 étiquettes**. À travers `[*]`, une non-liste vaut une liste vide et compte `0`.
>
> Le cas qui compte n'est pas « au moins 3 » mais **« aucune »** : `{"val":0,"op":"eq","alt":"count"}` **excluait** les fiches mal formées, précisément celles que la question cherche.
>
> **Rien ne bouge sur une donnée bien formée** : une vraie liste traverse la garde inchangée, donc chaque fonction répond exactement ce qu'elle répondait.

**Deux écritures restent volontairement en dehors :**

- **L'index `at`** — `{"key":"tags","at":0,"alt":"upper"}` compile toujours `UPPER(doc.tags[0])`. Il porte déjà un crochet, et l'index répond de toute façon `null` sur une chaîne.
- **La comparaison elle-même** — seule la clé que la chaîne enveloppe est gardée. `{"key":"tags","val":["a","b"]}` et les [quantificateurs](#quantificateurs-sur-tableaux--clé-quant) comparent toujours `doc.tags`.

**Sur une clé déclarée chaîne, `count` compte toujours des caractères** — c'est ce qu'il y veut dire :

```
{"key":"name","val":4,"op":"ge","alt":"count"}   ->  COUNT(doc.name) >= @value
```

### Quantificateurs sur tableaux — clé `quant`

Sur un champ tableau, deux axes **orthogonaux** se combinent :

| Axe | Question | Où | Valeurs |
|---|---|---|---|
| **Comparaison** | comment comparer un élément ? | `op` (+ `val`) ou `match` | `eq`, `ge`, `in`… |
| **Quantificateur** | combien d'éléments doivent matcher ? | `quant` | `any` *(défaut)*, `all`, `none`, `n` (≥ n) |

Le comparateur reste dans `op` ; `quant` dit **combien d'éléments** du tableau doivent le satisfaire. La même clé `quant` couvre les **deux familles** de tableaux :

- **tableaux de scalaires** (nombres, chaînes) → `doc.scores[? ALL FILTER CURRENT >= @v]` ;
- **tableaux d'objets** (`reviews[*].rating`, `contactPoint[*]` + `match`) → `doc.reviews[? ALL FILTER CURRENT.rating >= @v]`.

| `quant` | Sens | Scalaire (AQL) | Objet (AQL) |
|---|---|---|---|
| `"any"` *(défaut)* | au moins **1** | `…[? ANY FILTER CURRENT <cmp> @v]` | `…[? ANY FILTER …]` |
| `"all"` | **tous** | `…[? ALL FILTER CURRENT <cmp> @v]` | `…[? ALL FILTER …]` |
| `"none"` | **aucun** | `…[? NONE FILTER CURRENT <cmp> @v]` | `…[? NONE FILTER …]` |
| `n` *(entier)* | **au moins n** | `…[? AT LEAST (n) FILTER CURRENT <cmp> @v]` | `…[? AT LEAST (n) FILTER …]` |

> **Un seul vocabulaire, et désormais un seul opérateur.** Les deux familles émettent l'opérateur **« question-mark »** ; seule la condition change (`CURRENT` pour un scalaire, `CURRENT.<champ>` pour un objet).
>
> ⚠ **Les scalaires utilisaient auparavant l'opérateur de comparaison de tableau** (`doc.scores AT LEAST (2) >= @v`). Il se lit bien et il compte faux : ArangoDB répond `true` à `AT LEAST (n)` **dès que la liste compte moins de `n` éléments**, quels qu'ils soient. « Au moins 3 notes ≥ 4 » gardait donc tous les produits ayant **moins de 3 notes**. `any`, `all` et `none` étaient corrects dans les deux écritures — mesuré ligne à ligne — mais les quatre ont été alignés pour ne pas laisser deux formes dans la même clé.
>
> `any` avec `eq` ou `in` s'écrit autrement, pour lire un index : voir [Une liste simple](#une-liste-simple--la-même-écriture).

#### Exemple complet — des produits avec leurs notes clients (tableau scalaire)

```jsonc
// collection "products"
{ "_key":"A", "name":"Casque",  "ratings":[5,4,4,2] }
{ "_key":"B", "name":"Clavier", "ratings":[5,3,2]   }
{ "_key":"C", "name":"Souris",  "ratings":[4,4]     }
```

Besoin : « les produits qui ont **au moins 3 notes de 4 étoiles ou plus** ».

```jsonc
?filter={"key":"ratings","op":"ge","val":4,"quant":3}
// FILTER doc.ratings[? AT LEAST (3) FILTER CURRENT >= @value]   (@value = 4)
```

| Produit | ratings | notes ≥ 4 | gardé ? |
|---|---|---|---|
| **A** | `[5,4,4,2]` | 5, 4, 4 → **3** | ✅ |
| B | `[5,3,2]` | 5 → 1 | ❌ |
| C | `[4,4]` | 4, 4 → 2 | ❌ |

→ Résultat : **uniquement A**.

Le même filtre avec les autres quantificateurs montre l'intérêt du quantificateur numérique :

| `quant` | Sens | AQL | Résultat |
|---|---|---|---|
| `"any"` | au moins **1** note ≥ 4 | `doc.ratings[? ANY FILTER CURRENT >= 4]` | A, B, C |
| `"all"` | **toutes** les notes ≥ 4 | `doc.ratings[? ALL FILTER CURRENT >= 4]` | C |
| `3` | **au moins 3** notes ≥ 4 | `doc.ratings[? AT LEAST (3) FILTER CURRENT >= 4]` | **A** |

`ANY` est trop large, `ALL` trop strict : `n` (au moins n) exprime exactement « assez d'éléments qualifiants ».

```jsonc
// au moins 3 valeurs parmi celles fournies
{"key":"scores","op":"in","val":[1,2,3],"quant":3}
// FILTER doc.scores[? AT LEAST (3) FILTER CURRENT IN @value]
```

#### Tableaux d'objets — `quant` + opérateur « question-mark »

Quand chaque élément est un **objet**, la condition porte sur un sous-champ (`reviews[*].rating`) ou sur un `match` multi-sous-champs (`contactPoint[*]`). `quant` enveloppe alors l'opérateur question-mark — ce que `ALL`/`NONE`/`AT LEAST` rendent enfin possible (impossible avec le seul `LENGTH(...) > 0`) :

```jsonc
// au moins 3 reviews notées ≥ 4
{"key":"reviews[*].rating","op":"ge","val":4,"quant":3}
// doc.reviews[? AT LEAST (3) FILTER CURRENT.rating >= @v]

// tous les contacts vérifiés
{"key":"contactPoint[*]","match":{"verified":true},"quant":"all"}
// doc.contactPoint[? ALL FILTER CURRENT.verified == @v]

// aucune variante en rupture de stock
{"key":"variants[*]","match":{"stock":0},"quant":"none"}
// doc.variants[? NONE FILTER CURRENT.stock == @v]
```

> Sans `quant`, un tableau d'objets garde son comportement historique **existentiel** — `LENGTH(doc.reviews[* FILTER CURRENT.rating >= @v]) > 0` (au moins un). Une égalité simple répond la même chose sous une autre écriture, qu'un index sert : voir [juste en dessous](#égalité-sur-un-élément--la-forme-quun-index-sert). Ajouter `quant` ne casse rien (rétro-compatible). `quant` ne s'applique qu'aux tableaux d'objets de **1er niveau** ; sur un tableau imbriqué (`employee[*].contactPoint[*]`) il est **ignoré** (le niveau de liaison serait ambigu) et le comportement existentiel est conservé.

#### Égalité sur un élément — la forme qu'un index sert

**La situation.** Chaque colis cite les commandes qu'il transporte, `orders: [ { id: "B2" }, … ]`, et on cherche les colis d'une commande :

```jsonc
{"key":"orders[*].id","val":"B2"}
```

Une égalité simple sur un sous-champ s'écrit en **appartenance** à la projection de la liste :

```aql
@v IN doc.orders[*].id
```

C'est la **seule** écriture qu'ArangoDB sait chercher dans un index déclaré sur l'élément. La forme existentielle `LENGTH(doc.orders[* FILTER CURRENT.id == @v]) > 0` dit la même chose, mais elle laisse l'index à ses colonnes de tête : chaque document qu'elles désignent est lu, puis la liste est testée dans chacun. Une limite n'y change rien, puisque le total de la page compte toutes les correspondances.

L'index se déclare dans le projet, avec l'élément en queue :

```php
new PersistentIndex( fields : [ 'kind' , 'orders[*].id' ] )
```

| Document stocké | `orders[*].id == "B2"` |
|---|---|
| `orders: [ { id: "A1" } , { id: "B2" } ]` | ✓ |
| `orders: [ { id: "B2" } , { id: "B2" } ]` | ✓, une seule fois |
| `orders: []`, `orders: null`, attribut absent, `orders: "B2"` | ✗ |
| `orders: [ { ref: "B2" } ]` — élément sans `id` | ✗ |
| `orders: [ { id: 22 } ]` cherché avec `"22"` | ✗ — le type compte, comme pour `==` |

La réponse est la même que celle de la forme existentielle, sur chacun de ces cas : un essai d'intégration le vérifie contre un vrai ArangoDB, avec le plan d'exécution.

**Trois autres écritures posent la même question**, et passent aussi par l'index :

```jsonc
// une liste de valeurs : un IN par valeur, reliés par ||
{"key":"orders[*].id","op":"in","val":["B2","A1"]}
// (@a IN doc.orders[*].id || @b IN doc.orders[*].id)

// quant: "any" — « au moins un élément », la question de l'égalité
{"key":"orders[*].id","val":"B2","quant":"any"}
// @v IN doc.orders[*].id

// un match sur un seul sous-champ
{"key":"orders[*]","match":{"id":"B2"}}
// @v IN doc.orders[*].id
```

- **La liste s'écrit en `||`, jamais en `ANY IN`.** `doc.orders[*].id ANY IN @liste` dit la même chose, mais ArangoDB ne la cherche pas dans l'index : mesuré, comme `INTERSECTION()`.
- **Une liste vide** ne désigne aucun document : elle s'écrit `false`.
- **Les doublons sont retirés strictement** : `"22"` et `22` sont deux valeurs, comme pour `==`.
- **Une liste de plus de 100 valeurs** (`FilterLookup::MAX_VALUES`) garde la forme existentielle, qui rend les mêmes documents sans l'index. Le seuil est mesuré : sur 20 000 documents, ArangoDB cherche chaque valeur dans l'index jusqu'à 250 valeurs, abandonne l'index à partir de 255, et refuse la requête vers 500 (« too much nesting or too many objects »). La marge tient compte des autres conditions d'une vraie requête.
- **Les gardes du `match` jouent d'abord**, comme avant : un sous-champ non déclaré est refusé, une valeur non scalaire aussi.

**Les autres questions gardent la forme existentielle**, chacune pour sa raison :

- un **autre opérateur** (`ne`, `nin`, `like`, `ge`…) demande autre chose qu'une appartenance ;
- une valeur **`null`**, ou une liste qui contient un `null`, un objet ou une liste, n'est pas une valeur à chercher ;
- un **`alt`** transforme `CURRENT`, et l'index ne le garde pas transformé ;
- un **`quant`** autre que `any` (`all`, `none`, un nombre) compte les éléments, alors qu'un `IN` en trouve un ;
- un **`match` sur plusieurs sous-champs** parle d'un même élément, ce que deux `IN` ne disent pas ;
- une **liste imbriquée** (`employee[*].contactPoint[*].verified`) se déploie en liste de listes.

#### Une liste simple — la même écriture

Une liste de textes ou de nombres (`tags`) suit la même règle. « La liste contient-elle cette valeur ? » s'écrit avec un `IN` par valeur :

```jsonc
{"key":"tags","op":"any.eq","val":"bio"}
// @v IN doc.tags

{"key":"tags","op":"any.in","val":["bio","local"]}
// (@a IN doc.tags || @b IN doc.tags)

{"key":"tags","val":"bio","quant":"any"}
// @v IN doc.tags
```

L'index se déclare avec `[*]` ; un index sur `tags` tout court n'est pas lu :

```php
new PersistentIndex( fields : [ 'tags[*]' ] )
```

Les autres questions gardent leur opérateur, sans l'index : `all.…`, `none.…`, `any.ne`, `any.gt`…, un `alt`, une valeur `null`, une liste de plus de 100 valeurs. Les documents rendus sont les mêmes. La facette [`Facet::IN`](facets.md#facetin--appartenance-à-un-tableau-alias-list-list_field-list_field_sorted) s'écrit de la même façon.

#### Déclarer un sous-champ d'un élément — à plat ou en objet

**La situation.** Chaque offre porte un objet `seller`, et on filtre sur `seller.id`, par l'une ou l'autre écriture :

```jsonc
{"key":"offers[*].seller.id","val":"org-42"}                 // directe
{"key":"offers[*]","match":{"seller.id":"org-42"}}           // match
```

Le sous-champ se déclare de **deux façons**, et chacune sert les **deux** écritures :

```php
// à plat : le chemin à point entier, au niveau de la liste
'offers' => [ AQL::TYPE => Filter::ARRAY_EXPANSION , AQL::FILTERS => [ 'seller.id' => FilterType::STRING ] ] ,

// en objet : chaque segment déclaré dans l'objet du précédent
'offers' => [ AQL::TYPE => Filter::ARRAY_EXPANSION , AQL::FILTERS =>
[
    'seller' => [ AQL::TYPE => Filter::DOCUMENT , AQL::FILTERS => [ 'id' => FilterType::STRING ] ] ,
]] ,
```

> **Pourquoi c'est écrit.** Les deux écritures avaient chacune leur garde, et elles ne lisaient pas la déclaration de la même façon : l'écriture directe suivait le chemin segment par segment et ne lisait que la forme objet ; le `match` cherchait la clé à point telle quelle et ne lisait que la forme à plat. **Aucune déclaration ne servait les deux**, et l'une des deux écritures répondait `400` sur une clé pourtant déclarée. Elles partagent maintenant une seule règle (`isDeclaredFilterPath()`).

Un chemin qu'aucune des deux formes ne déclare reste **refusé** (`400`, `The filter key "seller.name" is not filterable…`), dans les deux écritures. Un objet déclaré sans sous-filtres est libre en dessous, comme une liste déclarée sans sous-filtres.

#### Une liste dans une liste — les éléments mis à plat

**La situation.** Chaque colis a ses arrêts, et chaque arrêt ses lectures de code-barres : `stops: [ { scans: [ { code: "S1" } , … ] } , … ]`. On cherche les colis passés par une lecture donnée.

```jsonc
{"key":"stops[*].scans[*].code","val":"S1"}                  // un sous-champ
{"key":"stops[*].scans[*]","match":{"code":"S1"}}            // un match
{"key":"stops[*].scans[*]","quant":"none"}                   // aucune lecture
```

`doc.stops[*].scans[* FILTER …]` rend **une liste par arrêt**. Comptée telle quelle, sa longueur est le nombre d'arrêts : un colis avec un arrêt et aucune lecture qui convient était retenu, quelle que soit la valeur cherchée. Les éléments de la liste du bas sont donc **filtrés là où ils sont, puis mis à plat**, et seulement ensuite comptés :

```aql
LENGTH(FLATTEN(doc.stops[*].scans[* FILTER CURRENT.code == @v],1)) > 0
LENGTH(FLATTEN(doc.stops[*].scans[*],1)) == 0                // quant: none
```

- **Filtrer avant de mettre à plat** garde un arrêt sans lectures hors du compte : son expansion est vide, alors qu'une mise à plat faite d'abord y glisserait un `null`.
- **Trois niveaux** (`routes[*].stops[*].scans[*]`) mettent à plat sur deux niveaux : `FLATTEN(…,2)`.
- **Le `match` sur la liste du bas** garde ses gardes : un sous-champ non déclaré est refusé (`400`), une valeur non scalaire aussi, et un sous-champ protégé par une permission neutralise le filtre.
- **Le nombre d'éléments** parle le vocabulaire d'une liste simple : rien ou `any` pour « au moins un », `none` pour « aucun », un entier pour « au moins n » ; `all` est refusé.
- **`quant` sur un sous-champ ou un `match`** de la liste du bas reste sans effet : le niveau qu'il compterait est ambigu.
- **Aucun index** ne sert ces filtres : ArangoDB refuse deux `[*]` dans un champ d'index.

#### Compatibilité & notations

- **Forme recommandée** : `quant` (uniforme scalaire + objet).
- **Alias historiques** (toujours valides) sur les tableaux scalaires : `op:"all.ge"` / `"any.ge"` / `"none.ge"` et `op:["atLeast.ge", n]` (forme tableau, élément 0 = code, élément 1 = seuil).
- **`lt` et `le` s'écrivent toujours avec le point d'interrogation**, alias compris : `op:"any.lt"` donne `doc.scores[? ANY FILTER (CURRENT > null && CURRENT < @v)]`, pour [écarter les éléments sans valeur](#une-valeur-absente-nest-sous-aucun-maximum).
- `quant` **absent** = comportement legacy inchangé (défaut `==` / existentiel `LENGTH(...) > 0`).
- `n` est converti en **entier** (anti-injection) ; un `quant` inconnu **rejette** le filtre (`ValidationException`). Le champ reste compatible `alt`.

#### Les deux formes de `match` — et les trois pièges rejetés

> Un sous-champ non déclaré dans le `match` répond `400` avec la phrase de toute clé inconnue, la liste nommée — il levait une `RuntimeException` que l'API transformait en `500`.

Un `match` sur un tableau d'objets s'écrit de **deux façons**. La forme choisie change ce que tu as le droit d'exprimer.

**Forme simple** — chaque clé est un sous-champ, chaque valeur est ce qu'il doit **égaler** (`==` sous-entendu, le tout en `AND`). Réservée aux **scalaires** :

```jsonc
{"key":"contactPoint[*]","match":{"verified":true,"type":"home"}}
// → CURRENT.verified == true  AND  CURRENT.type == "home"
```

**Forme `all` / `any` / `none`** — dès qu'il faut un **opérateur** (autre que `==`), une **valeur non scalaire** (objet, plage), ou une logique `OR` / `NOT` :

```jsonc
{"key":"offers[*]","match":{"all":[{"key":"price","op":"gt","val":0}]}}
// → CURRENT.price > 0
```

> **Pourquoi c'est important.** Trois écritures malformées produisaient autrefois une AQL **valide mais toujours fausse** → `total: 0` **en silence**. « 0 » ressemble à une vraie réponse métier : impossible de distinguer « il n'y a rien » de « j'ai mal écrit le filtre ». Ces trois formes **lèvent désormais une `ValidationException`** (cohérent avec le virage *fail-closed* de `sort` / `group` / facettes). Une **clé inconnue** est refusée de même, en `400` — voir [Ce qui est refusé](#ce-qui-est-refusé-et-ce-qui-rend-null).

**Piège 1 — sous-champ d'objet imbriqué après `[*]`** *(désormais corrigé automatiquement)*

**La situation.** Chaque `offer` contient un objet `seller`, et on veut filtrer sur `seller.id`.

```jsonc
{"key":"offers[*].seller.id","val":"org-42"}
```

Avant, le chemin pointé après `[*]` n'était pas reconnu et retombait sur `doc.offers[*].seller.id == @v` — une **projection de tableau** comparée à un scalaire, **jamais vraie**. Il construit maintenant une appartenance à cette projection, la forme qu'un index sert ([Égalité sur un élément](#égalité-sur-un-élément--la-forme-quun-index-sert)) :

```aql
@v IN doc.offers[*].seller.id
```

Avec un autre opérateur, la forme inline `LENGTH(doc.offers[* FILTER CURRENT.seller.id != @v]) > 0`.

*(Un sous-champ **direct** — `offers[*].priceCurrency` — fonctionnait déjà ; seul le sous-chemin **pointé** était cassé.)*

**Piège 2 — un opérateur glissé dans la forme simple** *(rejeté)*

```jsonc
// ✗ ce qu'on écrit par erreur
{"key":"offers[*]","match":{"price":{"op":"gt","val":0}}}
// l'objet {op,val} est pris comme « valeur à égaler » → CURRENT.price == @{op,val} → jamais vrai

// ✓ la forme correcte
{"key":"offers[*]","match":{"all":[{"key":"price","op":"gt","val":0}]}}
```

En forme simple, **toute valeur non scalaire** (objet ou tableau) est refusée. Même l'**égalité contre un objet** (`{"geo":{"latitude":48.85,"longitude":2.35}}`) doit passer par la forme `all` (`{"all":[{"key":"geo","op":"eq","val":{…}}]}`), où une `val` non scalaire est légitime.

**Piège 3 — un opérateur non câblé dans un `match` (ex. `between`)** *(rejeté)*

```jsonc
// ✗ ce qu'on écrit par erreur
{"key":"offers[*]","match":{"all":[{"key":"price","op":"between","val":[10,100]}]}}
// `between` (et tout opérateur non reconnu : contains, sw, regex, ou une faute de frappe)
// retombait sur `==` contre le tableau brut → CURRENT.price == @[10,100] → jamais vrai

// ✓ la forme correcte — deux conditions bornant la plage
{"key":"offers[*]","match":{"all":[{"key":"price","op":"ge","val":10},{"key":"price","op":"le","val":100}]}}
```

À l'intérieur d'un `match`, seuls les opérateurs **inline reconnus** sont acceptés : `eq`, `ne`, `gt`, `ge`, `lt`, `le`, `in`, `nin`, `like`, `nlike`, `match`, `nmatch`. Tout autre lève une `ValidationException` au lieu de dégrader silencieusement en `==`.

### Combinaisons hash

```jsonc
{"key":"password","val":"5f4dcc3b5aa765d61d8327deb882cf99","alt":"md5"}
// FILTER MD5(doc.password) == @password
```

## Permission (`REQUIRES`)

Whitelister *ce qu'on peut filtrer* (`AQL::FILTERS`) ne dit rien sur *ce qu'on a le droit de lire*. Un champ **caché à la lecture** par une permission (`Field::REQUIRES` dans la projection) mais laissé filtrable devient un **oracle** : `?filter={"key":"salary","op":"gt","val":1000}` inclut ou exclut le document selon une valeur qu'on n'a pas le droit de voir — et un prédicat bindable permet de la retrouver par dichotomie.

**La situation.** `salary` est protégé dans la projection, tout en restant déclaré filtrable.

```php
public array $fields  = [ 'name' => true , 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
public ?array $filters = [ 'name' => FilterType::STRING , 'salary' => FilterType::NUMBER ] ;
```

Le filtre **hérite** de la permission de l'attribut qu'il lit, quel que soit le nom sous lequel `$fields` le sert ([le champ lu, sous tous ses noms](../projection.md#ce-quun-verrou-ferme--le-champ-lu-sous-tous-ses-noms)). Refusé, le prédicat est **neutralisé en `false`** — jamais retiré (retirer une condition d'un `ET` élargirait le résultat, autre fuite). Il compose donc sans risque dans `and`/`or`/`not` :

| Contexte | Refusé donne | Fuite ? |
|---|---|---|
| `a && false` | branche vide | non |
| `a \|\| false` | `a` | non |
| `NOT false` | `true` (n'exclut rien) | non |

| Utilisateur **avec** `hr:read` | Utilisateur **sans** `hr:read` |
|---|---|
| `?filter=…salary…` → prédicat normal | `?filter=…salary…` → **neutralisé** (aucun résultat trahi) |

**Relations.** Une relation verrouillée à sa définition (`AQL::REQUIRES` sur l'edge/join) ne peut pas être filtrée à travers : la traversée entière est neutralisée. Les deux contrôles d'autorisation composent (logique ET).

**Une liste montrée en partie.** Quand la projection ne montre que certains éléments d'une liste (`Field::WHERE`), un filtre ne lit que ceux-là — voir [Ce que lit une requête](conditional-fields.md#ce-que-lit-une-requête).

**Sur la définition du filtre.** Le contrôle d'autorisation ci-dessus *hérite* de la permission de la projection. Mais parfois la projection est gardée par un **autre mécanisme** — ou volontairement toujours affichée — et ne porte donc pas de `Field::REQUIRES` : le filtre resterait alors ouvert. On déclare alors la permission **directement sur la définition du filtre**, exactement comme une facette porte la sienne.

**La situation.** `items` est toujours projeté (aucun `Field::REQUIRES` côté `$fields`), mais on ne veut le laisser filtrer qu'aux porteurs de `items:filter`.

```php
public ?array $filters =
[
    'items' => [ AQL::TYPE => Filter::ARRAY_EXPANSION , Field::REQUIRES => 'items:filter' , AQL::FILTERS => [ 'ref' => FilterType::STRING ] ] ,
] ;
```

Le `Field::REQUIRES` se déclare **à la racine de la définition**, y compris pour les formes imbriquées (`AQL::TYPE` / `AQL::FILTERS`). Refusé, le prédicat est **neutralisé en `false`** comme le contrôle hérité — jamais retiré. Les deux contrôles d'autorisation composent (logique ET) : un filtre s'applique seulement si la projection **et** sa propre définition l'autorisent.

| Utilisateur **avec** `items:filter` | Utilisateur **sans** `items:filter` |
|---|---|
| `?filter=…items[*].ref…` → prédicat normal | `?filter=…items[*].ref…` → **neutralisé** |

> Une définition **string** (`FilterType::STRING`, …) ou **callable** ne porte pas de `Field::REQUIRES` : ce contrôle ne s'y applique pas (rien à lire). C'est la **symétrie** avec les facettes, qui lisent déjà le `REQUIRES` de leur propre définition en plus de celui hérité de la projection.

> **Fail-open.** Aucun `Field::REQUIRES`, ou aucun *authorizer* branché → le filtre s'applique normalement (sémantique des `fields`). Un champ **non projeté** (absent de `$fields`) reste librement filtrable — c'est le cas d'usage « filtrer sur une donnée qu'on n'affiche pas ». Voir [La projection des champs](../projection.md) et [Tri](sort.md#permission-de-tri).
>
> **Profondeur.** Le contrôle d'autorisation descend au **champ feuille exact**, pas seulement à la racine : un sous-champ d'un document imbriqué (`address.city`), une feuille **à travers** un edge/join (`employee[*].salary` hérite du `Field::REQUIRES` du **modèle cible**) et un sous-champ de tableau d'objets (`contactPoint[*].email`, y compris via `match`) y sont tous soumis. Une feuille refusée neutralise **toute la traversée** en `false` — y compris sous le quantificateur `all`/`none` (jamais transformée en oracle d'existence).

## Bonnes pratiques

### Performance et index

Les transformations `alt` **empêchent l'utilisation d'un index** sur le champ transformé. Le moteur ArangoDB ne peut pas pré-calculer `LOWER(doc.email)` sans appliquer la fonction à chaque document.

```jsonc
// N'utilisera PAS l'index sur 'email'
{"key":"email","val":"john@example.com","alt":"lower"}

// Utilisera l'index sur 'email' (si la valeur est déjà normalisée en base)
{"key":"email","val":"john@example.com"}
```

Règle d'or : **normaliser à l'insertion** plutôt qu'au filtrage dès que la charge le justifie. Sinon, accepter le coût (raisonnable pour un volume modéré) et utiliser `alt` librement.

### Validation côté serveur

Le framework valide :

- que la clé `key` est dans `AQL::FILTERS` ;
- que la valeur `val` est compatible avec le `FilterType` déclaré (string pour `STRING`, nombre pour `NUMBER`, ISO 8601 ou ms pour `DATE`, etc.) ;
- que l'opérateur `op` est connu ;
- que la fonction `alt` (et ses paramètres) sont valides.

Une condition invalide est **refusée** en `400`, la faute nommée : clé inconnue, segment sans clé, marqueur `[*]` à contre-type, opérateur ou fonction inconnus. Un filtre qui « ne fait rien » n'existe plus que pour une borne vide, ou pour une init de liste qui ne porte aucun filtre.

### Ordre des fonctions dans `alt`

L'ordre change le résultat. Toujours **réduire la donnée avant de la transformer** :

```jsonc
// Bon ordre : substring avant lower
{"alt":[["substring",0,3],"lower"]}
// LOWER(SUBSTRING(doc.x, 0, 3))

// Mauvais ordre : transforme toute la chaîne puis extrait
{"alt":["lower",["substring",0,3]]}
// SUBSTRING(LOWER(doc.x), 0, 3)
```

### Limiter la longueur de la chaîne `alt`

Plus la chaîne est longue, plus la fonction AQL générée est coûteuse. En pratique, 2-3 transformations suffisent pour 95 % des besoins.

## Ce que reçoit un client qui se trompe

Un refus de la bibliothèque répond **`400 Bad Request`** quand la demande est malformée, et le
message dit quoi corriger :

```
?filter={"key":"tags","quant":"evry","val":"x"}
→ 400  Invalid filter quantifier 'evry'. Expected one of: any, all, none, or an integer (at least n).
```

Sont concernés : un `quant` inconnu ou inférieur à 1, un `all` sans condition de feuille, un
opérateur non reconnu dans un `match`, une valeur de `match` qui n'est pas un scalaire, un nom de
sous-champ dangereux venu de l'URL, un `alt` inconnu ou privé de son opérande, un filtre
booléen qui n'est ni `true`, ni `false`, ni `null`, un fuseau inconnu, une distance sans point ou sans rayon, [une facette qui ne
se lit pas](facets.md#une-facette-qui-ne-se-lit-pas), et un agrégat hors liste blanche sous `AggregatablePolicy::STRICT`.

> ⚠ **Un refus qui vient de ta déclaration, lui, répond `500`** — un `Field::PATH` mal écrit, une
> clé de position invalide, un `alt` déclaré dans un `Field::ALTERS` qui n'existe pas. Aucune URL ne
> corrigera ça : dire « mauvaise requête » enverrait le client chercher dans son URL une faute qui
> est dans ton code.

**Un opérateur employé hors de son terrain est refusé de la même façon.** Jusqu'en 1.6.0,
il devenait une **égalité**, en silence :

```
?filter={"key":"price","op":"sw","val":12}      ← « les prix qui commencent par 12 »
→ avant : doc.price == 12                        ← « les prix qui valent exactement 12 »
→ maintenant : 400  Unsupported filter operator "sw". Supported here: eq, ne, gt, …
```

Une poignée de résultats plausibles, en `200`, répondant à une question que personne n'avait
posée. Un opérateur qui n'existe pas (`GT`, `>`, `zzz`) tombait dans le même défaut. Une page
vide, ça se remarque ; une page fausse, non.

> `op` **absent** vaut toujours `eq` : c'est le défaut documenté, et le seul cas où retomber
> sur l'égalité est bien ce que l'appelant voulait. Une chaîne vide (`"op":""`) est traitée
> comme une absence — un `<select>` non renseigné en envoie une, et c'est une absence
> exprimée, pas une faute de frappe.

Techniquement, les premiers lèvent une `RequestValidationException`, les seconds une
`ValidationException` — la première **étend** la seconde, donc un `catch` existant les attrape
toujours toutes les deux.

## Voir aussi

- [Filtrage interne `AQL::CONDITIONS` + `AQL::BINDS`](filter-internal.md) — conditions serveur-only, `FilterType::VIRTUAL`.
- [Déclarer un modèle](../models/declaration.md) — toutes les clés d'un modèle, rangées par usage.
- [Fonctions AQL](../aql/aql-functions-strings.md) — équivalents PHP des transformations exposées ici.
- [Glossaire — Alteration](../getting-started/glossary.md#alteration-alt) — définition de `alt`.
