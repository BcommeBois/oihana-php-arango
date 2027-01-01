# Modèles `Documents` et `Edges`

Un modèle est l'objet PHP par lequel vous lisez et écrivez une collection d'ArangoDB. Vous lui dites une fois quels champs rendre, filtrer, trier ou chercher. Il écrit ensuite les requêtes à votre place.

Les contrôleurs et les commandes de la bibliothèque s'appuient sur lui : un même modèle sert votre code PHP, une route HTTP et le terminal.

## Un premier exemple

**La situation.** Une collection `users` contient trois utilisateurs, inventés : Alice et Bob habitent Lyon, Zoé habite Nantes. On veut ceux de Lyon, par ordre alphabétique.

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\Documents ;
use oihana\arango\models\enums\filters\FilterParam ;
use oihana\arango\models\enums\filters\FilterType ;

$users = new Documents( $container ,
[
    AQL::COLLECTION => 'users' ,
    AQL::DATABASE   => 'arango' , // l'identifiant de la base dans le conteneur
    AQL::FIELDS     => [ '_key' => Filter::DEFAULT , 'name' => Filter::DEFAULT , 'city' => Filter::DEFAULT ] ,
    AQL::FILTERS    => [ 'city' => FilterType::STRING ] ,
    AQL::SORTABLE   => [ 'name' ] ,
]) ;

$users->list
([
    Arango::FILTER => [ FilterParam::KEY => 'city' , FilterParam::VAL => 'Lyon' ] ,
    Arango::SORT   => 'name' ,
]) ; // Alice, puis Bob

$users->get( [ Arango::VALUE => 'zoe' ] ) ; // Zoé
```

Le premier tableau **déclare** le modèle : il vaut pour tous les appels. Celui que reçoit une méthode ne vaut que pour cet appel.

## Deux classes

| Classe | Ce qu'elle range | Exemple |
|---|---|---|
| `Documents` | Des documents. | des utilisateurs, des rôles, des livres |
| `Edges` | Des liens entre les documents de deux collections. ArangoDB les appelle des *arêtes*. | quel utilisateur a quel rôle |

`Edges` étend `Documents` : elle a toutes ses méthodes, et celles des liens en plus.

## Ce que vous voulez faire

| Je veux… | La page |
|---|---|
| écrire mon premier modèle, ou retrouver une clé | [Déclarer un modèle](models/declaration.md) |
| lire, compter ou résumer des documents | [Lire des documents](models/reading.md) |
| créer, modifier ou supprimer des documents | [Écrire des documents](models/writing.md) |
| relier des documents entre eux, et lire ces liens | [Les liens entre documents](models/edges.md) |
| choisir les champs rendus, selon le skin ou les permissions | [La projection des champs](projection.md) |
| montrer les documents reliés dans une réponse | [Projection des edges et joins](edges-joins-projection.md) |
| laisser un client filtrer et chercher | [Recherche & filtrage](db/search-and-filtering.md) |
| laisser un client trier | [Tri](db/sort.md) |
| imposer une condition que le client ne peut pas retirer | [Filtrage interne](db/filter-internal.md) |
| modifier un tableau rangé dans un document | [Champs-tableaux embarqués](db/arrays.md) |
| agir avant ou après une écriture, supprimer en cascade | [Signaux & cascade](lifecycle-signals-cascade.md) |
| servir un modèle par HTTP | [Contrôleurs Slim](controllers/README.md) |
| employer un modèle depuis le terminal | [Commandes](commands.md) |
| ajouter une méthode à un modèle, ou en réutiliser un morceau | [Comment un modèle est construit](models/traits.md) |

## Les méthodes de `Documents`

### Lire

| Méthode | Ce qu'elle rend |
|---|---|
| [`list()`](models/reading.md#list--lire-plusieurs-documents) | La liste des documents. |
| [`foundRows()`](models/reading.md#foundrows--le-total-dune-liste-en-pages) | Le total de la dernière liste, sans sa limite. |
| [`stream()`](models/reading.md#stream--lire-les-documents-un-par-un) | Les mêmes documents, un par un, sans les garder tous en mémoire. |
| [`get()`](models/reading.md#get--lire-un-document) | Un document, ou `null`. |
| [`last()`](models/reading.md#last--lire-le-dernier-document) | Le dernier document modifié, ou `null`. |
| [`count()`](models/reading.md#count--compter-des-documents) | Le nombre de documents. |
| [`exist()`, `existIn()`, `existByKey()`](models/reading.md#exist--savoir-si-un-document-existe) | `true` si les documents existent. |
| [`bounds()`](models/reading.md#bounds--la-plus-petite-et-la-plus-grande-valeur) | La plus petite et la plus grande valeur d'un attribut. |
| [`facetCounts()`, `facetCount()`](models/reading.md#facetcounts--compter-par-valeur) | Le nombre de documents par valeur. |
| [`getDocuments()`, `getFirstResult()`…](models/reading.md#lancer-votre-propre-requête) | Le résultat d'une requête que vous écrivez. |

### Écrire

| Méthode | Ce qu'elle fait |
|---|---|
| [`insert()`](models/writing.md#insert--créer-un-document) | Crée un document. |
| [`update()`](models/writing.md#update--modifier-un-document) | Change quelques attributs d'un document. |
| [`updateDate()`](models/writing.md#updatedate--noter-une-date) | Note une date dans un document. |
| [`updateMany()`](models/writing.md#updatemany--modifier-plusieurs-documents-tous-ou-aucun) | Modifie plusieurs documents, tous ou aucun. |
| [`replace()`](models/writing.md#replace--remplacer-un-document) | Remplace un document en entier. |
| [`upsert()`](models/writing.md#upsert--créer-ou-modifier) | Modifie le document s'il existe, le crée sinon. |
| [`repsert()`](models/writing.md#repsert--créer-ou-remplacer) | Remplace le document s'il existe, le crée sinon. |
| [`delete()`](models/writing.md#delete--supprimer-des-documents) | Supprime un ou plusieurs documents. |
| [`truncate()`](models/writing.md#truncate--vider-la-collection) | Vide la collection. |
| [`arrayInsert()`, `arrayRemove()`…](db/arrays.md) | Modifie un tableau rangé dans un document. |

## Les méthodes de `Edges`

| Méthode | Ce qu'elle fait |
|---|---|
| [`insertEdge()`](models/edges.md#insertedge--créer-un-lien) | Crée un lien. |
| [`existEdge()`](models/edges.md#existedge--savoir-si-un-lien-existe) | Dit si un lien existe. |
| [`countEdges()`](models/edges.md#countedges--compter-des-liens) | Compte des liens. |
| [`deleteEdge()`](models/edges.md#deleteedge--supprimer-un-lien) | Supprime un lien. |
| [`deleteEdges()`](models/edges.md#deleteedges--supprimer-tous-les-liens-dun-document) | Supprime tous les liens d'un document. |
| [`getVertices()`](models/edges.md#getvertices--lire-les-documents-reliés) | Lit les documents reliés à un autre. |
| [`countVertices()`](models/edges.md#countvertices--compter-les-documents-reliés) | Compte ces documents. |
| [`hasOutboundVertex()`](models/edges.md#hasoutboundvertex--savoir-si-deux-documents-sont-reliés) | Dit si deux documents sont reliés. |
| [`countBrokenEdges()`](models/edges.md#countbrokenedges--compter-les-liens-cassés) | Compte les liens qui mènent à un document supprimé. |

## Voir aussi

- [Référence des enums](enums.md) — les listes de constantes : `AQL`, `Arango`, `Filter`…
- [Indexes](indexes.md) — rendre une lecture rapide.
- [Quickstart `ArangoDB`](db/quickstart.md) — la connexion à la base, sur laquelle les modèles reposent.
- [CRUD côté client](clients/documents.md) — lire et écrire sans modèle.
