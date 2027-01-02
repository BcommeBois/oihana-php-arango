# Tri (`?sort=` et `?near=`)

Une requête de liste ne fait pas que **restreindre** (voir [Recherche & filtrage](search-and-filtering.md)) : elle **ordonne**. Cette page explique le tri par champ (`?sort=`), le tri par [distance](#tri-par-distance-near) à un point géographique (`?near=`), et surtout le **garde-fou** qui décide *sur quoi* un client a le droit de trier.

## Le principe : fail-closed

**L'analogie.** Comme pour la projection (`fields`) et les filtres, le tri a un videur à l'entrée. Le modèle tient la **liste des invités** — les champs déclarés triables dans `AQL::SORTABLE`. Une clé de tri qui n'est pas sur la liste n'entre pas : elle est **silencieusement ignorée**. Et un modèle qui ne tient **aucune** liste ne laisse trier sur **rien** — jamais « tout par défaut ».

> C'est le point à retenir : `AQL::SORTABLE` absent (`null`) signifie **rien n'est triable**, pas « tout est triable ». Le client ne choisit jamais un nom de champ que le modèle n'a pas explicitement ouvert.

## En PHP

**La situation.** La collection `users` contient Alice (12 visites), Bob (3 visites) et Zoé (aucune visite). Le modèle `$users` déclare `name` et `visits` dans `AQL::SORTABLE`, et trie par nom quand on ne demande rien. On veut d'abord les visiteurs les moins assidus.

Dans l'adresse :

```
?sort=visits
```

Dans votre code :

```php
use oihana\arango\enums\Arango ;

$users->list( [ Arango::SORT => 'visits' ] ) ; // Zoé, Bob, Alice
```

Les deux produisent le même tri :

```aql
SORT doc.visits ASC
```

**Le texte est celui de l'adresse.** Toute la grammaire de cette page s'emploie donc en PHP, avec la même règle : une clé non déclarée est ignorée, sans erreur.

### Un tableau écrit l'ordre lui-même

`Arango::SORT` accepte aussi un tableau. Ses éléments sont alors recopiés tels quels dans la clause `SORT` :

```php
$users->list( [ Arango::SORT => 'visits' ] ) ;              // vérifié : déclaration et permission
$users->list( [ Arango::SORT => [ 'doc.visits DESC' ] ] ) ; // écrit tel quel : rien n'est vérifié
```

- ⚠ **N'y mettez jamais une valeur reçue d'un client.** Aucune adresse ne peut produire ce tableau : il est réservé à votre code.
- **Écrivez-y de l'AQL, pas des clés.** `[ '-visits' ]` lève une erreur `404` : la base prend `visits` pour le nom d'une collection.
- **Le [départage](#lordre-total--aqlsort_tiebreak) du modèle est ajouté quand même**, sans savoir ce que le tableau nomme déjà. `[ 'doc.id DESC' ]` avec un départage `id` donne `doc.id DESC, doc.id ASC` : c'est redondant, mais sans effet sur le résultat.

Votre code appelle le modèle sans passer par le contrôleur : voir [ce qui est alors à sa charge](search-and-filtering.md#appeler-le-modèle-depuis-votre-code).

## La grammaire `?sort=`

`?sort=` est une **liste de clés séparées par des virgules** ; un `-` en tête inverse une clé en descendant.

```
?sort=name,-created   →   SORT doc.name ASC, doc.created DESC
```

Chaque clé est résolue contre la *whitelist* `AQL::SORTABLE` (clé URL → champ AQL). Une clé hors *whitelist* est **ignorée** (pas d'erreur, elle disparaît simplement de la clause `SORT`).

## Déclarer les champs triables — `AQL::SORTABLE`

La *whitelist* résout chaque clé de `?sort=` vers un champ AQL. Trois notations interchangeables sont acceptées et **peuvent être mélangées dans le même tableau** :

```php
// Raccourci indexé — la clé URL est identique au champ (le cas courant) :
AQL::SORTABLE => [ Prop::_FROM , Prop::_TO , Prop::CREATED , Prop::MODIFIED ]

// Alias indexé — la clé publique diffère du champ AQL (?sort=name → doc.givenName) :
AQL::SORTABLE => [ [ Prop::NAME => Prop::GIVEN_NAME ] , Prop::CREATED ]

// Associatif (historique) — toujours supporté, inchangé :
AQL::SORTABLE => [ Prop::CREATED => Prop::CREATED , Prop::NAME => Prop::GIVEN_NAME ]
```

- Le sens de la paire est toujours `[ cléURL => champAQL ]`, identique dans les trois formes.
- La valeur d'un champ peut être un chemin multi-segments (`[ 'address', 'city' ]` → `address.city`), y compris en forme alias.

La normalisation (`oihana\arango\models\helpers\normalizeSortable()`) replie n'importe laquelle des trois formes vers la map canonique `cléURL => champAQL`, une seule fois à la construction. Elle est **idempotente** et **rétro-compatible** : une map associative existante est renvoyée telle quelle.

## Le tri par défaut passe aussi par la *whitelist*

`AQL::SORT_DEFAULT` fixe le tri appliqué quand aucun `?sort=` n'est fourni. Il s'écrit dans **la même grammaire** que `?sort=` (ex. `'-created'`) et traverse **le même videur**.

> **La situation.** Un modèle veut trier par défaut sur `created`, mais ne déclare pas `SORTABLE`.

```php
AQL::SORT_DEFAULT => Prop::CREATED ,   // et pas de AQL::SORTABLE
```

Comme la *whitelist* est vide (fail-closed), la clé `created` du défaut est ignorée elle aussi : **le modèle ne trie rien**. La règle est unique et sans exception : *tout ce qui est nommé — par le client ou par le défaut — doit être dans `SORTABLE`.*

```php
AQL::SORTABLE     => [ Prop::CREATED , Prop::NAME ] ,
AQL::SORT_DEFAULT => descKey( Prop::CREATED ) ,        // '-created' — la clé est whitelistée : OK
```

Sans `?sort=`, trois demandes passent avant le tri par défaut, dans cet ordre : la pertinence d'une [recherche View](search/overview.md), la distance d'un [`?near=`](#tri-par-distance-near), puis l'ordre des valeurs d'une [facette `LIST_FIELD_SORTED`](facets.md#ranger-selon-lordre-des-valeurs-demandées--list_field_sorted). Les deux premières remplacent le tri par défaut ; la troisième le garde pour départager les égalités.

### Un tri qui n'a rien résolu vaut un tri absent

**La situation.** Un client demande `?sort=-price` sur un modèle qui ne déclare pas `price` triable — ou qui le déclare, mais derrière une permission que ce lecteur n'a pas. Le critère est écarté, comme toujours. Et s'il était le seul, il ne reste **aucun** critère.

Dans ce cas le modèle **retombe sur son tri par défaut**, comme si aucun `?sort=` n'avait été envoyé.

```
?sort=-price      sur un modèle SORT_DEFAULT => 'year', price non triable
→ SORT doc.year ASC          (et surtout pas doc.price)
```

> 🚨 **Pourquoi ce repli existe.** Sans lui la requête partait **sans aucun `SORT`** : le tri par défaut n'est lu que lorsque `?sort=` est **absent**, et une clé refusée n'est pas une absence. La réponse revenait alors dans l'ordre que le stockage avait sous la main — et comme ArangoDB ne garantit aucun ordre sans `SORT`, une pagination `LIMIT`/`OFFSET` pouvait servir deux fois le même document et n'en servir jamais un autre. En `200`, sans un mot.

Trois précisions qui comptent :

- **la clé refusée n'est jamais honorée** — le repli trie sur ce que le **modèle** déclare, jamais sur ce que le client a demandé ; le défaut traverse d'ailleurs le même videur ;
- **un seul critère survivant suffit** à ce que le repli ne se déclenche pas : `?sort=-name,price` trie sur `name` et laisse tomber `price`, sans y ajouter le défaut ;
- **sans `SORT_DEFAULT`, rien ne change** : il n'y a rien sur quoi retomber, la réponse reste sans ordre.

**Et `?sort=` vide compte comme rien de demandé.** `?sort=` tout court — ce qu'un écran envoie quand son sélecteur de tri est vide — laissait lui aussi le modèle sans son défaut, parce que `''` n'est pas `null`. Il applique maintenant le défaut, comme l'absence de paramètre. La même lecture vaut pour un tableau vide passé côté serveur.

## L'ordre total — `AQL::SORT_TIEBREAK`

`limit` et `offset` demandent « les cinquante premiers », puis « les cinquante suivants ». Le mot **premiers** n'a de sens que sous un ordre **total** : un ordre où il ne reste aucune paire de documents que l'on ne sache pas départager.

`SORT_DEFAULT` répond quand personne ne demande rien. `SORT_TIEBREAK` répond quand quelqu'un demande quelque chose.

> **La situation.** Un modèle trie par défaut sur `-year`, et un client demande `?sort=name`. Le `?sort=` **remplace** le défaut — `??`, pas une fusion — donc il emporte aussi le critère qui départageait ses égalités. Reste `SORT doc.name ASC` : les homonymes sont à égalité, la base est libre de leur ordre entre eux, et une promenade `LIMIT`/`OFFSET` peut servir deux fois le même document et n'en servir jamais un autre. En `200`, sans un mot au journal.

```php
AQL::SORTABLE      => [ Prop::ID , Prop::NAME , Prop::YEAR ] ,
AQL::SORT_DEFAULT  => descKey( Prop::YEAR ) ,
AQL::SORT_TIEBREAK => Prop::ID ,
```

```
?sort=name       → SORT doc.name ASC, doc.id ASC
?sort=-year,name → SORT doc.year DESC, doc.name ASC, doc.id ASC
(aucun ?sort=)   → SORT doc.year DESC, doc.id ASC
?sort=id         → SORT doc.id ASC            (déjà total : rien n'est ajouté)
?sort=-id        → SORT doc.id DESC           (idem — le sens ne change rien)
```

### Il ferme un ordre, il ne se règle pas clé par clé

Il y en a **un seul par modèle**, jamais un par clé triable : ce n'est pas une propriété d'un critère, c'est ce qui achève la liste. Et il s'applique à **tous** les tris que le modèle sert, y compris les clés synthétiques `distance` et `score`, où les égalités sont la règle plutôt que l'exception — deux adresses à égale distance d'un point, deux documents qui contiennent un terme autant de fois.

```
?near=…          → SORT DISTANCE(doc.geo.latitude, doc.geo.longitude, @lat, @lng) ASC, doc.id ASC
```

### La seule exception : l'ordre est déjà total

Un ordre qui nomme déjà le départage ne se raffine pas en le nommant deux fois — ce serait une comparaison pour rien, et sur une clé qu'un index sert, la marche de l'index tout entière.

🚨 **Et la clé qui ferme un ordre n'est pas la même partout.** `id` ferme une collection d'un seul type ; sur une collection qui en mélange deux sous le même `id`, il ne ferme rien. C'est pourquoi le départage est **déclaré par le modèle** et qu'aucune règle universelle ne peut s'y substituer — ni côté bibliothèque, ni côté client.

Un départage de plusieurs clés n'ajoute que ce qui manque :

```php
AQL::SORT_TIEBREAK => sortKeys( Prop::ID , Prop::ADDITIONAL_TYPE ) ,   // 'id,additionalType'
```

```
?sort=name → SORT doc.name ASC, doc.id ASC, doc.additionalType ASC
?sort=id   → SORT doc.id ASC, doc.additionalType ASC
```

### Trois règles, et rien de plus

- **il est ajouté en dernier** — il ne prend jamais le pas sur ce que l'appelant a demandé, il parle seulement quand tout le reste est à égalité ;
- **il traverse la *whitelist* et le contrôle d'autorisation**, comme n'importe quel critère. 🚨 Un départage absent de `SORTABLE` est jeté **en silence** : la requête a l'air normale et l'ordre se lit comme réglé alors qu'il ne l'est pas. Déclarez-le dans `SORTABLE` ;
- **il est ajouté après le repli** de la section précédente : un tri qui n'a rien résolu retombe sur le défaut du modèle, **puis** se ferme — jamais sur le départage tout seul.

> **`null` par défaut.** Un modèle qui ne déclare rien garde exactement le comportement qu'il avait : un tri nommé ordonne ce qu'il nomme, égalités comprises. Le mécanisme s'active modèle par modèle.

### Ce que ça coûte

Un critère de plus peut **retirer un tri à un index** : quand un `SORT` suit exactement les colonnes d'un index, ArangoDB déroule l'index et s'arrête au `LIMIT` ; dès que le `SORT` demande une colonne que l'index n'a pas en queue, il faut trier tout l'ensemble filtré avant de rendre la première page.

Le remède est dans l'index, pas dans le code : **allongez l'index de la clé de départage**.

```php
// l'index finissait sur `modified` ; il finit maintenant comme le tri
IndexOptions::FIELDS => [ Prop::ADDITIONAL_TYPE , Prop::MODIFIED , Prop::_KEY ] ,
```

Là où aucun index ne servait le tri — le cas le plus fréquent, un tri sur un libellé — le tri était déjà entièrement en mémoire et le départage n'ajoute qu'une comparaison.

## Trier à travers une relation

**La situation.** L'auteur d'un article n'est pas un de ses champs : il vit dans
un autre document, au bout d'une arête. `?sort=author` était impossible — le
compilateur de tri ne connaissait qu'une seule forme, `doc.<chemin>`, un chemin
**stocké** et rien d'autre.

C'est possible dès lors que la relation est **projetée**, et la raison vaut d'être
connue : projeter un champ `Filter::EDGE` émet un `LET`, et la requête compilée
place tous les `LET` **avant** le `SORT`. Ordonner sur le document lié revient
donc à *nommer cette variable*, pas à traverser une seconde fois. Une seule
traversée sert à la fois la projection et l'ordre.

Trois déclarations travaillent ensemble :

```php
AQL::FIELDS =>
[
    'title'  => [] ,
    'author' =>
    [
        Field::FILTER => Filter::EDGE ,   // ① relation singulière
        Field::UNIQUE => 'authorRef' ,    // ② épingler la variable du LET
    ] ,
] ,

AQL::EDGES =>
[
    'author' =>
    [
        AQL::MODEL     => $articlesAuthors ,
        AQL::DIRECTION => Traversal::OUTBOUND ,
        AQL::FIELDS    => [ '_key' => [] , 'name' => [] ] ,
    ] ,
] ,

AQL::SORTABLE =>
[
    'title' ,
    'author' => [ AQL::EDGE => 'author' , Field::PATH => 'name' ] ,  // ③
] ,
```

```
?sort=title,-author
```
```aql
FOR doc IN @@articles
  LET authorRef = ( FOR v IN OUTBOUND doc articles_authors RETURN … )
  SORT doc.title ASC, FIRST(authorRef).name DESC
  RETURN { title: doc.title, author: … }
```

- **`AQL::EDGE` nomme le champ projeté**, pas la collection d'arêtes. C'est ce qui
  permet au tri de retrouver la variable que la projection a déjà créée.
- **`Field::PATH` nomme le champ du document lié**, et accepte un chemin imbriqué
  (`[ 'address', 'city' ]` → `FIRST(authorRef).address.city`).
- **La relation doit être projetée** : la bibliothèque ne fabrique jamais une
  traversée juste pour ordonner. Si on trie dessus, on le renvoie.
- **`Field::UNIQUE` est obligatoire.** Sans lui, la variable du `LET` porte un nom
  aléatoire engendré (`author_e1626906831`), qu'aucune déclaration ne peut
  désigner.

### Ce qui est refusé, et à quel volume

La frontière est celle que toute la bibliothèque trace : une **déclaration** que
seul l'auteur du modèle peut corriger est refusée bruyamment ; une **clé client**
est jetée en silence.

| Situation | Réaction |
|---|---|
| Le champ nommé n'est pas projeté | **refus** (`500`) — aucun `LET` à nommer |
| La relation est plurielle (`Filter::EDGES`) | **refus** (`500`) — lequel des documents liés déciderait ? |
| Pas de `Field::UNIQUE` sur la relation | **refus** (`500`) — la variable est indésignable |
| Pas de `Field::PATH` sur l'entrée | **refus** (`500`) — rien ne dit ce qui ordonne |
| `?sort=` nomme une clé inconnue | **jetée**, en silence — contrat inchangé |
| La permission refuse la clé | **jetée**, en silence — pas d'oracle de tri |

**La permission** fonctionne comme partout ailleurs : un `Field::REQUIRES`
explicite sur l'entrée `SORTABLE` l'emporte, sinon le sujet de la **relation
projetée** est hérité. Ce qu'on ne peut pas lire, on ne peut pas s'en servir pour
ordonner — sinon l'ordre le trahit.

> **Avec `?group=`**, un critère relationnel est inerte : après un `COLLECT` les
> variables du document n'existent plus, et le tri groupé n'accepte que les
> variables que le `COLLECT` émet. La clé est jetée comme n'importe quelle autre
> clé non groupée.

## Trier un libellé multilingue

**La situation.** Un catalogue range ses libellés par langue :
`{ "name": "Zinc-3000", "alternateName": { "fr": "Aspirateur", "en": "Hoover" } }`.
Déclarer `'label' => 'alternateName.fr'` trie bien les documents traduits — et
range **en tête, dans un ordre arbitraire**, tous ceux qui n'ont pas de français :
ils trient sur `null`. La requête réussit, la page s'affiche, la liste est fausse.

Une entrée peut donc viser une langue **puis se replier** :

```php
AQL::FIELDS =>
[
    'name'          => [] ,
    'alternateName' => Filter::TRANSLATE ,   // ① l'objet de traductions
] ,

AQL::SORTABLE =>
[
    'name' ,
    'label' =>
    [
        Field::PATH         => 'alternateName' , // ② le chemin de l'objet
        Field::ELSE         => 'name' ,          // ③ le dernier recours (facultatif)
        Field::DEFAULT_LANG => 'fr' ,            // ④ la langue de repli (facultative)
    ] ,
] ,
```

`?sort=label&lang=en` compile alors :

```aql
SORT NOT_NULL(doc.alternateName["en"], doc.alternateName["fr"], doc.name) ASC
```

**Ce qui marque l'entrée comme multilingue** suit les deux temps que la permission
suit déjà — hérité d'abord, explicite ensuite :

| Forme | Quand |
|---|---|
| **héritée** — ① le champ visé est déclaré `Filter::TRANSLATE` dans `AQL::FIELDS` | le cas courant : le champ est projeté |
| **explicite** — `Field::FILTER => Filter::TRANSLATE` sur l'entrée elle-même | le champ est triable mais **non projeté** |

⚠ L'héritage lit un champ **racine**. Un champ traduit niché dans un sous-document
n'est pas parcouru : déclarez `Field::FILTER` sur l'entrée. Un raté n'est pas un
trou — l'entrée retombe sur le chemin stocké, ce qu'elle a toujours fait.

### La langue de repli, et qui la déclare

Trois endroits, du plus local au plus général ; **le premier qui répond gagne** :

| # | Où | Clé |
|---|---|---|
| 1 | l'entrée de tri | `Field::DEFAULT_LANG` |
| 2 | le modèle | `Arango::DEFAULT_LANG` à la construction (ou l'entrée `defaultLang` du container) |
| 3 | l'hôte, poussé par appel | `Arango::DEFAULT_LANG` dans l'init |

⚠ **Le modèle l'emporte sur l'hôte, et c'est voulu.** Ce que l'hôte pousse est un
*défaut*, et un défaut n'écrase jamais une déclaration explicite — sinon un modèle
changerait de comportement selon le site qui l'héberge, sans qu'une de ses lignes
ait bougé.

⚠ À ne pas confondre avec `Arango::LANG` (`?lang=`), la langue **demandée** : celle-là
est une *instruction*, et elle prime sur les trois. Les deux voyagent dans le même init.

### Ce que ça donne, cas par cas

Site en français (`defaultLang` = `fr`) :

| Requête | Expression émise |
|---|---|
| `?sort=label&lang=en` | `NOT_NULL(doc.alternateName["en"], doc.alternateName["fr"], doc.name)` |
| `?sort=label&lang=fr` | `NOT_NULL(doc.alternateName["fr"], doc.name)` — **dédoublonné** |
| `?sort=label` | idem : la langue demandée manque, le repli répond |
| `?sort=label&lang=all` | idem : `all` élargit le contenu rendu, il ne débranche pas le tri |
| `?sort=label&lang=zz` | idem : la langue est filtrée en amont par la liste blanche du contrôleur |
| sans `Field::ELSE` | `NOT_NULL(doc.alternateName["en"], doc.alternateName["fr"])` |
| aucune langue, aucun repli, aucun `ELSE` | `doc.alternateName` — le chemin stocké, comme une entrée ordinaire |

`Field::ELSE` est **facultatif** : sans lui, un document sans aucune traduction trie
sur `null`, exactement là où il triait avant. Et une déclaration vide de tout maillon
ne fait jamais disparaître le critère en silence : elle retombe sur le chemin stocké.

### Les gardes

Une langue nomme un **attribut** de l'objet de traductions, et un nom d'attribut ne
peut pas être un paramètre lié : il est écrit tel quel dans la requête. Il est donc
validé, et le blâme suit la provenance — la frontière que `assertAttributeName()`
trace déjà :

| Ce qui est fautif | Réponse |
|---|---|
| `?lang=` illisible (hors du contrôleur, qui filtre déjà) | `400` — l'appelant a écrit quelque chose d'illisible |
| `Field::DEFAULT_LANG => 'fr_FR'` (déclaré) | `500` — aucun appelant ne peut le corriger |
| `Field::ELSE => 'name || 1==1'` | `500` — même raison |
| `Field::ELSE` pointant un champ interdit | maillon **retiré** de la chaîne (pas d'oracle) |

⚠ L'accès à la langue est **entre crochets**, uniformément (`doc.alternateName["fr"]`)
et non en notation pointée. Un code à tiret (`pt-BR`) se lit comme une soustraction en
notation pointée : une seule forme pour toutes les langues vaut mieux qu'une forme qui
dépend de la langue.

⚠ **Aucun index n'est utilisable** sur cette expression : ArangoDB trie en mémoire le
jeu filtré. Indolore sur quelques milliers de documents ; sur une grosse collection
paginée, la parade est un attribut calculé à l'écriture (*computed value*), donc
indexable.

## Les documents sans valeur, en dernier — `Field::NULLS_LAST`

AQL range `null` **sous** toutes les autres valeurs : dans un tri croissant, les documents qui n'ont pas le champ passent **en tête**. Une liste de tâches triée par échéance montre alors d'abord toutes les tâches qui n'en ont pas, et les échéances les plus proches seulement après elles. Dans un tri décroissant, le problème ne se pose pas : les vides passent déjà en dernier.

Une entrée explicite de `AQL::SORTABLE` peut envoyer les vides en fin de liste, dans les deux sens :

```php
AQL::SORTABLE =>
[
    'due' => [ Field::PATH => 'dueDate' , Field::NULLS_LAST => true ] ,
] ,
// ?sort=due  → SORT IS_NULL(doc.dueDate) ASC, doc.dueDate ASC
// ?sort=-due → SORT IS_NULL(doc.dueDate) ASC, doc.dueDate DESC
```

Le premier critère vaut `false` pour un document qui a la valeur et `true` pour un vide. `false` passe avant `true` : les documents renseignés viennent donc d'abord, quel que soit le sens, et le critère demandé les ordonne.

- **L'option est opt-in.** Une entrée sans elle, une entrée à `false` ou un simple chemin trient exactement comme avant.
- **Elle vaut partout où l'entrée sert** : le tri demandé, le tri par défaut (`SORT_DEFAULT`), un tri à travers une relation (`IS_NULL(FIRST(authorRef).name) ASC, …`), un libellé multilingue (l'expression `NOT_NULL(…)` entière est testée).
- **Une clé refusée ne produit aucun des deux critères.** Le contrôle d'autorisation passe avant : un `IS_NULL()` seul dirait quels documents portent la valeur cachée.
- **Le départage reste en dernier**, après les deux critères.

⚠ **Aucun index ne sert un tri sur une expression** : ArangoDB trie en mémoire le jeu filtré. Ne posez pas l'option sur un tri qu'un index servait — il le perdrait. Sur un champ qu'aucun index ne trie, elle ne coûte qu'une comparaison de plus.

## Les valeurs qui ont leur propre ordre — `Field::ORDER`

Une priorité ou un statut ne se trie pas par son texte : `high`, `low`, `normal` est l'ordre alphabétique, pas celui des urgences. L'entrée donne ses valeurs, dans leur ordre :

```php
AQL::SORTABLE =>
[
    'priority' => [ Field::ORDER => [ 'high' , 'normal' , 'low' ] ] ,
] ,
// ?sort=priority  → SORT POSITION(@list,doc.priority,true) < 0 ASC, POSITION(@list,doc.priority,true) ASC
// ?sort=-priority → SORT POSITION(@list,doc.priority,true) < 0 ASC, POSITION(@list,doc.priority,true) DESC
```

`POSITION()` rend la place de la valeur dans la liste, et `-1` pour une valeur qui n'y est pas. Le premier critère envoie donc à la fin, **dans les deux sens**, les documents dont la valeur est inconnue, vide ou absente ; le second ordonne les autres.

- **La liste est liée** (`@…`), jamais écrite dans la requête. Une clé refusée ne lie rien.
- **La comparaison est stricte** : `1` n'est pas `"1"`, et un champ qui contient un tableau est une valeur inconnue.
- **Elle vaut partout où l'entrée sert** : `Field::PATH`, une relation (`AQL::EDGE`), `SORT_DEFAULT`, `SORT_TIEBREAK`.
- **Une déclaration illisible lève** une `ValidationException` : une liste vide, un tableau associatif, une valeur qui n'est ni un texte ni un entier. Un appel direct à `prepareSort()` sans les variables liées lève aussi.

⚠ Comme pour `NULLS_LAST`, le tri se fait en mémoire : aucun index ne le sert.

## Les clés qu'une clé amène avec elle — `Field::THEN`

Une clé qui a peu de valeurs laisse beaucoup de documents à égalité : toutes les tâches urgentes, dans quel ordre ? L'entrée le dit une fois, au lieu de le demander à chaque client :

```php
AQL::SORTABLE =>
[
    'due' ,
    'name' ,
    'priority' => [ Field::ORDER => [ 'high' , 'normal' , 'low' ] , Field::THEN => sortKeys( 'due' , 'name' ) ] ,
] ,
```

| Demande | Ordre obtenu |
|---|---|
| `?sort=priority` | la priorité, puis `due` et `name` croissants |
| `?sort=-priority` | la priorité **inversée**, puis `due` et `name` toujours croissants |
| `?sort=priority,-name` | la priorité, `due` croissant, puis `name` **décroissant** : l'appelant garde le dernier mot |

- **La grammaire est celle de `?sort=`** : des clés séparées par des virgules, un `-` devant celles qui décroissent. [`sortKeys()` et `descKey()`](../helpers.md) la composent.
- **Le `-` de la clé ne retourne que la clé.** Chaque clé amenée garde le sens de sa déclaration.
- **Une clé que le tri nomme lui-même n'est pas amenée** : elle est triée à la place, et dans le sens, que l'appelant a choisis.
- **Chaque clé amenée passe la *whitelist* et le contrôle d'autorisation.** Une clé absente de `SORTABLE` est jetée en silence, comme pour le départage : déclarez-la. Si la clé principale est refusée, elle n'amène rien.
- **Un seul niveau** : une clé amenée n'amène pas les siennes. Le départage (`SORT_TIEBREAK`) vient après, sauf s'il est déjà nommé.

## Permission de tri

Whitelister ne suffit pas toujours. Un champ peut être **caché à la lecture** par une permission (`Field::REQUIRES` dans la projection) : s'il reste triable, l'ordre des résultats trahit sa valeur. C'est l'**oracle de tri** — trier sur `salary` sans le droit de le lire, et deviner qui gagne le plus rien qu'en regardant l'ordre.

Le tri se ferme donc au même endroit que la lecture. La permission se résout de deux façons.

### Façon héritée (le cas courant)

**La situation.** Le champ `salary` est déjà protégé dans la projection ; on veut le rendre triable sans redire la permission.

```php
public array  $fields   = [ Prop::NAME => true , Prop::SALARY => [ Field::REQUIRES => 'hr:read' ] ] ;
public ?array $sortable = [ Prop::NAME , Prop::SALARY ] ;   // juste la liste
```

Quand `?sort=salary` arrive, le tri **hérite la permission du champ visé dans `$fields`, au chemin résolu** — pas seulement à la racine. Un alias vers un chemin profond (`'salary' => 'address.salary'`) hérite le `Field::REQUIRES` du **sous-champ exact** `address.salary`, exactement comme `?groupBy=` et `?bounds=`, quel que soit le nom sous lequel la projection le sert ([le champ lu, sous tous ses noms](../projection.md#ce-quun-verrou-ferme--le-champ-lu-sous-tous-ses-noms)). *« Ce que tu ne peux pas lire, tu ne peux pas le trier »* — automatiquement, sans déclaration en double, et sans se tromper de champ (jamais l'homonyme de la clé URL).

| Utilisateur **avec** `hr:read` | Utilisateur **sans** `hr:read` |
|---|---|
| `?sort=salary` → `SORT doc.salary ASC` | `?sort=salary` → clé **ignorée**, aucun tri sur ce champ |

### Façon explicite (champ non projeté, ou règle propre au tri)

**La situation.** Un champ triable qui n'existe **pas** dans la projection — il n'y a donc aucune permission à hériter. On l'écrit directement dans l'entrée `SORTABLE`.

```php
AQL::SORTABLE =>
[
    Prop::NAME ,
    'rank' => [ Field::PATH => 'internal.rank' , Field::REQUIRES => 'staff:read' ] ,
] ,
```

L'entrée porte son propre champ (`Field::PATH` → `doc.internal.rank`) et sa propre permission (`Field::REQUIRES`). Une permission écrite ici **prime** sur celle héritée de `$fields`.

> **Règle de résolution.** La permission explicite de l'entrée `SORTABLE` gagne ; sinon on hérite de celle du **champ visé dans `$fields`, au chemin résolu** (profondeur incluse — jamais le champ homonyme de la clé URL) ; sinon aucune permission (le champ trie librement). Aucune permission, ou aucun *authorizer* branché → tri libre (*fail-open* — exactement la sémantique des `fields`).

**Une liste montrée en partie.** Quand la projection ne montre que certains éléments d'une liste (`Field::WHERE`), le tri et la distance ne lisent que ceux-là — voir [Ce que lit une requête](conditional-fields.md#ce-que-lit-une-requête).

## Les clés synthétiques `distance` et `score`

Deux clés de tri ne désignent pas un champ mais un **calcul**, et sont résolues **en amont** de la *whitelist* — elles trient donc même sans `SORTABLE` :

- **`distance`** — pilotée par `?near=` (voir ci-dessous). Sans ancrage `?near=`, `?sort=distance` est ignoré.
- **`score`** — la pertinence d'une recherche View (`?search=` sur une View déclarée). Voir [Recherche View](search/overview.md). Une recherche active seule trie par `score` décroissant par défaut (le plus pertinent d'abord).

## Tri par distance (`?near=`)

`?near=` classe la liste du plus proche au plus loin d'un point géographique. Il ne retire aucun document : pour ne garder que ceux d'un rayon, ajoutez un [filtre `geo`](filter.md#opérateur-distance-géolocalisation).

```
?near={"key":"geo","latitude":48.8566,"longitude":2.3522}
# → SORT DISTANCE(doc.geo.latitude, doc.geo.longitude, @lat, @lng) ASC
```

`?near=` fournit le **point d'ancrage** (attribut Schema.org `GeoCoordinates`, alias `lat`/`lng`/`lon` acceptés) et expose la **clé de tri synthétique `distance`** que `?sort=` pilote — `?sort=` reste l'**unique autorité de tri** :

| Requête | Tri |
|---|---|
| `?near=…` seul | plus proche d'abord, même si le modèle ou le contrôleur a un tri par défaut |
| `?near=…&sort=-distance` | plus loin d'abord |
| `?near=…&sort=distance,name` | distance puis nom (vous choisissez la priorité) |
| `?near=…&sort=name` | nom seul — distance **non** ajoutée (le `?sort` explicite décide) |
| `?near=…` et une recherche View, sans `?sort=` | la pertinence d'abord ; ajoutez `sort=distance` pour classer par distance |
| `?sort=distance` sans `?near=` | ignoré (pas d'ancrage) — et comme aucun critère ne survit, le tri par défaut du modèle s'applique |

### Le tri par distance en PHP

**La situation.** Alice et Bob sont à Lyon, Zoé à Nantes. On cherche qui est le plus près du centre de Nantes. Le modèle déclare `geo` dans `AQL::SORTABLE`.

```php
$users->list
([
    Arango::NEAR => [ 'key' => 'geo' , 'latitude' => 47.2184 , 'longitude' => -1.5536 ] ,
]) ; // Zoé d'abord, puis Alice et Bob
```

- **Donnez un tableau, pas un texte JSON.** Un texte ou un objet lèvent une `RequestValidationException`, de code `400`.
- **Pour un autre ordre, ajoutez `Arango::SORT`** : il se lit comme dans l'adresse.

### Ce qui est refusé, et ce qui est ignoré

| La requête | La réponse |
|---|---|
| un `?near=` qui n'est pas un objet JSON : `?near={"key"`, `?near="geo"`, `?near=[48.85,2.35]` | `400`, avec la raison |
| un point sans `key`, ou auquel il manque une coordonnée | `400`, avec la raison, même si `?sort=` demande un autre ordre |
| une coordonnée qui n'est pas un nombre (`"48.85"` est un texte) | la même chose |
| une `key` absente de `AQL::SORTABLE`, ou refusée par une permission | le point est ignoré : la liste garde son tri par défaut |
| `?near=` vide, `null` ou `{}` | rien n'est demandé : la liste garde son tri par défaut |

### La clé géo est une dimension de tri — donc whitelistée

**La situation.** Le `"key":"geo"` du payload nomme le champ géo depuis lequel la distance est mesurée. C'est un champ que le client désigne : il passe **le même videur** que n'importe quelle clé de tri.

La clé géo doit donc être **déclarée dans `AQL::SORTABLE`**, et peut être **soumise à un contrôle d'autorisation** comme le reste :

```php
// Tri par distance ouvert à tous :
AQL::SORTABLE => [ Prop::NAME , 'geo' ] ,

// Tri par distance réservé (position sensible) :
AQL::SORTABLE => [ Prop::NAME , 'geo' => [ Field::PATH => 'geo' , Field::REQUIRES => 'geo:read' ] ] ,
```

| Clé géo whitelistée (et autorisée) | Clé géo absente de `SORTABLE`, ou refusée |
|---|---|
| `?near={"key":"geo",…}` → tri par distance | clé **ignorée**, aucun tri par distance |

Combinaison typique — les 10 lieux **les plus proches**, musées, dans 5 km :

```
?near={"key":"geo","latitude":48.8566,"longitude":2.3522}
&filter=[{"key":"type","val":"museum"},{"key":"geo","op":"distance","val":{"latitude":48.8566,"longitude":2.3522},"max":5000}]
&limit=10
```

`DISTANCE` opère sur deux scalaires → tri **index-accéléré** par un [`GeoIndex`](../clients/indexes.md) à deux champs. Les coordonnées ne sont bindées que si un critère `distance` est réellement émis (jamais de bind inutilisé). Voir les [fonctions géospatiales](../aql/aql-functions-geo.md).

## Limites

- ⚠ **Le départage ne ferme pas une liste groupée.** Après un `COLLECT` (`?group=`), `doc` n'existe plus : le critère qui ferme l'ordre devrait être une **dimension** du groupement, pas un champ du document. `?group=year&sort=-sum_revenue` reste donc sans ordre total, et paginer profond dedans garde le défaut décrit plus haut.

## Voir aussi

- [Recherche & filtrage](search-and-filtering.md) — les trois leviers qui **restreignent** la liste.
- [La projection des champs](../projection.md) — `Field::REQUIRES`, skins et le système de permission dont le tri hérite.
- [Filtres `?filter=`](filter.md) — dont l'[opérateur `distance`](filter.md#opérateur-distance-géolocalisation) qui **borne** un rayon.
- [Recherche View (ArangoSearch)](search/overview.md) — la clé de tri `score`.
- [Lire des documents](../models/reading.md) — la requête de liste, ses options et ses pages.
