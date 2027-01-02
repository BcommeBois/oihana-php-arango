# Facettes HTTP `?facets=`

Le framework expose, à côté du [filtrage `?filter=`](filter.md), un système de **facettes** sur les routes `GET` adossées à un modèle [`Documents`](../models.md). Là où un filtre compare un **champ scalaire du document courant**, une facette répond à des questions **relationnelles ou multi-valeurs** : « les documents liés à tel sommet », « ceux dont le tableau contient telles valeurs », « ceux ayant un document joint qui matche plusieurs champs »…

Le client envoie son intention en JSON dans le paramètre URL `?facets=`, le framework la convertit en fragments `FILTER` AQL avec *bind variables*, et l'exécute sur la collection cible.

Cette page documente :

1. [Facettes vs filtres vs recherche](#facettes-vs-filtres-vs-recherche) — laquelle utiliser.
2. L'[appel en PHP](#en-php), puis la [syntaxe URL](#syntaxe-url) `?facets=`.
3. La [déclaration côté modèle](#déclaration-côté-modèle) (`Arango::FACETS` + `Facet::TYPE`).
4. Le [catalogue des types de facettes](#catalogue-des-types-de-facettes), avec exemples concrets et AQL généré.
5. Les [opérateurs `op`](#opérateurs-op), la [négation](#négation) et les [comportements par défaut](#comportements-par-défaut).
6. La [sécurité](#sécurité-et-injection-aql) (anti-injection).
7. Les [compteurs de facettes `?facetCounts=`](#compteurs-de-facettes-facetcounts) (ventilations à côté de la liste).

> Chaque parcours d'arêtes écarte aussi les documents supprimés (`FILTER <sommet> != null`) ; les exemples de cette page l'omettent. Voir [Une arête vers un document supprimé](../edges-joins-projection.md#une-arête-vers-un-document-supprimé).

## Facettes vs filtres vs recherche

Le choix entre les trois, leurs différences et leur socle commun sont expliqués dans une seule page : [Recherche & filtrage](search-and-filtering.md#quand-utiliser-quoi).

## En PHP

**La situation.** La collection `users` contient trois utilisateurs :

| Nom | `city` | `tags` |
|---|---|---|
| Alice | Lyon | `[ "sport" , "cuisine" ]` |
| Bob | Lyon | `[ "sport" ]` |
| Zoé | Nantes | `[ "jardin" ]` |

Le modèle `$users` déclare une facette pour la ville, et une pour les mots-clés :

```php
AQL::FACETS =>
[
    'city' => [ Facet::TYPE => Facet::FIELD , Facet::OP => FilterComparator::EQ ] ,
    'tags' => [ Facet::TYPE => Facet::IN ] ,
] ,
```

L'utilisateur coche « cuisine » et « jardin ». Dans l'adresse :

```
?facets={"tags":"cuisine,jardin"}
```

Dans votre code :

```php
use oihana\arango\enums\Arango ;

$users->list( [ Arango::FACETS => [ 'tags' => [ 'cuisine' , 'jardin' ] ] ] ) ; // Alice et Zoé
```

Les deux produisent le même filtre :

```aql
FILTER (@tags_0 IN doc.tags || @tags_1 IN doc.tags)
```

Chaque facette se donne par son nom :

| `Arango::FACETS =>` | Ce que j'obtiens |
|---|---|
| `[ 'city' => 'Lyon' ]` | Alice et Bob |
| `[ 'city' => [ 'Lyon' , 'Nantes' ] ]` | les trois : Lyon **ou** Nantes |
| `[ 'city' => '-Lyon' ]` | Zoé : tous sauf Lyon |
| `[ 'city' => 'Lyon' , 'tags' => 'cuisine' ]` | Alice : les deux facettes sont exigées |
| `[ 'tags' => [ 'op' => 'all.in' , 'val' => [ 'sport' , 'cuisine' ] ] ]` | Alice : elle porte les **deux** mots-clés |

- **Préférez une liste à un texte avec des virgules.** Les deux sont acceptés, mais un texte est coupé à chaque virgule. Une ville qui en contient une, comme `'Saint-Denis, Réunion'`, ne se donne donc que dans une liste.
- **Donnez un tableau, pas un texte JSON.** Un texte, un objet, un nombre ou un booléen lèvent une `RequestValidationException`, de code `400`. C'est vrai pour `list()`, `stream()`, `count()`, `last()`, `bounds()` et `facetCounts()`.
- **`null` et un tableau vide ne choisissent rien.** Tous les documents sont rendus, sans erreur.
- **Une date se donne en texte ou avec un objet `DateTime`**, comme dans un filtre : voir [Une date en PHP](filter.md#une-date-en-php).
- **Une facette non déclarée est refusée**, comme dans l'adresse : une `RequestValidationException`, de code `400`.

Pour compter les documents de chaque valeur, voir [`facetCounts()`](../models/reading.md#facetcounts--compter-par-valeur). Votre code appelle le modèle sans passer par le contrôleur : voir [ce qui est alors à sa charge](search-and-filtering.md#appeler-le-modèle-depuis-votre-code).

## Syntaxe URL

Le paramètre `?facets=` est un **objet JSON** dont chaque clé est le **nom d'une facette déclarée** sur le modèle, et la valeur l'intention de filtrage :

```
?facets={"withStatus":"draft","keywords":"cuisine,jardin"}
```

- Le JSON doit être URL-encodé (la plupart des clients HTTP le font).
- Une facette qui ne se lit pas répond **`400`**, avec un message qui la nomme — voir [Une facette qui ne se lit pas](#une-facette-qui-ne-se-lit-pas).

### Une facette qui ne se lit pas

Une facette restreint une liste. Écartée en silence, elle rend **plus** de documents que la requête n'en demandait, et rien ne le dit au client. Elle est donc refusée :

| La requête | La réponse |
|---|---|
| une clé que le modèle ne déclare pas | `400` |
| un sous-champ qu'une facette complexe ne déclare pas | `400` |
| un opérateur inconnu, ou un agrégateur inconnu | `400` |
| un objet sans valeur : `{"op":"eq"}` | `400` |
| une valeur de la mauvaise forme : un texte là où une facette complexe attend un objet, une liste là où un agrégat attend un nombre | `400` |

```
?facets={"withStatos":"draft"}
→ 400  The facet "withStatos" is not declared.
```

Ce qui ne choisit **rien** n'est pas une erreur — un formulaire l'envoie quand aucune case n'est cochée — et ne filtre pas : `null`, `""`, `[]`, `{}`, un `between` sans aucune borne. Un `op` vide garde celui de la déclaration.

Une faute dans la **déclaration** (opérateur, agrégateur, sens ou fonction `alt` inconnu) n'est pas celle du client : elle lève son exception, et répond `500`.

En PHP :

```php
$facets = [ 'withStatus' => 'draft' , 'keywords' => 'cuisine,jardin' ] ;
$url    = '/articles?facets=' . urlencode( json_encode( $facets ) ) ;
```

## Déclaration côté modèle

Chaque facette exposable est déclarée sous la clé **`Arango::FACETS`** (= `'facets'`) à la construction du modèle. Chaque entrée porte au minimum un **`Facet::TYPE`** :

```php
use oihana\arango\enums\Arango ;
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterComparator ;

$articles = new Documents( $container ,
[
    Arango::FACETS =>
    [
        'withStatus' => [ Facet::TYPE => Facet::FIELD ] ,
        'keywords'   => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'keywords' ] ,
        'location'   => [ Facet::TYPE => Facet::EDGE , AQL::EDGE => 'orgs_places' ] ,
        'author'     => [ Facet::TYPE => Facet::JOIN , AQL::COLLECTION => 'authors' , Facet::PROPERTY => 'authorId' , AQL::FIELDS => 'name' ] ,
    ]
]) ;
```

> La clé d'URL (`"withStatus"`) et la **propriété document** ciblée peuvent différer : voir `Facet::PROPERTY` ci-dessous.

Clés de configuration communes :

| Clé | Rôle | Défaut |
|---|---|---|
| `Facet::TYPE` | Le type de facette (obligatoire). | — |
| `Facet::PROPERTY` | La propriété document visée (alias de la clé d'URL). | la clé de facette |
| `Facet::EXPRESSION` | La fonction qui écrit la valeur d'une [facette calculée](#facetexpression--une-valeur-calculée), à la place de `Facet::PROPERTY` (`FIELD` seulement). | — |
| `Facet::OP` | L'opérateur de comparaison (selon le type). | `eq` (sauf `IN` → `any.in`, `FIELD` → `match`) |
| `AQL::FIELDS` | Le(s) champ(s) recherché(s) (EDGE/JOIN), les sous-champs qu'une requête peut lire (`*_COMPLEX`), les champs qu'elle peut agréger (`*_AGGREGATE`) — CSV ou liste. | `_key` (EDGE/JOIN) ; aucun sinon |
| `AQL::MODEL` | Le modèle cible, dont les `Field::REQUIRES` protègent les champs lus dans le document lié : ceux d'une facette `EDGE` / `JOIN` et de son compte, les sous-champs (EDGE_COMPLEX / JOIN_COMPLEX) et le champ agrégé. | — |
| `AQL::EDGE` | La collection d'edges (EDGE / EDGE_COMPLEX / EDGE_AGGREGATE). | — |
| `AQL::DIRECTION` | Le sens de suivi des arêtes (`INBOUND` / `OUTBOUND` / `ANY`). | `INBOUND` |
| `AQL::COLLECTION` | La collection jointe (JOIN / JOIN_COMPLEX). | — |
| `AQL::KEY` | Le champ côté collection jointe. | `_key` |
| `AQL::ARRAY` | Jointure sur un **tableau** de clés (`IN`). | `false` |

## Catalogue des types de facettes

Les exemples ci-dessous utilisent des collections concrètes (celles du harnais d'intégration `FacetIntegrationTest`).

### `Facet::FIELD` — comparaison sur un champ scalaire

Filtre sur une propriété simple du document (statut, identifiant, prix…). Valeurs CSV en `OR`, préfixe `-` pour exclure une valeur. **Opérateur par défaut : `match` (`=~`, regex)** — pour de l'égalité exacte, préciser `op: eq`.

```php
'withStatus' => [ Facet::TYPE => Facet::FIELD ] ,
'price'      => [ Facet::TYPE => Facet::FIELD , Facet::OP => FilterComparator::GE ] ,
```
```
?facets={"withStatus":"draft"}                    // (doc.withStatus =~ @0)            ⚠ regex : "draft" matche aussi "predraft"
?facets={"withStatus":"draft,review"}             // (doc.withStatus =~ @0 || doc.withStatus =~ @1)
?facets={"withStatus":"-draft"}                    // (doc.withStatus !~ @0)
?facets={"withStatus":"new,open,-draft"}           // ((doc.withStatus =~ @0 || doc.withStatus =~ @1) && doc.withStatus !~ @2)
?facets={"withStatus":{"op":"eq","val":"draft"}}   // (doc.withStatus == @0)            exact
?facets={"price":{"op":"ge","val":100}}            // (doc.price >= @0)                 numérique (le type est préservé)
?facets={"name":{"op":"like","val":"jo%"}}         // (doc.name LIKE @0)
?facets={"withStatus":{"op":"in","val":"new,open"}} // (doc.withStatus IN [@0,@1])
```
Opérateurs : `eq`, `ne`, `gt`, `ge`, `lt`, `le`, `like`, `nlike`, `match` (défaut), `nmatch`, [`in`, `nin`, `between`](#opérateurs-op).

### `Facet::EXPRESSION` — une valeur calculée

Une facette `FIELD` peut porter sur une valeur qu'aucun document n'enregistre : l'état d'un livre, tiré de sa date de publication et de son rayon. Une fonction de la déclaration l'écrit en AQL, et cette même expression sert à **compter** et à **filtrer** :

```php
use oihana\arango\enums\Field ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterComparator ;

use function oihana\arango\db\binds\aqlBind ;

'state' =>
[
    Facet::TYPE       => Facet::FIELD ,
    Facet::OP         => FilterComparator::EQ ,
    Field::REQUIRES   => 'books:state' ,
    Facet::EXPRESSION => fn( array &$binds , string $docRef ) :string =>
        $docRef . '.published == null ? "draft" : ( ' . $docRef . '.shelf IN ' . aqlBind( $publicShelves , $binds , 'publicShelves' ) . ' ? "open" : "held" )' ,
] ,
```
```
?facetCounts=state             // COLLECT value = (doc.published == null ? "draft" : …) WITH COUNT INTO count
?facets={"state":"open"}       // ((doc.published == null ? "draft" : …) == @state_0)
```

La fonction reçoit les variables liées **par référence** (le `&` est nécessaire) et la référence du document. Elle peut aussi être donnée par son nom, comme pour un filtre.

- **Elle n'est appelée que si la facette est écrite**, demandée dans `?facetCounts=` ou `?facets=`. Elle peut donc lier des valeurs : ArangoDB refuse une valeur liée que rien ne lit. Elle est appelée une fois par usage.
- **Les variables sont communes à toute la requête.** Deux facettes, ou un filtre et une facette, peuvent lier la **même** valeur sous le même nom avec `aqlBind()` ; une autre valeur sous un nom déjà pris est une erreur.
- **Le reste ne change pas** : les opérateurs, `Facet::ALT`, `Facet::LIMIT` et `?facetCountsLimit=`, et des comptes calculés sur les mêmes documents que la liste, recherche View et `?metaOnly=` compris.
- **L'opérateur par défaut reste `match`** (une expression régulière) : pour des états, préciser `Facet::OP => FilterComparator::EQ`.

> 🔒 **Une facette calculée se verrouille à la main.** La bibliothèque ne sait pas quels champs l'expression lit : elle n'hérite d'aucun de leurs verrous. Si l'un d'eux est réservé, c'est à la déclaration de porter `Field::REQUIRES`. Seul le verrou d'un champ qui porte **le nom de la facette** est hérité. Voir [Permission](#permission-requires).

Ce que la fonction écrit part tel quel dans la requête : une valeur venue de l'extérieur se lie, elle ne se colle jamais dans le texte.

Une déclaration illisible est la faute du **modèle**, pas du client : `ValidationException`, `500`. C'est le cas d'une `Facet::EXPRESSION` qui n'est pas une fonction ou qui ne rend aucun texte, posée à côté d'une `Facet::PROPERTY`, ou sur un autre type que `FIELD`.

### `Facet::IN` — appartenance à un tableau *(alias `LIST`, `LIST_FIELD`, `LIST_FIELD_SORTED`)*

Filtre sur une propriété **tableau** du document. **Opérateur par défaut : `any.in`** (le document possède **au moins une** des valeurs). Accepte une CSV, une liste, ou un objet `{op, val}`.

```php
'keywords' => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'keywords' ] ,
```
```
?facets={"keywords":"cuisine,jardin"}                        // (@0 IN doc.keywords || @1 IN doc.keywords)   (cuisine OU jardin)
?facets={"keywords":["cuisine","jardin"]}                    // forme tableau, même résultat
?facets={"keywords":{"op":"all.in","val":"cuisine,jardin"}}  // ALL IN  : possède les DEUX
?facets={"keywords":{"op":"none.in","val":["cuisine"]}}      // NONE IN : ne possède AUCUNE
```
Opérateurs (de `FilterArrayComparator`) : `any.in` (défaut), `all.in`, `none.in`, `any.nin`, …

`any.in` lit un index déclaré sur `keywords[*]`, jusqu'à 100 valeurs et sans `alt` — voir [Une liste simple](filter.md#une-liste-simple--la-même-écriture). Les autres opérateurs lisent chaque document.

> `LIST` et `LIST_FIELD` sont des **alias historiques** de `IN` (opérateur `any.in`). `LIST_FIELD_SORTED` garde les mêmes documents, et les range en plus.

#### Ranger selon l'ordre des valeurs demandées — `LIST_FIELD_SORTED`

**La situation.** Avec les utilisateurs du [début de la page](#en-php), on cherche ceux qui aiment le jardin ou le sport, les jardiniers d'abord. Le modèle est trié par nom :

```php
AQL::FACETS       => [ 'tags' => [ Facet::TYPE => Facet::LIST_FIELD_SORTED ] ] ,
AQL::SORTABLE     => [ 'name' ] ,
AQL::SORT_DEFAULT => 'name' ,
```
```
?facets={"tags":"jardin,sport"}   // Zoé, puis Alice et Bob
```

Zoé porte la première valeur demandée, elle passe en tête. Alice et Bob portent tous deux la seconde : le tri par défaut les départage.

```aql
FILTER (@tags_0 IN doc.tags || @tags_1 IN doc.tags)
SORT MIN((doc.tags)[* FILTER POSITION([@tags_0,@tags_1],CURRENT) RETURN POSITION([@tags_0,@tags_1],CURRENT,true)]) ASC, doc.name ASC
```

- **Un document qui porte plusieurs des valeurs compte pour la première demandée.** Avec `"cuisine,sport"`, Alice porte les deux : elle est rangée avec « cuisine ».
- **Un `?sort=` demandé par le client l'emporte** : l'ordre des valeurs n'est alors pas ajouté. Une recherche View classée par pertinence et un `?near=` utilisable l'emportent aussi.
- **Seul `any.in` range, et à partir de deux valeurs différentes.** Avec `all.in`, `none.in` ou une seule valeur, la facette restreint la liste sans la ranger.
- **Deux facettes de ce type se suivent** dans l'ordre où elles sont écrites : la seconde départage les égalités de la première.
- ⚠ **Ce tri ne lit aucun index** : il est calculé pour chaque document trouvé.

### `Facet::EDGE` — existence d'un sommet lié *(simple)*

« Garder les documents liés (ou non liés) à un sommet via une traversée d'edge ». Match sur un ou plusieurs champs du sommet (`AQL::FIELDS`, OR), opérateur configurable. La traversée suit `AQL::DIRECTION` — `INBOUND` par défaut, voir [Sens de traversée](#sens-de-traversée-aqldirection).

```php
'location' => [ Facet::TYPE => Facet::EDGE , AQL::EDGE => 'orgs_places' ] ,
```
```
?facets={"location":1234}            // LENGTH(FOR doc_location IN INBOUND doc orgs_places FILTER doc_location._key == @0 RETURN doc_location._key) > 0
?facets={"location":"1234,5678"}     // … == @0 || … == @1 …                            (lié à 1234 OU 5678)
?facets={"location":"-1234"}         // LENGTH(…) == 0                                  (NON lié à 1234)
?facets={"location":"1234,-5678"}    // (LENGTH(…>0) && LENGTH(…==0))                   (lié à 1234 ET pas à 5678)
?facets={"location":{"op":"in","val":[1234,5678]}}   // … doc_location._key IN [@0,@1] … > 0    (lié à l'un des deux)
?facets={"location":{"op":"nin","val":[1234,5678]}}  // … doc_location._key IN [@0,@1] … == 0   (lié à aucun des deux)
```
**Le type de la valeur compte**, comme pour une facette `FIELD` : un nombre du JSON se compare à un nombre, un booléen à un booléen. Les attributs qu'ArangoDB écrit lui-même (`_key`, `_id`, `_rev`, `_from`, `_to`) sont toujours des textes : un nombre envoyé pour l'un d'eux y est lu comme un texte, et `-1234` l'exclut.
```
?facets={"area":{"op":"le","val":100}}   // AQL::FIELDS => 'area' : … doc_area.area <= 100   les surfaces de 100 au plus
?facets={"area":{"op":"le","val":"100"}} // … doc_area.area <= "100"   toutes les surfaces : ArangoDB range les nombres avant les textes
```
Un champ qui garde des chiffres dans un texte (un code postal) se demande entre guillemets : `{"zip":"97400"}`.

**Recherche multi-champs (l'ex-`THESAURUS`)** — chercher un terme dans plusieurs champs du sommet lié avec `like` :
```php
'subjects' => [ Facet::TYPE => Facet::EDGE , AQL::EDGE => 'has_subject' ,
                AQL::FIELDS => '_key,name,alternateName' , Facet::OP => 'like' ] ,
```
```
?facets={"subjects":"art"}  // LENGTH(FOR doc_subjects IN INBOUND doc has_subject
                            //   FILTER (doc_subjects._key LIKE @0 || doc_subjects.name LIKE @0 || doc_subjects.alternateName LIKE @0)
                            //   RETURN doc_subjects._key) > 0
```
> La même déclaration peut être **comptée** : `?facetCounts=` bucketise les
> sommets liés, voir [Compter des documents liés](#compter-des-documents-liés-facetedge--facetjoin).

### `Facet::EDGE_COMPLEX` — sommet lié matchant plusieurs champs *(complexe)*

Comme `EDGE`, mais la valeur est un **objet** `{champ: condition}` et **tous** les champs doivent matcher **le même sommet** (AND). Chaque champ accepte une valeur, une liste (OR) et la négation `-` (inline `!=`). Une requête ne lit que les [sous-champs que la facette déclare](#les-sous-champs-quune-requête-peut-lire-aqlfields).

```php
'numbers' => [ Facet::TYPE => Facet::EDGE_COMPLEX , AQL::EDGE => 'livestocks_has_numbers' ,
               AQL::FIELDS => [ 'value' , 'kind' ] ] ,
```
```
?facets={"numbers":{"value":"459"}}                  // LENGTH(FOR doc_numbers IN INBOUND doc livestocks_has_numbers FILTER doc_numbers.value == @… RETURN doc_numbers._key) > 0
?facets={"numbers":{"value":"459","kind":"ear"}}     // … value == @ && kind == @ …      (même sommet)
?facets={"numbers":{"value":["459","460"]}}          // … (value == @0 || value == @1) …
?facets={"numbers":{"value":"-459","kind":"ear"}}    // … value != @ && kind == @ …      (négation interne au même sommet)
```

#### Les sous-champs qu'une requête peut lire (`AQL::FIELDS`)

Les noms des sous-champs viennent de l'**URL**. Laissée libre, une facette dirait si n'importe quel champ du document lié porte telle valeur, y compris un champ qu'aucune réponse ne sert. Les trois facettes `*_COMPLEX` sont donc **fermées** : elles lisent les sous-champs de `AQL::FIELDS` (un texte CSV ou une liste, un chemin comme `breeding.alternateName` compris), et répondent `400` à tout autre. Sans `AQL::FIELDS`, elles n'en lisent aucun.

Un sous-champ déclaré suit aussi le `Field::REQUIRES` du modèle qui le décrit :

- `EDGE_COMPLEX` / `JOIN_COMPLEX` : le modèle cible, quand la facette le nomme (`AQL::MODEL`) ;
- `ARRAY_COMPLEX` : le modèle de la facette elle-même, par les `Field::FIELDS` de la liste.

Pour un utilisateur sans ce droit, la condition vaut `false` : la facette ne trouve rien, et la valeur n'atteint jamais la requête.

### `Facet::JOIN` — existence d'un document joint par clé *(simple)*

Le pendant **key-join** d'`EDGE` (pas d'edge : une jointure par attribut). « Garder les documents ayant au moins un document joint dont le champ matche la valeur ». La jointure est `doc_join.<KEY> == doc.<PROPERTY>`.

```php
'author' => [ Facet::TYPE => Facet::JOIN , AQL::COLLECTION => 'authors' ,
              Facet::PROPERTY => 'authorId' , AQL::KEY => '_key' , AQL::FIELDS => 'name' ] ,
```
```
?facets={"author":"alice"}        // LENGTH(FOR doc_author IN authors FILTER doc_author._key == doc.authorId && doc_author.name == @0 RETURN 1) > 0
?facets={"author":"alice,bob"}    // … && (doc_author.name == @0 || doc_author.name == @1) …
?facets={"author":"-spammer"}     // … == 0                                              (exclut les posts liés à "spammer")
?facets={"author":{"op":"like","val":"al"}}  // … doc_author.name LIKE @0 …
?facets={"author":{"op":"nin","val":"alice,bob"}}  // … doc_author.name IN [@0,@1] … == 0
```
- Le type de la valeur compte, comme pour [`EDGE`](#facetedge--existence-dun-sommet-lié-simple).
- `AQL::KEY` : le champ côté collection jointe (défaut `_key`). `Facet::PROPERTY` : le champ côté document principal (défaut = la clé de facette).
- `AQL::ARRAY => true` : la jointure devient `doc_join.<KEY> IN doc.<PROPERTY>` (le document principal porte un **tableau** de clés).

> La même déclaration peut être **comptée** : `?facetCounts=` bucketise les
> documents joints, voir [Compter des documents liés](#compter-des-documents-liés-facetedge--facetjoin).

### `Facet::JOIN_COMPLEX` — document joint matchant plusieurs champs *(complexe)*

Le pendant key-join d'`EDGE_COMPLEX`. Valeur **objet** `{champ: condition}`, champs **ANDés** sur le même document joint. Une requête ne lit que les [sous-champs que la facette déclare](#les-sous-champs-quune-requête-peut-lire-aqlfields).

```php
'comments' => [ Facet::TYPE => Facet::JOIN_COMPLEX , AQL::COLLECTION => 'comments' ,
                AQL::KEY => 'postId' , Facet::PROPERTY => '_key' , AQL::FIELDS => [ 'status' , 'score' ] ] ,
```
```
?facets={"comments":{"status":"approved"}}              // LENGTH(FOR doc_comments IN comments FILTER doc_comments.postId == doc._key && doc_comments.status == @… RETURN 1) > 0
?facets={"comments":{"status":"approved","score":"5"}}  // … status == @ && score == @ …
?facets={"comments":{"status":["a","b"]}}               // … (status == @0 || status == @1) …
?facets={"comments":{"status":"-spam"}}                 // … status != @ …                 (négation interne)
```
Topologies couvertes par `AQL::KEY` / `Facet::PROPERTY` / `AQL::ARRAY` : 1-1 (le doc porte la clé), 1-n inversé (les docs joints référencent le doc), 1-n par tableau.

### `Facet::EDGE_AGGREGATE` / `Facet::JOIN_AGGREGATE` — agrégat sur les documents liés

Au lieu de tester la simple **existence** d'un document lié (`EDGE`/`JOIN` ⇒ `LENGTH(…) > 0`), ces facettes **agrègent un champ numérique** sur **tous** les documents liés et comparent le résultat à un seuil :

```
AGG(FOR doc_x IN <source> [FILTER <jointure>] RETURN doc_x.<champ>) <op> @seuil
```

- `EDGE_AGGREGATE` remonte les sommets liés par traversée **`INBOUND doc <edge>`** (pas de FILTER) ;
- `JOIN_AGGREGATE` itère une collection avec **`FILTER doc_x.<KEY> == doc.<PROPERTY>`** (ou `IN` si `AQL::ARRAY`).

La valeur de requête est l'objet **`{agg, field, op, val}`** ; chaque clé est facultative côté URL et retombe sur la définition :

| Clé | Rôle | Défaut |
|---|---|---|
| `agg` | l'agrégateur : `avg`, `sum`, `min`, `max`, `count` | `Facet::AGG`, sinon `count` |
| `field` | le champ numérique agrégé du document lié (ignoré par `count`) — **doit appartenir à la liste blanche `AQL::FIELDS`** (voir *Permission du champ agrégé*) | `AQL::FIELDS` (1er élément) |
| `op` | le comparateur du seuil (`ge`, `gt`, `le`, `lt`, `eq`, `ne`) | `Facet::OP`, sinon `ge` |
| `val` | le seuil (numérique) — **requis** dans un objet (sinon `400`) | — |

Une valeur **scalaire** est lue comme le seuil directement (`?facets={"comments":5}` ⇒ défauts `count`/`ge`).

#### Exemple 1 — `JOIN_AGGREGATE` (jointure par clé)

Des **articles** et leurs **commentaires** ; un commentaire pointe son article par `articleId`. On veut *« les articles dont la note moyenne des commentaires est ≥ 4 »*.

```php
'comments' => [
    Facet::TYPE     => Facet::JOIN_AGGREGATE ,
    AQL::COLLECTION => 'comments' ,  // collection jointe
    AQL::KEY        => 'articleId' , // champ côté joint     (défaut _key)
    Facet::PROPERTY => '_key' ,      // champ côté principal (défaut = la clé de facette)
    Facet::AGG      => 'avg' ,       // agrégateur par défaut
    AQL::FIELDS     => 'score' ,     // champ agrégé par défaut
    Facet::OP       => 'ge' ,        // comparateur par défaut
] ,
```
```
?facets={"comments":{"agg":"avg","field":"score","op":"ge","val":4}}
// (LENGTH(FOR doc_comments IN comments FILTER doc_comments.articleId == doc._key RETURN 1) > 0
//  && AVERAGE(FOR doc_comments IN comments FILTER doc_comments.articleId == doc._key RETURN doc_comments.score) >= @comments_0)

?facets={"comments":{"val":4}}                       // identique (défauts de la config : avg / score / ge)
?facets={"comments":{"agg":"count","val":3}}         // au moins 3 commentaires
?facets={"comments":{"agg":"sum","field":"score","val":10}}    // somme des notes ≥ 10
?facets={"comments":{"agg":"min","field":"score","val":3}}     // pire note ≥ 3
?facets={"comments":{"agg":"count","op":"lt","val":2}}         // peu commentés (moins de 2, mais au moins 1)
```
`AQL::ARRAY => true` fait passer la jointure à `doc_x.<KEY> IN doc.<PROPERTY>` (le doc principal porte un tableau de clés).

#### Exemple 2 — `EDGE_AGGREGATE` (graphe par arête)

Des **organisations** et leurs **bilans** annuels reliés par une arête `balance_edges` (le bilan pointe l'org). On veut *« les organisations dont le CA moyen des bilans reliés ≥ 1 000 000 »*.

```php
'balanceSheets' => [
    Facet::TYPE => Facet::EDGE_AGGREGATE ,
    AQL::EDGE   => 'balance_edges' , // collection d'arêtes (INBOUND doc)
    Facet::AGG  => 'avg' ,
    AQL::FIELDS => 'revenue' ,
    Facet::OP   => 'ge' ,
] ,
```
```
?facets={"balanceSheets":{"agg":"avg","field":"revenue","op":"ge","val":1000000}}
// (LENGTH(FOR doc_balanceSheets IN INBOUND doc balance_edges RETURN 1) > 0
//  && AVERAGE(FOR doc_balanceSheets IN INBOUND doc balance_edges RETURN doc_balanceSheets.revenue) >= @balanceSheets_0)

?facets={"balanceSheets":{"agg":"sum","field":"revenue","val":5000000}}  // CA cumulé ≥ 5 M
?facets={"balanceSheets":{"agg":"count","op":"ge","val":3}}              // au moins 3 bilans déposés
?facets={"balanceSheets":{"agg":"max","field":"revenue","val":2000000}} // meilleure année ≥ 2 M
```

> **`count` généralise l'existentiel.** `{"agg":"count","op":"gt","val":0}` reproduit exactement le `LENGTH(…) > 0` des facettes `EDGE`/`JOIN`.

> ⚠️ **Ensembles liés vides.** Une facette aggregate ne matche **que** les documents ayant **au moins un** document lié (d'où la garde `LENGTH(…) > 0 && …` dans l'AQL). C'est volontaire : en AQL `AVERAGE([])`/`MIN([])`/`MAX([])` valent `null` (et `SUM([])`/`COUNT([])` valent `0`), et comme `null` se trie **sous** tout nombre, un seuil `lt`/`le` ferait sinon remonter par accident les documents **sans aucun** lié.
>
> Exemple : avec trois orgs `o1` (bilans 1,2 M / 0,9 M), `o2` (bilan 0,2 M) et `o3` (aucun bilan), la requête `?facets={"balanceSheets":{"agg":"min","field":"revenue","op":"lt","val":500000}}` ne renvoie **que `o2`** — `o3` est exclu par la garde, alors que sans elle `MIN([]) = null < 500000` l'aurait fait remonter.
>
> **Des documents liés sans valeur** comptent de même : avec `avg`, `min` et `max`, un seuil `lt`/`le` écarte un document dont aucun lié ne porte le champ, car l'agrégat vaut `null`. L'AQL le demande alors directement (`AGG(…) > null && AGG(…) < @seuil`). `sum` vaut `0` dans ce cas, et se compare comme tel.

> **Pas de négation `-` ni d'`alt`** sur les facettes aggregate : l'`op` porte déjà le sens (`ne`/`lt`/…), et le champ comme le seuil sont numériques. Un `field` venant de l'URL est validé (`assertAttributeName`) **et doit appartenir à la liste blanche `AQL::FIELDS`** (voir ci-dessous) ; un `agg` inconnu est refusé (`400`).

#### Permission du champ agrégé (liste blanche `AQL::FIELDS` + `AQL::MODEL`)

Le champ agrégé peut venir de l'**URL** (`{"field":"…"}`). Laissé libre, il serait un **oracle** : `{"agg":"max","field":"salary",…}` + une dichotomie sur `val` reconstruit une **borne** d'un champ pourtant caché. Deux verrous le ferment.

**Verrou 1 — liste blanche, fermée par défaut.** L'URL ne peut choisir qu'un champ **déclaré** dans `AQL::FIELDS` : une **chaîne** = le seul champ autorisé, une **liste** = l'ensemble autorisé (son 1ᵉʳ élément est le défaut). Un champ hors liste — ou n'importe quel champ si **rien** n'est déclaré — **neutralise la facette** (`false`).

La situation. Une facette qui déclare un seul champ, et une requête qui en réclame un autre :

```php
'balanceSheets' => [ Facet::TYPE => Facet::EDGE_AGGREGATE , AQL::EDGE => 'balance_edges' , AQL::FIELDS => 'revenue' ] ,
```
```
?facets={"balanceSheets":{"agg":"max","field":"revenue","val":X}}   // ✅ dans la liste → agrège revenue
?facets={"balanceSheets":{"agg":"max","field":"salary","val":X}}    // ❌ hors liste → facette neutralisée (false)
```
Pour autoriser plusieurs champs : `AQL::FIELDS => [ 'revenue' , 'ebitda' ]`.

**Verrou 2 — verrou de lecture du champ cible (opt-in `AQL::MODEL`).** Si la facette déclare son **modèle cible**, le champ agrégé hérite du `Field::REQUIRES` de ce modèle, **par utilisateur** :

```php
'balanceSheets' => [
    Facet::TYPE => Facet::EDGE_AGGREGATE , AQL::EDGE => 'balance_edges' ,
    AQL::FIELDS => [ 'revenue' , 'ebitda' ] , AQL::MODEL => Models::BALANCE ,
] ,
```

Si `revenue` porte `Field::REQUIRES => 'finance:read'` dans le modèle `BALANCE`, la facette est **neutralisée** pour un utilisateur sans ce droit (et agrège normalement pour un utilisateur autorisé). Sans `AQL::MODEL`, ce verrou est **sauté** — seule la liste blanche s'applique.

> ⚠️ **Migration.** Une facette aggregate qui laissait l'URL choisir le `field` **sans** déclarer `AQL::FIELDS` doit désormais le déclarer (même bascule *fermée par défaut* que `?sort=` / `?groupBy=`). Une facette qui déclarait déjà `AQL::FIELDS` et interroge ce même champ est inchangée.

### `Facet::ARRAY_COMPLEX` — tableau d'objets embarqués *(complexe)*

« Garder les documents dont une propriété **tableau embarqué** contient au moins un élément matchant les conditions ». Valeur **objet** `{sous-champ: condition}`. Une requête ne lit que les [sous-champs que la facette déclare](#les-sous-champs-quune-requête-peut-lire-aqlfields). Un document sans la liste est écarté.

```php
'workshops' => [ Facet::TYPE => Facet::ARRAY_COMPLEX , AQL::FIELDS => 'breeding.alternateName' ] ,
```
```
?facets={"workshops":{"breeding.alternateName":"pig"}}            // LENGTH(FOR doc_workshops IN (IS_ARRAY(doc.workshops) ? doc.workshops : []) FILTER doc_workshops.breeding.alternateName == @… RETURN 1) > 0
?facets={"workshops":{"breeding.alternateName":["pig","cattle"]}} // … == @0 || == @1 …    (un élément pig OU cattle)
?facets={"workshops":{"breeding.alternateName":["-pig","cattle"]}}// … == @1 && != @0 …    (un élément cattle ET pas pig)
```

## Opérateurs `op`

Les facettes **réutilisent le vocabulaire des filtres** — aucun code maison :

- Scalaire ([`FilterComparator`](filter.md#opérateurs)) : `eq`, `ne`, `gt`, `ge`, `lt`, `le`, `like`, `nlike`, `match`, `nmatch`.
- Tableau ([`FilterArrayComparator`](filter.md)) : `any.in`, `all.in`, `none.in`, `any.nin`, `all.nin`, `none.nin`, …

L'`op` se déclare soit en config (`Facet::OP`), soit par requête dans un objet `{ "op": "…", "val": … }`. Un `op` inconnu est **refusé** : `400` dans une requête, une `ValidationException` dans la déclaration.

**Un maximum écarte les documents sans valeur**, comme [dans un filtre](filter.md#une-valeur-absente-nest-sous-aucun-maximum) : `lt`, `le` et un `between` sans `min` sur `FIELD`, `EDGE` et `JOIN`. Les opérateurs de tableau écrivent la valeur **à gauche** (`[@v] ANY >= doc.x`) : ce sont `any.gt`, `any.ge`, `all.gt` et `all.ge` qui donnent un maximum à la propriété, et qui écartent les documents sans elle.

La facette `FIELD` accepte aussi l'opérateur **`between`** (plage inclusive), avec les clés `min`/`max` au lieu de `val` ; une borne omise abandonne son côté (comparaison unilatérale), et sans aucune borne la facette ne filtre pas :

```
?facets={"price":{"op":"between","min":100,"max":200}}
// (doc.price >= @price_min && doc.price <= @price_max)
```

Deux opérateurs comparent la propriété à **toute la liste** des valeurs, sur `FIELD`, `EDGE` et `JOIN` : `in` garde les documents qui portent l'une d'elles, `nin` ceux qui n'en portent aucune.

**La situation.** L'utilisateur coche deux villes, « Lyon » et « Nantes ». Il veut voir les utilisateurs de ces villes, ou tous les autres.

```
?facets={"city":{"op":"in","val":["Lyon","Nantes"]}}
// (doc.city IN [@city_0,@city_1])

?facets={"city":{"op":"nin","val":["Lyon","Nantes"]}}
// (doc.city NOT IN [@city_0,@city_1])
```

- **`in` rend les mêmes documents que `eq`** avec la même liste : `eq` compare les valeurs une par une, `in` toutes ensemble.
- **Un document sans ville est gardé par `nin`** : il ne porte aucune des valeurs exclues.
- **Une liste vide ne filtre pas**, comme pour les autres opérateurs d'une facette. Dans un [filtre](filter.md#opérateurs), `in` avec une liste vide ne garde aucun document.

**La situation.** Chaque utilisateur est relié aux lieux où il travaille : Alice à Lyon et à Nantes, Bob à Nantes. Zoé n'a encore aucun lieu. La facette `place`, de type `EDGE`, compare le nom du lieu :

| `?facets=` | Ce que j'obtiens |
|---|---|
| `{"place":{"op":"in","val":["Lyon","Nantes"]}}` | Alice et Bob : reliés à **l'un** des lieux |
| `{"place":{"op":"nin","val":["Lyon"]}}` | Bob et Zoé : reliés à **aucun** des lieux |

- **Alice est écartée par `nin`**, même si elle travaille aussi à Nantes : un seul lien vers une valeur exclue suffit. C'est la même règle que `"-Lyon"`.
- **Zoé est gardée par `nin`** : sans aucun lieu, elle n'est reliée à aucune valeur exclue.

## Transformations `alt`

Le moteur est celui des filtres, et ses règles aussi : [un paramètre venu d'une requête est une valeur](filter.md#-un-paramètre-venu-dune-requête-est-une-valeur), et [un nom inconnu est refusé](filter.md#un-nom-que-le-catalogue-ne-porte-pas-est-refusé).

Comme les [filtres](filter.md#transformations-alt), une facette peut envelopper la comparaison par des fonctions AQL (`lower`, `trim`, `abs`, `dateDay`…). `alt` agit sur le **champ comparé** (gauche) et/ou la **valeur** (droite) :

- `alt:"lower"` / `alt:["trim","lower"]` → **champ seul** (`LOWER(doc.x) == @v`).
- `alt:{ "key":<chaîne>, "val":<chaîne> }` → une chaîne par côté.
- `alt:{ "key":<chaîne>, "val":true }` → `val:true` = **miroir** (même chaîne des deux côtés), pour une comparaison symétrique (ex. égalité insensible à la casse).

### Deux endroits, l'URL l'emporte

`alt` se déclare **soit dans la définition du modèle** (`Facet::ALT`, défaut pour toutes les requêtes), **soit dans la requête URL** (`{op,val,alt}`, au cas par cas). Si les deux sont présents, **l'URL gagne** — exactement comme `op`.

**① Figé dans la définition** — l'email est insensible à la casse pour tout le monde ; le client envoie une valeur brute :
```php
Arango::FACETS => [
    Prop::EMAIL => [
        Facet::TYPE => Facet::FIELD ,
        Facet::OP   => FilterComparator::EQ ,
        Facet::ALT  => [ 'key' => 'lower' , 'val' => true ] , // défaut appliqué à chaque requête
    ] ,
]
```
```
?facets={"email":"JEAN@X.COM"}
// (LOWER(doc.email) == LOWER(@0))
```

**② Fourni par l'URL** — aucun `alt` en définition, le client décide :
```
?facets={"email":{"op":"eq","val":"JEAN@X.COM","alt":{"key":"lower","val":true}}}
// (LOWER(doc.email) == LOWER(@0))
```

**③ L'URL surcharge la définition** — définition `upper`, requête `lower` ⇒ c'est `lower` :
```
?facets={"email":{"val":"jean@x.com","alt":{"key":"lower","val":true}}}
// (LOWER(doc.email) == LOWER(@0))
```

### Sur les facettes liées (EDGE / JOIN)

`alt` enveloppe le **champ du document lié** et la valeur, à l'intérieur du `LENGTH(…)` :
```php
Prop::LOCATION => [
    Facet::TYPE => Facet::EDGE , AQL::EDGE => 'orgs_places' ,
    AQL::FIELDS => 'name' , Facet::ALT => [ 'key' => 'lower' , 'val' => true ] ,
]
```
```
?facets={"location":"paris"}
// LENGTH(FOR v IN INBOUND doc orgs_places FILTER LOWER(v.name) == LOWER(@0) RETURN …) > 0
```

> ⚠️ **Extracteurs vs normaliseurs** — même règle que les filtres : pour un **extracteur** (`dateYear`, `count`…) la valeur fournie est *déjà* la cible, gardez la forme chaîne `alt:"dateYear"` (champ seul) ; pour un **normaliseur symétrique** (`lower`, `abs`…), utilisez la forme objet ou `val:true`.

### Sur les facettes complexes (`EDGE_COMPLEX` / `JOIN_COMPLEX` / `ARRAY_COMPLEX`)

Pour les facettes complexes, `alt` se déclare **uniquement dans la définition** (`Facet::ALT`) et s'applique **globalement à tous les sous-champs** de l'objet `{sous-champ : condition}` :

```php
Prop::NUMBERS => [
    Facet::TYPE => Facet::EDGE_COMPLEX , AQL::EDGE => 'has_numbers' , AQL::FIELDS => 'value,kind' ,
    Facet::ALT  => [ 'key' => 'lower' , 'val' => true ] , // s'applique à CHAQUE sous-champ
]
```
```
?facets={"numbers":{"value":"459","kind":"EAR"}}
// LENGTH(FOR v IN … FILTER LOWER(v.value) == LOWER(@0) && LOWER(v.kind) == LOWER(@1) RETURN …) > 0
```
La clé structurelle de jointure (`doc_x.<KEY> == doc.<PROPERTY>` d'un `JOIN_COMPLEX`) n'est **jamais** enveloppée — seules les conditions de sous-champs le sont.

> **Limite (volontaire, Option A).** Pour les complexes, `alt` est **global** : on ne peut pas (encore) cibler un seul sous-champ, ni le fournir par l'URL au cas par cas. C'est le cas d'usage principal (« cette facette liée est insensible à la casse »). La granularité **par sous-champ** (forme `{sous-champ:{val,alt}}` dans l'URL) est possible techniquement mais **non prévue à ce stade** — elle pourra être ajoutée si un besoin concret apparaît.

### Sur la facette `Facet::IN` (membership tableau)

`Facet::IN` (et ses alias `LIST` / `LIST_FIELD` / `LIST_FIELD_SORTED`) accepte `alt` côté définition **et** URL, comme FIELD/EDGE/JOIN. Particularité : la propriété comparée est un **tableau**, donc le côté champ est **projeté élément par élément** (`doc.tags[* RETURN LOWER(CURRENT)]`) — un simple `LOWER(doc.tags)` renverrait `null`. Le côté valeur enveloppe chaque valeur demandée ; l'ordre de `LIST_FIELD_SORTED` compare les mêmes valeurs transformées :

```
?facets={"tags":{"val":["TECH","News"],"alt":{"key":"lower","val":true}}}
// TO_ARRAY([LOWER(@0),LOWER(@1)]) ANY IN doc.tags[* RETURN LOWER(CURRENT)]
```

La propriété peut aussi être un champ lu dans une **liste d'objets**.

**La situation.** Un produit a deux offres, l'une vendue par « DUPONT », l'autre par « Martin ». La facette `seller` lit le vendeur de chaque offre, et l'utilisateur cherche « dupont » en minuscules :

```php
'seller' => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'offers[*].seller' , Facet::ALT => [ 'key' => 'lower' , 'val' => true ] ] ,
```
```
?facets={"seller":"dupont"}   // le produit est trouvé
// TO_ARRAY([LOWER(@0)]) ANY IN (doc.offers[*].seller)[* RETURN LOWER(CURRENT)]
```

Couvert : **`FIELD`, `EDGE`, `JOIN`, `IN`** (+ alias `LIST*`) — champ + valeur, définition **ou** URL — et **`EDGE_COMPLEX` / `JOIN_COMPLEX` / `ARRAY_COMPLEX`** (global via la définition). Aucun risque d'injection : les noms de fonctions sont sur liste blanche (une fonction inconnue est refusée), seules les valeurs sont liées.

## Négation

La sémantique du préfixe `-` **dépend du type**, et c'est volontaire :

| Type | `-valeur` signifie | AQL |
|---|---|---|
| `FIELD` | exclut la valeur, avec l'opérateur négatif (`match`→`nmatch`, `eq`→`ne`, `like`→`nlike`, `in`→`nin`) | `doc.x !~ @` |
| `IN` | utiliser `op: none.in` au niveau ensemble | `… NONE IN doc.x` |
| `EDGE` / `JOIN` *(simple)* | **exclusion** : le document n'est lié à aucune valeur niée | `LENGTH(…) == 0` |
| `EDGE_COMPLEX` / `JOIN_COMPLEX` / `ARRAY_COMPLEX` | **négation interne** : il existe un doc lié dont le champ **≠** valeur | `… != @ …` (dans `LENGTH(…) > 0`) |

> **Valeurs voulues et valeurs exclues ensemble.** Le document porte **l'une** des valeurs voulues **et aucune** des valeurs exclues, dans n'importe quel ordre : `"new,open,-draft"` se lit `((x =~ new || x =~ open) && x !~ draft)`. La même règle vaut pour la liste d'un sous-champ dans une facette complexe.

> Pour les facettes complexes, la négation est **existentielle interne** (« il existe un élément ≠ X »), pas « exclure les documents contenant X » — c'est la seule sémantique cohérente avec le couplage multi-champs sur le même document lié.

### Chercher une valeur qui commence par un tiret

Dans une facette, un tiret placé devant une valeur l'**exclut**, même quand la requête donne un opérateur. Il existe une écriture pour chercher une valeur dont le tiret fait vraiment partie.

**La situation.** Trois produits portent un code : le vélo `A12`, le cerf-volant `-A12` et la tente `B7`. La facette `code` est de type `FIELD`, avec l'opérateur `eq` :

| `?facets=` | Ce que j'obtiens |
|---|---|
| `{"code":"A12"}` | le vélo |
| `{"code":"-A12"}` | le cerf-volant et la tente : tous **sauf** `A12` |
| `{"code":{"op":"in","val":[["-A12"]]}}` | le cerf-volant : le code `-A12` lui-même |
| `{"code":"--A12"}` | le vélo et la tente : tous **sauf** `-A12` |

- **Les deux crochets comptent.** Dans une liste placée **dans une liste**, chaque valeur est lue telle quelle : `[["-A12","B7"]]` cherche l'un de ces deux codes. Avec un seul crochet, `["-A12"]` exclut encore `A12`.
- **Seul le premier tiret exclut** : c'est pourquoi `--A12` exclut `-A12`.
- **`EDGE` et `JOIN` suivent les mêmes règles** que `FIELD`.
- **`Facet::IN` et l'opérateur `nin` n'interprètent pas le tiret** : `-A12` y est toujours le code lui-même.
- **Une facette complexe ne peut pas chercher une telle valeur** : le tiret y exclut toujours. Passez par un [filtre](filter.md), où le tiret est un caractère comme un autre.

## Comportements par défaut

| Type | `op` défaut | Champ(s) défaut | Forme de valeur |
|---|---|---|---|
| `FIELD` | `match` (`=~`) | la clé (ou `Facet::PROPERTY`) | scalaire / CSV / `{op,val,alt}` |
| `IN` (+ alias) | `any.in` | la clé (ou `Facet::PROPERTY`) | CSV / liste / `{op,val,alt}` |
| `EDGE` | `eq` | `_key` (`AQL::FIELDS`) | scalaire / CSV / `{op,val,alt}` |
| `JOIN` | `eq` | `_key` (`AQL::FIELDS`) | scalaire / CSV / `{op,val,alt}` |
| `EDGE_COMPLEX` | `eq`/`!=` par champ | aucun (`AQL::FIELDS` requis) | objet `{champ:cond}` *(+ `Facet::ALT` global)* |
| `JOIN_COMPLEX` | `eq`/`!=` par champ | aucun (`AQL::FIELDS` requis) | objet `{champ:cond}` *(+ `Facet::ALT` global)* |
| `ARRAY_COMPLEX` | `eq`/`!=` par champ | aucun (`AQL::FIELDS` requis) | objet `{champ:cond}` *(+ `Facet::ALT` global)* |

Plusieurs facettes d'une même requête sont jointes par `&&`.

## Sécurité et injection AQL

Le contrat est strict : **seules les valeurs liées (`@bind`) sont sous contrôle de l'utilisateur**.

- Les **valeurs** passent toujours par un *bind* paramétré (jamais injectables).
- Les **opérateurs** sont whitelistés (inconnu → `400`).
- Les **clés de facette** sont whitelistées (`Arango::FACETS` du modèle ; clé absente → `400`).
- Les **noms de sous-champs** des facettes complexes (issus de l'URL et concaténés dans `doc.<champ>`) sont whitelistés (`AQL::FIELDS` ; tout autre nom → `400`), et les noms déclarés sont validés par [`assertAttributeName`](helpers.md#garde-anti-injection--isattributename--assertattributename).

## Permission (`REQUIRES`)

Comme les filtres, une facette sur un champ **caché à la lecture** (`Field::REQUIRES`) fuit : utilisée comme filtre elle laisse ce champ restreindre le jeu ; via `?facetCounts=`, elle renvoie ses **valeurs distinctes et leurs comptes en clair** (oracle direct).

La permission est **héritée** de l'attribut que la facette lit — son `Facet::PROPERTY`, ou à défaut son nom — et du champ qui porte le nom de la facette ([le champ lu, sous tous ses noms](../projection.md#ce-quun-verrou-ferme--le-champ-lu-sous-tous-ses-noms)), **ou** par un `Field::REQUIRES` posé directement sur la définition de facette (elle est déjà un tableau) :

```php
public array $fields = [ 'name' => true , 'salary' => [ Field::REQUIRES => 'hr:read' ] ] ;
public ?array $facets = [ 'salary' => [ Facet::TYPE => Facet::FIELD ] ] ; // hérite de $fields
// ou explicite : 'salary' => [ Facet::TYPE => Facet::FIELD , Field::REQUIRES => 'hr:read' ]
```

| Surface | Refusée → |
|---|---|
| `?facets=` (facette-filtre) | **neutralisée en `false`** (comme un filtre — jamais élargie) |
| `?facetCounts=` (distribution) | **dimension écartée** (retire une sortie, n'assouplit rien) |

**Une liste montrée en partie.** Quand la projection ne montre que certains éléments d'une liste (`Field::WHERE`), une facette ne trouve que ceux-là — voir [Ce que lit une requête](conditional-fields.md#ce-que-lit-une-requête).

> **Fail-open** identique aux filtres (aucun `REQUIRES` ou aucun *authorizer* → facette normale). **Champ agrégé** : le champ d'une facette aggregate est verrouillé par **liste blanche** (`AQL::FIELDS`) et, en option, par le `Field::REQUIRES` du **modèle cible** (`AQL::MODEL`) — voir *Permission du champ agrégé*. **Sous-champs d'une facette complexe** : les deux mêmes verrous — voir [Les sous-champs qu'une requête peut lire](#les-sous-champs-quune-requête-peut-lire-aqlfields). **Facettes de relation** (EDGE/JOIN) : verrouillées par un `Field::REQUIRES` posé **sur la facette** (pas d'héritage automatique depuis une relation homonyme), et par ceux du **modèle cible** quand la facette le nomme (`AQL::MODEL`) : un champ réservé est retiré de la recherche, la facette ne trouve rien s'il n'en reste aucun, et son compte n'est pas servi. Voir [La projection des champs](../projection.md) et [Tri](sort.md#permission-de-tri).

## Compteurs de facettes `?facetCounts=`

Les facettes ci-dessus **filtrent** la liste. Pour afficher, à côté de la liste, le **nombre de documents par valeur** de chaque facette (la barre latérale « Catégorie : Cuisine (42), Voyage (17) »), on demande des **compteurs**. Un compteur ne **restreint jamais** la liste — il dénombre sur ce que la liste affiche déjà, donc il n'entre jamais en conflit avec `?filter=` / `?facets=` (il en *hérite* les filtres) :

```
GET /articles?facetCounts=category,keywords
```

- Les dimensions sont des **clés de `Arango::FACETS`** déjà déclarées (les facettes filtrables deviennent les facettes comptées) ; une clé inconnue est ignorée.
- Types supportés : `Facet::FIELD` (champ scalaire, ou [valeur calculée](#facetexpression--une-valeur-calculée)), `Facet::IN` (appartenance à un tableau, dépliée), les **sous-champs de tableaux d'objets via `[*]`** (ex. `offers[*].priceCurrency`) et les facettes **liées** `Facet::EDGE` / `Facet::JOIN` (voir plus bas) ; les autres types sont ignorés.
- Les comptes sont **conjonctifs** : calculés sur l'ensemble **déjà filtré** (mêmes `?filter` / `?facets` / `?search` que la liste). Avec une [recherche View](search/overview.md) active, chaque sous-requête de comptage itère la View avec le **même `SEARCH`** que la liste, donc les buckets reflètent exactement l'ensemble affiché.

Les buckets sont renvoyés sous la clé `facets` de l'enveloppe de succès standard,
à côté de `total`, **sans modifier** la liste de documents :

```json
{
  "status": "success",
  "url": "https://api.example.org/articles?facetCounts=category,keywords",
  "count": 50,
  "total": 120,
  "facets": {
    "category": [ {"value":"Cuisine","count":42}, {"value":"Voyage","count":17} ],
    "keywords": [ {"value":"bio","count":31}, {"value":"local","count":12} ]
  },
  "result": [ /* …documents filtrés… */ ]
}
```

AQL généré (une sous-requête `LET` par dimension, cf. [`aqlCollect`](../aql/aql-operations.md#aqlcollect)) :
```aql
LET category = (FOR doc IN @@articles FILTER <mêmes filtres> COLLECT value = doc.category WITH COUNT INTO count SORT count DESC RETURN { value, count })
LET keywords = (FOR doc IN @@articles FILTER <mêmes filtres> FOR item IN (IS_ARRAY(doc.keywords) ? doc.keywords : []) COLLECT value = item WITH COUNT INTO count SORT count DESC RETURN { value, count })
RETURN { category, keywords }
```

Chaque boucle d'une facette « liste » (et chaque saut `[*]` ci-dessous) parcourt `IS_ARRAY(x) ? x : []` : un
document où la liste manque, vaut `null` ou n'est pas une liste ne compte rien. Une boucle nue sur une telle valeur
est une erreur AQL (1563) qui ferait échouer toute la requête des facettes.

### Compter un sous-champ d'un tableau d'objets (`[*]`)

Le côté comptage atteint les **mêmes chemins** que les côtés [filtre](filter.md) et
[recherche](search/overview.md) acceptent déjà. Un `Facet::PROPERTY` portant le
marqueur d'expansion `[*]` (ex. `offers[*].priceCurrency`) compte un **sous-champ
d'un tableau d'objets embarqué** : le tableau est déplié et le sous-champ projeté,
de sorte que **chaque élément compte pour son propre bucket**. C'est de la pure
parité de notation — cela n'ajoute aucun pouvoir de restriction et ne **couple
pas** les compteurs de facettes à `?filter=`.

Soit un produit avec un tableau `offers` embarqué :

```json
{ "_key": "prod-1", "category": "outillage",
  "offers": [ { "priceCurrency": "EUR" }, { "priceCurrency": "USD" } ] }
```

On déclare la facette comptable, pointant sur le sous-champ du tableau :

```php
Arango::FACETS => [
    'currency' => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'offers[*].priceCurrency' ] ,
]
```
```
GET /products?filter={"category":"outillage"}&facetCounts=currency
```

La sous-requête de comptage déplie le tableau et projette le sous-champ (et hérite
toujours du filtre de la liste) :

```aql
LET currency = (FOR doc IN @@products FILTER doc.category == @0
                FOR item IN (IS_ARRAY(doc.offers) ? doc.offers : [])
                COLLECT value = item.priceCurrency WITH COUNT INTO count
                SORT count DESC RETURN { value, count })
```
```json
"facets": { "currency": [ {"value":"EUR","count":120}, {"value":"USD","count":45} ] }
```

- Le marqueur `[*]` est le signal : il **prime** sur le type `FIELD` / `IN` déclaré.
- **Chaque `[*]` est une boucle `FOR`**, donc les tableaux d'objets imbriqués sont comptés par feuille ; le chemin entre deux marqueurs descend à l'intérieur de l'élément (`a[*].b.c[*].d`).
- Le conteneur et le sous-champ sont gardés par [`assertAttributeName`](helpers.md#garde-anti-injection--isattributename--assertattributename) : un chemin dangereux fait échouer la facette, sans jamais atteindre l'AQL.
- `offers[*]` sans sous-champ compte l'élément lui-même (comme une facette `IN` simple).
- Si la projection ne montre qu'une partie de la liste (`Field::WHERE`), **seuls les éléments montrés sont comptés** — voir [Ce que lit une requête](conditional-fields.md#ce-que-lit-une-requête).

Les tableaux imbriqués se déplient d'un cran par marqueur — ex. `offers[*].prices[*].currency` :

```aql
LET currency = (FOR doc IN @@products FILTER <mêmes filtres>
                FOR item  IN (IS_ARRAY(doc.offers) ? doc.offers : [])
                FOR item2 IN (IS_ARRAY(item.prices) ? item.prices : [])
                COLLECT value = item2.currency WITH COUNT INTO count
                SORT count DESC RETURN { value, count })
```

> C'est le bon outil quand on veut **plusieurs ventilations indépendantes** dans une réponse. Pour transformer la liste elle-même en **une** agrégation, voir le [Regroupement `?groupBy=` / `?group=`](grouping.md).

### Compter des documents liés (`Facet::EDGE` / `Facet::JOIN`)

La situation. Le **lieu** d'un article n'est pas un champ de l'article : c'est un
sommet atteint par une arête, ou un document joint par clé. La facette sait déjà
**filtrer** dessus (`?facets={"location":"1234"}`) — la barre latérale veut
maintenant le nombre **à côté de chaque valeur** : « Paris (12), Lyon (8) ». Une
dimension liée compte les documents à l'**autre bout de la relation**, sur le
même ensemble filtré que n'importe quel autre compteur.

On déclare quel champ du document **lié** devient la valeur du bucket avec
`Facet::VALUE` (défaut `_key`) — tout le reste est la déclaration sur laquelle la
facette filtre déjà :

```php
Arango::FACETS => [
    // Arête : les sommets atteints par une traversée INBOUND
    'location' => [
        Facet::TYPE  => Facet::EDGE ,
        AQL::EDGE    => 'organizations_places' ,
        Facet::VALUE => 'name' ,  // le champ du sommet qui alimente `value` (défaut _key)
    ] ,
    // Jointure par clé : les documents joints sur doc.authorId == author._key
    'author' => [
        Facet::TYPE     => Facet::JOIN ,
        AQL::COLLECTION => 'authors' ,
        Facet::PROPERTY => 'authorId' , // côté principal, inchangé (la jointure, pas le bucket)
        Facet::VALUE    => 'name' ,
    ] ,
]
```
```
GET /articles?facetCounts=location,author
```

La relation est la source du comptage : une traversée d'arête n'a besoin d'aucun
prédicat — elle vise déjà les bons sommets — tandis qu'une jointure ouvre la
collection et la resserre avec son match :

```aql
LET location = (FOR doc IN @@articles FILTER <mêmes filtres>
                FOR doc_location IN INBOUND doc organizations_places
                COLLECT value = doc_location.name WITH COUNT INTO count
                SORT count DESC RETURN { value, count })
LET author   = (FOR doc IN @@articles FILTER <mêmes filtres>
                FOR doc_author IN authors FILTER doc_author._key == doc.authorId
                COLLECT value = doc_author.name WITH COUNT INTO count
                SORT count DESC RETURN { value, count })
```
```json
"facets": { "location": [ {"value":"Paris","count":12}, {"value":"Lyon","count":8} ] }
```

- **`Facet::VALUE` nomme le bucket, jamais la jointure.** Sur un `JOIN`,
  `Facet::PROPERTY` garde son sens — le côté principal du prédicat de jointure —
  donc les deux n'entrent jamais en concurrence. Bucketer sur un **libellé**
  (`name`) plutôt que sur le `_key` par défaut rend le bucket auto-suffisant :
  l'UI n'a plus rien à résoudre.
- **La déclaration de jointure est partagée avec la facette filtrante**, donc une
  dimension compte exactement sur la relation qu'elle filtre : `AQL::KEY` (côté
  joint, défaut `_key`) couvre le un-à-plusieurs inversé, et `AQL::ARRAY => true`
  transforme le prédicat en test d'appartenance quand le côté principal porte un
  **tableau de clés** (`doc_tags._key IN doc.tagIds`).
- **`AQL::MODEL` nomme le modèle lié**, dont les champs réservés (`Field::REQUIRES`) ne
  sont alors plus comptés. La collection seule ne permet pas de le retrouver.
- **`AQL::DIRECTION` dit dans quel sens les arêtes sont suivies** — voir
  [Sens de traversée](#sens-de-traversée-aqldirection) plus bas. Elle vaut aussi
  pour les constructeurs de filtre : une seule déclaration sert les deux.
- **Une facette liée ne déplie jamais le document principal.** Sa source est la
  relation, donc un marqueur `[*]` dans son `Facet::PROPERTY` est une déclaration
  fautive et se voit **refusée**, plutôt que de compter en silence les clés
  brutes au lieu des documents joints. Les noms déclarés — collection d'arêtes,
  collection jointe, clés de jointure et `Facet::VALUE` — sont gardés par
  [`assertAttributeName`](helpers.md#garde-anti-injection--isattributename--assertattributename) ;
  une collection **manquante** est refusée elle aussi, plutôt que compilée en
  `FOR … IN` tronqué.
- **Compte des lignes par défaut**, donc voir `Facet::DISTINCT` ci-dessous — le
  sur-comptage y est plus fréquent que sur un tableau (deux arêtes parallèles
  vers le même sommet, ou plusieurs documents joints).
- Les facettes **agrégats** (`EDGE_AGGREGATE` / `JOIN_AGGREGATE`) comparent un
  seuil au lieu de nommer une dimension : il n'y a pas de bucket à compter, elles
  restent donc ignorées, comme les facettes `*_COMPLEX`.
- ⚠ **Permission** : l'héritage de projection ne peut rien dire d'un champ d'une
  **autre** collection, donc une dimension liée est gardée par le
  `Field::REQUIRES` déclaré **sur la facette elle-même** — exactement comme du
  côté filtrant. Voir [Permission](#permission-requires).
- **Fonctionne sous une [recherche View](search/overview.md)** : quand `?search=`
  est actif, la sous-requête de comptage itère la View et la traversée part de la
  ligne de View (`doc._key` y est disponible, donc `Facet::DISTINCT` marche aussi)
  — mesuré en live. ⚠ En **cluster**, une traversée dans une sous-requête réclame
  un `WITH` nommant les collections de sommets, que la requête n'émet pas ; la
  librairie vise le serveur unique (c'est déjà le cas d'une facette `EDGE`
  employée comme filtre).

### Sens de traversée (`AQL::DIRECTION`)

La situation. Une arête a un sens, et une facette doit la suivre dans le bon.
Si les termes de vocabulaire pointent **vers** vos documents (`terme → document`),
on les atteint en `INBOUND` ; si vos documents pointent **vers** les termes
(`document → terme`), on les atteint en `OUTBOUND`.

Ça compte plus qu'il n'y paraît, parce que **le mauvais sens est silencieux**. La
traversée reste de l'AQL valide ; elle ne correspond simplement à rien — donc la
dimension renvoie une liste de seaux **vide**, en `200`, sans un avertissement.
Vue seule, elle est indistinguable de « cette relation n'a aucune valeur ».

```php
Arango::FACETS => [
    // Le document est le `_from` : les arêtes en SORTENT.
    'subject' => [
        Facet::TYPE    => Facet::EDGE ,
        AQL::EDGE      => 'articles_subjects' ,
        AQL::DIRECTION => Traversal::OUTBOUND ,
        Facet::VALUE   => 'name' ,
    ] ,
]
```
```aql
FOR doc_subject IN OUTBOUND doc articles_subjects
```

- **Valeurs** : `Traversal::INBOUND` (le défaut), `Traversal::OUTBOUND` et
  `Traversal::ANY` — lié dans un sens ou dans l'autre, la bonne réponse pour une
  relation non orientée. ⚠ Avec `ANY`, un document lié **dans les deux sens** au
  même sommet est atteint deux fois : `Facet::DISTINCT` y gagne son utilité.
- **Le défaut est `INBOUND`**, c'est-à-dire ce que compilait toute facette liée
  avant que l'option existe : une déclaration qui ne dit rien garde sa requête
  octet pour octet.
- **Elle vaut aussi côté filtre** (`Facet::EDGE`, `EDGE_COMPLEX`,
  `EDGE_AGGREGATE`) — une seule déclaration, donc une dimension *compte toujours
  exactement sur la relation qu'elle filtre*.
- ⚠ **Une valeur inconnue est refusée**, jamais remplacée en silence par le
  défaut. Une faute de frappe qui se replierait deviendrait des seaux vides,
  c'est-à-dire précisément la panne que cette option ferme.
- ⚠ Les **surfaces d'arêtes** (`?edges=`, traversées, hiérarchies) ont pour
  défaut `OUTBOUND`, pas `INBOUND`. Le défaut des facettes diffère pour la seule
  compatibilité ascendante — donc mieux vaut déclarer le sens explicitement que
  se fier à un défaut qui n'est pas le même partout.

### Compter des documents distincts par bucket (`Facet::DISTINCT`)

La situation. Une facette qui **déplie** — que ce soit un sous-champ `[*]`
(`offers[*].sellerId`), une facette d'appartenance `Facet::IN` (`keywords`) ou
une facette **liée** `EDGE` / `JOIN` — compte par défaut les **lignes**, pas les
documents. Si le **même** vendeur apparaît dans 3 offres du **même** produit, ce
produit est compté **3 fois** dans le bucket.

C'est cohérent tant qu'on veut « combien d'éléments matchent ». Mais une barre
latérale d'UI attend en général « combien de **documents** matchent » — le même
nombre que renverrait le filtre d'existence équivalent
`?filter={"key":"offers[*].sellerId","val":"X"}`, qui compte des **documents**
(`LENGTH(...) > 0`). Le compteur par éléments affiche alors un nombre **gonflé**
qui ne correspond pas au nombre de résultats du filtre.

Soit un produit dont le même `sellerId` se répète sur plusieurs offres :

```json
{ "_key": "prod-1",
  "offers": [ { "sellerId": "acme" }, { "sellerId": "acme" }, { "sellerId": "globex" } ] }
```

- Compte **par éléments** (défaut) : `acme` → 2, `globex` → 1.
- Compte **par documents** : `acme` → 1, `globex` → 1 (le produit apparaît une
  seule fois par bucket, comme avec `?filter=`).

Pour basculer sur le comptage par documents, on pose l'option **opt-in**
`Facet::DISTINCT => true` sur la déclaration de la facette :

```php
Arango::FACETS => [
    'seller' => [ Facet::TYPE => Facet::IN , Facet::PROPERTY => 'offers[*].sellerId' , Facet::DISTINCT => true ] ,
]
```

Seule l'**agrégation** change : le `WITH COUNT INTO count` devient un
`AGGREGATE count = COUNT_DISTINCT( doc._key )`. Le dépliage, le tri et la
projection `{ value, count }` restent identiques :

```aql
LET seller = (FOR doc IN @@products FILTER <mêmes filtres>
              FOR item IN (IS_ARRAY(doc.offers) ? doc.offers : [])
              COLLECT value = item.sellerId AGGREGATE count = COUNT_DISTINCT( doc._key )
              SORT count DESC RETURN { value, count })
```

- **Opt-in, rétro-compatible** : sans le flag, le comportement (compte par
  éléments) est **inchangé**.
- S'applique à **toutes les facettes qui déplient** : les sous-champs `[*]`
  (mono‑ et multi‑hops), la famille `Facet::IN` / `Facet::LIST` /
  `Facet::LIST_FIELD` / `Facet::LIST_FIELD_SORTED`, **et** les facettes liées
  `Facet::EDGE` / `Facet::JOIN` — où deux arêtes parallèles vers le même sommet,
  ou plusieurs documents joints, sur-comptent exactement comme un élément répété.
- Le « distinct » porte **toujours** sur la clé du **document racine**
  (`doc._key`), quelle que soit la profondeur des `[*]` (`a[*].b[*].c` compte
  quand même des documents racine distincts).
- **Sans effet** sur une facette scalaire `Facet::FIELD` : elle émet déjà une
  ligne par document, donc le flag est ignoré (le `WITH COUNT` est conservé).
- Ne touche ni au mode `?metaOnly=` (ni à son alias déprécié `?facetsOnly=`) ni au
  `total` exact — ils proviennent déjà d'un `count()` dédié.

### Ne garder que les plus gros buckets (`Facet::LIMIT`)

La situation. Une dimension renvoie **toutes** les valeurs qu'elle trouve. Une
barre latérale en affiche dix — et un vocabulaire lié peut en contenir des
milliers, toutes sérialisées, toutes transférées, pour une liste que personne ne
déroule. `Facet::LIMIT => n` garde les **n plus gros** buckets :

```php
Arango::FACETS => [
    'category' => [ Facet::TYPE => Facet::FIELD , Facet::LIMIT => 10 ] ,
]
```

Seule la fin de la sous-requête change — le `LIMIT` la referme **après** le tri,
donc ce qui survit ce sont les plus gros buckets, pas n buckets au hasard :

```aql
LET category = (FOR doc IN @@articles FILTER <mêmes filtres>
                COLLECT value = doc.category WITH COUNT INTO count
                SORT count DESC LIMIT 10 RETURN { value, count })
```

- **S'applique à tous les types** — le champ scalaire, la famille `Facet::IN`,
  les sous-champs `[*]` et les facettes liées `EDGE` / `JOIN` — parce qu'ils
  finissent tous sur la même fin de requête. Se combine librement avec
  `Facet::DISTINCT` : le compte devient par document, et la limite garde toujours
  les plus gros de ces buckets.
- **Opt-in, rétro-compatible** : sans l'option, tous les buckets sont renvoyés
  comme avant.
- ⚠ **Une limite nulle, négative ou non entière est refusée**, pas ignorée.
  `LIMIT 0` n'émettrait **aucune clause `LIMIT`** et renverrait donc *tout* en
  silence — l'exact contraire de ce que la déclaration demande. Pour tous les
  buckets, on omet l'option.

#### La changer par requête (`?facetCountsLimit=`)

La déclaration est un **défaut**, pas un plafond : une requête peut la relever,
l'abaisser ou l'annuler. La barre latérale prend les dix déclarés ; le panneau
« tous les filtres » demande tout.

```
GET /articles?facetCounts=keywords                      // la déclaration décide
GET /articles?facetCounts=keywords&facetCountsLimit=25  // les 25 plus gros
GET /articles?facetCounts=keywords&facetCountsLimit=all // tous les buckets
```

- **Trois états distincts**, et celui du milieu compte : *absent* rend la main à
  la déclaration, un *entier* la remplace, et `all` l'annule. Absent n'est donc
  **pas** la même chose que `all` — l'un obéit au modèle, l'autre passe outre.
- **Une seule valeur pour toute la requête** : elle s'applique à chaque dimension
  du même `?facetCounts=`. Une limite par dimension demanderait une autre
  syntaxe, non supportée.
- **Aucun plafond à faire respecter**, et ça découle de la façon dont les
  compteurs sont construits : le `COLLECT` calcule tous les buckets quelle que
  soit la limite, qui n'élague que ce qui voyage. Une requête demandant plus de
  buckets qu'il n'en existe reçoit ceux qui existent — exactement ce qu'elle
  obtiendrait sans limite.
- ⚠ **`all` est un mot, jamais `0`.** Même règle partout : une limite est un
  entier positif, et « tous les buckets » se dit avec le mot-clé.
  `?facetCountsLimit=0` (ou `-5`, ou `2.5`, ou n'importe quoi d'illisible) est
  refusé par un **`400`** qui dit quoi écrire — là où une *déclaration* fautive
  vaut un `500`, puisque l'appelant ne peut pas la corriger.
- **Les ex æquo sont tranchés de façon reproductible.** Les buckets sont ordonnés
  `count DESC, value ASC` : quand le n-ième et le (n+1)-ième partagent le même
  compte, c'est la valeur du bucket qui décide — et la même requête garde le même
  sous-ensemble à chaque fois. Sans ce second critère, l'ordre des ex æquo est
  celui que le serveur a produit (AQL ne garantit aucun tri stable), et un top-N
  varierait en silence entre deux requêtes identiques.
- Le **total** n'est pas affecté : il vient d'un `count()` dédié, pas de la somme
  des buckets — qu'une dimension limitée ne peut de toute façon plus fournir.

### Les comptes sans les documents (`?metaOnly=`)

Une barre latérale de recherche à facettes n'a souvent besoin **que des comptes**
— les documents sont chargés par un appel paginé séparé. Ajoutez
`?metaOnly=true` pour **sauter entièrement la requête documents** : le tableau
`result` revient vide, tandis que les buckets `facets` et un **`total` exact**
sont quand même calculés.

```
GET /products?facetCounts=category&metaOnly=true
```

```json
{
  "status": "success",
  "count": 0,
  "total": 120,
  "facets": {
    "category": [ {"value":"tools","count":80}, {"value":"garden","count":40} ]
  },
  "result": []
}
```

- **Pourquoi pas `?limit=0` ?** `limit=0` veut dire **aucune limite** (tout
  renvoyer) — ce n'est *pas* « zéro résultat ». `?metaOnly=` est le signal dédié,
  sans ambiguïté.
- Le `total` est **exact** dans tous les cas (facettes scalaires *et* tableaux) :
  il provient d'une requête `count()` dédiée qui hérite des **mêmes** `?filter=` /
  `?facets=` / `?search=` que les comptes, jamais de la somme des buckets
  (potentiellement multi-valués).
- Accepte toute forme booléenne : `true`, `1`, `yes`, `on`.
- Employé **seul** (sans `?facetCounts=`), il renvoie quand même le `total` exact
  avec un `result` vide et sans `facets` — une sonde « combien y en a-t-il ? » peu
  coûteuse.
- **Permissions respectées.** Les compteurs et le `total` de ce mode passent par
  les **mêmes contrôles** `Field::REQUIRES`, du champ et de la facette, que
  le mode normal : une dimension masquée à un utilisateur reste masquée ici.
  `?metaOnly=` n'est **pas** une porte dérobée vers les comptes d'un champ interdit.

#### En faire le défaut d'un endpoint dédié

La situation. Vous exposez une route qui *est*, par nature, une sonde de facettes —
une barre latérale, un histogramme, un sélecteur de bornes. Là, renvoyer les
documents à chaque appel n'a aucun sens : vous voudriez que `metaOnly` soit **vrai
par défaut**, sans obliger chaque client à ajouter `?metaOnly=true`.

Plutôt que de le répéter dans l'URL, posez-le une fois pour toutes dans le `$init`
du contrôleur (sa définition DI), via la clé `Arango::META_ONLY` :

```php
$init = [ Arango::META_ONLY => true , /* … */ ] ;
```

Le contrôleur mémorise ce défaut au constructeur (`initializeMetaOnly()`) et
`list()` le lit comme valeur de base. La cascade, du plus faible au plus fort :

1. `false` — le défaut d'origine : **rien ne change** pour les contrôleurs
   existants (compatibilité ascendante) ;
2. `Arango::META_ONLY => true` dans le `$init` — votre défaut durable, propre à cet
   endpoint ;
3. `?metaOnly=false` dans l'URL — le client garde toujours le dernier mot et
   récupère les documents.

Autrement dit : l'endpoint « facettes » ne ramène plus les documents par défaut,
mais reste capable de les rendre à la demande. Les autres contrôleurs ne bougent pas.

> **`?facetsOnly=` est déprécié — préférez `?metaOnly=`.** L'ancien drapeau
> `?facetsOnly=` (limité aux compteurs) est supplanté par le drapeau générique
> `?metaOnly=`, qui saute pareillement les documents mais conserve **aussi** les
> [bornes `?bounds=`](bounds.md), pas seulement les compteurs. `?facetsOnly=`
> reste un **alias** vrai (le contrôleur combine les deux drapeaux) — aucun
> changement pour les appels existants, mais utilisez `?metaOnly=` dans tout
> nouveau code.

## Voir aussi

- [Bornes HTTP `?bounds=`](bounds.md) — l'étendue `{ min, max }` d'un champ numérique, à côté de la liste.
- [Filtres HTTP `?filter=`](filter.md) — comparateurs, transformations `alt`, conditions composées.
- [Regroupement HTTP `?groupBy=` / `?group=`](grouping.md) — transformer la liste en agrégation.
- [Helpers AQL `db/helpers/`](helpers.md) — `isAttributeName` / `assertAttributeName`, introspection AQL.
- [Bind variables `db/binds/`](binds.md) — placeholders sûrs.
- [Lire des documents](../models/reading.md#facetcounts--compter-par-valeur) — appeler `facetCounts()` en PHP.
- [Déclarer un modèle](../models/declaration.md) — toutes les clés d'un modèle, rangées par usage.
