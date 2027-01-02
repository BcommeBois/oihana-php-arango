# Lire des documents — `list()`, `get()`, `count()`…

Cette page explique les méthodes d'un modèle `Documents` qui lisent des documents, les comptent et les résument. Pour les créer ou les modifier, voir [Écrire des documents](writing.md). Pour lire les documents reliés à un autre, voir [Les liens entre documents](edges.md).

Tous les exemples partent des mêmes données, inventées. La collection `users` contient trois utilisateurs, Alice, Bob et Zoé :

| Clé (`_key`) | `name` | `city` | `visits` | `settings` |
|---|---|---|---|---|
| `alice` | Alice | Lyon | `12` | `{ language : "fr" , theme : "dark" }` |
| `bob` | Bob | Lyon | `3` | *(absent)* |
| `zoe` | Zoé | Nantes | `0` | *(absent)* |

Chaque document porte aussi deux dates, `created` et `modified`. Zoé est la dernière créée, et la dernière modifiée.

Le modèle `$users` déclare ce qu'on peut lire, filtrer, trier et compter :

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterType ;
use oihana\controllers\enums\Skin ;

$users = new Documents( $container ,
[
    AQL::COLLECTION   => 'users' ,
    AQL::FIELDS       =>
    [
        '_key'     => Filter::DEFAULT ,
        'name'     => Filter::DEFAULT ,
        'city'     => Filter::DEFAULT ,
        'visits'   => Filter::DEFAULT ,
        'settings' => [ Field::FILTER => Filter::DEFAULT , Field::SKINS => [ Skin::FULL ] ] ,
    ] ,
    AQL::FILTERS      => [ 'city' => FilterType::STRING , 'visits' => FilterType::NUMBER ] ,
    AQL::SEARCHABLE   => [ 'name' ] ,
    AQL::SORTABLE     => [ 'name' , 'city' , 'visits' ] ,
    AQL::SORT_DEFAULT => 'name' ,
    AQL::FACETS       => [ 'city' => [ Facet::TYPE => Facet::FIELD ] ] ,
    AQL::BOUNDS       => [ 'visits' ] ,
]) ;
```

## Les méthodes en un coup d'œil

| Je veux… | Méthode |
|---|---|
| lire plusieurs documents | [`list()`](#list--lire-plusieurs-documents) |
| connaître le total d'une liste découpée en pages | [`foundRows()`](#foundrows--le-total-dune-liste-en-pages) |
| lire un très grand nombre de documents, un par un | [`stream()`](#stream--lire-les-documents-un-par-un) |
| lire un seul document | [`get()`](#get--lire-un-document) |
| lire le dernier document modifié | [`last()`](#last--lire-le-dernier-document) |
| compter des documents | [`count()`](#count--compter-des-documents) |
| savoir si un document existe | [`exist()`](#exist--savoir-si-un-document-existe) |
| connaître la plus petite et la plus grande valeur | [`bounds()`](#bounds--la-plus-petite-et-la-plus-grande-valeur) |
| compter les documents de chaque valeur | [`facetCounts()`](#facetcounts--compter-par-valeur) |
| lancer ma propre requête | [`getDocuments()`](#lancer-votre-propre-requête) et ses voisines |

Aucune de ces méthodes ne prévient d'écouteur : les signaux ne concernent que les écritures.

## `list()` — lire plusieurs documents

`list()` rend les documents qui remplissent vos critères, dans l'ordre demandé.

**La situation.** On affiche les utilisateurs de Lyon, les plus assidus en premier, dix par page.

```php
$lyon = $users->list
([
    Arango::FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ] ,
    Arango::SORT   => '-visits' ,
    Arango::LIMIT  => 10 ,
]) ;
```

### Comment ça marche

1. Le modèle traduit vos critères en conditions. Il vérifie que chaque attribut filtré est déclaré.
2. Il construit une seule requête, et l'envoie.
3. Il fait passer chaque document par la classe du modèle (`AQL::SCHEMA`) et ses transformations (`AQL::ALTERS`), s'il en déclare.
4. Il rend un tableau, avec tous les documents en mémoire.

### La requête produite

```aql
FOR doc IN @@collection
  FILTER doc.city == @value
  SORT doc.visits DESC
  LIMIT 10
  RETURN { _key:doc._key, name:doc.name, city:doc.city, visits:doc.visits, settings:doc.settings }
```

| Partie | Ce qu'elle fait |
|---|---|
| `FOR doc IN @@collection` | Parcourt la collection `users`. |
| `FILTER …` | Garde les documents qui remplissent **toutes** vos conditions. Les valeurs voyagent à part : elles ne peuvent pas changer la requête. |
| `SORT …` | Les met dans l'ordre. |
| `LIMIT 10` | S'arrête au dixième. |
| `RETURN { … }` | Ne rend que les attributs déclarés dans `AQL::FIELDS`. Sans cette déclaration, la requête rend le document entier. |

### Ce que vous obtenez

| Ce que j'écris | Ce que j'obtiens |
|---|---|
| `list()` | Alice, Bob et Zoé, dans l'ordre de `AQL::SORT_DEFAULT` |
| `FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ]` | Alice et Bob |
| `FILTER => [ 'key' => 'visits' , 'op' => 'ge' , 'val' => 3 ]` | Alice et Bob : trois visites ou plus |
| `SEARCH => 'ali'` | Alice : son nom contient « ali » |
| `CONDITIONS => [ 'doc.city == "Paris"' ]` | `[]` : aucun document ne convient |
| `FILTER => [ 'key' => 'name' , 'val' => 'Bob' ]` | une `RequestValidationException`, de code `400` : `name` n'est pas dans `AQL::FILTERS` |
| `SORT => '-country'` | les trois, dans l'ordre par défaut : un tri non déclaré est ignoré |

Un attribut déclaré mais absent du document est rendu `null` : Bob a `settings: null`.

### Les options

| Option | Ce qu'elle fait |
|---|---|
| `Arango::FILTER` | Un filtre, ou plusieurs combinés : voir [Filtres](../db/filter.md). |
| `Arango::SEARCH` | Un texte à chercher dans les attributs de `AQL::SEARCHABLE` : voir [Recherche](../db/search/README.md). |
| `Arango::FACETS` | Des valeurs choisies dans les facettes : voir [Facettes](../db/facets.md). |
| `Arango::CONDITIONS` et `Arango::BINDS` | [Vos propres conditions](#ajouter-vos-conditions--arangoconditions), et leurs valeurs. |
| `Arango::ACTIVE` | `true` ou `false` : voir [Les documents actifs](#les-documents-actifs--arangoactive). |
| `Arango::SORT` | L'ordre : `'city,-visits'` trie par ville, puis par visites de la plus grande à la plus petite. Voir [Tri](../db/sort.md). |
| `Arango::LIMIT` et `Arango::OFFSET` | Le nombre de documents à rendre, et le nombre à sauter avant. |
| `Arango::SKIN` | [Les attributs à rendre](#choisir-les-attributs-rendus--arangoskin). |
| `Arango::GROUP` | Regroupe les documents au lieu de les rendre : voir [Regroupement](../db/grouping.md). |
| `Arango::CURSOR_OPTIONS` | [Les options de curseur](#les-options-de-curseur--arangocursor_options) : taille des lots, mémoire, durée. |

Tous les critères **s'ajoutent**. Un document doit remplir le filtre, la recherche, les facettes et vos conditions, tous ensemble.

Pour voir comment la base exécute une liste, sans la lancer, voir [`explainList()`](../db/explain-and-profiling.md).

### Les pièges

- **Sans `Arango::LIMIT`, tout est lu.** La liste entière entre en mémoire. Pour une grande collection, utilisez [`stream()`](#stream--lire-les-documents-un-par-un).
- **`Arango::OFFSET` sans `Arango::LIMIT` rend toute la suite.** Avec `Arango::OFFSET => 1`, on reçoit Bob et Zoé. Pensez à la limite : sur une grande collection, la suite aussi est grande. Un nombre négatif ne saute rien.
- **Un tri inconnu ne lève pas d'erreur**, alors qu'un filtre ou une facette inconnus en lèvent une.
- **Un tableau dans `Arango::SORT` est écrit tel quel dans la requête.** Le modèle ne le vérifie pas : n'y mettez jamais une valeur reçue d'un client. Donnez un texte.

## `foundRows()` — le total d'une liste en pages

`foundRows()` dit combien de documents la dernière liste aurait rendus sans sa limite ni son saut.

**La situation.** On affiche deux utilisateurs par page, et on veut écrire « 3 résultats ».

```php
$page  = $users->list( [ Arango::LIMIT => 2 , Arango::OFFSET => 0 ] ) ;
$total = $users->foundRows() ;

count( $page ) ; // 2
$total ;         // 3
```

Aucune requête de plus ne part : la base a compté pendant la lecture de la page.

| Après… | `foundRows()` rend |
|---|---|
| `list( [ LIMIT => 2 ] )` | `3` |
| `list( [ LIMIT => 2 , OFFSET => 20 ] )`, une page vide | `3` |
| `list( [ OFFSET => 1 ] )`, sans limite | `3` |
| `list()`, sans limite ni saut | `0` : utilisez `count()` sur le tableau rendu |
| `list( [ LIMIT => 2 ] )`, puis `get()` ou `count()` sur le même modèle | `0` |

**Le piège.** Lisez le total **juste après** la liste. Toute autre requête du même modèle, lecture ou écriture, le remet à zéro. Les requêtes d'un autre modèle n'y changent rien.

## `stream()` — lire les documents un par un

`stream()` lit les mêmes documents que `list()`, mais les donne un par un, sans les garder tous en mémoire.

**La situation.** Chaque nuit, on écrit tous les utilisateurs dans un fichier.

```php
foreach ( $users->stream( [ Arango::SORT => 'name' ] ) as $user )
{
    $export->write( $user ) ;
}
```

La requête et les options sont celles de [`list()`](#les-options). La différence est dans ce que PHP garde en mémoire : un lot de documents à la fois, au lieu de tous. La taille de ce lot [se règle](#borner-ce-que-php-garde-en-mémoire).

| | `list()` | `stream()` |
|---|---|---|
| Rend | un tableau | un `Generator`, à parcourir avec `foreach` |
| En mémoire | tous les documents | un lot |
| La requête part | tout de suite | au premier tour de la boucle |

### Les pièges

- **Rien ne se passe avant la boucle.** Un filtre refusé lève son erreur au premier tour, pas à l'appel de `stream()`. Entourez la boucle, pas l'appel.
- **On ne parcourt le résultat qu'une fois.** Une deuxième boucle sur la même variable lève une exception. Appelez de nouveau `stream()`.
- **Une boucle trop lente peut perdre son curseur** : voir [Laisser le curseur survivre à une boucle lente](#laisser-le-curseur-survivre-à-une-boucle-lente).

## `get()` — lire un document

`get()` rend un seul document, retrouvé par sa clé, ou `null` s'il n'existe pas.

**La situation.** On ouvre la fiche d'Alice.

```php
$alice = $users->get( [ Arango::VALUE => 'alice' ] ) ;
```

```aql
FOR doc IN @@collection
  FILTER doc._key == @value
  RETURN { _key:doc._key, name:doc.name, city:doc.city, visits:doc.visits, settings:doc.settings }
```

| Ce que j'écris | Ce que j'obtiens |
|---|---|
| `VALUE => 'alice'` | Alice |
| `VALUE => 'inconnu'` | `null` |
| `KEY => 'name'` , `VALUE => 'Alice'` | Alice |
| `KEY => 'city'` , `VALUE => 'Lyon'` | **un seul** des deux utilisateurs de Lyon |
| `VALUE => 'alice'` , `CONDITIONS => [ 'doc.city == "Nantes"' ]` | `null` : Alice n'est pas à Nantes |
| `get()`, sans valeur | `null` |

### Les options

| Option | Ce qu'elle fait |
|---|---|
| `Arango::VALUE` | La valeur cherchée. |
| `Arango::KEY` | L'attribut à comparer, `_key` par défaut. |
| `Arango::SKIN` | [Les attributs à rendre](#choisir-les-attributs-rendus--arangoskin). |
| `Arango::CONDITIONS` et `Arango::BINDS` | [Vos propres conditions](#ajouter-vos-conditions--arangoconditions), et leurs valeurs. |
| `Arango::ACTIVE` | Voir [Les documents actifs](#les-documents-actifs--arangoactive). |

**La situation.** Un utilisateur ne peut ouvrir que les fiches de sa ville.

```php
$user = $users->get
([
    Arango::VALUE      => $key ,
    Arango::CONDITIONS => [ 'doc.city == @city' ] ,
    Arango::BINDS      => [ 'city' => 'Lyon' ] ,
]) ;
// null si la fiche n'existe pas, ou si elle est d'une autre ville
```

### Les pièges

- **`Arango::FILTER`, `Arango::SEARCH` et `Arango::FACETS` ne sont pas lues.** `get()` rend Alice même si le filtre demande une autre ville. Utilisez `Arango::CONDITIONS`.
- **N'oubliez pas `Arango::VALUE` quand vous donnez `Arango::KEY`.** `KEY => 'nickname'` sans valeur, ou avec `null`, lève une `InvalidArgumentException` : l'appel viserait tous les utilisateurs qui n'ont pas de `nickname`. Pour les trouver, utilisez `list()` avec un filtre. Avec `_key`, `_id` ou `_rev`, que tous les documents possèdent, une valeur absente rend simplement `null`.
- **Avec une valeur partagée, la base choisit.** Rien ne dit lequel des documents est rendu. Pour les avoir tous, utilisez `list()`.
- **Une clé est un texte.** `Arango::VALUE => 12` ne trouve pas le document de clé `'12'`.

## `last()` — lire le dernier document

`last()` rend le document dont la date `modified` est la plus récente.

**La situation.** On affiche « dernière modification : Zoé » en haut d'une page.

```php
$latest = $users->last() ; // Zoé
```

```aql
FOR doc IN @@collection
  SORT doc.modified DESC
  LIMIT 1
  RETURN { … }
```

`Arango::PROPERTY` choisit un autre attribut. Le « dernier » est celui qui a la plus grande valeur :

| Ce que j'écris | Ce que j'obtiens |
|---|---|
| `last()` | Zoé, modifiée en dernier |
| `last( [ PROPERTY => 'created' ] )` | Zoé, créée en dernier |
| `last( [ PROPERTY => 'visits' ] )` | Alice, celle qui a le plus de visites |
| `last( [ FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ] ] )` | Bob, le dernier modifié de Lyon |
| `last( [ CONDITIONS => [ 'doc.city == "Paris"' ] ] )` | `null` |

`last()` lit les mêmes critères que `list()`, et `Arango::SKIN`. Elle ne lit ni `Arango::SORT`, ni `Arango::LIMIT`.

## `count()` — compter des documents

`count()` rend le nombre de documents qui remplissent vos critères. Aucun document n'est envoyé à PHP.

**La situation.** On affiche le nombre d'utilisateurs de Lyon.

```php
$users->count( [ Arango::FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ] ] ) ; // 2
```

```aql
RETURN LENGTH(
  FOR doc IN @@collection
    FILTER doc.city == @value
    RETURN 1
)
```

| Ce que j'écris | Ce que j'obtiens |
|---|---|
| `count()` | `3` |
| `count( [ FILTER => [ 'key' => 'city' , 'val' => 'Lyon' ] ] )` | `2` |
| `count( [ CONDITIONS => [ 'doc.city == "Paris"' ] ] )` | `0` |
| `count( [ LIMIT => 1 ] )` | `3` : la limite n'est pas lue |

`count()` lit les mêmes critères que `list()`. Avec les mêmes options, le compte est celui de la liste sans limite. Si vous venez de lire une page, [`foundRows()`](#foundrows--le-total-dune-liste-en-pages) donne ce nombre sans nouvelle requête.

**Compter toute la collection, très vite.** `Arango::OPTIMIZED => true` demande à la base la taille de la collection, sans la parcourir :

```php
$users->count( [ Arango::OPTIMIZED => true ] ) ; // RETURN LENGTH( @@collection )
```

- ⚠ **Les critères de l'appel sont ignorés** : avec un filtre en plus, la réponse reste `3`.
- **Sur un modèle qui déclare `AQL::CONDITIONS`, l'option est sans effet.** La taille de la collection compterait des documents que le modèle écarte : `count()` compte donc normalement. Un modèle limité aux utilisateurs de Lyon répond `2`.

## `exist()` — savoir si un document existe

`exist()` répond `true` ou `false`.

**La situation.** Avant de créer un utilisateur, on vérifie que son nom est libre.

```php
$taken = $users->exist( [ Arango::KEY => 'name' , Arango::VALUE => 'Alice' ] ) ; // true
```

```aql
RETURN LENGTH(
  FOR doc IN @@collection
    FILTER doc.name IN [ @value ]
    RETURN DISTINCT doc.name
)
```

La requête compte les **valeurs** trouvées. `DISTINCT` évite de compter deux fois la même valeur, quand plusieurs documents la portent.

Deux raccourcis existent pour la clé `_key` :

| Ce que j'écris | Ce qui est vérifié | Ce que j'obtiens |
|---|---|---|
| `existByKey( 'alice' )` | le document `alice` existe | `true` |
| `exist( [ VALUE => 'alice' ] )` | la même chose | `true` |
| `existIn( [ 'alice' , 'bob' ] )` | les deux existent | `true` |
| `existIn( [ 'alice' , 'inconnu' ] )` | les deux existent | `false` |
| `existIn( [ 'alice' , 'inconnu' ] , ArrayComparator::ANY )` | au moins un existe | `true` |
| `exist( [ KEY => 'city' , VALUE => 'Lyon' ] )` | au moins un utilisateur est à Lyon | `true` |
| `exist()` ou `exist( [ VALUE => [] ] )` | rien : aucune requête ne part | `false` |

`ArrayComparator` se trouve dans `oihana\arango\db\enums`. Avec `exist()`, le même choix s'écrit `Arango::MATCH => ArrayComparator::ANY`.

**La situation.** Alice modifie sa fiche. Son nom doit être libre, sans compter sa propre fiche.

```php
$taken = $users->exist
([
    Arango::KEY        => 'name' ,
    Arango::VALUE      => 'Alice' ,
    Arango::CONDITIONS => [ 'doc._key != @me' ] ,
    Arango::BINDS      => [ 'me' => 'alice' ] ,
]) ; // false : personne d'autre ne porte ce nom
```

### Les pièges

- **Entre la question et l'écriture, un autre peut prendre le nom.** Seul un [index unique](../indexes.md#lookup-unique--persistent--unique) l'empêche vraiment.
- **Seule `Arango::CONDITIONS` est lue.** `Arango::FILTER`, `Arango::SEARCH`, `Arango::FACETS` et `Arango::ACTIVE` sont ignorées.
- **Une clé est un texte.** `Arango::VALUE => 12` ne trouve pas le document de clé `'12'`.

## `bounds()` — la plus petite et la plus grande valeur

`bounds()` rend la plus petite et la plus grande valeur d'un attribut numérique.

**La situation.** On prépare un curseur « nombre de visites », et on veut savoir où il commence et où il finit.

```php
$bounds = $users->bounds( [ Arango::BOUNDS => [ 'visits' ] ] ) ;

$bounds[ 'visits' ][ 'min' ]   ; // 0
$bounds[ 'visits' ][ 'max' ]   ; // 12
$bounds[ 'visits' ][ 'count' ] ; // 3 : les documents qui ont une valeur
```

```aql
FOR doc IN @@collection
  COLLECT AGGREGATE visits_min   = MIN(doc.visits) ,
                    visits_max   = MAX(doc.visits) ,
                    visits_count = SUM(doc.visits != null ? 1 : 0)
  RETURN { visits: { min: visits_min, max: visits_max, count: visits_count } }
```

`Arango::BOUNDS` donne les attributs à mesurer. Chacun doit être déclaré dans `AQL::BOUNDS`. Les autres critères sont ceux de `list()` : ils disent sur quels documents mesurer.

| Ce que j'écris | Ce que j'obtiens |
|---|---|
| `BOUNDS => [ 'visits' ]` | `[ 'visits' => [ 'min' => 0 , 'max' => 12 , 'count' => 3 ] ]` |
| la même chose, avec un filtre sur Lyon | `[ 'visits' => [ 'min' => 3 , 'max' => 12 , 'count' => 2 ] ]` |
| la même chose, mais aucun document ne convient | `[ 'visits' => [ 'min' => null , 'max' => null , 'count' => null ] ]` |
| `BOUNDS => [ 'age' ]`, non déclaré | `[]`, et aucune requête ne part |
| `bounds()` | `[]`, et aucune requête ne part |

**Le piège.** Quand aucun document ne convient, `count` vaut `null`, pas `0`. Testez-le avec `empty()`.

La déclaration, les valeurs à écarter et la mesure d'un document relié sont expliquées dans [Bornes](../db/bounds.md).

## `facetCounts()` — compter par valeur

`facetCounts()` compte les documents de chaque valeur d'un attribut.

**La situation.** À côté de la liste, on affiche « Lyon (2), Nantes (1) ».

```php
$counts = $users->facetCounts( [ Arango::FACET_COUNTS => [ 'city' ] ] ) ;

foreach ( $counts[ 'city' ] as $row )
{
    echo $row[ 'value' ] , ' (' , $row[ 'count' ] , ')' ; // Lyon (2), puis Nantes (1)
}
```

```aql
LET city = (
  FOR doc IN @@collection
    COLLECT value = doc.city WITH COUNT INTO count
    SORT count DESC, value ASC
    RETURN { value, count }
)
RETURN { city }
```

La valeur la plus fréquente vient en premier. `Arango::FACET_COUNTS` donne les facettes à compter : chacune doit être déclarée dans `AQL::FACETS`. Les autres critères sont ceux de `list()`.

| Ce que j'écris | Ce que j'obtiens |
|---|---|
| `FACET_COUNTS => [ 'city' ]` | Lyon `2`, Nantes `1` |
| la même chose, avec `CONDITIONS => [ 'doc.visits > 5' ]` | Lyon `1` : seule Alice convient |
| la même chose, avec `FACETS => [ 'city' => 'Lyon' ]` | Lyon `2` : Nantes n'est plus comptée |
| la même chose, avec `FACET_COUNTS_LIMIT => 1` | Lyon `2` : on ne garde que la valeur la plus fréquente |
| aucun document ne convient | `[ 'city' => [] ]` |
| `FACET_COUNTS => [ 'country' ]`, non déclarée | `[]`, et aucune requête ne part |

`Arango::FACET_COUNTS_LIMIT` doit être un entier plus grand que zéro, ou `false` pour tout garder. Une autre valeur lève une `ValidationException`.

**Une seule facette, en plus simple.** `facetCount()` rend directement un tableau « valeur => compte » :

```php
$users->facetCount( 'city' ) ; // [ 'Lyon' => 2 , 'Nantes' => 1 ]
```

### Les pièges

- **Un document sans ville est compté aussi**, sous la valeur `null`, par `facetCounts()`. `facetCount()` l'écarte.
- **Choisir une valeur fait disparaître les autres.** Pour garder « Nantes (1) » affiché quand l'utilisateur coche Lyon, comptez sans donner `Arango::FACETS`.
- **Un document qui porte plusieurs valeurs est compté plusieurs fois.** Avec une liste de mots-clés, la somme des comptes dépasse le nombre de documents.

Les types de facettes qui se comptent sont donnés dans [Compteurs de facettes](../db/facets.md#compteurs-de-facettes-facetcounts).

## Lancer votre propre requête

Quand aucune méthode ne convient, le modèle peut lancer une requête que vous écrivez.

**La situation.** On veut la somme de toutes les visites.

```php
$users->getFirstResult( 'RETURN SUM( FOR doc IN users RETURN doc.visits )' ) ; // 15
```

Chaque méthode prend la requête, puis ses valeurs. Elles diffèrent par ce qu'elles rendent :

| Méthode | Ce qu'elle rend | Si la requête ne trouve rien |
|---|---|---|
| `getDocuments( $query , $bindVars )` | la liste des résultats | `[]` |
| `getResult( $query , $bindVars )` | la même liste | `null` |
| `getObject( $query , $bindVars )` | le premier document | `null` |
| `getFirstResult( $query , $bindVars )` | le premier résultat, même un nombre ou un texte | `null` |
| `streamDocuments( $query , $bindVars )` | un `Generator`, comme `stream()` | une boucle vide |

```php
$regulars = $users->getDocuments
(
    'FOR doc IN users FILTER doc.visits > @min SORT doc.visits RETURN doc' ,
    [ 'min' => 1 ]
) ; // Bob, puis Alice
```

Les résultats passent par la classe et les transformations du modèle. Ajoutez `raw: true` pour les recevoir tels quels.

### Les pièges

- **Les gardes du modèle ne s'appliquent pas.** Ni ses conditions (`AQL::CONDITIONS`), ni ses champs déclarés, ni ses permissions : votre requête rend exactement ce qu'elle demande.
- ⚠ **N'écrivez jamais dans la requête une valeur reçue d'un client.** Passez-la dans le deuxième paramètre.

## Les réglages communs

| Option | `list()`, `stream()` | `last()` | `count()` | `bounds()`, `facetCounts()` | `get()` | `exist()` |
|---|---|---|---|---|---|---|
| `Arango::FILTER`, `SEARCH`, `FACETS` | oui | oui | oui | oui | non | non |
| `Arango::CONDITIONS`, `BINDS` | oui | oui | oui | oui | oui | oui |
| `Arango::ACTIVE` | oui | oui | oui | oui | oui | non |
| `Arango::SORT`, `LIMIT`, `OFFSET` | oui | non | non | non | non | non |
| `Arango::SKIN` | oui | oui | — | — | oui | — |
| `Arango::CURSOR_OPTIONS` | oui | oui | oui | oui | oui | oui |
| `Arango::DEBUG` | oui | oui | oui | oui | oui | oui |

Une option qu'une méthode ne lit pas est **ignorée sans erreur**.

Les conditions déclarées par le modèle dans `AQL::CONDITIONS` s'appliquent à toutes ces méthodes. Un modèle limité aux utilisateurs de Lyon ne trouve Zoé ni avec `get()`, ni avec `exist()`.

`Arango::DEBUG => true` écrit la requête et ses valeurs dans le journal du modèle.

### Ajouter vos conditions — `Arango::CONDITIONS`

`Arango::CONDITIONS` est une liste de conditions écrites en AQL. Le document s'y appelle `doc`. Les valeurs vont dans `Arango::BINDS`.

**La situation.** Votre code impose un critère que le client ne doit pas pouvoir changer.

```php
$users->list
([
    Arango::FILTER     => $filter ,                       // ce que le client demande
    Arango::CONDITIONS => [ 'doc.visits >= @minimum' ] ,  // ce que votre code impose
    Arango::BINDS      => [ 'minimum' => 3 ] ,
]) ;
```

Les conditions s'ajoutent au filtre du client : elles ne le remplacent pas.

- ⚠ **N'y écrivez jamais une valeur reçue d'un client.** Passez-la par `Arango::BINDS`.
- **Écrivez toujours `doc.` devant l'attribut.** `city == "Lyon"` lève une erreur `404` : la base prend `city` pour le nom d'une collection.

### Nommer le document — `Arango::PREFIX`

Dans une condition, le document s'appelle `doc`. `Arango::PREFIX` lui donne un deuxième nom, et les deux sont alors valables.

**La situation.** Vos conditions sont écrites dans une fonction partagée par plusieurs requêtes, et elles appellent l'utilisateur `user`.

```php
$users->get
([
    Arango::VALUE      => 'alice' ,
    Arango::PREFIX     => 'user' ,
    Arango::CONDITIONS => [ 'user.visits >= @minimum' ] ,
    Arango::BINDS      => [ 'minimum' => 3 ] ,
]) ;
// FOR doc IN @@collection LET user = doc FILTER user._key == @key && user.visits >= @minimum RETURN …
```

- **Ces méthodes lisent l'option** : `get()` et `exist()` pour la lecture, `update()`, `updateDate()`, `replace()` et `delete()` pour l'écriture, et les [méthodes des champs-tableaux](../db/arrays.md). `delete()` accepte aussi le nom `Arango::DOC_REF`.
- **`list()`, `stream()`, `last()` et `count()` ne la lisent pas** : une condition qui y emploie `user` lève une erreur `404`.
- **Les conditions du modèle ne changent pas.** Celles de `AQL::CONDITIONS` s'écrivent toujours avec `doc`.
- ⚠ **N'y mettez jamais une valeur reçue d'un client.** Le nom est écrit tel quel dans la requête.

### Choisir les attributs rendus — `Arango::SKIN`

Un skin est le nom d'une présentation du document. Ici, `settings` est réservé au skin `Skin::FULL` : voir la déclaration en haut de la page.

| Ce que j'écris | Ce que j'obtiens pour Alice |
|---|---|
| `SKIN => Skin::DEFAULT` | la clé, le nom, la ville et les visites |
| `SKIN => Skin::FULL` | la même chose, et `settings` |
| *(aucun skin)* | tous les attributs déclarés, `settings` compris |

**Le piège.** Ne donner aucun skin ne veut pas dire « le plus léger » : tous les attributs déclarés sont rendus. Donnez un skin dès que le modèle réserve des attributs à l'un d'eux.

La déclaration des skins et des permissions est expliquée dans [La projection des champs](../projection.md).

### Les documents actifs — `Arango::ACTIVE`

`Arango::ACTIVE => true` garde les documents actifs, et `false` les inactifs.

L'option n'agit que si le modèle déclare `Arango::ACTIVABLE => true`. Sans cela, elle est ignorée, et tous les documents sont rendus.

| `active` dans la base | `Arango::ACTIVE => true` | `Arango::ACTIVE => false` |
|---|---|---|
| `true` ou `1` | gardé | écarté |
| `false` ou `0` | écarté | gardé |
| `null`, absent, ou une autre valeur | écarté | écarté |

**Le piège.** Un document sans attribut `active` n'est ni actif ni inactif : aucune des deux valeurs ne le rend. Donnez une valeur à `active` dès la création.

## Les options de curseur — `Arango::CURSOR_OPTIONS`

Quand un modèle lit, il ouvre un **curseur** sur le serveur : ArangoDB calcule le résultat et le renvoie par lots. `Arango::CURSOR_OPTIONS` règle ce curseur : la taille des lots, sa durée de vie entre deux lots, un plafond de mémoire ou de durée, le mode flux. C'est un tableau, dont les clés sont les constantes de `CursorField`.

`list()`, `stream()`, `get()`, `last()`, `count()`, `exist()`, `bounds()` et `facetCounts()` lisent cette option.

| Option | Constante | Type | Ce qu'elle règle |
|---|---|---|---|
| `batchSize` | `CursorField::BATCH_SIZE` | entier > 0 | le nombre de lignes par lot |
| `ttl` | `CursorField::TTL` | entier > 0 | les secondes que le curseur survit **entre deux lots** |
| `memoryLimit` | `CursorField::MEMORY_LIMIT` | entier > 0 | le plafond de mémoire de la requête, en octets |
| `maxRuntime` | `CursorField::MAX_RUNTIME` | nombre > 0 | le plafond de durée de la requête, en secondes |
| `stream` | `CursorField::STREAM` | booléen | le serveur calcule chaque lot quand on le demande, au lieu de tout calculer d'avance |

Les exemples de cette partie emploient une autre collection inventée, `events` : un journal de deux millions d'événements. Chaque nuit, une tâche la parcourt avec `stream()` et écrit chaque événement dans un fichier. La configuration de l'application fixe `batchSize = 80000`.

### Borner ce que PHP garde en mémoire

**La situation.** Avec `batchSize = 80000`, les lots sont énormes. `stream()` rend les lignes une à une, mais le lot dont elles viennent reste entier en mémoire pendant qu'on le parcourt.

```php
use oihana\arango\clients\cursor\enums\CursorField ;

foreach ( $events->stream( [ Arango::CURSOR_OPTIONS => [ CursorField::BATCH_SIZE => 1000 ] ] ) as $event )
{
    $export->write( $event ) ;
}
```

PHP ne tient plus que mille événements à la fois. L'option de l'appel remplace la valeur de la configuration, qui n'est qu'une valeur par défaut. C'est vrai aussi pour `maxRuntime`.

### Laisser le curseur survivre à une boucle lente

**La situation.** L'export envoie chaque événement à un service distant, et chaque envoi prend du temps. Entre deux lots, le curseur attend sur le serveur. S'il attend plus que sa durée de vie, le serveur le supprime, et le lot suivant répond « cursor not found ».

```php
$options = [ CursorField::BATCH_SIZE => 1000 , CursorField::TTL => 600 ] ;

foreach ( $events->stream( [ Arango::CURSOR_OPTIONS => $options ] ) as $event )
{
    $remote->send( $event ) ; // jusqu'à dix minutes pour finir un lot de mille
}
```

Le `ttl` se règle sur **le temps passé à traiter un lot**, pas sur la durée totale de la lecture.

### Faire calculer le serveur au fil de l'eau

**La situation.** On ne veut pas que le serveur prépare les deux millions d'événements d'un coup.

```php
$events->stream( [ Arango::CURSOR_OPTIONS => [ CursorField::STREAM => true , CursorField::BATCH_SIZE => 1000 ] ] ) ;
```

⚠ **Mesurez ce mode sur vos données avant de l'adopter.** Un curseur en flux garde sa requête vivante sur le serveur pendant tout le parcours. Une lecture qui dépassait déjà un délai peut le dépasser encore.

Une boucle quittée en route, par un `break` ou une exception, **ferme son curseur sur le serveur**. La requête ne reste pas vivante jusqu'à la fin de son `ttl`.

### Plafonner une lecture

**La situation.** Un tableau de bord trie toute la collection. On préfère une erreur franche à une requête qui s'emballe.

```php
$events->list
([
    Arango::SORT           => '-date' ,
    Arango::LIMIT          => 50 ,
    Arango::CURSOR_OPTIONS => [ CursorField::MEMORY_LIMIT => 256_000_000 , CursorField::MAX_RUNTIME => 5 ] ,
]) ;
```

`bounds()` et `facetCounts()` parcourent tous les documents retenus : un plafond leur est utile aussi.

Au-delà du plafond, la lecture lève une `HttpException` :

| Ce qui est dépassé | Code |
|---|---|
| `memoryLimit` | `500` |
| `maxRuntime` | `410` |
| `ttl` | `404`, au lot suivant, au milieu de la boucle |

### Ce qui est refusé

Le serveur **ne dit rien** d'une option qu'il ne connaît pas, ni d'une valeur du mauvais type. `batchsize`, sans majuscule, serait ignoré sans un mot. Le modèle vérifie donc les options lui-même, et lève une `ValidationException` :

| Ce que je donne | Pourquoi c'est refusé |
|---|---|
| une option hors des cinq | le serveur l'ignorerait sans un mot |
| une valeur du mauvais type, `null`, zéro ou un nombre négatif | la même raison |
| `query`, `bindVars` | elles remplaceraient la requête que le modèle construit, et toutes ses gardes avec |
| `fullCount` | c'est la lecture qui le décide : il alimente [`foundRows()`](#foundrows--le-total-dune-liste-en-pages) |
| `profile` | il passe par [`Arango::PROFILE`](../db/explain-and-profiling.md) |
| `count` | aucune lecture du modèle ne rend le compte du curseur |
| `stream: true` avec `Arango::LIMIT` ou `Arango::OFFSET` (`list()`, `stream()`) | en mode flux, le serveur ne compte pas les documents laissés de côté : `foundRows()` rendrait `0` |

### Les pièges

- **`batchSize` n'allège pas `list()`.** Elle rassemble tous les lots avant de rendre son tableau : des lots plus petits font plus d'allers-retours, pas moins de mémoire. Seul `stream()` en profite.
- **Un curseur expiré donne un code `404`.** Si un contrôleur de votre application transmet ce code, le client croira que le document n'existe pas.
- **`stream()` refuse une mauvaise option au premier tour de la boucle**, pas à l'appel.
- **`memoryLimit` n'arrête pas une lecture simple.** Un compte ou une fiche lue par sa clé consomment trop peu pour l'atteindre. Ce plafond protège des lectures qui trient, regroupent ou rassemblent.

## Voir aussi

- [Déclarer un modèle](declaration.md) — un modèle pas à pas, toutes les clés, et ce qui se passe quand l'une d'elles manque.
- [Écrire des documents](writing.md) — créer, modifier et supprimer des documents.
- [Les liens entre documents](edges.md) — lire les documents reliés à un autre.
- [Recherche & filtrage](../db/search-and-filtering.md) — choisir entre un filtre, une recherche et une facette.
- [La projection des champs](../projection.md) — les champs, les skins et les permissions.
- [Expliquer et profiler les requêtes](../db/explain-and-profiling.md) — savoir pourquoi une lecture est lente.
