# Champs conditionnels — `Field::WHEN`

Une projection scalaire peut être **gardée par une condition** : la valeur du champ n'est
calculée que si la condition tient, sinon elle retombe sur une branche `else`. C'est
l'équivalent AQL du `CASE WHEN … THEN … ELSE …` SQL, rendu par un ternaire :

```aql
price: doc.visibility == 'public' ? doc.price : null
```

- La **clé est toujours présente** — seule la *valeur* bascule. `Field::WHEN` ne retire
  jamais la clé (cela demanderait un `MERGE`, volontairement hors périmètre ; une valeur
  absente s'exprime par `null`).
- La condition est **résolue à l'exécution** à partir des attributs du document (décision
  par ligne), contrairement à `Field::SKINS` / `Field::REQUIRES` qui décident de
  l'*inclusion* en amont (par requête / par permission). Les trois sont orthogonaux et se
  cumulent.
- Les valeurs de condition sont **inlinées** (non bindées) : un `WHEN` est de la
  configuration déclarée par le développeur, jamais une entrée utilisateur — voir
  [Sécurité](#sécurité).

> S'applique à la **projection scalaire par défaut** et aux deux projections qui fabriquent
> une valeur sans garde propre : la reconstruction d'un sous-document
> (`Filter::DOCUMENT`, voir [Garder un sous-document](#garder-un-sous-document--fieldnullable))
> et celle d'un lien
> (`Filter::URL`, voir [Le lien, seulement s'il y a une clé](#le-lien-seulement-sil-y-a-une-clé--fieldwhen-sur-un-filterurl)).
> Un `Field::WHEN` sur un autre filtre typé/structurel (`EDGES`, `JOINS`, `MAP`, …) lève une
> `UnsupportedOperationException` : ces filtres ont leur propre forme et leur propre garde,
> il n'y a rien à ajouter.

## Démarrage rapide

```php
use oihana\arango\enums\Field ;

$fields =
[
    // montrer le vrai prix au public, le prix de base sinon
    'price' =>
    [
        Field::WHEN => [ 'visibility' , 'public' ] ,
        Field::ELSE => [ Field::PROPERTY => 'basePrice' ] ,
    ],
];
// price: doc.visibility == 'public' ? doc.price : doc.basePrice
```

L'attribut de condition est **indépendant** du champ projeté — ici la valeur est `price`
mais le test lit `visibility`.

## La condition

Une condition est une **feuille** (une comparaison) ou un **groupe** (des feuilles
combinées par de la logique).

### Formes de feuille

| Déclaré | Sens | AQL |
|---|---|---|
| `'active'` (chaîne) | véracité | `TO_BOOL(doc.active)` |
| `[ 'visibility', 'public' ]` | égalité | `doc.visibility == 'public'` |
| `[ 'stock', 'gt', 0 ]` | comparateur explicite | `doc.stock > 0` |
| `[ FilterParam::KEY => 'status', FilterParam::OP => 'eq', FilterParam::VAL => 'public' ]` | forme associative | `doc.status == 'public'` |

La forme associative reprend le vocabulaire de feuille du DSL `?filter=` (`FilterParam`
`key` / `op` / `val` / `alt`) — une condition écrite pour un filtre se lit pareil ici.

**Comparateurs supportés** (infixes uniquement) : `eq`, `ne`, `ge`, `gt`, `le`, `lt`, `in`,
`nin`, `like`, `nlike`, `match`, `nmatch`. Les opérateurs en forme de fonction (`contains`,
`sw`, `ew`, `regex`, …) sont **rejetés** — utilisez le `?filter=` plat pour ceux-ci.

**Une valeur absente est sous tout maximum.** La condition d'un modèle est écrite telle que déclarée, contrairement à un filtre : `[ 'stock', 'lt', 5 ]` est vrai d'un document sans `stock`. Pour l'écarter, ajouter `[ 'stock', 'ne', null ]` à la condition.

**Comparer deux attributs** — une valeur qui ressemble à une référence de document est
conservée brute :

```php
Field::WHEN => [ 'price', 'gt', 'doc.minPrice' ]
// doc.price > doc.minPrice
```

### `alt` sur les opérandes

Une feuille peut porter une chaîne `alt` qui enrobe l'attribut comparé (gauche) et/ou la
valeur (droite) — même vocabulaire miroir `"lower"` / `{ key, val }` / `{ key, val:true }`
que les filtres plats :

```php
Field::WHEN =>
[
    FilterParam::KEY => 'status' ,
    FilterParam::VAL => 'PUBLIC' ,
    FilterParam::ALT => [ 'key' => 'lower' , 'val' => true ] , // miroir des deux côtés
]
// LOWER(doc.status) == LOWER('PUBLIC')
```

> Ne pas confondre les deux portées d'`alt` : un `alt` **dans une feuille** enrobe les
> *opérandes de condition* ; `Field::ALTERS` sur le champ enrobe la *valeur projetée*
> (voir plus bas).

### Groupes — AND / OR / NOT

Les groupes reprennent la grammaire récursive de `?filter=` :

| Déclaré | AQL |
|---|---|
| `[ [ 'visibility', 'public' ], [ 'stock', 'gt', 0 ] ]` (AND implicite) | `(doc.visibility == 'public' && doc.stock > 0)` |
| `[ 'and', c1, c2 ]` | `(c1 && c2)` |
| `[ 'or', [ 'role', 'admin' ], [ 'owner', 'eq', true ] ]` | `(doc.role == 'admin' \|\| doc.owner == true)` |
| `[ 'not', [ 'anonymized', true ] ]` | `!(doc.anonymized == true)` |
| `[ 'and', [ 'or', c1, c2 ], [ 'active', true ] ]` (imbriqué) | `((c1 \|\| c2) && doc.active == true)` |

Désambiguïsation : une liste commençant par `and` / `or` / `not` est un **groupe** ; une
liste dont tous les éléments sont des tableaux est un **AND implicite** ; une liste de
scalaires est une **feuille unique**.

## La branche `else`

Sans `Field::ELSE`, le repli est `null`. Deux formes sinon :

| Déclaré | else AQL | Sens |
|---|---|---|
| `Field::ELSE => 0` | `0` | littéral (inliné ; `null` / `0` / `'inconnu'` …) |
| `Field::ELSE => [ Field::PROPERTY => 'basePrice' ]` | `doc.basePrice` | un autre attribut du document |

### Garder la référence quand une jointure ne résout rien — `Field::ELSE` sur un `Filter::JOIN`

`Field::ELSE` a un second emploi, sans `Field::WHEN` : sur un **`Filter::JOIN`**, il nomme ce qui
est servi quand la jointure ne trouve **aucun** document. Une jointure résout une référence que le
document **stocke** — un code de client, de dépôt, de terme — vers la collection cible ; si la cible
ne tient pas ce document (un compte collectif, un code orphelin, une fiche jamais moissonnée), la
variable `LET` est un tableau vide et la clé **disparaît** de la réponse. Le lecteur perd alors le
code lui-même, qu'il avait pourtant sous la main.

```php
AQL::FIELDS =>
[
    'about' => [ Field::FILTER => Filter::JOIN , Field::ELSE => true ] ,   // sinon, le code stocké
],
```

```aql
about: NOT_NULL( IS_OBJECT(about_j1) ? about_j1 : IS_ARRAY(about_j1) ? FIRST(about_j1) : null , doc.about )
```

| Déclaré | Repli AQL | Sens |
|---|---|---|
| `Field::ELSE => true` | `doc.about` | la référence stockée elle-même — l'attribut source du champ (`Field::NAME` s'il y en a un) |
| `Field::ELSE => [ Field::PROPERTY => 'code' ]` | `doc.code` | un autre attribut du document |
| `Field::ELSE => 'inconnu'` | `'inconnu'` | un littéral, avec la même règle de guillemets que ci-dessous |

Trois choses à savoir :

- **Le repli enveloppe toute la normalisation**, il ne remplace pas sa dernière branche : la
  variable d'une jointure est un tableau, vide quand rien ne répond, et `FIRST([])` vaut `null` lui
  aussi — seul un `NOT_NULL()` autour du résultat attrape les deux cas.
- **Sans le marqueur, rien ne change** : la clé disparaît comme avant. Le repli s'active jointure
  par jointure, là où un code nu vaut mieux qu'une absence.
- **Un edge ne le connaît pas** : il ne stocke aucune référence, il n'a rien sur quoi retomber. Le
  marqueur y est ignoré, comme il l'a toujours été.

Côté hydratation, un scalaire à la place d'un objet est un cas prévu : les fonctions `hydrate*()`
gardent une référence non résolue telle quelle, elles n'en font pas un objet vide.

### Une liste qui garde ce qu'elle ne résout pas — `Field::ELSE` sur un `Filter::JOINS`

Une jointure sur une **liste** (`Filter::JOINS`) rend les documents qu'elle **trouve**, à la place
de la liste stockée : une référence dont la cible ne tient pas le document **disparaît** de la
liste, sans un mot. Avec `Field::ELSE` sur le champ, la liste est parcourue **élément par élément**
et chaque élément devient son document — ou, s'il n'y en a pas, ce que dit `Field::ELSE` :

```php
AQL::FIELDS => [ 'refs' => [ Field::FILTER => Filter::JOINS , Field::ELSE => true ] ] ,
AQL::JOINS  => [ 'refs' => [ AQL::MODEL => 'tracks' , Arango::PROPERTY => '[*]._key' ] ] ,
```

```aql
LET refs = (
  FOR item IN ( IS_ARRAY( doc.refs ) ? doc.refs : [] )
    LET doc_join_hit = FIRST( ( FOR doc_join IN tracks FILTER doc_join._key == item._key LIMIT 1 RETURN { … } ) )
    RETURN NOT_NULL( doc_join_hit , item )
)
```

Stocké `[ { _key: "t1" } , { id: "3" } , { _key: "t2" } ]`, avec `t1` et `t2` dans la collection :

| Déclaré | Servi |
|---|---|
| *(sans `Field::ELSE`)* | `[ t2 , t1 ]` — les documents trouvés, triés sur leur clé, l'élément du milieu perdu |
| `Field::ELSE => true` | `[ t1 , { id: "3" } , t2 ]` — l'élément tel qu'il est stocké |
| `Field::ELSE => [ Field::PROPERTY => 'id' ]` | `[ t1 , "3" , t2 ]` — un attribut **de l'élément** |
| `Field::ELSE => 'inconnu'` | `[ t1 , "inconnu" , t2 ]` — un littéral |

Quatre choses à savoir :

- ⚠️ **L'attribut est lu sur l'élément, pas sur le document.** C'est la seule différence avec la
  jointure simple : lu sur le document, chaque élément manquant recevrait la même valeur.
- **L'ordre est celui de la liste stockée.** Un `Arango::SORT` sur la même jointure est **refusé**
  (`UnsupportedOperationException`) : trier un mélange de documents et de références nues n'a pas de
  sens sûr. Sans `Field::ELSE`, le tri reste celui de toujours (la clé, décroissante, par défaut).
- **Chaque élément se cherche par égalité**, `LIMIT 1` : l'index primaire quand la clé est `_key`.
  `Arango::CONDITIONS` s'applique dans cette recherche — un document masqué laisse son élément à son
  repli.
- **Une jointure polymorphe ne le connaît pas** : sur une liste, `Field::ELSE` y est refusé avec un
  message qui nomme le champ.

### Un littéral ambigu — `aqlString()`

Un littéral chaîne est quoté automatiquement… **sauf s'il ressemble déjà à de l'AQL**. C'est
volontaire : c'est ce qui permet d'écrire `[ 'price' , 'gt' , 'doc.minPrice' ]` et de comparer
deux attributs plutôt qu'un attribut à du texte. Mais quelques littéraux métier tombent dans
le même filet — `N/A` a la forme d'un *document handle* (`collection/clé`), `en/US` aussi.

Pour lever l'ambiguïté, dis-le explicitement avec `aqlString()` :

```php
use function oihana\arango\db\helpers\aqlString ;

Field::ELSE => aqlString( 'N/A' ) ,   // →  : 'N/A'
Field::ELSE => 'N/A' ,                    // →  : N/A   ⛔
```

Sans elle, ArangoDB lit `N/A` comme du code et **refuse la requête entière** — y compris pour
les lignes qui ne prennent pas la branche `else`, la résolution des noms se faisant au plan et
non à l'exécution :

```
RETURN { p: true  ? 1 : N/A }    → ERREUR 1203 : collection or view not found: A
RETURN { p: false ? 1 : N/A }    → ERREUR 1203 : collection or view not found: A
RETURN { p: false ? 1 : 'N/A' }  → OK  [ { "p": "N/A" } ]
```

Pour `N/A`, l'échec est franc. Pour un nombre écrit en texte, il ne se voit pas : `'12'` devient
le nombre `12`, et `'true'` le booléen `true`. Comparé à un texte, il ne lui est jamais égal.

La règle : **un texte qui n'est pas fait de mots ordinaires se déclare avec `aqlString()`**. C'est
le cas d'un nombre, de `true` et `false`, et de tout texte qui contient un `/`, un `.`, un `@` ou
des parenthèses. Les mots simples (`'inconnu'`, `'Non renseigné'`), `0` et `null` n'en ont pas
besoin.

## Combinaison avec les autres options

`Field::WHEN` se compose avec les autres options par champ :

```php
'slug' =>
[
    Field::NAME   => 'title' ,                  // source de la valeur ≠ clé de sortie
    Field::WHEN   => [ 'published', 'eq', true ] ,
    Field::ALTERS => [ 'trim', 'lower' ] ,      // enrobe la valeur du THEN
]
// slug: doc.published == true ? LOWER(TRIM(doc.title)) : null
```

- `Field::ALTERS` décore la branche **then** (`cond ? ALTERS(valeur) : else`).
- `Field::NAME` aliase la source projetée, indépendamment de l'attribut de condition.
- `Field::REQUIRES` (gating de permission) et `Field::SKINS` (variantes nommées)
  s'appliquent toujours — ils décident si le champ est présent du tout, avant que la
  condition soit évaluée.

## Garder un sous-document — `Field::NULLABLE`

**La situation.** Un `Filter::DOCUMENT` ne lit pas un sous-document, il le **reconstruit**
attribut par attribut. C'est ce qui permet, par exemple, de recalculer une `url` à la
lecture au lieu de la stocker :

```php
'thing' =>
[
    Field::FILTER => Filter::DOCUMENT ,
    Field::FIELDS =>
    [
        '_key' => [] ,
        'name' => [] ,
        'url'  => [ Field::FILTER => Filter::URL , Field::PATH => '/things' ] ,
    ] ,
]
```

Cette reconstruction n'était **jamais gardée**. Quand l'attribut source est absent, chaque
ligne lit un attribut d'un objet qui n'existe pas — ce qui, en AQL, vaut `null` sans lever
d'erreur — et l'objet est tout de même émis. Une case vide revient donc **habillée** :

| Le document en base | Ce qui sortait |
|---|---|
| `{ "_key": "u1", "name": "Alice", "thing": { "_key": "t9" } }` | `{ "thing": { "_key": "t9", "name": null, "url": "https://base/things/t9" } }` |
| `{ "_key": "u2", "name": "Bob" }` — pas de `thing` | `{ "thing": { "_key": null, "name": null, "url": "https://base/things/" } }` |

La deuxième ligne est le problème : `url` vaut `"https://base/things/"`, une adresse qui ne
mène nulle part, et côté consommateur `if (x.thing)` est **vrai** alors qu'il n'y a rien.
Il fallait savoir écrire `x.thing?._key`, ce que rien n'annonçait.

**Le remède.** Une ligne, qui déclare l'intention « pas de source, pas d'objet » :

```php
'thing' =>
[
    Field::FILTER   => Filter::DOCUMENT ,
    Field::NULLABLE => true ,            // ← la seule ligne ajoutée
    Field::FIELDS   => [ … idem … ] ,
]
```

```aql
thing:IS_OBJECT(doc.thing) ? {_key:doc.thing._key, name:doc.thing.name, url:CONCAT('https://base/things','/',doc.thing._key)} : null
```

| Le document en base | Ce qui sort |
|---|---|
| `{ …, "thing": { "_key": "t9" } }` | `{ "thing": { "_key": "t9", "name": null, "url": "https://base/things/t9" } }` — inchangé |
| `{ … }` — pas de `thing` | `{ "thing": null }` |

L'objet entre les accolades n'a pas bougé d'un caractère : il est seulement passé derrière
une garde.

> **Pourquoi `IS_OBJECT()` et non `!= null`.** Un attribut qui *existe* mais n'est pas un
> objet — une chaîne, un nombre — reconstruit exactement le même objet de `null`. Le test
> porte donc sur le **type**, comme partout ailleurs dans la librairie (`Filter::ARRAY`
> teste `IS_ARRAY`, `Filter::EDGE` teste `IS_OBJECT`).

### La condition libre — `Field::WHEN` sur un `Filter::DOCUMENT`

`Field::NULLABLE` n'est qu'une condition écrite d'avance. Quand la garde doit être autre
chose que « la source existe », elle s'écrit avec la grammaire de condition décrite plus
haut :

```php
'contact' =>
[
    Field::FILTER => Filter::DOCUMENT ,
    Field::WHEN   => [ 'visibility' , 'public' ] ,
    Field::FIELDS => [ 'email' => [] , 'telephone' => [] ] ,
]
// contact: doc.visibility == 'public' ? {email:doc.contact.email, telephone:doc.contact.telephone} : null
```

La branche inverse se choisit comme sur un scalaire (`Field::ELSE`, défaut `null`), et les
deux gardes se composent en `&&` — inutile de réécrire l'existence à la main :

```php
    Field::NULLABLE => true ,
    Field::WHEN     => [ 'visibility' , 'public' ] ,
// contact: (IS_OBJECT(doc.contact) && doc.visibility == 'public') ? { … } : null
```

**La condition se lit sur le document parent**, jamais sur le sous-document reconstruit :
`doc.visibility`, pas `doc.contact.visibility`. Ce n'est pas un détail d'implémentation —
c'est ce qui fait que le contrôle d'autorisation décrit en [Sécurité](#sécurité)
s'applique tel quel : il garde les attributs lus par une condition contre la projection du
**niveau courant**. Si `visibility` porte un `Field::REQUIRES` refusé, le champ `contact`
disparaît entièrement, au lieu de devenir un oracle sur `visibility`.

### Imbrication

Chaque niveau porte sa propre garde ; elles ne se gênent pas, le ternaire externe
n'évaluant jamais l'objet interne quand il est faux :

```php
'thing' =>
[
    Field::FILTER   => Filter::DOCUMENT ,
    Field::NULLABLE => true ,
    Field::FIELDS   =>
    [
        'name'  => [] ,
        'owner' => [ Field::FILTER => Filter::DOCUMENT , Field::NULLABLE => true , Field::FIELDS => [ 'name' => [] ] ] ,
    ] ,
]
// thing: IS_OBJECT(doc.thing) ? {name:doc.thing.name, owner:IS_OBJECT(doc.thing.owner) ? {name:doc.thing.owner.name} : null} : null
```

### Où le marqueur s'applique — et où il lève

`Filter::DOCUMENT` est le **seul** filtre qui reconstruit un **objet** sans garde propre.
Les autres se gardent déjà eux-mêmes, chacun avec le test qui convient à sa forme — poser
`Field::NULLABLE` sur l'un d'eux serait un no-op silencieux, c'est donc une erreur de
définition qui lève une `UnsupportedOperationException` :

| Filtre | Reconstruit | Source absente | `Field::NULLABLE` |
|---|---|---|---|
| `Filter::DOCUMENT` | un objet | un objet de `null` | ✅ `IS_OBJECT()` |
| `Filter::BOOL` | un booléen | `false` — une réponse à une question jamais posée | ✅ `!= null`, [plus bas](#garder-un-cast--fieldnullable-sur-un-filterbool-ou-un-filternumber) |
| `Filter::NUMBER` | un nombre | `0` — « gratuit » et « pas de prix » confondus | ✅ `!= null`, [plus bas](#garder-un-cast--fieldnullable-sur-un-filterbool-ou-un-filternumber) |
| `Filter::ID` | rien — il projette la clé telle quelle (`id: doc._key`) | `null` | ⛔ lève — rien n'est fabriqué |
| `Filter::MAP` | un tableau | `[]` — `IS_ARRAY()` déjà posé | ⛔ lève |
| `Filter::TRANSLATE` | un texte traduit | `null` — `IS_OBJECT()` déjà posé | ⛔ lève |
| `Filter::WRAP` | un objet | sans objet : projette la référence courante, qui existe par construction | ⛔ lève |
| `Filter::EDGE` / `Filter::JOIN` | un objet | `null` — `IS_OBJECT()` déjà posé | ⛔ lève |
| `Filter::URL` | un lien | une adresse tronquée | ⛔ lève — sa garde est `Field::WHEN`, [section suivante](#le-lien-seulement-sil-y-a-une-clé--fieldwhen-sur-un-filterurl) |

La dernière ligne mérite une seconde lecture. Un `Filter::URL` fabrique lui aussi sans
garde, exactement comme un `Filter::DOCUMENT` — mais à partir d'une **clé scalaire**, pas
d'un objet : `IS_OBJECT()` n'y serait jamais vrai et le champ ne sortirait tout simplement
jamais. `Field::NULLABLE` garde son sens unique ; l'URL se garde avec une condition.

> **Une réserve, à connaître.** Les `Field::EDGES` / `Field::JOINS` déclarés **sous** un
> sous-document gardé continuent d'émettre leur `LET` en amont, même quand la garde rend
> `null`. La requête reste juste, elle n'est pas plus rapide. C'est structurel : un `LET`
> ne se conditionne pas en AQL.

**Rétrocompatibilité.** Sans le marqueur, l'AQL émis est **identique au caractère près** à
celui d'avant : pas de `IS_OBJECT`, pas de ternaire, pas un espace de plus. Toutes les
projections existantes sont inchangées, et un test le fige.

## Garder un cast — `Field::NULLABLE` sur un `Filter::BOOL` ou un `Filter::NUMBER`

**La situation.** `TO_BOOL()` répond même quand on ne lui a rien demandé. Un document qui ne
dit rien de l'attribut revient en disant « non », exactement comme celui qui stocke vraiment
`false` — et depuis la réponse, les deux sont indiscernables. Mesuré sur un vrai serveur :

| Le document stocké | Ce qui sortait |
|---|---|
| `{ "active": true }` | `{ "active": true }` |
| `{ "active": false }` | `{ "active": false }` |
| `{ }` — rien sur `active` | `{ "active": false }` ← **la même réponse** |

**Le remède.** Le même marqueur que sur un sous-document, avec le test que sa forme appelle :

```php
'active' =>
[
    Field::FILTER   => Filter::BOOL ,
    Field::NULLABLE => true ,        // ← la seule ligne ajoutée
]
// active:doc.active != null ? TO_BOOL(doc.active) : null
```

`Field::ELSE` dit quoi répondre à la place de `null` — le `false` historique, par exemple,
mais déclaré au lieu d'être inventé :

```php
    Field::NULLABLE => true ,
    Field::ELSE     => false ,
// active:doc.active != null ? TO_BOOL(doc.active) : false
```

> **Pourquoi `!= null` et pas `IS_BOOL()`.** Sur un objet reconstruit, la garde est un test
> de **type** — ici elle ne doit surtout pas l'être. `TO_BOOL()` existe justement pour
> accepter ce qui n'est *pas* un booléen : un document qui stocke `1`, `"yes"` ou `"on"`
> compte aujourd'hui pour `true`, et doit continuer. `IS_BOOL()` les aurait fait s'abstenir
> tous d'un coup — réparer un cas en en cassant trois. La question posée est seulement
> « l'attribut est-il là ? », c'est donc la seule question émise. Un test live fige ces
> documents-là comme toujours `true`.

### La même chose sur un nombre

`Filter::NUMBER` fabrique exactement de la même façon — et l'ambiguïté qu'il crée se sent
mieux encore : l'offre qui est vraiment **gratuite** et celle dont on n'a **pas le prix**
reviennent toutes les deux à `0`.

```php
'price' => [ Field::FILTER => Filter::NUMBER , Field::NULLABLE => true ] ,
// price:doc.price != null ? TO_NUMBER(doc.price) : null
```

| Le document stocké | Sans le marqueur | Avec |
|---|---|---|
| `{ "price": 19.9 }` | `19.9` | `19.9` |
| `{ "price": 0 }` — vraiment gratuit | `0` | `0` — un `0` stocké reste un `0` |
| `{ }` — pas de prix | `0` ← **la même réponse** | `null` |
| `{ "price": "42" }` — une chaîne | `42` | `42` — toujours converti |

Le raisonnement sur le test est identique : `IS_NUMBER()` aurait fait tomber la dernière
ligne, celle que `TO_NUMBER()` existe justement pour accepter. Un cas live le fige.

> **`Filter::ID` ne convertit plus du tout.** Il émettait `TO_NUMBER(doc._key)`, ce qui est
> un autre problème — la clé est **présente**, c'est la conversion qui nuit : toute clé non
> numérique devenait `0`, si bien que tous ces documents partageaient un seul identifiant,
> les zéros de tête sautaient (`"007"` → `7`) et la précision se perdait au-delà de 2^53. Il
> émet désormais `id: doc._key` et rend la clé telle qu'elle est stockée. Plus rien n'est
> fabriqué, donc `Field::NULLABLE` y reste refusé — une source absente rend déjà `null`.

**Rétrocompatibilité.** Sans le marqueur, l'AQL émis est inchangé **au caractère près** — pas
de test, pas de ternaire. Toutes les projections existantes continuent de répondre `false`
et `0`.

## Le lien, seulement s'il y a une clé — `Field::WHEN` sur un `Filter::URL`

**La situation.** Un `Filter::URL` ne lit pas davantage une adresse stockée : il en
**reconstruit** une, en concaténant une route et la clé du document.

```php
'url' => [ Field::FILTER => Filter::URL , Field::PATH => '/things' ] ,
// url:CONCAT('https://base/things','/',doc._key)
```

Or AQL **ignore** les arguments nuls d'un `CONCAT()`. Un document sans clé ne revient donc
pas sans URL : il revient avec une adresse qui ne mène nulle part, et rien dans la réponse
ne le dit.

Ce n'est pas un cas d'école. Une projection en sous-document reconstruit des **copies
figées** : certaines proviennent d'un enregistrement et en portent la clé, leur lien est
donc légitimement refabriqué à la lecture ; d'autres sont des valeurs saisies à la main,
sans aucun enregistrement derrière elles, donc **sans la moindre clé**. Les deux cohabitent
dans le même champ, distinguées par un discriminant qu'elles portent. Mesuré sur un vrai
serveur, côte à côte :

| La copie stockée | Ce qui sortait |
|---|---|
| `{ "_key": "t9", "additionalType": "Place", "name": "Widget" }` | `{ "name": "Widget", "url": "/things/t9" }` |
| `{ "additionalType": "Text", "name": "Saisi à la main" }` — pas de clé | `{ "name": "Saisi à la main", "url": "/things/" }` |
| `{ "_key": "", "additionalType": "Place", … }` — une clé vide | `{ "name": "Clé vide", "url": "/things/" }` |

**Le remède.** La même grammaire de condition, posée sur l'URL elle-même — l'objet autour
n'est pas gardé, seul le lien s'abstient :

```php
'url' =>
[
    Field::FILTER => Filter::URL ,
    Field::PATH   => '/things' ,
    Field::WHEN   => [ '_key' ] ,        // ← la seule ligne ajoutée
]
```

```aql
url:TO_BOOL(doc._key) ? CONCAT('https://base/things','/',doc._key) : null
```

| La copie stockée | Ce qui sort |
|---|---|
| `{ "_key": "t9", … }` | `{ "name": "Widget", "url": "/things/t9" }` — inchangé |
| pas de clé | `{ "name": "Saisi à la main", "url": null }` |
| une clé vide | `{ "name": "Clé vide", "url": null }` |

> **Pourquoi une condition à un seul élément.** `[ '_key' ]` est une feuille de **véracité**
> (`TO_BOOL()`), pas une égalité. C'est ce qui couvre la clé vide autant que la clé absente
> — les deux produisent exactement le même lien tronqué, et un test `!= null` n'aurait
> attrapé que la seconde.

### Lire le discriminant de la copie

La condition est compilée contre **la référence que la projection lit elle-même**. Pour une
URL projetée dans un sous-document, cette référence *est* le sous-document — un discriminant
porté par la copie décide donc, sans un mot sur le parent :

```php
'thing' =>
[
    Field::FILTER => Filter::DOCUMENT ,
    Field::FIELDS =>
    [
        'name' => [] ,
        'url'  => [ Field::FILTER => Filter::URL , Field::PATH => '/things' , Field::WHEN => [ 'additionalType' , 'Place' ] ] ,
    ] ,
]
// thing:{name:doc.thing.name, url:doc.thing.additionalType == 'Place' ? CONCAT('/things','/',doc.thing._key) : null}
```

C'est aussi ce qui fait que le verrou d'autorisation s'applique mot pour mot, comme sur un
`Filter::DOCUMENT` : les attributs lus par une condition sont vérifiés contre la projection
du niveau **courant**, si bien qu'une URL dont la condition lit un champ refusé disparaît
entièrement au lieu de devenir un oracle sur lui.

> **Une limite, mesurée plutôt que supposée.** Un discriminant dit ce qu'une copie *est*,
> pas si elle est adressable. Une copie qui se déclare `Place` et qui n'a pourtant aucune
> clé utilisable revient avec le lien tronqué — garder sur le type est une autre question
> que garder sur la clé. Quand les deux comptent, `Field::WHEN` accepte un groupe `and`.

**Rétrocompatibilité.** Sans le marqueur, l'AQL émis est inchangé **au caractère près**, sur
la route simple comme sur la route à discriminant (`Field::PATHS`) — pas de ternaire, pas de
test. Deux tests le figent.

## Filtrer les éléments d'un tableau projeté — `Field::WHERE`

`Field::WHEN` décide **la valeur** d'un champ scalaire. `Field::WHERE` décide **quels
éléments** d'un tableau projeté (`Filter::MAP`) sont retournés — un `FILTER` posé dans la
boucle imbriquée, **entre** le `FOR` et le `RETURN` :

```aql
addresses: ( FOR item IN doc.addresses
             FILTER item.region IN @allowedRegions
             RETURN { street: item.street, city: item.city } )
```

Ne pas les confondre :

| Marqueur | Décide | Posé sur | Compilé contre |
|---|---|---|---|
| `Field::WHEN` | la *valeur* d'un champ (ternaire) | projection scalaire par défaut, `Filter::DOCUMENT` ou `Filter::URL` | la référence du niveau projeté — `doc` pour un sous-document, le sous-document lui-même pour une URL imbriquée dedans |
| `Field::NULLABLE` | si la valeur fabriquée est émise (`IS_OBJECT` de la source sur un `Filter::DOCUMENT`, `!= null` sur un `Filter::BOOL` / `Filter::NUMBER`) | un `Filter::DOCUMENT`, un `Filter::BOOL`, un `Filter::NUMBER` | `doc` (le **parent**) |
| `Field::WHERE` | *quels éléments* d'un tableau sont projetés (`FILTER`) | un `Filter::MAP` | l'élément (`item`) |
| `AQL::WHERE` | *quels sommets* une relation projette (`FILTER`) | une **définition** d'edge | le sommet traversé (`vertex`) |
| `AQL::EDGE_WHERE` | *par quelles arêtes* une relation passe (`FILTER`) | une **définition** d'edge | l'arête traversée (`edge`) |

`Field::WHERE` réutilise **exactement** la grammaire de condition de `Field::WHEN` (feuilles,
groupes `AND` / `OR` / `NOT`, `alt`) — compilée contre **l'élément du tableau** (`item`), pas
contre `doc`.

> **La même question, un cran plus loin : `AQL::WHERE`.** Ce que `Field::WHERE` fait pour un
> tableau **embarqué** dans le document, `AQL::WHERE` le fait pour une **relation** (`Filter::EDGE`
> / `EDGES` / `EDGES_COUNT`) : il restreint les sommets traversés, avec cette même grammaire, ce
> même support de `aqlBindRef()` et ce même contrat *fail-closed*. La différence est le siège —
> `Field::WHERE` se déclare sur une **entrée de projection**, `AQL::WHERE` sur une **définition de
> relation**, où il vaut pour tous les points d'entrée à la fois. Le couple reprend celui de
> `Field::REQUIRES` (entrée) et `AQL::REQUIRES` (définition). Détail dans
> [Projection des edges et joins](../edges-joins-projection.md#restreindre-les-sommets-projetés--aqlwhere).

### Comparer à une valeur connue seulement à l'exécution — `aqlBindRef()`

**La situation.** Chaque `user` porte un tableau `addresses[]`, chaque adresse a une
`region`. On veut qu'un appelant ne voie que les adresses de **ses** régions autorisées — et
cette liste n'est connue **qu'à l'exécution**, pas à l'écriture du modèle.

Une condition `WHEN` **inline** ses valeurs : de la configuration figée. Ici la valeur — la
liste des régions — n'existe qu'à la requête. `aqlBindRef('nom')` déclare « cette valeur est
une **variable liée** `@nom`, fournie ailleurs » : le nom est **validé** (règles de bind
ArangoDB), **aucune valeur n'est inlinée**, seul le jeton `@nom` est émis.

**1. Le modèle** (statique) :

```php
use function oihana\arango\db\binds\aqlBindRef ;

'addresses' =>
[
    Field::FILTER => Filter::MAP ,
    Field::WHERE  => [ 'region' , 'in' , aqlBindRef( 'allowedRegions' ) ] ,
    Field::FIELDS => [ 'street' => Filter::DEFAULT , 'city' => Filter::DEFAULT ] ,
]
```

**2. L'appelant fournit les valeurs** (par requête, via le mécanisme existant `AQL::BINDS`) :

```php
$init[ AQL::BINDS ] = [ 'allowedRegions' => [ 'eu-west' , 'eu-north' ] ] ;
```

**3. L'AQL produit** — le jeton `@allowedRegions`, jamais la liste inlinée ; sa valeur voyage
dans la carte `bindVars` **unique** de la requête (fusionnée par `AQL::BINDS`). La projection
n'a qu'à **nommer** le créneau ; l'hôte le **remplit**.

### Le bind peut aussi être à gauche

Un bind **booléen** peut occuper la position d'attribut — un interrupteur fourni à la
requête. `[ aqlBindRef('unrestricted') ]` compile en `@unrestricted` (jeton nu, ni `doc.`, ni
`TO_BOOL`). Utile pour « voit tout, **sauf si** restreint » :

```php
Field::WHERE =>
[ 'or' ,
    [ aqlBindRef( 'unrestricted' ) ] ,                    // → @unrestricted
    [ 'region' , 'in' , aqlBindRef( 'allowedRegions' ) ] , // → item.region IN @allowedRegions
]
// FILTER (@unrestricted || item.region IN @allowedRegions)
```

### Fermé par défaut (*fail-closed*)

Contrairement à `Field::REQUIRES` (ouvert en l'absence d'authorizer), `Field::WHERE`
**ferme** :

- bind lié à un tableau **vide** → `IN []` → **aucun élément** (comportement voulu) ;
- bind **absent** de la carte finale → la requête AQL **échoue** (erreur ArangoDB) → aucune
  donnée. Un bind manquant n'est **jamais** réinterprété en « pas de filtre » (ce serait
  *fail-open*).

### Ce que lit une requête

**La situation.** Alice a une adresse à Lyon, dans le sud, et une à Lille, dans le nord. Bob habite
Lyon. L'appelant n'a droit qu'au sud : la réponse montre deux fois Lyon, jamais Lille.

Les [filtres](filter.md), les [facettes](facets.md), leurs
[comptages](facets.md#compteurs-de-facettes-facetcounts), les [bornes](bounds.md), le [tri](sort.md),
le [regroupement](grouping.md) et la [recherche simple](search/README.md) suivent la même règle, sans
rien déclarer de plus. Un élément masqué n'y répond jamais :

| Demande | Résultat |
|---|---|
| `?filter={"key":"addresses[*].city","val":"Lyon"}` | Alice et Bob |
| `?filter={"key":"addresses[*].city","val":"Lille"}` | personne |
| `?filter={"key":"addresses[*].city","val":"Lille","quant":"none"}` | Alice et Bob : ils n'ont aucune adresse visible à Lille |
| `?filter={"key":"addresses[*]","quant":2}` | personne : Alice n'a qu'une adresse visible |
| `?facets={"city":"Lille"}`, sur `addresses[*].city` | personne |
| `?facetCounts=city`, sur `addresses[*].city` | Lyon : 2. Lille n'apparaît pas |
| `?bounds=size`, sur `addresses[*].size` | les surfaces de Lyon seulement |
| `?search=Lille`, sur `addresses[*].city` | personne |
| `?sort=city`, sur `addresses[*].city` | Alice et Bob sont à égalité : Lille ne les départage pas |

Dans un filtre, la liste est remplacée par ses éléments visibles :

```aql
LENGTH((IS_ARRAY(doc.addresses)
  ? NOOPT(doc.addresses[* FILTER CURRENT.region IN @allowedRegions])
  : null)[* FILTER CURRENT.size > @size]) > 0
```

`NOOPT()` ne change pas la valeur. Il empêche ArangoDB de répondre avec un index posé sur
`addresses[*].city`, qui contient aussi les éléments masqués. Une égalité garde quand même son
index : la condition cherche d'abord la valeur dans la liste entière, puis vérifie les éléments
visibles.

- **Donnez la variable à tous ces appels.** `count()`, `facetCounts()` et `bounds()` lisent
  `AQL::BINDS`, comme `list()`. Sans `allowedRegions`, la requête échoue : elle n'ouvre jamais la
  liste. Un tri par défaut sur la liste la demande aussi, même quand le skin ne montre pas la liste.
- **Une règle déclarée pour un skin vaut pour tous**, même quand la requête en demande un autre.
- **Si deux champs lisent la même liste**, un élément compte dès que l'un des deux le montre.
- **Une valeur qui contient la liste ne peut pas être restreinte.** Comparer l'objet `company` qui
  contient `places` lirait les éléments masqués : un filtre ou une facette répond alors `false`, un
  comptage, une borne, un tri, un regroupement ou un champ de recherche est écarté. Tester la présence
  de l'objet reste permis.
- **À travers une relation, c'est la règle du modèle lié qui s'applique.** Un filtre sur
  `friend.addresses[*].city` demande donc aussi la variable de ce modèle. Une facette de relation la
  suit quand elle nomme le modèle (`AQL::MODEL`).
- **Un filtre écrit dans votre code suit la règle, comme celui d'un client.** Une condition AQL
  brute (`AQL::CONDITIONS`) ne la suit pas.
- **Un filtre personnalisé, une facette calculée (`Facet::EXPRESSION`) et un agrégat calculé
  (`AggregateExpression`) ne sont pas concernés** : ils lisent ce que votre code écrit. C'est à lui de
  poser la condition.

⚠ **Une recherche par View ignore la liste.** L'index d'une View contient tous les éléments et ne sait
pas écarter ceux qui sont masqués. La recherche laisse donc la liste de côté : chercher « Lille » ne
trouve personne, mais chercher « Lyon » non plus. Les autres champs de la View, comme le nom, répondent
toujours. Pour chercher par ville, utilisez le filtre sur `addresses[*].city`.

⚠ **Une [recherche fédérée](search/federated.md) ne suit pas la règle.** Elle lit les champs que vous lui
déclarez, avec tous leurs éléments. N'y déclarez pas une liste dont une partie doit rester inconnue.

Le câblage applicatif (résoudre la liste, injecter les binds) se fait **hors** de la librairie,
dans le projet consommateur.

### Champ skinné : le bind orphelin est élagué automatiquement

La situation. Le champ qui porte le `Field::WHERE` est **projeté conditionnellement** : selon
le skin actif (ou un `?fields` explicite), il peut **ne pas** être rendu. Or l'appelant, lui,
a déjà fourni la valeur du bind dans `AQL::BINDS` — il ne peut pas raisonnablement savoir *à
l'avance* si le champ survivra. Résultat : la requête finale ne contient **aucune** référence
`@monBind`, alors que le bind est déclaré. ArangoDB rejette :

```
bind parameter 'monBind' was not declared in the query
```

La responsabilité revient donc à la couche qui exécute la requête. Juste avant l'exécution
(`prepareAndExecute()`, le point de passage **unique** de toutes les requêtes — `get()`,
`list()`, `count()`, `exist()`, edges…), la librairie **retire les binds réellement inutilisés
par le texte de la requête**. Le bind orphelin disparaît, la requête passe.

Ce tri est **borné et sûr** :

- il ne touche **que** les binds déclarés « optionnels » — c'est-à-dire ceux que le modèle déclare
  lui-même : ses valeurs par défaut (`AQL::BINDS`), et les noms d'`aqlBindRef` découverts dans ses
  projections (`$fields` / `$skinFields`) **et ses registres de relations** (`$edges` / `$joins`).
  Un bind que seul l'appel donne n'est **jamais** retiré ;
- un bind optionnel n'est retiré **que** s'il est absent du texte ; s'il est référencé, il est
  gardé (le nom est comparé au **jeton complet**, donc `@offers` ne matche pas dans
  `@offersScope`) ;
- il ne fait que **retirer du surplus** : un bind référencé-mais-absent des valeurs échoue
  toujours comme avant. On ne perd donc que la protection d'ArangoDB contre les binds « en
  trop » — sans intérêt pour des requêtes construites par la librairie.

Un sommet lu par `getVertices()` ou compté par `countVertices()` suit aussi les déclarations de **son** modèle : un bind
que seul le modèle cible déclare ne bloque pas la lecture. `explainList()` trie les binds comme `list()`.

Rien à câbler côté hôte : la source de vérité est le `aqlBindRef` que tu as déjà écrit dans le
champ. Le paramètre `prepareAndExecute( …, $optionalBinds )` (4ᵉ position) reste disponible
pour **forcer** la liste, ou pour **désactiver** le tri en passant `[]`.

Les **registres de relations** comptent autant que les projections. Une définition d'arête ou
de jointure est un arbre de déclarations à part entière : elle peut porter un bind, soit dans
sa propre sous-projection (`AQL::FIELDS`), soit dans un prédicat de définition. Et une relation
est projetée conditionnellement elle aussi — un skin peut l'écarter en entier — donc son bind
se retrouve orphelin exactement de la même façon. C'est pourquoi la découverte lit les quatre
sources, et pas seulement les deux arbres de projection.

## Sécurité

La condition d'un `Field::WHEN` est compilée **inline** ; celle d'un `Field::WHERE` peut en
plus **référencer un bind**. Les deux sont sûres par construction :

- Les **noms d'attributs** (opérandes de condition et `else` valué par attribut) sont
  validés par `assertAttributeName()` — tout caractère capable de s'échapper d'un accesseur
  `doc.<attr>` est rejeté par une `ValidationException`.
- Les **valeurs littérales** sont déclarées par le développeur dans la définition du champ
  (jamais une entrée de requête — celles-ci passent par des binds dans `?filter=`), inlinées
  et échappées par `aqlValue()`.
- Une **référence de bind** (`aqlBindRef('nom')`) n'inline rien : le **nom** est validé par
  `assertBindVariable()`, et seul le jeton `@nom` est émis. La **valeur** est fournie à la
  requête via `AQL::BINDS` — donc jamais concaténée dans le texte AQL, quel que soit son
  contenu.
- Le **contrôle d'autorisation** ne garde pas seulement le champ *porteur* de la condition
  (déjà couvert par son propre `Field::REQUIRES`) : les champs **lus** par la condition
  (`Field::WHEN` / `Field::WHERE`, et la branche `else` valuée par attribut) le sont aussi.
  Si l'un est masqué à la lecture (`Field::REQUIRES` refusé pour cet utilisateur), **tout le
  champ conditionnel est retiré** de la projection — sinon la présence/absence de sa valeur
  (ou la branche `else`) trahirait le champ masqué (oracle d'inférence). *Fail-open* : un
  champ lu **sans** `Field::REQUIRES`, absent de la projection, ou sans authorizer branché,
  laisse le champ conditionnel intact.

## AQL généré — référence

```
price : (TO_BOOL(doc.active) && LOWER(doc.status) == 'public') ? LOWER(TRIM(doc.price)) : doc.basePrice
        └─────────────── condition ───────────────┘            └──── then (+ALTERS) ───┘   └── else ──┘
```

Voir aussi : [Helpers AQL](helpers.md) · [La projection des champs](../projection.md).
