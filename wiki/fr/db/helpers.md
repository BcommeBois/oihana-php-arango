# Helpers AQL `db/helpers/`

Le dossier [`src/oihana/arango/db/helpers/`](../../../src/oihana/arango/db/helpers/) rassemble les fonctions standalone qui composent les **fragments de texte AQL** : encodage d'une valeur, construction d'un document inline, sérialisation d'expressions, sous-expressions des opérations de modification, et *field builders* pour les `RETURN { ... }`.

> Ne pas confondre avec deux autres dossiers homonymes :
>
> - [`db/operations/`](../../../src/oihana/arango/db/operations/) — opérations AQL complètes (`aqlFor`, `aqlFilter`, `aqlReturn`, ...), documentées en [Construire une requête AQL pas à pas](../aql/aql-building-queries.md).
> - [`db/functions/`](../../../src/oihana/arango/db/functions/) — fonctions AQL côté valeur (`CONCAT`, `LOWER`, `DATE_NOW`, ...), documentées dans les pages [Fonctions de chaînes](../aql/aql-functions-strings.md) et suivantes.
>
> Les helpers de cette page travaillent sur le **texte AQL** : ils produisent des chaînes prêtes à être injectées dans une requête.

## Catégories

Le dossier compte 32 fonctions, organisées en cinq catégories :

| Catégorie | Fonctions | Rôle |
|---|---|---|
| Encodage de valeurs | `aqlValue`, `aqlString`, `aqlExpression`, `aqlDocument`, `aqlArray`, `aqlSafeArray` | Transformer une valeur PHP en fragment AQL. |
| Composition de fragments | `aqlAssignments`, `aqlSerialize` | Sérialiser des paires *key/value*. |
| Sous-expressions CUD | `aqlInsertExpression`, `aqlUpdateExpression`, `aqlReplaceExpression`, `aqlUpsertExpression` | Construire le corps des opérations `INSERT` / `UPDATE` / `REPLACE` / `UPSERT`. |
| *Field builders* (`fields/`) | `aqlFields` + 12 `aqlField*` typés | Construire les `RETURN { key: doc.value, ... }`. |
| Texte cherché | `escapeLike`, `accentPattern` | Chercher un texte comme il est écrit, ou sans ses accents. |
| Introspection et projection | `isAQLExpression`, `isAQLFunction`, `isAQLId`, `isAQLString`, `isAttributeName`, `assertAttributeName`, `matchesSkin`, `resolveSkinFields`, `unknownOptions` | Détecter, valider et router. |

## Encodage de valeurs

### `aqlValue()` — la fondation

```php
function aqlValue( mixed $value , array $rawValues = [] ) : string
```

Transforme une valeur PHP en expression AQL. C'est la fonction la plus utilisée du dossier — toutes les autres en dépendent directement ou indirectement.

Pour les chaînes, la fonction tente d'abord une détection automatique : si la chaîne ressemble à une **expression AQL** (appel de fonction comme `CONCAT(...)`, référence document `doc.field`, *bind variable* `@var`, *document handle* `users/123`), elle est retournée telle quelle. Sinon, elle est échappée et entourée de *quotes* simples.

```php
use function oihana\arango\db\helpers\aqlValue ;

aqlValue( 'hello'       ) ;        // "'hello'"
aqlValue( 42            ) ;        // '42'
aqlValue( true          ) ;        // 'true'
aqlValue( null          ) ;        // 'null'
aqlValue( [1, 2, 3]     ) ;        // '[1,2,3]'

// Détection automatique
aqlValue( 'CONCAT("a","b")' ) ;    // 'CONCAT("a","b")' (raw)
aqlValue( 'doc.name'        ) ;    // 'doc.name'        (raw)
aqlValue( '@userId'         ) ;    // '@userId'         (raw)
aqlValue( 'users/123'       ) ;    // 'users/123'       (raw)
```

Le second paramètre `$rawValues` permet de forcer le traitement *raw* pour des chaînes qui passeraient sinon par l'échappement. Il liste des **valeurs** (chaînes exactes), pas des clés :

```php
aqlValue( 'my_variable' )                       ; // "'my_variable'" (quotée)
aqlValue( 'my_variable' , [ 'my_variable' ] )   ; // 'my_variable'   (raw, forcée)
```

> **Jamais pour une valeur qui vient de l'extérieur.** `ref/12` ou `www.exemple` ont la forme d'une référence, et `LENGTH(x)` celle d'un appel : ils sont lus comme du code. Une valeur reçue d'une requête, d'un formulaire ou d'un fichier passe par `aqlBind()`.

Un nombre à virgule est écrit avec tous ses chiffres (`1234567890.1234567`). Un nombre infini, ou `NAN`, n'a pas de forme en AQL : `UnsupportedOperationException`.

#### Ce que la détection ne reconnaît pas

**La situation.** Une valeur contient une sous-requête, ou un calcul : `(FOR x IN things RETURN x)`, `i + 1`. La détection ne reconnaît que des **atomes** — un appel qui commence par une fonction connue, `doc.champ`, `@bind`, `collection/clé`. Une expression composée ou une sous-requête entre parenthèses n'en fait pas partie : elle revient **entre guillemets**, comme un texte.

```php
aqlValue( '(FOR x IN things RETURN x)' ) ;   // "'(FOR x IN things RETURN x)'"  (quotée)
aqlValue( 'i + 1' ) ;                        // "'i + 1'"                       (quotée)
```

C'est voulu. Reconnaître `(FOR …` ferait d'un texte ordinaire du code — les mots-clés AQL sont insensibles à la casse, donc `(for sale)` passerait — et une sous-requête bien formée venue d'une **donnée** s'exécuterait. On déclare l'expression à la place : `$rawValues` ici, `AQL::RAW_KEYS` dans `aqlDocument()` (ci-dessous).

#### Ce que la détection prend pour un nombre

**La situation.** Une valeur est un code à zéros en tête, `'01000'`, ou un téléphone, `'0612345678'`. PHP les dit numériques ; AQL non — le serveur refuse un zéro en tête suivi d'un chiffre, et un point final (`'5.'`), par une erreur de syntaxe qui fait tomber **toute la requête**. Une chaîne numérique ne sort donc brute que si elle suit la grammaire des nombres AQL ; toute autre est mise entre guillemets.

```php
aqlValue( '01000' ) ;   // "'01000'"  ✓ une chaîne        (écrit 01000 auparavant : erreur de syntaxe)
aqlValue( '5.'    ) ;   // "'5.'"     ✓ une chaîne
aqlValue( '123'   ) ;   // '123'      brut : un nombre AQL
aqlValue( '+5'    ) ;   // '+5'       brut
aqlValue( '1e3'   ) ;   // '1e3'      brut
```

La frontière est celle du serveur, vérifiée contre lui sur toutes les chaînes numériques qu'une petite grammaire engendre (signes, zéros en tête, points, exposants, espaces).

Une chaîne qui **est** un nombre AQL est lue comme un nombre — le piège qui reste, sans erreur :

| Chaîne | Écrit | Le serveur lit… |
|---|---|---|
| `'123'` | `123` | un nombre : `FILTER doc.code == 123` ne trouve pas un `'123'` stocké, et `{_key:123}` est refusé |
| `'12.50'` | `12.50` | `12.5` |
| `'true'` / `'false'` | `true` | un booléen |
| `'12345678901234567890'` | idem | `1.2345678901234567e+19` (au-delà des entiers 64 bits, arrondi) |

Pour garder une telle valeur en chaîne, la déclarer avec `aqlString()` :

```php
aqlDocument( [ '_key' => '123' ] ) ;                // "{_key:123}"    ✗ un nombre, refusé comme clé
aqlDocument( [ '_key' => aqlString( '123' ) ] ) ;   // "{_key:'123'}"  ✓ une chaîne
```

Les tableaux associatifs sont délégués à `aqlDocument()`, les objets à `aqlDocument(get_object_vars(...))`, les tableaux indexés sont sérialisés en `[v1,v2,v3]`. Tout type non pris en charge lève `oihana\exceptions\UnsupportedOperationException`.

### `aqlString()` — un texte, toujours

```php
function aqlString( string $value ) : string
```

Écrit un texte entre apostrophes, et protège les siennes ainsi que ses barres obliques inverses. Contrairement à `aqlValue()`, rien n'est lu comme du code. Un texte déjà écrit en AQL (`isAQLString()`) revient tel quel.

```php
aqlString( "l'été"    ) ;   // 'l\'été'
aqlString( 'C:\new'   ) ;   // 'C:\\new'
aqlString( 'doc.name' ) ;   // 'doc.name'
aqlString( "'hello'"  ) ;   // 'hello'
```

### `aqlExpression()` — point d'entrée simplifié

```php
function aqlExpression( object|string|array|null $value ) : ?string
```

Variante allégée d'`aqlValue()` qui prend en charge trois cas : `null` retourne `null`, une chaîne est retournée telle quelle (jamais quotée), et un *array* ou un *object* est délégué à `aqlDocument()`. À utiliser quand on sait que la valeur est soit une expression AQL textuelle déjà formée, soit un document à sérialiser — pas un scalaire à échapper.

```php
use function oihana\arango\db\helpers\aqlExpression ;

aqlExpression( 'FOR u IN users RETURN u'   ) ;     // 'FOR u IN users RETURN u'
aqlExpression( [ 'name' => 'John' ]        ) ;     // "{name:'John'}"
aqlExpression( null                        ) ;     // null
```

### `aqlDocument()` — construire un document AQL

```php
function aqlDocument
(
    object|array|string|null $keyValues = []   ,
    array                    $options   = []
) : string
```

Construit une expression de type document inline `{key:value,...}`. Accepte un *array* associatif, un *array* indexé de paires `[key, value]`, un objet, une chaîne (placée telle quelle entre accolades), ou `null` (retourne `'{}'`).

Trois options :

- `AQL::USE_SPACE` *(bool)* — ajoute des espaces autour des accolades et après les virgules (lisibilité des requêtes longues).
- `AQL::RAW_KEYS` *(array)* — liste de **clés** dont la valeur reste brute (pas d'échappement, pas de *quotes*). La clé elle-même reste échappée si ce n'est pas un identifiant. Premier niveau seulement.
- `AQL::RAW_VALUES` *(array)* — liste de **valeurs** (chaînes exactes) qui restent brutes partout où elles apparaissent, sous-documents compris. Elle ne correspond jamais à une clé.

```php
use function oihana\arango\db\helpers\aqlDocument ;
use oihana\arango\db\enums\AQL ;

aqlDocument( [ '_from' => 'u._id' , '_to' => 'p._id' ] ) ;
// "{_from:u._id,_to:p._id}"

aqlDocument
(
    [ '_key' => 'CONCAT("u_", i)' , 'name' => 'test' ] ,
    [ AQL::USE_SPACE => true ]
) ;
// "{ _key:CONCAT(\"u_\", i), name:'test' }"  (appel de fonction connue : détecté, aucune option)

aqlDocument( [ 'user' => [ 'name' => 'Eka' , 'age' => 47 ] , 'active' => true ] ) ;
// "{user:{name:'Eka',age:47},active:true}"
```

Les clés sont validées : seules celles qui matchent `/^[a-zA-Z_]\w*$/` sont laissées telles quelles, les autres sont quotées et échappées.

#### `RAW_KEYS` ou `RAW_VALUES`

**La situation.** Un document porte une sous-requête sous `items` : la détection ne la reconnaît pas (voir [`aqlValue()`](#ce-que-la-détection-ne-reconnaît-pas)), il faut donc la déclarer. `RAW_KEYS` nomme la **clé** ; `RAW_VALUES` nomme la **valeur** elle-même — une clé listée dans `RAW_VALUES` n'a aucun effet.

```php
$doc = [ 'items' => '(FOR x IN things RETURN x)' ] ;

aqlDocument( $doc ) ;                                           // "{items:'(FOR x IN things RETURN x)'}"  ✗ quotée, une chaîne
aqlDocument( $doc , [ AQL::RAW_KEYS   => [ 'items' ] ] ) ;      // "{items:(FOR x IN things RETURN x)}"    ✓ la sous-requête
aqlDocument( $doc , [ AQL::RAW_VALUES => [ 'items' ] ] ) ;      // "{items:'(FOR x IN things RETURN x)'}"  ✗ 'items' est une clé, pas une valeur
aqlDocument( $doc , [ AQL::RAW_VALUES => [ '(FOR x IN things RETURN x)' ] ] ) ; // "{items:(FOR x IN things RETURN x)}" ✓
```

Préférer `RAW_KEYS` : il dit *où* est le code. `RAW_VALUES` dit *quel* est le code, et descend aussi dans les sous-documents — toute occurrence de cette chaîne exacte sort brute.

> **Opérations d'écriture.** `aqlInsert()`, `aqlUpdate()` et `aqlReplace()` recopient `AQL::DOC` / `AQL::WITH` tels quels et ne lisent aucune de ces options : construire le document avec `aqlDocument()` d'abord.

### `aqlArray()` et `aqlSafeArray()`

```php
function aqlArray    ( mixed  $value = null                         ) : string
function aqlSafeArray( string $path , ?string $default = '[]'      ) : string
```

`aqlArray()` produit une expression de tableau AQL à partir d'une valeur PHP : un *array* est JSON-encodé, une chaîne est retournée telle quelle (supposée être une référence AQL `doc.items`), un objet est *casté* en *array*, tout autre type retourne `[]`.

`aqlSafeArray()` produit une expression défensive qui garantit qu'un accès à un champ tableau retourne au moins le `$default` (`[]` par défaut) si le champ n'est pas un tableau côté serveur. Utile pour les projections sur des champs optionnels.

```php
use function oihana\arango\db\helpers\aqlArray ;
use function oihana\arango\db\helpers\aqlSafeArray ;

aqlArray( [ 1 , 2 , 3 ]  ) ;        // '[1,2,3]'
aqlArray( 'doc.items'    ) ;        // 'doc.items'
aqlArray( null           ) ;        // '[]'

aqlSafeArray( 'doc.offers' ) ;      // expression défensive sur doc.offers
```

## Composition de fragments

### `aqlAssignments()`

```php
function aqlAssignments
(
    ?array $assignments = []   ,
    string $separator   = ', '
) : string
```

Sérialise un tableau associatif en une liste d'affectations `key = value` séparées. Utilisé par `aqlCollect()` et `aqlWindow()`, pour les variables de groupe et les agrégats. Chaque clé est un nom de variable, écrit tel quel dans la requête : elle passe par [`assertVariableName()`](#garde-des-noms-de-variables--isvariablename--assertvariablename).

### `aqlSerialize()`

```php
function aqlSerialize( mixed $value , bool $topLevel = true ) : string
```

Sérialiseur générique récursif. Convertit une valeur arbitraire (scalaire, *array*, objet) en fragment AQL en délégant aux helpers spécialisés selon le type rencontré. Le paramètre `$topLevel` contrôle si la valeur racine doit être encapsulée (utile pour la récursion interne).

## Sous-expressions des opérations CUD

Quatre fonctions construisent le **corps** d'une opération de modification AQL. Elles consomment toutes un tableau `$init` aux clés `AQL::*` (collection, document, options, etc.) et retournent la sous-expression textuelle correspondante.

| Fonction | Signature | Produit |
|---|---|---|
| `aqlInsertExpression` | `(array $init = []) : string` | `INSERT { ... } INTO collection [OPTIONS { ... }]` |
| `aqlUpdateExpression` | `(array $init = []) : string` | `UPDATE key WITH { ... } IN collection [OPTIONS { ... }]` |
| `aqlReplaceExpression` | `(array $init = []) : string` | `REPLACE key WITH { ... } IN collection [OPTIONS { ... }]` |
| `aqlUpsertExpression` | `(array $init = []) : string` | `UPSERT { ... } INSERT { ... } UPDATE { ... } IN collection [OPTIONS { ... }]` |

Ces fonctions sont consommées par les *traits* CRUD des modèles (`DocumentsInsertTrait`, `DocumentsUpdateTrait`, ...) — en usage direct dans une requête custom, on les appelle rarement.

## *Field builders* — sous-dossier `fields/`

Le sous-dossier [`fields/`](../../../src/oihana/arango/db/helpers/fields/) contient 12 *builders* qui produisent les sous-expressions `key: doc.value` typées d'un `RETURN { ... }`. Chacun prend en charge un type de champ et applique la projection appropriée (cast, accès, transformation).

### Point d'entrée — `aqlFields()`

```php
function aqlFields
(
    ?array              $fields    = null      ,
    string              $docRef    = AQL::DOC  ,
    ?ContainerInterface $container = null
) : string
```

Compose une expression `RETURN { ... }` complète à partir d'un tableau de définitions de champs. Chaque définition est routée vers le *field builder* approprié selon son `Field::FILTER`. Le `$docRef` est l'alias du document dans la requête (par défaut `doc`). Le `$container` est utilisé par certains *builders* qui ont besoin de résoudre une dépendance (par exemple `aqlFieldUrl` pour le *base URL*).

### Catalogue des 12 *field builders*

| *Builder* | Filter associé | Rôle |
|---|---|---|
| `aqlFieldDefault` | `Filter::DEFAULT` | Référence simple `key: doc.keyName`. Porte aussi `Filter::ID`, dont la source par défaut est `_key` — la clé du document projetée sous un nom public, **telle quelle** : c'est une chaîne, jamais convertie. |
| `aqlFieldBool` | `Filter::BOOL` | Cast booléen `key: TO_BOOL(doc.x)`, avec une garde optionnelle `Field::NULLABLE` pour qu'un attribut absent rende `null` plutôt que `false`. |
| `aqlFieldNumber` | `Filter::NUMBER` | Cast numérique `key: TO_NUMBER(doc.x)`, avec une garde optionnelle `Field::NULLABLE` pour qu'un attribut absent rende `null` plutôt que `0`. |
| `aqlFieldDateTime` | `Filter::DATETIME` | Cast date ISO 8601. |
| `aqlFieldArray` | `Filter::ARRAY` | Champ tableau défensif. |
| `aqlFieldArrayCount` | `Filter::ARRAY_COUNT` | Nombre d'éléments du tableau. |
| `aqlFieldArrayFirst` | `Filter::ARRAY_FIRST` | Premier élément du tableau. |
| `aqlFieldDocument` | `Filter::DOCUMENT` | Document imbriqué (avec sous-projection). |
| `aqlFieldObject` | `Filter::EDGE`, `Filter::JOIN` | Objet ou premier élément d'un tableau. |
| — | `Filter::DISTANCE` | Écrit `key: distance`, la variable `distance` de la requête. À une requête écrite à la main de la déclarer (`LET distance = DISTANCE( … )`) : aucune lecture d'un modèle ne le fait, et sa requête échouerait. |
| `aqlFieldMap` | `Filter::MAP` | Mapping d'un tableau vers des documents structurés. |
| `aqlFieldTranslate` | `Filter::TRANSLATE` | Champ traduit (sélection de la *locale* courante), gardé par `IS_OBJECT()` — voir plus bas. |
| `aqlFieldUrl` | `Filter::URL` | URL d'un document avec *placeholders* dynamiques (et routage par type optionnel). |

Exemple minimal du *builder* le plus simple :

```php
use function oihana\arango\db\helpers\fields\aqlFieldDefault ;

aqlFieldDefault( 'name'   , 'doc'          ) ;    // "name: doc.name"
aqlFieldDefault( 'userId' , 'doc' , 'id' ) ;      // "userId: doc.id"
```

En usage normal, on n'appelle pas ces *builders* directement : on déclare un modèle `Documents` avec des `Field::FILTER` typés et `aqlFields()` route automatiquement.

### Options par champ

En plus de `Field::FILTER`, chaque définition de champ accepte des options :

| Option | Effet | Exemple de sortie |
|---|---|---|
| `Field::NAME` | Alias : la clé de sortie diffère de l'attribut source | `slug:doc.title` |
| `Field::ALTERS` | Chaîne de transformation `alt` appliquée à la valeur projetée | `name:LOWER(TRIM(doc.name))` |
| `Field::QUOTED` | Étiquette de sortie entre guillemets (clés à caractères spéciaux) | `` "my-key":doc.`my-key` `` |
| `Field::UNIQUE` | Nomme la variable `LET` à laquelle une **relation** est liée. Déclaré, il est honoré et **stable** ; absent, un nom aléatoire est engendré (`author_e1626906831`) et rien d'autre dans la requête ne peut le désigner. Deux champs ne peuvent pas partager un nom — le doublon est refusé. | `LET authorRef = ( … )` |
| `Field::REQUIRES` | Sujet(s) de permission : le champ est retiré si l'autorisation est refusée | — |
| `Field::SCOPE` | Source de projection dans une sous-requête d'edge : `Scope::VERTEX` (défaut) ou `Scope::EDGE` (la métadonnée de la relation) | `since:DATE_ISO8601(e.created)` |
| `Field::WHEN` / `Field::ELSE` | Valeur conditionnelle : ne projeter le champ que si une condition tient, sinon repli. Voir [Champs conditionnels](conditional-fields.md). | `price:doc.visibility == 'public' ? doc.price : null` |
| `Field::NULLABLE` | Sur un `Filter::DOCUMENT` : rendre `null` quand la source est absente, au lieu d'un objet reconstruit à partir de rien. Voir [Garder un sous-document](conditional-fields.md#garder-un-sous-document--fieldnullable). | `thing:IS_OBJECT(doc.thing) ? { … } : null` |

> `Field::QUOTED` met des guillemets **uniquement sur l'étiquette** de sortie et accède à l'attribut en **backticks** (`` doc.`my-key` ``) — la forme AQL valide pour un attribut à caractères spéciaux (`doc."my-key"` est invalide et rejeté par ArangoDB). Un `Field::NAME` fournit alors la source : seule l'étiquette est quotée (`"slug":doc.title`).

Exemples travaillés :

```php
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use function oihana\arango\db\helpers\aqlFields ;

// Projection par défaut
aqlFields([ 'name' => [] ]);
// name:doc.name

// Plusieurs champs typés (séparés par ', ')
aqlFields([
    'name'   => [] ,
    'price'  => [ Field::FILTER => Filter::NUMBER ] ,
    'active' => [ Field::FILTER => Filter::BOOL ] ,
]);
// name:doc.name, price:TO_NUMBER(doc.price), active:TO_BOOL(doc.active)

// Référence document personnalisée (sous-requête edge/join)
aqlFields([ 'tags' => [ Field::FILTER => Filter::ARRAY ] ], 'edge');
// tags:IS_ARRAY(edge.tags) ? edge.tags : []

// Alias de clé (Field::NAME)
aqlFields([ 'slug' => [ Field::NAME => 'title' ] ]);
// slug:doc.title

// Transformation de sortie (Field::ALTERS)
aqlFields([ 'name' => [ Field::ALTERS => [ 'trim' , 'lower' ] ] ]);
// name:LOWER(TRIM(doc.name))

// Clé à caractères spéciaux (étiquette quotée, attribut en backticks)
aqlFields([ 'my-key' => [ Field::QUOTED => true ] ]);
// "my-key":doc.`my-key`
```

### Champs traduits — `Filter::TRANSLATE`

Un champ `Filter::TRANSLATE` lit un **document de traductions** (`{ fr: …, en: … }`) et rend
celle qui correspond à la langue de la requête, prise dans `Arango::LANG`. Sans langue
déclarée, il retombe sur le champ brut.

```php
aqlFields([ 'title' => [ Field::FILTER => Filter::TRANSLATE ] ], 'doc', null, [ Arango::LANG => 'fr' ]);
// title:IS_OBJECT(doc.title) ? TRANSLATE("fr",doc.title,"") : null

aqlFields([ 'title' => [ Field::FILTER => Filter::TRANSLATE ] ], 'doc');   // sans langue
// title:doc.title
```

**Pourquoi la garde `IS_OBJECT()`.** `TRANSLATE()` cherche la langue *dans un document* : son
deuxième argument doit donc en être un. Passez-lui autre chose — un attribut absent, ou une
chaîne héritée d'un enregistrement écrit avant l'i18n — il rend `null` **et lève un
avertissement AQL** (`1542`), une fois par ligne concernée. Cet avertissement n'est pas
cosmétique : une requête lancée avec l'option de curseur `failOnWarning` **échoue purement et
simplement**, si bien qu'un seul document non traduit pouvait casser une liste entière. La
garde pose la question d'abord et rend exactement le même `null`, donc **aucune valeur
projetée ne change** — mesuré sur un vrai serveur :

| Stocké | Projeté | Avertissement (avant la garde) |
|---|---|---|
| `{ "fr": "Bonjour", "en": "Hello" }` | `"Bonjour"` | — |
| `{ "en": "Hi" }` — pas de français | `""` | — |
| aucun attribut | `null` | ⚠ levé |
| `"plain"` — pas un document | `null` | ⚠ levé |

> ⚠ **Deux façons de dire « pas de texte », deux valeurs.** Relisez la deuxième ligne : un
> document qui *a* l'attribut mais pas la langue demandée rend la **chaîne vide**, pas `null`
> — c'est le troisième argument `""` de `TRANSLATE()`. La garde n'y touche pas. Un
> consommateur qui teste la vacuité doit accepter les deux (`!valeur` les couvre,
> `valeur === null` non).

### Champs URL — `Filter::URL`

Un champ `Filter::URL` construit une URL complète `CONCAT(<chemin>, '/', doc._key)`. Le
chemin (`Field::PATH`) est résolu **au moment de la construction**, côté PHP : les
*placeholders* `{param}` sont remplacés depuis `Arango::ARGS` et l'*URL de base* (résolue
depuis le conteneur) est préfixée — le même chemin s'applique donc à tous les documents.

```php
aqlFields([ 'url' => [ Field::FILTER => Filter::URL , Field::PATH => '/places' ] ], 'doc', $container);
// url:CONCAT('https://base.url/places','/',doc._key)
```

**Routage par type — `Field::PATHS`.** Lorsque la route dépend du type du document,
déclarez une *map* `Field::PATHS` `'<valeur discriminante>' => '<route>'`. Le chemin est
alors choisi **à l'exécution** via la fonction AQL `TRANSLATE()` sur un attribut
discriminant — par défaut `Schema::ADDITIONAL_TYPE`, surchargeable avec `Field::PROPERTY`.
`Field::PATH` devient la route de repli **obligatoire** pour les documents dont le type
n'est pas dans la *map* (elle est émise comme troisième argument de `TRANSLATE()`, de sorte
qu'un type non mappé ne laisse jamais fuiter le discriminant brut dans l'URL).

```php
aqlFields([ 'url' =>
[
    Field::FILTER   => Filter::URL ,
    Field::PATH     => '/thing' ,                              // repli (obligatoire avec PATHS)
    Field::PATHS    => [ 'Place' => '/places' , 'Person' => '/people' ] ,
    Field::PROPERTY => Schema::ADDITIONAL_TYPE ,               // optionnel, c'est la valeur par défaut
]], 'doc');
// url:CONCAT(TRANSLATE(doc.additionalType,{Place:'/places',Person:'/people'},'/thing'),'/',doc._key)
```

> Les *placeholders* et l'*URL de base* sont appliqués à **chaque** branche comme au repli.
> Déclarer `Field::PATHS` **sans** repli `Field::PATH` (ou avec une *map* vide / non associative)
> lève une `UnsupportedOperationException` au build ; l'attribut discriminant est validé par
> `assertAttributeName` (garde anti-injection).

**Une fin après la clé — `Field::SUFFIX`.** L'adresse se termine par la clé du document.
`Field::SUFFIX` écrit une fin fixe après elle — l'adresse d'une sous-ressource du document —,
sur la route simple comme sur la route à discriminant :

```php
aqlFields([ 'contentUrl' => [ Field::FILTER => Filter::URL , Field::PATH => '/medias' , Field::SUFFIX => '/content' ] ], 'doc');
// contentUrl:CONCAT('/medias','/',doc._key,'/content')
```

> La fin commence par `/`, comme une fin de chemin : c'est aussi ce qui la garde entre
> guillemets dans l'AQL (`files/raw` a la forme d'un identifiant de document et serait écrit
> tel quel). Une fin qui n'est pas une chaîne, ou qui ne commence pas par `/`, lève une
> `UnsupportedOperationException` au build. Vide ou absente, rien n'est écrit après la clé.

**S'abstenir — `Field::WHEN`.** AQL ignore les arguments nuls d'un `CONCAT()` : un document
sans clé ne rend donc pas une URL `null`, il rend une adresse tronquée
(`https://base.url/places/`). Une condition optionnelle garde l'expression entière, sur la
route simple comme sur la route à discriminant :

```php
aqlFields([ 'url' => [ Field::FILTER => Filter::URL , Field::PATH => '/places' , Field::WHEN => [ '_key' ] ] ], 'doc');
// url:TO_BOOL(doc._key) ? CONCAT('/places','/',doc._key) : null
```

Voir [Le lien, seulement s'il y a une clé](conditional-fields.md#le-lien-seulement-sil-y-a-une-clé--fieldwhen-sur-un-filterurl).

## Introspection AQL

Quatre prédicats permettent de classifier une chaîne :

| Fonction | Signature | Vrai si... |
|---|---|---|
| `isAQLExpression` | `(mixed $value) : bool` | La chaîne ressemble à une expression AQL (fonction, référence doc, bind, *handle*). Des atomes seulement : une expression composée ou une sous-requête n'est jamais reconnue ([pourquoi](#ce-que-la-détection-ne-reconnaît-pas)). |
| `isAQLFunction` | `(string $expression) : bool` | La chaîne est un appel de fonction AQL valide et reconnu (`COUNT(doc)`, `DATE_NOW()`, ...). |
| `isAQLId` | `(mixed $value) : bool` | La chaîne respecte le format *document handle* `collection/key`. |
| `isAttributeName` | `(mixed $value) : bool` | La chaîne est un nom d'attribut sûr — un ou plusieurs segments identifiant séparés par des points (`value`, `_key`, `breeding.alternateName`). |

Les trois premiers prédicats sont consommés en interne par `aqlValue()` pour décider d'échapper ou non une chaîne. Ils sont publics pour les cas où l'on a besoin de la même heuristique côté validation custom.

### Texte cherché — `escapeLike` et `accentPattern`

`escapeLike( string $text ) : string` fait précéder `%`, `_` et `\` d'un `\`, pour que `LIKE` cherche un texte comme il est écrit. Le texte est fait pour être lié.

```php
use function oihana\arango\db\helpers\escapeLike;

$bind = '%' . escapeLike( 'plan_a' ) . '%' ; // %plan\_a%
```

`accentPattern( string $text ) : string` écrit le motif qui trouve un texte sans regarder ses accents, pour un `REGEX_TEST` qui ignore les majuscules. Chaque lettre devient la liste de ses variantes, et les autres signes sont cherchés comme ils sont écrits. Le motif est fait pour être lié.

```php
use function oihana\arango\db\functions\strings\regexTest;
use function oihana\arango\db\helpers\accentPattern;

$binds[ 'word' ] = accentPattern( 'chene' ) ;

regexTest( 'doc.name' , '@word' , caseInsensitive: true ) ; // REGEX_TEST(doc.name,@word,true) : trouve « Chêne »
```

### Garde anti-injection — `isAttributeName` / `assertAttributeName`

Une **valeur** non fiable est toujours placée derrière un *bind* (voir [Bind variables](binds.md)), donc jamais injectable. Mais un **nom d'attribut** (clé) issu d'une entrée utilisateur et concaténé dans un accesseur `doc.<nom>` ne peut **pas** être un *bind* : c'est un identifiant, pas une valeur. C'est le rôle de cette paire (le pendant, pour les attributs, de `isBindVariable` / `assertBindVariable`) :

| Fonction | Signature | Rôle |
|---|---|---|
| `isAttributeName` | `(mixed $value) : bool` | Prédicat : `true` si la chaîne est un nom (ou chemin pointé) d'attribut sûr. |
| `assertAttributeName` | `(mixed $value, bool $fromRequest = false) : void` | Lève `ValidationException` si le nom n'est pas sûr — une `RequestValidationException` (`400`) quand le nom vient de la requête. |

Le motif accepté est `^[a-zA-Z_][a-zA-Z0-9_]*(\.[a-zA-Z_][a-zA-Z0-9_]*)*$` : tout caractère capable de s'échapper d'un chemin d'attribut (espace, `(`, `||`, `"`, `;`, `-`, ...) est rejeté.

```php
use function oihana\arango\db\helpers\assertAttributeName;

assertAttributeName( 'breeding.alternateName' ); // ok (chemin imbriqué)
assertAttributeName( 'a || 1==1' );              // throws ValidationException
```

Utilisé par les facettes complexes (`Facet::ARRAY_COMPLEX`, `Facet::EDGE_COMPLEX`, `Facet::JOIN_COMPLEX`) pour valider les **noms de sous-champs** qu'elles déclarent dans `AQL::FIELDS` avant de les concaténer dans la requête ; tout autre nom de `?facets=` est refusé avant cela. Voir [Facettes](facets.md).

### Garde des noms de variables — `isVariableName` / `assertVariableName`

Le pendant **variable** de la paire ci-dessus, et non interchangeable avec elle.
Un nom d'attribut peut être un *chemin* (`address.city`) ; un nom de variable,
non — `LET address.city = …` est une erreur de syntaxe. Tout ce qui est
interpolé comme identifiant de `LET`, de `COLLECT` ou de `WINDOW` (le
`Field::UNIQUE` d'une relation projetée, les noms de `?group=`) passe par
celle-ci.

| Fonction | Signature | Rôle |
|---|---|---|
| `isVariableName` | `(mixed $value) : bool` | Prédicat : `true` quand la chaîne est un identifiant unique et bien formé. |
| `assertVariableName` | `(mixed $value, bool $fromRequest = false) : void` | Lève une `ValidationException` nommant ce qui a été écrit et ce qui est attendu — une `RequestValidationException` (`400`) quand le nom vient de la requête. |

Le motif accepté est `^[a-zA-Z_][a-zA-Z0-9_]*$` — celui des attributs **sans** la
continuation pointée.

```php
use function oihana\arango\db\helpers\assertVariableName;

assertVariableName( 'authorRef'    ) ; // ok
assertVariableName( 'address.city' ) ; // lève — un chemin, pas un identifiant
```

> ⚠ **Deux échecs que cette garde ne peut pas voir**, parce qu'ils ne relèvent
> pas de la forme : un **mot-clé AQL** (`LET`, `RETURN`, …) et un nom **déjà
> lié** dans la requête (`doc` au premier chef) sont tous deux des identifiants
> bien formés. ArangoDB les refuse bruyamment dès la première requête —
> `syntax error … expecting identifier`, et `variable 'doc' is assigned multiple
> times` — donc ils se voient tout de suite au lieu de corrompre un résultat.
> Recopier ici la liste des mots-clés du serveur ne serait qu'une copie à tenir
> à jour.

## Helpers de projection par *skin*

Deux fonctions liées au système de projection par *skin* (couvert en détail dans [La projection des champs](../projection.md)) :

| Fonction | Signature | Rôle |
|---|---|---|
| `matchesSkin` | `(mixed $skins, ?string $currentSkin) : bool` | Évalue un marqueur `Field::SKINS` contre le *skin* de la requête. |
| `resolveSkinFields` | `(array $definition, ?string $skin) : mixed` | Sélectionne la projection à utiliser pour une définition d'*edge* ou de *join*, en fonction du *skin* courant (`AQL::SKIN_FIELDS` puis `AQL::FIELDS`). |

Ces deux fonctions ne sont presque jamais appelées directement par le code applicatif — elles sont consommées en interne par `FieldsTrait::filterFieldsBySkin` et `buildVariables`. Documentées ici par cohérence du catalogue.

## Voir aussi

- [Bind variables `db/binds/`](binds.md) — placer les valeurs réelles produites par `aqlValue()` derrière des *placeholders* sûrs.
- [Construire une requête AQL pas à pas](../aql/aql-building-queries.md) — assembler ces helpers avec les opérations AQL.
- [La projection des champs](../projection.md) — `matchesSkin` et `resolveSkinFields` en contexte.
- [Documentation officielle AQL — fundamentals](https://docs.arangodb.com/stable/aql/fundamentals/).
