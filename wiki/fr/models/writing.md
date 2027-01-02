# Écrire des documents — `insert()`, `update()`, `delete()`…

Cette page explique les méthodes d'un modèle `Documents` qui créent, modifient et suppriment des documents. Pour les liens entre documents, voir [Les liens entre documents](edges.md).

Tous les exemples partent des mêmes données, inventées. La collection `users` contient trois utilisateurs, Alice, Bob et Zoé :

| Clé (`_key`) | `name` | `city` | `visits` | `settings` |
|---|---|---|---|---|
| `alice` | Alice | Lyon | `12` | `{ language : "fr" , theme : "dark" }` |
| `bob` | Bob | Lyon | `3` | *(absent)* |
| `zoe` | Zoé | Nantes | `0` | *(absent)* |

Chaque document porte aussi deux dates : `created`, le jour de sa création, et `modified`, celui de sa dernière modification.

Le modèle `$users` lit et écrit ces documents :

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Arango ;
use oihana\arango\models\Documents ;

$users = new Documents( $container , [ AQL::COLLECTION => 'users' ] ) ;
```

Dans chaque tableau de résultats, chaque ligne repart de ces trois documents.

## Les méthodes en un coup d'œil

| Je veux… | Méthode |
|---|---|
| créer un document | [`insert()`](#insert--créer-un-document) |
| changer quelques attributs d'un document | [`update()`](#update--modifier-un-document) |
| noter seulement une date | [`updateDate()`](#updatedate--noter-une-date) |
| changer plusieurs documents, tous ou aucun | [`updateMany()`](#updatemany--modifier-plusieurs-documents-tous-ou-aucun) |
| remplacer tout le contenu d'un document | [`replace()`](#replace--remplacer-un-document) |
| créer un document, ou le modifier s'il existe | [`upsert()`](#upsert--créer-ou-modifier) |
| créer un document, ou le remplacer s'il existe | [`repsert()`](#repsert--créer-ou-remplacer) |
| supprimer un ou plusieurs documents | [`delete()`](#delete--supprimer-des-documents) |
| vider la collection | [`truncate()`](#truncate--vider-la-collection) |

Pour ajouter, déplacer ou retirer un élément dans une liste rangée à l'intérieur d'un document, voir [Champs-tableaux](../db/arrays.md).

**Modifier ou remplacer ?** C'est la différence la plus importante de cette page. On donne la même chose, `[ 'city' => 'Nantes' ]`, pour Alice :

| Méthode | Ce qui reste d'Alice |
|---|---|
| `update()` | son nom, ses visites et ses réglages sont gardés ; seule la ville change |
| `replace()` | la ville, et rien d'autre : le nom, les visites et les réglages sont perdus |

## `insert()` — créer un document

`insert()` ajoute un document à la collection, et le rend tel qu'il est rangé.

**La situation.** Paul s'inscrit. On ne connaît pas encore sa ville.

```php
$paul = $users->insert
([
    Arango::DOC => [ 'name' => 'Paul' , 'city' => null , 'visits' => 1 ] ,
]) ;
```

### Comment ça marche

1. Le modèle prévient les écouteurs de `beforeInsert`.
2. Il retire du document les attributs qui valent `null` : ici, `city`.
3. Il ajoute les dates `created` et `modified`, qui valent le moment présent. Si le document donne déjà `created`, cette date est gardée.
4. Une requête écrit le document. Si vous ne donnez pas de `_key`, la base en choisit une.
5. Il prévient les écouteurs de `afterInsert`, avec le document créé.

### La requête produite

```aql
INSERT @insert INTO @@collection
RETURN NEW
```

| Partie | Ce qu'elle fait |
|---|---|
| `INSERT @insert` | Écrit le document. Vos valeurs voyagent à part, dans `@insert` : elles ne peuvent pas changer la requête. |
| `INTO @@collection` | Dans la collection `users`. |
| `RETURN NEW` | Rend le document créé, avec sa clé et ses dates. |

### Ce que vous obtenez

| Ce que j'écris dans `Arango::DOC` | Ce qui se passe | Ce que j'obtiens |
|---|---|---|
| `[ 'name' => 'Paul' , 'city' => null ]` | le document est créé, sans `city` | ce document, avec sa clé et ses dates |
| `[ '_key' => 'paul' , 'name' => 'Paul' ]` | le document est créé, avec cette clé | ce document |
| `[ '_key' => 'alice' , 'name' => 'Paul' ]` | rien : la clé est déjà prise | une `ArangoException`, de code `409` |
| `[]` | un document vide est créé, avec ses seules dates | ce document |
| *(rien : `Arango::DOC` est absent)* | rien | une `InvalidArgumentException` |

Une valeur déjà prise dans un [index unique](../indexes.md#lookup-unique--persistent--unique) donne la même erreur `409`.

### Les options

| Option | Ce qu'elle fait |
|---|---|
| `Arango::DOC` | Le document : un tableau, un objet, ou une [expression AQL](#écrire-une-expression-aql). |
| `Arango::OMIT_WHEN` | Choisit les attributs à retirer avant l'écriture : voir [Les valeurs vides](#les-valeurs-vides--arangoomit_when). |
| `Arango::REMOVE_KEYS` | Les clés à [ne jamais écrire](#ne-pas-écrire-certaines-clés--arangoremove_keys). |
| `Arango::ENSURE` | Une fonction qui [complète le document](#compléter-le-document--arangoensure) juste avant l'écriture. |
| `Arango::TOUCH` | `false` : n'écrit [aucune date](#les-dates--arangotouch), le document garde les siennes. |
| `Arango::OPTIONS` | Les options de l'`INSERT` : `overwriteMode`, `waitForSync`… Voir [`InsertOptions`](../options.md#options-par-opération). |

**Quand la clé existe déjà.** `overwriteMode` dit quoi faire, au lieu de l'erreur `409` :

| `Arango::OPTIONS` | Ce qui arrive à Alice | Ce que j'obtiens |
|---|---|---|
| `[ 'overwriteMode' => 'ignore' ]` | rien, elle est gardée telle quelle | `null` |
| `[ 'overwriteMode' => 'update' ]` | ses attributs sont modifiés, les autres gardés | Alice, modifiée |
| `[ 'overwriteMode' => 'replace' ]` | tout son contenu est remplacé | Alice, remplacée |

**La situation.** On reçoit la nouvelle ville d'Alice, sans savoir si elle est déjà inscrite.

```php
$alice = $users->insert
([
    Arango::DOC     => [ '_key' => 'alice' , 'city' => 'Nantes' ] ,
    Arango::OPTIONS => [ 'overwriteMode' => 'update' ] ,
]) ;
// name : "Alice" , city : "Nantes" , visits : 12 , …
```

Alice garde sa date de création, avec `update` comme avec `replace`. Seul un `created` donné dans le document la change. `update` garde aussi les listes déclarées dans [`AQL::ARRAYS`](../db/arrays.md) que vous ne donnez pas. Si Alice n'existait pas, elle serait créée avec la date du moment et des listes vides.

### Ce que reçoivent les écouteurs

| Signal | Ce que contient `data` |
|---|---|
| `beforeInsert` | `null` : rien n'est encore écrit. |
| `afterInsert` | Le document créé. `null` si `overwriteMode: "ignore"` a gardé celui qui existait. |

Quand la base refuse l'écriture, seuls les écouteurs de `beforeInsert` ont été prévenus. Quand `Arango::DOC` est absent, l'exception part avant les signaux : aucun écouteur n'est prévenu.

### Les pièges

- **Un `modified` donné dans le document est remplacé par le moment présent.** Un `created` donné est gardé. Pour garder les deux, ajoutez [`Arango::TOUCH => false`](#les-dates--arangotouch).
- **Avec `Arango::TOUCH => false`, aucune date n'est ajoutée.** Un document donné sans `created` est rangé sans date de création. Avec `overwriteMode: "replace"`, le document déjà rangé perd aussi la sienne.
- **Avec `overwriteMode: "update"`, `Arango::ENSURE` reçoit ce que vous donnez, pas le document rangé.** Une fonction qui met `visits` à `0` quand il manque remettrait donc à `0` le compteur d'Alice. Pour ne compléter que les nouveaux documents, utilisez [`upsert()`](#upsert--créer-ou-modifier).
- **Un `null` est aussi retiré à l'intérieur d'un objet ou d'une liste.** La liste `[ 'a' , null , 'b' ]` est rangée `[ 'a' , 'b' ]`.

## `update()` — modifier un document

`update()` change les attributs que vous donnez, et garde tous les autres.

**La situation.** Alice déménage à Nantes.

```php
$alice = $users->update
([
    Arango::VALUE => 'alice' ,
    Arango::DOC   => [ 'city' => 'Nantes' ] ,
]) ;
```

### Comment ça marche

1. Le modèle prévient les écouteurs de `beforeUpdate`.
2. Il ajoute la date `modified` à vos changements.
3. Une seule requête cherche le document et écrit les changements.
4. Il prévient les écouteurs de `afterUpdate`, avec le document modifié.

### La requête produite

```aql
FOR doc IN @@collection
  FILTER doc._key == @key
  UPDATE doc WITH @update IN @@collection
  RETURN NEW
```

| Partie | Ce qu'elle fait |
|---|---|
| `FOR doc IN @@collection` | Parcourt la collection `users`. |
| `FILTER doc._key == @key` | Garde le document dont la clé est `alice`. |
| `UPDATE doc WITH @update` | Écrit vos changements dans ce document. |
| `RETURN NEW` | Rend le document tel qu'il est après l'écriture. |

### Ce que vous obtenez

| Ce que j'écris | Ce qui se passe | Ce que j'obtiens |
|---|---|---|
| `VALUE => 'alice'` , `DOC => [ 'city' => 'Nantes' ]` | la ville change | Alice, entière et à jour |
| `VALUE => 'alice'` , `DOC => [ 'city' => null ]` | la ville vaut maintenant `null` | Alice, avec `city: null` |
| `VALUE => 'alice'` , `DOC => [ 'settings' => [ 'theme' => 'light' ] ]` | le thème change, la langue est gardée | Alice, à jour |
| `VALUE => 'inconnu'` , `DOC => [ 'city' => 'Nantes' ]` | rien | `null` |
| `KEY => 'city'` , `VALUE => 'Lyon'` , `DOC => [ 'zone' => 'B' ]` | Alice et Bob sont modifiés | la liste des deux |
| `VALUE => 'alice'`, sans `DOC` | rien | une `InvalidArgumentException` |

Un objet est donc complété, mais une liste est remplacée en entier. Pour ajouter un seul élément à une liste, voir [Champs-tableaux](../db/arrays.md).

### Les options

| Option | Ce qu'elle fait |
|---|---|
| `Arango::VALUE` | La clé du document à modifier. |
| `Arango::KEY` | L'attribut à comparer, `_key` par défaut. Choisissez un attribut **unique** : voir [les pièges](#les-pièges-de-update-et-de-replace). |
| `Arango::DOC` | Les changements : un tableau, un objet, ou une [expression AQL](#écrire-une-expression-aql). |
| `Arango::CONDITIONS` et `Arango::BINDS` | Des conditions que le document doit remplir en plus, et leurs valeurs. |
| `Arango::PREFIX` | Un [deuxième nom pour le document](reading.md#nommer-le-document--arangoprefix) dans vos conditions, qui s'ajoute à `doc`. |
| `Arango::RETURN` | `Clause::NEW` par défaut : le document après l'écriture. `Clause::OLD` : le document d'avant. |
| `Arango::TOUCH` | `false` : ne change pas [la date `modified`](#les-dates--arangotouch). |
| `Arango::OPTIONS` | Les options de l'`UPDATE` : `keepNull`, `mergeObjects`, `waitForSync`… Voir [`UpdateOptions`](../options.md#options-par-opération). |

`update()` lit aussi `Arango::OMIT_WHEN`, `Arango::REMOVE_KEYS` et `Arango::ENSURE`, expliquées dans [Les réglages communs](#les-réglages-communs).

Pour écrire un lien en même temps que le document, `insert()`, `update()`, `replace()`, `upsert()` et `repsert()` lisent `Arango::RELATIONS` : voir [Écrire les liens d'un document en même temps que lui](declaration.md#écrire-les-liens-dun-document-en-même-temps-que-lui--arangorelations).

**La situation.** Deux personnes modifient la même fiche. On ne veut changer la ville d'Alice que si elle est encore à Lyon.

```php
$alice = $users->update
([
    Arango::VALUE      => 'alice' ,
    Arango::DOC        => [ 'city' => 'Nantes' ] ,
    Arango::CONDITIONS => [ 'doc.city == @from' ] ,
    Arango::BINDS      => [ 'from' => 'Lyon' ] ,
]) ;
// FILTER doc._key == @key && doc.city == @from
// null si Alice n'est plus à Lyon : rien n'est écrit
```

Le document est vérifié et écrit par la même requête. Dans une condition, il s'appelle `doc`.

**La situation.** On veut effacer la ville d'Alice, pas la ranger à `null`.

```php
$users->update
([
    Arango::VALUE   => 'alice' ,
    Arango::DOC     => [ 'city' => null ] ,
    Arango::OPTIONS => [ 'keepNull' => false ] ,
]) ;
// l'attribut city n'existe plus dans le document
```

### Ce que reçoivent les écouteurs

| Signal | Ce que contient `data` |
|---|---|
| `beforeUpdate` | `null` : rien n'est encore écrit. |
| `afterUpdate` | Ce que la méthode rend : le document modifié, la liste des documents si la valeur est partagée, ou `null` si aucun n'a été trouvé. |

Un écouteur de `afterUpdate` doit donc vérifier `data` avant de s'en servir : voir [Ce que reçoit un écouteur](../lifecycle-signals-cascade.md#ce-que-reçoit-un-écouteur).

Quand `Arango::DOC` est absent, aucun écouteur n'est prévenu, comme pour `insert()`.

### Les pièges de `update()` et de `replace()`

- **Une valeur partagée modifie tous les documents qui la portent.** Avec `Arango::KEY => 'city'` et `Arango::VALUE => 'Lyon'`, Alice et Bob sont modifiés tous les deux. La méthode rend alors leur liste, et non un objet : prévoyez les deux, ou choisissez un attribut unique. Pour donner à chaque document ses propres changements, utilisez [`updateMany()`](#updatemany--modifier-plusieurs-documents-tous-ou-aucun).
- **N'oubliez pas `Arango::VALUE` quand vous donnez `Arango::KEY`.** `Arango::KEY => 'nickname'` sans valeur, ou avec `null`, lève une `InvalidArgumentException`, avant toute écriture et avant tout signal : l'appel viserait tous les documents qui n'ont pas de `nickname`. Pour les modifier, cherchez-les avec `list()`, puis utilisez [`updateMany()`](#updatemany--modifier-plusieurs-documents-tous-ou-aucun). Avec `_key`, `_id` ou `_rev`, que tous les documents possèdent, une valeur absente ne modifie rien et rend `null`.
- **Une clé est un texte.** `Arango::VALUE => 12` ne trouve pas le document de clé `'12'`, et rend `null`.
- **`null` veut dire « introuvable ou refusé ».** La méthode ne lève pas d'erreur quand le document n'existe pas ou ne remplit pas les conditions.

### `updateDate()` — noter une date

`updateDate()` écrit le moment présent dans un attribut, `modified` par défaut.

**La situation.** On note la dernière visite d'Alice. Ce n'est pas une modification de sa fiche.

```php
$users->updateDate( [ Arango::VALUE => 'alice' , Arango::TOUCH => false ] , 'lastVisit' ) ;
```

| Ce que j'écris | Ce qui change |
|---|---|
| `updateDate( [ Arango::VALUE => 'alice' ] )` | `modified` |
| `updateDate( [ Arango::VALUE => 'alice' ] , 'lastVisit' )` | `lastVisit` **et** `modified` |
| `updateDate( [ Arango::VALUE => 'alice' , Arango::TOUCH => false ] , 'lastVisit' )` | `lastVisit` seulement |

La requête est celle d'`update()`, avec les mêmes refus, et la méthode rend la même chose. **Elle ne prévient aucun écouteur.**

## `updateMany()` — modifier plusieurs documents, tous ou aucun

`updateMany()` change plusieurs documents en une seule requête. Si l'un d'eux n'existe pas, aucun n'est modifié.

**La situation.** On remet à zéro le compteur d'Alice, et on fait déménager Bob.

```php
$changed = $users->updateMany
([
    Arango::DOCUMENTS =>
    [
        'alice' => [ 'visits' => 0 ] ,
        'bob'   => [ 'city' => 'Nantes' ] ,
    ] ,
]) ;
```

`Arango::DOCUMENTS` donne les changements de chaque document, rangés par clé. Ils s'écrivent comme avec `update()` : les autres attributs sont gardés. Tous les documents reçoivent la même date `modified`.

```aql
FOR item IN @items
  UPDATE item IN @@collection
  RETURN NEW
```

| Ce que contient `Arango::DOCUMENTS` | Ce qui se passe | Ce que j'obtiens |
|---|---|---|
| `alice` et `bob` | les deux sont modifiés | la liste des deux, à jour |
| `alice` et `inconnu` | **rien** : Alice n'est pas modifiée non plus | une `ArangoException`, de code `404` |
| `[]` | aucune requête ne part | `[]` |

**Les options.** `Arango::TOUCH => false` ne change pas `modified`. `Arango::OPTIONS` porte les options de l'`UPDATE`. Si un changement contient un `_key`, c'est la clé du tableau qui compte. La méthode ne lit ni `Arango::CONDITIONS`, ni `Arango::REMOVE_KEYS`, ni `Arango::OMIT_WHEN`.

**La situation.** Tous les utilisateurs de Lyon déménagent à Nantes. On lit leurs clés, puis on les modifie ensemble.

```php
$lyon = $users->list( [ Arango::CONDITIONS => [ 'doc.city == @city' ] , Arango::BINDS => [ 'city' => 'Lyon' ] ] ) ;

$users->updateMany
([
    Arango::DOCUMENTS => array_fill_keys( array_column( $lyon , '_key' ) , [ 'city' => 'Nantes' ] ) ,
]) ;
```

### Les pièges

- **Aucun écouteur n'est prévenu**, comme pour [d'autres écritures](../lifecycle-signals-cascade.md#les-écritures-qui-ne-préviennent-personne). Les services déclarés dans [`Arango::INVALIDATES`](../lifecycle-signals-cascade.md) ne le sont pas non plus : appelez leur `invalidate()` après l'écriture.
- **Les liens sont refusés.** La méthode change les attributs des documents, rien d'autre. Avec un lien dans `Arango::RELATIONS`, elle lève une `InvalidArgumentException` avant toute écriture.
- **`ignoreErrors: true` annule la promesse.** Avec cette option, un document introuvable est passé, et les autres sont modifiés.
- **Sur plusieurs serveurs, la promesse a une limite.** Quand une collection est répartie en plusieurs morceaux (*shards*), une partie des documents peut être écrite et pas l'autre.

## `replace()` — remplacer un document

`replace()` remplace tout le contenu d'un document par celui que vous donnez. Ce que vous ne donnez pas est perdu.

**La situation.** La fiche d'Alice est saisie à nouveau, en entier.

```php
$alice = $users->replace
([
    Arango::VALUE => 'alice' ,
    Arango::DOC   => [ 'name' => 'Alice' , 'city' => 'Nantes' ] ,
]) ;
// visits et settings n'existent plus
```

Le document garde sa clé et sa date de création : c'est toujours le même document.

```aql
FOR doc IN @@collection
  FILTER doc._key == @key
  REPLACE doc WITH MERGE( KEEP( doc , "created" ) , @replace ) IN @@collection
  RETURN NEW
```

| Partie | Ce qu'elle fait |
|---|---|
| `FILTER …` | Garde le document dont la clé est `alice`. |
| `KEEP( doc , "created" )` | Reprend sa date de création. |
| `REPLACE doc WITH …` | Remplace tout le reste par vos attributs et la nouvelle date `modified`. |

| Ce que j'écris | Ce qui se passe | Ce que j'obtiens |
|---|---|---|
| `VALUE => 'alice'` , `DOC => [ 'name' => 'Alice' ]` | il ne reste que le nom et les dates | Alice, remplacée |
| `VALUE => 'alice'` , `DOC => [ 'name' => 'Alice' , 'city' => null ]` | la ville est rangée à `null` | Alice, avec `city: null` |
| `VALUE => 'inconnu'` , `DOC => [ 'name' => 'Alice' ]` | rien : aucun document n'est créé | `null` |
| `VALUE => 'alice'` , `DOC => []` | tout est effacé, sauf la clé et les dates | Alice, vide |
| `VALUE => 'alice'`, sans `DOC` | rien | une `InvalidArgumentException` |

`replace()` lit les mêmes options qu'[`update()`](#les-options-1), sauf `keepNull` et `mergeObjects`, qui n'ont pas de sens ici.

**Ce que reçoivent les écouteurs.** `beforeReplace` porte `null`. `afterReplace` porte ce que la méthode rend : le document remplacé, la liste des documents si la valeur est partagée, ou `null`. Sans `Arango::DOC`, aucun écouteur n'est prévenu.

**Les pièges.** Ce sont [ceux d'`update()`](#les-pièges-de-update-et-de-replace), et ils coûtent plus cher : avec une valeur partagée, tous les documents qui la portent reçoivent le même contenu. Il y en a un de plus : avec `Arango::TOUCH => false`, la date de création n'est plus reprise. Donnez-la dans le document.

## `upsert()` — créer ou modifier

`upsert()` cherche un document. S'il existe, elle le modifie ; sinon, elle le crée.

**La situation.** À chaque connexion, on compte une visite. À la première, l'utilisateur n'existe pas encore.

```php
$user = $users->upsert
([
    Arango::SEARCH => [ 'name' => 'Alice' ] ,
    Arango::INSERT => [ 'name' => 'Alice' , 'visits' => 1 ] ,
    Arango::UPDATE => '{ visits : OLD.visits + 1 }' ,
]) ;
```

### Comment ça marche

1. Vous donnez trois choses : ce qu'on cherche, le document à créer, et les changements à écrire s'il existe déjà.
2. Le modèle prévient les écouteurs de `beforeUpsert`.
3. Une seule requête cherche le document, puis le crée ou le modifie.
4. Il prévient les écouteurs de `afterUpsert`, avec le document écrit.

### La requête produite

```aql
UPSERT @search
INSERT @insert
UPDATE MERGE( { visits : OLD.visits + 1 } , { modified : DATE_ISO8601( DATE_NOW() ) } )
IN users
RETURN NEW
```

| Partie | Ce qu'elle fait |
|---|---|
| `UPSERT @search` | Cherche un document dont le nom est « Alice ». |
| `INSERT @insert` | S'il n'y en a pas, crée celui-ci. |
| `UPDATE …` | S'il y en a un, écrit ces changements. `OLD` est le document trouvé. |
| `RETURN NEW` | Rend le document après l'écriture. |

Quand `Arango::UPDATE` est un tableau, la requête devient `UPDATE @update`.

### Ce que vous obtenez

| Le nom cherché | Ce qui se passe | Ce que j'obtiens |
|---|---|---|
| `Alice` | le compteur passe de `12` à `13`, le reste est gardé | Alice, à jour |
| `Paul` | un document est créé, avec `visits: 1` | ce nouveau document |

S'il manque `Arango::INSERT`, `Arango::UPDATE`, ou de quoi chercher, la méthode lève une `InvalidArgumentException`.

### Les options

| Option | Ce qu'elle fait |
|---|---|
| `Arango::SEARCH` | Les valeurs que le document doit avoir. |
| `Arango::FILTER` et `Arango::BINDS` | L'autre façon de chercher : des conditions, et leurs valeurs. Le document cherché s'y appelle `$CURRENT`. |
| `Arango::INSERT` | Le document à créer. |
| `Arango::UPDATE` | Les changements à écrire : un tableau, un objet, ou une [expression AQL](#écrire-une-expression-aql). |
| `Arango::RETURN` | `Clause::NEW` par défaut. `Clause::WITH_STATUS` dit aussi ce qui s'est passé. |
| `Arango::RAW` | `true` : rend le résultat sans le passer par la classe ni les transformations du modèle. |
| `Arango::TOUCH` | `false` : n'écrit [aucune date](#les-dates--arangotouch). |
| `Arango::RELATIONS` | Les liens à écrire avec le document, qu'il soit créé ou modifié : voir [Écrire les liens d'un document en même temps que lui](declaration.md#écrire-les-liens-dun-document-en-même-temps-que-lui--arangorelations). |
| `Arango::OPTIONS` | Voir [`UpsertOptions`](../options.md#options-par-opération). |

`Arango::REMOVE_KEYS` vaut pour la création et la modification. `Arango::ENSURE` ne vaut que pour la création.

**La situation.** On veut savoir si l'utilisateur vient d'être créé, pour lui souhaiter la bienvenue.

```php
use oihana\arango\db\enums\Clause ;

$result = $users->upsert
([
    Arango::SEARCH => [ 'name' => 'Paul' ] ,
    Arango::INSERT => [ 'name' => 'Paul' , 'visits' => 1 ] ,
    Arango::UPDATE => '{ visits : OLD.visits + 1 }' ,
    Arango::RETURN => Clause::WITH_STATUS ,
    Arango::RAW    => true ,
]) ;

$result->type ; // 'insert' : Paul vient d'être créé ( 'update' s'il existait )
$result->doc  ; // le document
```

**La situation.** On cherche sans tenir compte des majuscules.

```php
$users->upsert
([
    Arango::FILTER => [ 'LOWER( $CURRENT.name ) == @name' ] ,
    Arango::BINDS  => [ 'name' => 'alice' ] ,
    Arango::INSERT => [ 'name' => 'Alice' , 'visits' => 1 ] ,
    Arango::UPDATE => '{ visits : OLD.visits + 1 }' ,
]) ;
```

Écrivez la condition entre apostrophes : entre guillemets, PHP prendrait `$CURRENT` pour une de ses variables.

### Ce que reçoivent les écouteurs

| Signal | Ce que contient `data` |
|---|---|
| `beforeUpsert` | `null` : rien n'est encore écrit. |
| `afterUpsert` | Ce que la méthode rend : le document, ou l'objet `{ doc , type }` avec `Clause::WITH_STATUS`. |

Les écouteurs d'`insert()` et d'`update()` ne sont pas prévenus. Un service qui suit toutes les écritures doit donc écouter aussi `afterUpsert`.

Quand il manque ce qu'on cherche, le document à créer ou le changement à écrire, l'exception part avant les signaux : aucun écouteur n'est prévenu.

### Les pièges

- **Mettez dans `Arango::INSERT` ce que vous cherchez.** Sinon, le document créé n'est pas retrouvé au passage suivant, et chaque appel en crée un nouveau.
- **Un seul document est modifié.** Si plusieurs correspondent, comme avec `[ 'city' => 'Lyon' ]`, la base en prend un, sans dire lequel.
- **Deux appels au même instant peuvent créer deux documents.** Seul un index unique sur l'attribut cherché l'empêche : voir [Index](../indexes.md#lookup-unique--persistent--unique).
- **Avec `Clause::WITH_STATUS`, ajoutez `Arango::RAW => true`** si le modèle déclare une classe (`AQL::SCHEMA`). Sans cela, l'objet `{ doc , type }` est lu comme s'il était un document, et son contenu est perdu.
- **`Arango::CONDITIONS` n'est pas lue.** Mettez vos conditions dans `Arango::FILTER`.
- **Pour écrire un lien, la méthode doit rendre le document.** Avec `Arango::RELATIONS`, gardez `Clause::NEW`, ou `Clause::WITH_STATUS` et `Arango::RAW => true`. Sinon le document est écrit, le lien ne l'est pas, et l'appel lève une `UnexpectedValueException`.

## `repsert()` — créer ou remplacer

`repsert()` cherche un document, comme `upsert()`. S'il existe, elle **remplace** tout son contenu ; sinon, elle le crée.

**La situation.** On copie les fiches d'un autre logiciel. La copie doit être fidèle, avec les dates d'origine.

```php
$copy = [ 'name' => 'Alice' , 'city' => 'Lyon' , 'created' => '2024-05-12' , 'modified' => '2025-11-03' ] ;

$users->repsert
([
    Arango::SEARCH  => [ 'name' => 'Alice' ] ,
    Arango::INSERT  => $copy ,
    Arango::REPLACE => $copy ,
    Arango::TOUCH   => false ,
]) ;
```

Sans `Arango::TOUCH => false`, chaque passage daterait toutes les fiches du moment de la copie. On ne verrait plus lesquelles ont vraiment changé.

```aql
UPSERT @search
INSERT @insert
REPLACE @replace
IN users
RETURN NEW
```

| Le nom cherché | Ce qui se passe | Ce que j'obtiens |
|---|---|---|
| `Alice` | tout son contenu est remplacé : `visits` et `settings` sont perdus | Alice, remplacée |
| `Paul` | un document est créé | ce nouveau document |

Par rapport à [`upsert()`](#upsert--créer-ou-modifier) :

- les changements se donnent dans `Arango::REPLACE`, à la place d'`Arango::UPDATE` ;
- avec `Clause::WITH_STATUS`, `type` vaut `'replace'` ou `'insert'` ;
- sans `Arango::TOUCH => false`, le document remplacé garde sa date de création.

Les autres options, les signaux (`beforeUpsert` et `afterUpsert`) et les pièges sont les mêmes.

## `delete()` — supprimer des documents

`delete()` supprime un ou plusieurs documents, et rend ce qui a été supprimé.

**La situation.** Alice ferme son compte.

```php
$deleted = $users->delete( [ Arango::VALUE => 'alice' ] ) ;
```

### Comment ça marche

1. Le modèle prévient les écouteurs de `beforeDelete`.
2. Une seule requête cherche les documents et les supprime.
3. Il prévient les écouteurs de `afterDelete`, avec ce qui a été supprimé. Les modèles de liens en font partie, et passent avant les écouteurs habituels : ils retirent alors les liens d'Alice.

### La requête produite

```aql
FOR doc IN @@collection
  FILTER doc._key IN [ @value ]
  REMOVE { _key: doc._key } IN users
  RETURN OLD
```

| Partie | Ce qu'elle fait |
|---|---|
| `FOR doc IN @@collection` | Parcourt la collection `users`. |
| `FILTER doc._key IN [ … ]` | Garde les documents dont la clé est dans la liste. |
| `REMOVE …` | Les supprime. |
| `RETURN OLD` | Rend chaque document tel qu'il était avant d'être supprimé. |

### Ce que vous obtenez

| Ce que j'écris | Ce qui est supprimé | Ce que j'obtiens |
|---|---|---|
| `VALUE => 'alice'` | Alice | Alice |
| `VALUE => 'inconnu'` | rien | `null` |
| `VALUE => [ 'alice' , 'zoe' ]` | Alice et Zoé | la liste des deux |
| `VALUE => [ 'alice' , 'inconnu' ]` | Alice | une liste, avec Alice seule |
| `VALUE => [ 'inconnu' , 'absent' ]` | rien | `[]` |
| `KEY => 'city'` , `VALUE => 'Lyon'` | Alice et Bob | la liste des deux |
| `KEY => 'city'` , `VALUE => 'Nantes'` | Zoé | Zoé |
| *(rien : `Arango::VALUE` est absente)* | rien, et aucune requête ne part | `null` |

La règle tient en deux lignes :

- **plusieurs valeurs** : toujours une liste ;
- **une seule valeur** : le document s'il n'y en a qu'un, leur liste s'il y en a plusieurs, `null` s'il n'y en a aucun.

### Les options

| Option | Ce qu'elle fait |
|---|---|
| `Arango::VALUE` | La valeur cherchée, ou une liste de valeurs. |
| `Arango::KEY` | L'attribut à comparer, `_key` par défaut. |
| `Arango::CONDITIONS` et `Arango::BINDS` | Des conditions que les documents doivent remplir en plus, et leurs valeurs. Le document s'y appelle `doc`. |
| `Arango::DOC_REF` ou `Arango::PREFIX` | Un [deuxième nom pour le document](reading.md#nommer-le-document--arangoprefix) dans vos conditions, qui s'ajoute à `doc`. |

**La situation.** On supprime les utilisateurs de Lyon venus moins de dix fois, et on veut savoir combien.

```php
$deleted = $users->delete
([
    Arango::KEY        => 'city' ,
    Arango::VALUE      => [ 'Lyon' ] ,
    Arango::CONDITIONS => [ 'doc.visits < @min' ] ,
    Arango::BINDS      => [ 'min' => 10 ] ,
]) ;
// Bob seul est supprimé : Alice est venue douze fois

$count = match( true )
{
    is_array( $deleted ) => count( $deleted ) ,
    $deleted === null    => 0 ,
    default              => 1 ,
} ;
```

Une liste d'une seule valeur compte comme une seule valeur : le résultat peut être un document, une liste ou `null`. Il faut donc prévoir les trois.

### Ce que reçoivent les écouteurs

| Signal | Ce que contient `data` |
|---|---|
| `beforeDelete` | `null` : rien n'est encore supprimé. |
| `afterDelete` | Exactement ce que la méthode rend : un document, une liste, ou `null`. |

Les deux signaux partent même quand rien n'est supprimé.

### Les pièges

- **Les liens ne disparaissent que si leur modèle est chargé.** C'est le modèle `Edges` qui écoute la suppression. S'il n'est pas en mémoire, les liens restent, cassés : voir [la purge automatique](../lifecycle-signals-cascade.md#couche-1--purge-automatique-des-arêtes).
- **Une clé est un texte.** `Arango::VALUE => 12` ne supprime pas le document de clé `'12'`.
- **Un attribut absent vaut `null`.** `Arango::KEY => 'nickname'` avec `Arango::VALUE => [ null ]` supprime tous les documents qui n'ont pas de `nickname`.
- **Un attribut absent passe aussi le test « plus petit que ».** La condition `doc.visits < @min` retient un utilisateur qui n'a pas de compteur. Ajoutez `doc.visits != null` pour le garder.

## `truncate()` — vider la collection

`truncate()` supprime tous les documents de la collection. La collection et ses index restent.

**La situation.** On remet à zéro une base d'essai.

```php
$users->truncate() ; // true
```

Elle rend `true` si la collection a été vidée, et `false` sinon, par exemple si elle n'existe pas.

**Ce que reçoivent les écouteurs.** `beforeTruncate`, puis `afterTruncate` si la collection a été vidée. Ces deux signaux ne portent pas de `data` : ils ne disent pas quels documents ont disparu.

**Le piège.** Les liens ne sont pas supprimés. Après `$users->truncate()`, ceux de la collection `user_has_roles` partent tous d'un utilisateur qui n'existe plus. Videz aussi leur collection :

```php
$userHasRoles->truncate() ;
```

## Les réglages communs

| Réglage | `insert()` | `update()` | `replace()` | `upsert()`, `repsert()` | `updateMany()` |
|---|---|---|---|---|---|
| Un attribut `null` est… | retiré | écrit | écrit | retiré à la création, écrit sinon | écrit |
| `Arango::OMIT_WHEN` | oui | oui | oui | oui | non |
| `Arango::REMOVE_KEYS` | oui | oui | oui | oui | non |
| `Arango::ENSURE` | oui | oui | oui | à la création | non |
| `Arango::TOUCH` | oui | oui | oui | oui | oui |
| `Arango::DEBUG` | oui | oui | oui | oui | oui |

`Arango::DEBUG => true` écrit la requête et ses valeurs dans le journal du modèle. `delete()` la lit aussi.

### Ce que rend une écriture

Une méthode d'écriture rend le document **tel qu'il est rangé**, avec tous ses attributs, même ceux que le modèle ne déclare pas dans `AQL::FIELDS`. Il passe ensuite par la classe (`AQL::SCHEMA`) et les transformations (`AQL::ALTERS`) du modèle, qui ne changent pas la base.

Pour répondre à un client, relisez le document avec `get()` : les champs déclarés, les skins et les permissions ne s'appliquent qu'à la lecture. C'est ce que font [les contrôleurs](../controllers/README.md).

### Les valeurs vides — `Arango::OMIT_WHEN`

`Arango::OMIT_WHEN` est une liste de fonctions. Chaque valeur du document leur est présentée ; si l'une répond `true`, l'attribut n'est pas écrit.

**La situation.** Un formulaire envoie des champs vides. On ne veut pas qu'ils effacent ce qui est rangé.

```php
$users->update
([
    Arango::VALUE     => 'alice' ,
    Arango::DOC       => [ 'name' => 'Alice B.' , 'city' => '' ] ,
    Arango::OMIT_WHEN => [ fn( $value ) => $value === null || $value === '' ] ,
]) ;
// le nom change, la ville est gardée
```

| `Arango::OMIT_WHEN` | Ce qui n'est pas écrit |
|---|---|
| `null` | les attributs qui valent `null` : c'est le choix par défaut d'une création |
| `[]` | rien n'est retiré : c'est le choix par défaut des autres écritures |
| `[ fn( $value ) => … ]` | les attributs pour lesquels la fonction répond `true` |

### Ne pas écrire certaines clés — `Arango::REMOVE_KEYS`

Les clés données sont retirées du document avant l'écriture, à toute profondeur :

```php
$users->insert( [ Arango::DOC => [ 'name' => 'Paul' , 'token' => 'x' ] , Arango::REMOVE_KEYS => [ 'token' ] ] ) ;
// token n'est pas écrit
```

Avec `update()`, l'attribut déjà rangé n'est pas effacé : il n'est simplement pas changé.

### Compléter le document — `Arango::ENSURE`

`Arango::ENSURE` est une fonction. Elle reçoit le document juste avant l'écriture, et doit le rendre.

**La situation.** Chaque nouvel utilisateur a un compteur, même si personne ne l'a donné.

```php
$users->insert
([
    Arango::DOC    => [ 'name' => 'Paul' ] ,
    Arango::ENSURE => function( array $doc ) :array
    {
        $doc[ 'visits' ] ??= 0 ;
        return $doc ;
    } ,
]) ;
// { name : "Paul" , visits : 0 , … }
```

**Le piège.** Avec `update()`, la fonction reçoit vos **changements**, pas le document rangé. La même fonction remettrait donc à `0` le compteur d'Alice à chaque modification.

### Les dates — `Arango::TOUCH`

Une création écrit `created` et `modified`. Les autres écritures changent `modified` seulement, et gardent `created`. Une route `PUT` fait de même.

**La situation.** Chaque nuit, on reprend les clients d'un autre logiciel. Paul y a été créé le 12 mai 2024, et il arrive chez nous aujourd'hui.

```php
$client = [ 'name' => 'Paul' , 'created' => '2024-05-12T00:00:00.000Z' ] ;

$users->upsert
([
    Arango::SEARCH => [ 'name' => 'Paul' ] ,
    Arango::INSERT => $client ,
    Arango::UPDATE => $client ,
]) ;
// created  : 2024-05-12T00:00:00.000Z , la date donnée
// modified : le moment présent
```

La date `created` que vous donnez est toujours gardée, à la création comme aux passages suivants. Cela vaut pour `insert()`, `upsert()`, `repsert()`, `update()` et `replace()`. Une date `null` compte comme une date absente quand le document est donné en tableau ou en objet.

Elle est rangée **telle que vous l'écrivez**. Donnez-la dans la forme de l'exemple, en heure universelle (`Z`) : les dates sont triées comme des textes, et deux formes différentes se classeraient mal.

`modified` est, elle, toujours remplacée par le moment présent, sauf avec `Arango::TOUCH => false`.

`Arango::TOUCH => false` laisse les dates en paix. Il sert dans deux cas :

- **une copie** : le document garde ses dates d'origine, avec `insert()` s'il est nouveau, ou [`repsert()`](#repsert--créer-ou-remplacer) s'il peut déjà exister ;
- **une tâche de maintenance** : un fichier rangé ailleurs ou un index recalculé ne changent pas le document pour ceux qui le lisent.

```php
$users->update
([
    Arango::VALUE => 'alice' ,
    Arango::DOC   => [ 'folder' => 'archive' ] ,
    Arango::TOUCH => false ,
]) ;
// modified n'a pas bougé
```

À la création, donnez les deux dates dans le document : aucune n'est ajoutée.

```php
$users->insert
([
    Arango::DOC   => [ 'name' => 'Paul' , 'created' => '2024-05-12T00:00:00.000Z' , 'modified' => '2025-11-03T00:00:00.000Z' ] ,
    Arango::TOUCH => false ,
]) ;
// created  : 2024-05-12T00:00:00.000Z
// modified : 2025-11-03T00:00:00.000Z
```

[`insertEdge()`](edges.md#insertedge--créer-un-lien) lit aussi cette option, pour un lien. Les relations reçues par un contrôleur ne la lisent pas : l'écriture du document l'a déjà daté.

### Écrire une expression AQL

À la place d'un tableau, vous pouvez donner un texte : il est écrit tel quel dans la requête. Le calcul se fait alors dans la base, à partir de la valeur rangée.

**La situation.** On ajoute une visite à Alice, sans lire son compteur avant.

```php
$users->update( [ Arango::VALUE => 'alice' , Arango::DOC => '{ visits : doc.visits + 1 }' ] ) ;
// UPDATE doc WITH MERGE( { visits : doc.visits + 1 } , { modified : DATE_ISO8601( DATE_NOW() ) } ) …
```

Le document déjà rangé s'appelle `doc` dans `update()` et `replace()`, et `OLD` dans `upsert()` et `repsert()`. Les dates sont ajoutées comme d'habitude.

- ⚠ **N'y mettez jamais une valeur reçue d'un client.** Passez-la par `Arango::BINDS` : `'{ city : @city }'` avec `[ 'city' => $city ]`.
- `Arango::OMIT_WHEN`, `Arango::REMOVE_KEYS` et `Arango::ENSURE` n'agissent pas sur une expression.

### Un objet vide devient une liste vide

PHP lit `{}` et `[]` comme le même tableau vide. Un champ qui vaut `{}` dans la base est donc rendu `[]`, et le réécrire après l'avoir lu le range en `[]`. Un tableau vide ou `new stdClass` donnent aussi `[]`. Seule une expression AQL garde l'objet : `Arango::DOC => '{ settings : {} }'`.

## Voir aussi

- [Déclarer un modèle](declaration.md) — un modèle pas à pas, toutes les clés, et ce qui se passe quand l'une d'elles manque.
- [Lire des documents](reading.md) — lire, compter et résumer des documents.
- [Les liens entre documents](edges.md) — créer, lire et supprimer les liens d'un modèle `Edges`.
- [Signaux & cascade](../lifecycle-signals-cascade.md) — brancher un écouteur, refuser une écriture, et ce qui arrive aux liens quand un document est supprimé.
- [Champs-tableaux](../db/arrays.md) — écrire un seul élément d'une liste.
- [Payloads](../controllers/payloads.md) — ce qu'un contrôleur accepte d'écrire à partir d'une requête HTTP.
