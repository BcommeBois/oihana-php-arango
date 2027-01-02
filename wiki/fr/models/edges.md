# Les liens entre documents — `Edges`

Un modèle `Edges` range les liens entre deux collections : quel utilisateur a quel rôle, quel livre est dans quel rayon. ArangoDB appelle ces liens des *arêtes*. Chacun est un petit document, avec un départ (`_from`), une arrivée (`_to`), et les attributs que vous lui donnez.

Tous les exemples de cette page partent des mêmes données, inventées :

- la collection `users` contient trois utilisateurs, Alice, Bob et Zoé. Leurs clés (`_key`) sont `alice`, `bob` et `zoe` ;
- la collection `roles` contient deux rôles : `admin`, dont le nom (`name`) est « Administrateur », et `editor`, dont le nom est « Rédacteur » ;
- la collection `user_has_roles` contient les liens, qui disent quel utilisateur a quel rôle, et depuis quand (`since`). Zoé n'a aucun rôle.

| Lien | `since` |
|---|---|
| Alice → `admin` | `2019-03-01` |
| Alice → `editor` | `2024-06-01` |
| Bob → `admin` | *(absent)* |

Le modèle `$userHasRoles` lit et écrit ces liens :

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\models\Edges ;

$userHasRoles = new Edges( $container ,
[
    AQL::COLLECTION => 'user_has_roles' ,
    AQL::FROM       => $users , // le modèle des documents de départ
    AQL::TO         => $roles , // le modèle des documents d'arrivée
]) ;
```

## Les méthodes en un coup d'œil

| Je veux… | Méthode |
|---|---|
| créer un lien | [`insertEdge()`](#insertedge--créer-un-lien) |
| savoir si un lien existe | [`existEdge()`](#existedge--savoir-si-un-lien-existe), `existEdgeFrom()`, `existEdgeTo()` |
| compter des liens | [`countEdges()`](#countedges--compter-des-liens) |
| supprimer un lien, ou ceux d'un côté d'un document | [`deleteEdge()`](#deleteedge--supprimer-un-lien), `deleteEdgeFrom()`, `deleteEdgeTo()` |
| supprimer tous les liens d'un ou plusieurs documents | [`deleteEdges()`](#deleteedges--supprimer-tous-les-liens-dun-document) |
| lire les documents reliés | [`getVertices()`](#getvertices--lire-les-documents-reliés) et ses six raccourcis |
| compter les documents reliés | [`countVertices()`](#countvertices--compter-les-documents-reliés) et ses trois raccourcis |
| savoir si deux documents sont reliés | [`hasOutboundVertex()`](#hasoutboundvertex--savoir-si-deux-documents-sont-reliés), `hasInboundVertex()`, `hasAnyVertex()` |
| compter les liens cassés | [`countBrokenEdges()`](#countbrokenedges--compter-les-liens-cassés) |

Les méthodes en `…Edge` lisent les **liens**. Les méthodes en `…Vertices` ou `…Vertex` suivent les liens et lisent les **documents** au bout ; ArangoDB les appelle des *sommets*.

Un modèle `Edges` est aussi un modèle `Documents` : `get()`, `list()`, `update()` et les autres lisent et écrivent les liens comme n'importe quel document.

## `insertEdge()` — créer un lien

`insertEdge()` relie deux documents, et refuse de créer deux fois le même lien.

**La situation.** Zoé devient `editor`. On note la date sur le lien.

```php
$userHasRoles->insertEdge( 'zoe' , 'editor' , [ 'since' => '2026-09-01' ] ) ;
```

Le troisième argument porte les attributs du lien. Le quatrième porte les options.

### Comment ça marche

1. Vous donnez la clé du document de départ et celle du document d'arrivée. Les deux sont obligatoires.
2. Le modèle complète chaque clé avec le nom de sa collection : `zoe` devient `users/zoe`.
3. Une première requête cherche si le lien existe déjà. S'il existe, la méthode lève une erreur `409` et s'arrête là.
4. Le modèle prévient les écouteurs de `beforeInsert`.
5. Une seconde requête crée le lien. Le modèle y ajoute les dates `created` et `modified`.
6. Il prévient les écouteurs de `afterInsert`, avec le lien créé.

### Les requêtes produites

La première compte les liens qui existent déjà :

```aql
RETURN LENGTH(
  FOR doc IN @@collection
    FILTER doc._from == @from && doc._to == @to
    RETURN 1
)
```

La seconde écrit le lien et le rend :

```aql
INSERT @insert INTO @@collection
RETURN NEW
```

### Ce que vous obtenez

Chaque ligne repart des trois liens du début.

| Ce que j'écris | Ce qui se passe | Ce que j'obtiens |
|---|---|---|
| `insertEdge( 'zoe' , 'editor' )` | le lien est créé | ce lien |
| `insertEdge( 'alice' , 'admin' )` | rien : le lien existe déjà | une erreur `409` (`Error409`) |
| `insertEdge( 'alice' , 'admin' , [] , [ AQL::UNIQUE => false ] )` | un second lien Alice → `admin` est créé | ce second lien |
| `insertEdge( '' , 'admin' )` | rien | une `InvalidArgumentException` |

### Les options

| Option | Ce qu'elle fait |
|---|---|
| `AQL::UNIQUE` | `true` par défaut : refuse un lien qui existe déjà. `false` : ne cherche pas, et crée le lien. |
| `AQL::FILTER` et `AQL::BINDS` | Précisent quel lien existant compte comme un doublon. |
| `Arango::OPTIONS` | Les options de l'`INSERT` : `overwriteMode`, `waitForSync`… Voir [`InsertOptions`](../options.md#options-par-opération). |
| `Arango::TOUCH` | `false` : n'écrit ni `created` ni `modified`, le lien garde [les dates que vous lui donnez](writing.md#les-dates--arangotouch). |

**La situation.** Alice peut recevoir plusieurs fois le rôle `admin`, mais pas deux fois à la même date.

```php
$userHasRoles->insertEdge( 'alice' , 'admin' , [ 'since' => '2026-09-01' ] ,
[
    AQL::FILTER => [ 'doc.since == @since' ] ,
    AQL::BINDS  => [ 'since' => '2026-09-01' ] ,
]) ;
// le lien de 2019 n'a pas cette date : il ne compte pas comme un doublon, le nouveau lien est créé
```

### Ce que reçoivent les écouteurs

| Signal | Ce que contient `data` |
|---|---|
| `beforeInsert` | `null` : rien n'est encore écrit. |
| `afterInsert` | Le lien créé. `null` si l'option `overwriteMode: "ignore"` a gardé un lien qui avait déjà cette clé. |

Quand le lien existe déjà, l'erreur `409` part avant les signaux : aucun écouteur n'est prévenu.

### Les pièges

- **La méthode ne vérifie pas que les deux documents existent.** `insertEdge( 'inconnu' , 'admin' )` crée un lien qui part de nulle part. [`countBrokenEdges()`](#countbrokenedges--compter-les-liens-cassés) compte ces liens.
- **Deux appels au même instant peuvent créer deux fois le même lien.** La recherche et l'écriture sont deux requêtes séparées. Seul un index unique sur `_from` et `_to` l'empêche : voir [Indexes](../indexes.md).

## `existEdge()` — savoir si un lien existe

`existEdge()` répond par oui ou par non : ce lien existe-t-il ?

**La situation.** Avant d'afficher un bouton, on veut savoir si Alice est `admin`.

```php
$userHasRoles->existEdge( 'alice' , 'admin' ) ; // true
```

La requête compte les liens trouvés, comme la première requête d'`insertEdge()`. La méthode rend `true` s'il y en a au moins un. Elle n'écrit rien, et ne prévient aucun écouteur.

| Ce que j'écris | La question posée | Ce que j'obtiens |
|---|---|---|
| `existEdge( 'alice' , 'admin' )` | Alice est-elle `admin` ? | `true` |
| `existEdge( 'zoe' )` ou `existEdgeFrom( 'zoe' )` | Zoé a-t-elle un rôle ? | `false` |
| `existEdge( null , 'admin' )` ou `existEdgeTo( 'admin' )` | Quelqu'un est-il `admin` ? | `true` |
| `existEdge()` | La collection contient-elle un lien ? | `true` |

Elle lit les mêmes [options](#les-options-dune-recherche-de-liens) que `countEdges()` et `deleteEdge()`.

**Le piège.** La méthode lit le lien, pas les documents. Si le rôle `editor` a été supprimé et que le lien est resté, `existEdge( 'alice' , 'editor' )` répond encore `true`. Pour vérifier que le document est là, utilisez [`hasOutboundVertex()`](#hasoutboundvertex--savoir-si-deux-documents-sont-reliés).

## `countEdges()` — compter des liens

`countEdges()` compte les liens entre deux documents, d'un seul document, ou de toute la collection.

```php
$userHasRoles->countEdges( 'alice' ) ; // 2
```

```aql
RETURN LENGTH(
  FOR doc IN @@collection
    FILTER doc._from == @from
    RETURN 1
)
```

| Ce que j'écris | Ce qui est compté | Ce que j'obtiens |
|---|---|---|
| `countEdges( 'alice' )` | les liens qui partent d'Alice | `2` |
| `countEdges( null , 'admin' )` | les liens qui arrivent à `admin` | `2` |
| `countEdges( 'zoe' )` | les liens qui partent de Zoé | `0` |
| `countEdges()` | tous les liens | `3` |

### Les options d'une recherche de liens

`existEdge()`, `countEdges()` et `deleteEdge()` lisent les mêmes options. Avec les mêmes options, ce que l'une trouve est ce que l'autre supprime.

| Option | Ce qu'elle fait |
|---|---|
| `AQL::FILTER` | Des conditions que le lien doit remplir en plus. |
| `AQL::BINDS` | Les valeurs de ces conditions. |
| `AQL::OPERATOR` | `Logic::AND` par défaut : le lien relie les deux documents. `Logic::OR` : il touche l'un ou l'autre. |
| `AQL::DOC_REF` | Le nom du lien dans la requête, `doc` par défaut. Vos conditions doivent employer le même nom. |

**La situation.** On veut savoir combien de rôles seraient retirés, avant de les retirer.

```php
$old =
[
    AQL::FILTER => [ 'doc.since < @date' ] ,
    AQL::BINDS  => [ 'date' => '2020-01-01' ] ,
] ;

$userHasRoles->countEdges( 'alice' , null , $old ) ; // 1
$userHasRoles->deleteEdge( 'alice' , null , $old ) ; // supprime ce lien-là
```

⚠ Une condition est écrite telle quelle dans la requête. N'y mettez jamais une valeur reçue d'un client : passez-la par `AQL::BINDS`.

## `deleteEdge()` — supprimer un lien

`deleteEdge()` supprime le lien entre deux documents, ou tous les liens qui partent d'un document, ou tous ceux qui y arrivent.

**La situation.** Alice change de poste : elle ne doit plus être `admin`, mais elle reste `editor`.

```php
$userHasRoles->deleteEdge( 'alice' , 'admin' ) ;
```

### Comment ça marche

1. Vous donnez la clé du document de départ, celle du document d'arrivée, ou une seule des deux.
2. Le modèle complète chaque clé avec le nom de sa collection : `alice` devient `users/alice`. Un identifiant déjà complet est gardé tel quel.
3. Il prévient les écouteurs de `beforeDelete`.
4. Une seule requête cherche les liens et les supprime.
5. Il prévient les écouteurs de `afterDelete`, avec la liste des liens supprimés.

### La requête produite

```aql
FOR doc IN @@collection
  FILTER doc._from == @from && doc._to == @to
  REMOVE { _key: doc._key } IN @@collection
  RETURN OLD
```

| Partie | Ce qu'elle fait |
|---|---|
| `FOR doc IN @@collection` | Parcourt les liens de `user_has_roles`. |
| `FILTER …` | Garde celui qui part de `users/alice` et arrive à `roles/admin`. |
| `REMOVE …` | Le supprime. |
| `RETURN OLD` | Rend le lien tel qu'il était avant d'être supprimé. |

Si vous ne donnez que le départ, le `FILTER` ne teste que `doc._from`. Si vous ne donnez que l'arrivée, il ne teste que `doc._to`.

### Ce que vous obtenez

Chaque ligne repart des trois liens du début.

| Ce que j'écris | Ce qui est supprimé | Ce que j'obtiens |
|---|---|---|
| `deleteEdge( 'alice' , 'admin' )` | Alice → `admin` | ce lien |
| `deleteEdge( 'alice' )` | les deux liens d'Alice | **un seul** des deux |
| `deleteEdge( 'alice' , null , [ AQL::FIRST => false ] )` | les deux liens d'Alice | la liste des deux |
| `deleteEdge( null , 'admin' )` | Alice → `admin` et Bob → `admin` | **un seul** des deux |
| `deleteEdge( 'zoe' )` | rien : Zoé n'a aucun lien | `null` |
| `deleteEdge( 'zoe' , null , [ AQL::FIRST => false ] )` | rien | `[]` |
| `deleteEdge()` | rien | une `InvalidArgumentException` |

`deleteEdgeFrom( 'alice' )` est une autre façon d'écrire `deleteEdge( 'alice' )`, et `deleteEdgeTo( 'admin' )` une autre façon d'écrire `deleteEdge( null , 'admin' )`.

### Les options

`AQL::FIRST` est propre à `deleteEdge()` : `true` par défaut, la méthode rend un seul lien ; `false`, elle les rend tous. La requête ne change pas.

Les autres sont les [options d'une recherche de liens](#les-options-dune-recherche-de-liens) : `AQL::FILTER`, `AQL::BINDS`, `AQL::OPERATOR` et `AQL::DOC_REF`.

**La situation.** On retire à Alice les rôles reçus avant 2020, et on veut savoir lesquels.

```php
$removed = $userHasRoles->deleteEdge( 'alice' , null ,
[
    AQL::FILTER => [ 'doc.since < @date' ] ,
    AQL::BINDS  => [ 'date' => '2020-01-01' ] ,
    AQL::FIRST  => false ,
]) ;
// FILTER doc.since < @date && doc._from == @from
// $removed : la liste, avec un seul lien, Alice → admin
```

### Ce que reçoivent les écouteurs

| Signal | Ce que contient `data` |
|---|---|
| `beforeDelete` | `null` : rien n'est encore supprimé. |
| `afterDelete` | La liste de **tous** les liens supprimés, même quand la méthode n'en rend qu'un. `[]` si aucun lien n'a été trouvé. |

Quand `deleteEdge()` est appelée sans document ni condition, l'exception part avant les signaux : aucun écouteur n'est prévenu.

### Les pièges

- **Avec un seul document, plusieurs liens peuvent disparaître.** La méthode n'en rend pourtant qu'un. Ajoutez `AQL::FIRST => false` pour les connaître tous.
- **Un attribut absent passe le test « plus petit que ».** Pour ArangoDB, un attribut absent vaut `null`, et `null` est plus petit que n'importe quel texte. Avec la condition `doc.since < @date`, `deleteEdge( null , 'admin' , … )` supprime donc aussi le lien de Bob, qui n'a pas de date. Ajoutez la condition `doc.since != null` pour le garder.
- **Seul le lien est supprimé.** Alice et le rôle `admin` restent en place. Pour supprimer aussi les documents reliés, voir [la purge dirigée](../lifecycle-signals-cascade.md#couche-2--purge-dirigée-des-documents-liés-purge) : elle part de la suppression d'un document, pas de celle d'un lien.
- **Pour vider toute la collection**, appelez `truncate()`. `deleteEdge()` refuse de le faire.

## `deleteEdges()` — supprimer tous les liens d'un document

`deleteEdges()` supprime les liens qui partent d'un document **et** ceux qui y arrivent. Elle accepte aussi plusieurs documents.

**La situation.** Le compte d'Alice est fermé. On retire tous ses liens, sans supprimer Alice.

```php
$userHasRoles->deleteEdges( 'alice' ) ; // rend la liste des deux liens supprimés
```

```aql
FOR doc IN @@collection
  FILTER ( doc._from IN [ @id ] || doc._to IN [ @id ] )
  REMOVE { _key: doc._key } IN @@collection
  RETURN OLD
```

C'est la méthode que la bibliothèque appelle elle-même quand un document relié est supprimé : voir [la purge automatique](../lifecycle-signals-cascade.md#couche-1--purge-automatique-des-arêtes).

| Ce que j'écris | Ce qui est supprimé | Ce que j'obtiens |
|---|---|---|
| `deleteEdges( 'alice' )` | les deux liens d'Alice | la liste des deux |
| `deleteEdges( [ 'alice' , 'bob' ] )` | les liens d'Alice et de Bob | la liste des trois |
| `deleteEdges( 'admin' , [ AQL::CONTEXT => AQL::TO ] )` | les liens qui touchent le rôle `admin` | la liste des deux |
| `deleteEdges( 'roles/admin' )` | les mêmes | la même liste |
| `deleteEdges( 'zoe' )` | rien | `[]` |
| `deleteEdges( [] )` | rien | une `InvalidArgumentException` |

Elle rend toujours une liste. Elle lit aussi `AQL::FILTER`, `AQL::BINDS` et `AQL::DOC_REF`, comme `deleteEdge()`.

**Ce que reçoivent les écouteurs.** `beforeDelete` porte `null`, et `afterDelete` la liste des liens supprimés, comme pour `deleteEdge()`. Avec une liste vide, l'exception part avant les signaux : aucun écouteur n'est prévenu.

**Le piège.** Une clé seule est complétée avec la collection de **départ**. `deleteEdges( 'admin' )` cherche donc `users/admin`, ne trouve rien, et rend `[]` sans erreur. Pour un document d'arrivée, donnez `AQL::CONTEXT => AQL::TO` ou l'identifiant complet.

## `getVertices()` — lire les documents reliés

`getVertices()` suit les liens d'un document, et rend les documents au bout.

**La situation.** On affiche les rôles d'Alice, puis la liste des administrateurs.

```php
$userHasRoles->getOutboundVertices( 'alice' ) ; // les rôles d'Alice : « Rédacteur » et « Administrateur »
$userHasRoles->getInboundVertices ( 'admin' ) ; // les utilisateurs qui ont le rôle admin : Bob et Alice
```

### Choisir le sens

Un lien a un sens : il part d'un utilisateur et arrive à un rôle. On peut le suivre dans ce sens, à rebours, ou dans les deux.

| Raccourci | Équivaut à | On part de | On obtient |
|---|---|---|---|
| `getOutboundVertices( 'alice' )` | `getVertices( Traversal::OUTBOUND , 'alice' )` | un utilisateur | ses rôles |
| `getInboundVertices( 'admin' )` | `getVertices( Traversal::INBOUND , 'admin' )` | un rôle | ses utilisateurs |
| `getAnyVertices( 'alice' )` | `getVertices( Traversal::ANY , 'alice' )` | l'un ou l'autre | les documents reliés, quel que soit le sens |

Le troisième sert surtout quand une collection relie des documents de même nature, comme des catégories entre elles.

`getFirstOutboundVertex()`, `getFirstInboundVertex()` et `getFirstAnyVertex()` rendent un seul document au lieu d'une liste.

### La requête produite

```aql
WITH roles
FOR vertex IN OUTBOUND @startVertex @@edgeCollection
  FILTER vertex != null
  RETURN { _key: vertex._key , name: vertex.name }
```

| Partie | Ce qu'elle fait |
|---|---|
| `WITH roles` | Annonce la collection où mènent les liens. ArangoDB en a besoin quand il tourne sur plusieurs serveurs. |
| `FOR vertex IN OUTBOUND …` | Part de `users/alice` et suit les liens de `user_has_roles`. `vertex` est le document au bout. |
| `FILTER vertex != null` | Écarte un lien dont le document a été supprimé. |
| `RETURN …` | Rend les champs que le modèle des rôles déclare dans `AQL::FIELDS`. |

Un document relié est lu **comme le lit son propre modèle** : ses champs, son tri par défaut, sa classe et ses transformations. Les clés `AQL::SCHEMA`, `AQL::HYDRATION` et `AQL::ALTERS` du modèle `Edges`, elles, décrivent le lien. Avec `getAnyVertices()`, les documents peuvent venir des deux collections : ils sont rendus tels qu'ils sont stockés.

### Ce que vous obtenez

| Ce que j'écris | Ce que j'obtiens |
|---|---|
| `getOutboundVertices( 'alice' )` | la liste des deux rôles |
| `getFirstOutboundVertex( 'alice' )` | un seul rôle |
| `getOutboundVertices( 'zoe' )` | `[]` |
| `getFirstOutboundVertex( 'zoe' )` | `null` |
| `getOutboundVertices()` | une `InvalidArgumentException` : il faut un document de départ |

### Les options

| Option | Ce qu'elle fait |
|---|---|
| `AQL::FILTER` et `AQL::BINDS` | Des conditions sur le document relié, nommé `vertex`, et leurs valeurs. |
| `AQL::EDGE_REF` | Donne un nom au lien, pour l'employer dans les conditions et dans `AQL::RETURN`. |
| `AQL::VERTEX_REF` ou `AQL::DOC_REF` | Change le nom du document relié : voir [ci-dessous](#nommer-le-document-relié--aqlvertex_ref). |
| `AQL::SORT` | L'ordre, par exemple `'vertex.name ASC'`. Remplace le tri par défaut du modèle relié. |
| `AQL::LIMIT` et `AQL::OFFSET` | Combien de documents rendre, et combien en passer avant. |
| `AQL::FIRST` | `true` : rend un seul document. C'est ce que font les raccourcis `getFirst…`. |
| `AQL::RETURN` | Ce que la requête rend, à la place des champs du modèle. |
| `AQL::RAW` | `true` : rend les documents tels qu'ils sont stockés. |
| `AQL::SCHEMA` | La classe des documents rendus, à la place de celle du modèle relié. |
| `AQL::MIN_DEPTH` et `AQL::MAX_DEPTH` | Suit les liens sur plusieurs niveaux. Par défaut, un seul. |
| `AQL::TARGET` | Le modèle qui lit les documents, utile avec `getAnyVertices()`. |
| `AQL::ANY_REF` | Avec `getAnyVertices()`, la collection qui complète une clé seule : `AQL::FROM` par défaut, ou `AQL::TO`. |

**La situation.** On veut les rôles d'Alice avec la date, qui est rangée sur le lien.

```php
$userHasRoles->getOutboundVertices( 'alice' ,
[
    AQL::EDGE_REF => 'edge' ,
    AQL::SORT     => 'edge.since' ,
    AQL::RETURN   => '{ role : vertex.name , since : edge.since }' ,
]) ;
// [ { role : "Administrateur" , since : "2019-03-01" } , { role : "Rédacteur" , since : "2024-06-01" } ]
```

### Nommer le document relié — `AQL::VERTEX_REF`

Dans la requête, le document relié s'appelle `vertex`. `AQL::VERTEX_REF` change ce nom.

**La situation.** Vos conditions sont partagées avec d'autres requêtes, et elles appellent le rôle `role`.

```php
$userHasRoles->getOutboundVertices( 'alice' ,
[
    AQL::VERTEX_REF => 'role' ,
    AQL::FILTER     => [ 'role.name != @name' ] ,
    AQL::BINDS      => [ 'name' => 'Administrateur' ] ,
    AQL::SORT       => 'role.name ASC' ,
]) ;
// FOR role IN OUTBOUND … FILTER role != null FILTER role.name != @name SORT role.name ASC RETURN …
```

- **Le nouveau nom remplace `vertex`.** Employez-le partout : dans `AQL::FILTER`, `AQL::SORT` et `AQL::RETURN`. Une condition restée sur `vertex` lève une erreur `404`.
- **`AQL::DOC_REF` fait la même chose.** Une seule des deux options suffit. Si vous donnez les deux, `AQL::VERTEX_REF` est lue.
- **`countVertices()`, `hasOutboundVertex()` et leurs voisines** lisent ces options de la même façon.
- **Pour le lien, c'est `AQL::EDGE_REF`.** Donnez-lui un autre nom que celui du document.

### Les pièges

- **Sans tri, l'ordre n'est pas garanti.** Le « premier » document de `getFirstOutboundVertex()` n'est donc pas choisi. Donnez un `AQL::SORT`.
- **Tous les champs déclarés sont rendus**, même ceux qu'un skin réserve à la fiche complète. Une transformation qui relit la base le fait aussi pour chaque document relié.
- **Les raccourcis `getFirst…` lisent tous les documents** avant d'en rendre un. Ajoutez `AQL::LIMIT => 1` si le document a beaucoup de liens.
- **`AQL::FILTER`, `AQL::SORT` et `AQL::RETURN` sont écrits tels quels dans la requête.** N'y mettez jamais un texte reçu d'un client.
- **Pour joindre les documents reliés à une réponse**, déclarez plutôt la relation dans le modèle : voir [Projection des edges et joins](../edges-joins-projection.md).

## `countVertices()` — compter les documents reliés

`countVertices()` suit les liens comme `getVertices()`, et rend le nombre de documents trouvés.

```php
$userHasRoles->countOutboundVertices( 'alice' ) ; // 2 : Alice a deux rôles
$userHasRoles->countInboundVertices ( 'admin' ) ; // 2 : deux utilisateurs sont admin
```

```aql
WITH roles
FOR vertex IN OUTBOUND @startVertex @@edgeCollection
  FILTER vertex != null
  COLLECT WITH COUNT INTO length
  RETURN length
```

Les raccourcis sont `countOutboundVertices()`, `countInboundVertices()` et `countAnyVertices()`. Ils lisent `AQL::FILTER`, `AQL::BINDS`, `AQL::EDGE_REF` et les deux options de profondeur. Sans document de départ, ils lèvent une `InvalidArgumentException`.

**`countEdges()` ou `countVertices()` ?** La première compte les liens, la seconde les documents qui existent encore.

| Les liens d'Alice | `countEdges( 'alice' )` | `countOutboundVertices( 'alice' )` |
|---|---|---|
| Alice → `admin`, Alice → `editor` | `2` | `2` |
| les mêmes, mais le rôle `editor` a été supprimé | `2` | `1` |
| les mêmes, avec un second lien Alice → `admin` | `3` | `3` |

**Le piège.** La dernière ligne le montre : un document relié deux fois est compté deux fois. Pour le compter une fois, ajoutez :

```php
Arango::OPTIONS => [ 'order' => 'bfs' , 'uniqueVertices' => 'global' ]
```

## `hasOutboundVertex()` — savoir si deux documents sont reliés

`hasOutboundVertex()` répond par oui ou par non : un lien mène-t-il de ce document à celui-là, **et le document au bout existe-t-il** ?

| Méthode | Ce qu'on donne | Exemple | Ce que j'obtiens |
|---|---|---|---|
| `hasOutboundVertex()` | le départ, puis l'arrivée | `hasOutboundVertex( 'alice' , 'admin' )` | `true` |
| `hasInboundVertex()` | l'arrivée, puis le départ | `hasInboundVertex( 'admin' , 'alice' )` | `true` |
| `hasAnyVertex()` | les deux documents, le lien dans un sens ou dans l'autre | `hasAnyVertex( 'alice' , 'admin' )` | `true` |

La requête est celle de `countVertices()`, avec une condition de plus sur l'identifiant du document cherché.

**`existEdge()` ou `hasOutboundVertex()` ?** Quand tout est en place, les deux répondent la même chose. Si le rôle `editor` a été supprimé et que le lien est resté, `existEdge( 'alice' , 'editor' )` répond `true`, et `hasOutboundVertex( 'alice' , 'editor' )` répond `false`.

**Le piège.** Avec `hasAnyVertex()`, la première clé est complétée avec la collection de départ. `hasAnyVertex( 'admin' , 'alice' )` cherche `users/admin` et répond `false`. Donnez l'identifiant complet, `roles/admin`.

## `countBrokenEdges()` — compter les liens cassés

Un lien est cassé quand l'un de ses deux documents n'existe plus. `countBrokenEdges()` les compte, sans rien supprimer.

**La situation.** Le rôle `editor` a été supprimé directement dans la base. Le lien Alice → `editor` est resté.

```php
$report = $userHasRoles->countBrokenEdges() ;

$report->broken ; // 1 : un lien est cassé
$report->from   ; // 0 : aucun n'a perdu son départ
$report->to     ; // 1 : un lien a perdu son arrivée
$report->total  ; // 3 : tous les liens de la collection
```

La requête lit chaque lien de la collection, et cherche ses deux documents :

```aql
FOR edge IN @@collection
  LET noFrom = DOCUMENT( edge._from ) == null
  LET noTo   = DOCUMENT( edge._to ) == null
  COLLECT AGGREGATE
    broken = SUM( noFrom || noTo ? 1 : 0 ) ,
    from   = SUM( noFrom ? 1 : 0 ) ,
    to     = SUM( noTo ? 1 : 0 ) ,
    total  = LENGTH( 1 )
  RETURN { broken , from , to , total }
```

**Le piège.** Sur une grande collection, c'est long : réservez cet appel à la maintenance. La commande [`doctor --edges`](../commands/arangodb.md#compter-les-arêtes-cassées----edges) fait ce compte pour tous vos modèles.

## Voir aussi

- [Déclarer un modèle](declaration.md) — un modèle pas à pas, toutes les clés, et ce qui se passe quand l'une d'elles manque.
- [Lire des documents](reading.md) — lire, compter et résumer des documents.
- [Écrire des documents](writing.md) — créer, modifier et supprimer les documents que les liens relient.
- [Signaux & cascade](../lifecycle-signals-cascade.md) — ce qui arrive aux liens quand un document est supprimé.
- [Projection des edges et joins](../edges-joins-projection.md) — montrer les documents reliés dans une réponse.
- [Collections et documents](../clients/documents.md) — écrire des liens avec le client HTTP, sans modèle.
