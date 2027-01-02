# Payloads

## Qu'est-ce qu'un *payload* ?

Quand un client envoie une requête HTTP qui crée ou modifie une ressource — typiquement un `POST`, un `PATCH` ou un `PUT` — il transporte les nouvelles données dans le **corps** (*body*) de la requête, le plus souvent au format JSON. On appelle ce contenu le **payload**, littéralement « charge utile » : c'est la donnée applicative à proprement parler, à distinguer des *headers* (métadonnées de transport, authentification) et des paramètres d'URL (`?filter=...&limit=...`).

Exemple concret. Pour créer un rôle dans l'API, le client envoie :

```http
POST /roles HTTP/1.1
Content-Type: application/json
Authorization: Bearer <token>

{
    "name": "editor",
    "description": { "fr": "Éditeur", "en": "Editor" },
    "color": "#3498db",
    "level": 50
}
```

Le bloc JSON de fin est le *payload*. Pour le serveur, ce n'est **qu'un tableau associatif brut** : aucun champ n'est garanti présent, aucune valeur n'est typée, et un client malveillant ou simplement bogué peut envoyer n'importe quoi (`{ "system": true }`, un nombre dans `name`, une chaîne plate dans `description`...).

## Pourquoi une couche dédiée

Avant qu'un *payload* puisse être passé au [modèle `Documents`](../models.md) pour insertion ou mise à jour en base, il faut le **discipliner** :

1. **Whitelist** — n'accepter que les champs explicitement autorisés pour la collection cible. Tout le reste est silencieusement ignoré (sécurité contre l'injection de champ : un client ne doit pas pouvoir écrire dans `_key`, `system`, `internalNotes`...).
2. **Typage** — convertir une valeur HTTP (toujours chaîne ou tableau JSON) en type PHP / AQL natif : `int`, `bool`, `array`, ou un objet `i18n` typé.
3. **Transformation** — appliquer des valeurs par défaut (`level: 0` si absent), des valeurs forcées (`system: false` quoi que dise le body), des fonctions de normalisation (lowercase, *trim*, génération de `_key`...).

Tant qu'on écrit ces trois choses en code impératif éparpillé dans chaque contrôleur, on a deux problèmes : c'est verbeux, et c'est facile d'oublier une étape sur un endpoint nouvellement ajouté. Le framework `oihana/php-arango` les regroupe en une **structure déclarative** unique — un tableau PHP — dans la définition DI du contrôleur. Toute la mécanique d'extraction, validation de forme, typage et transformation tourne automatiquement à partir de cette déclaration.

## De quoi parle cette page

Toute la mécanique vit dans [`PayloadsTrait`](../../../src/oihana/arango/controllers/traits/PayloadsTrait.php), consommé par `DocumentsController`, `EdgesController` et `PropertyController`. La configuration applicative se fait via la clé [`Arango::PAYLOAD`](../enums.md#aql) dans la définition DI du contrôleur.

Ce qu'on documente ici :

- Le **format** de la clé `Arango::PAYLOAD` (structure par méthode HTTP, options par champ).
- Le **catalogue des types** acceptés par les champs (`AQLType`).
- Le **cycle de vie** complet, du *body* brut au document prêt à insérer.
- Les **pièges** récurrents (`COMPRESS` pour PATCH, `VALUE` vs `DEFAULT`, validation i18n).

Pour la **validation des valeurs** au sens contraintes métier (regex, longueur min/max, *required*), voir [Rules](rules.md) — c'est une couche distincte qui s'applique **après** la préparation du payload.

## Vue d'ensemble du cycle

```
HTTP body
  → enforceI18nShape($init)                       (422 si un champ i18n est une string plate)
  → preparePayload($init, &$relations)            extraction + typage + alter
  → validator->validate($payload, $rules)         (cf. rules.md — 422 si invalide)
  → beforeModelCall($request, &$init)             hook utilisateur
  → model->insert/update($payload, $relations)    écriture AQL
  → afterModelCall($request, &$init, &$result)    hook utilisateur
  → response                                       sérialisation finale
```

Cette page couvre les **deux premières étapes** (`enforceI18nShape` et `preparePayload`). La validation par `rules` est documentée en [Rules](rules.md), les hooks et les *skins* dans [README](README.md) et [Skins](skins.md).

## Format de définition `Arango::PAYLOAD`

La clé `Arango::PAYLOAD` accepte un tableau **double-indexé** : par méthode HTTP, puis par nom de champ.

```php
Arango::PAYLOAD =>
[
    Arango::COMPRESS => [ HttpMethod::PATCH ] ,     // option globale (cf. plus bas)

    HttpMethod::ALL  => [ /* champs partagés par toutes les méthodes */ ] ,
    HttpMethod::POST => [ /* champs ajoutés / surchargés en POST  */ ] ,
    HttpMethod::PATCH => [ /* champs ajoutés / surchargés en PATCH */ ] ,
    HttpMethod::PUT   => [ /* champs ajoutés / surchargés en PUT   */ ] ,
] ,
```

**Règle de fusion** : pour une requête `POST`, le framework concatène `ALL` et `POST` via `array_merge` — les clés définies dans `POST` **remplacent** celles définies dans `ALL`. Idem pour `PATCH` et `PUT`.

### Seul le corps est lu

Une écriture ne lit ses champs que dans le **corps** de la requête. Un champ donné dans l'URL est ignoré, sans erreur, comme un champ non déclaré :

```http
PATCH /books/12?pages=900

{ "title": "Atlas" }
```

Le titre change, le nombre de pages ne change pas. La règle vaut pour `POST`, `PATCH` et `PUT`, pour les relations (`EDGE`) et pour les champs d'un payload imbriqué, quelle que soit la valeur de `ControllerParam::PARAMS_STRATEGY`.

Un type personnalisé, c'est-à-dire une méthode du contrôleur, reçoit la requête entière : c'est à lui de ne lire que le corps.

### Un verbe non déclaré est refusé

Seuls les champs déclarés sont pris. Ce qui se passe quand le payload ne dit rien, ou presque :

| `Arango::PAYLOAD` | `DocumentsController` | `EdgesController` |
|---|---|---|
| déclare le verbe, ou `HttpMethod::ALL` | les champs déclarés, et eux seuls | idem |
| déclare le verbe avec une liste vide (`HttpMethod::PATCH => []`) | le verbe est ouvert, aucun champ n'est pris | idem |
| déclare d'autres verbes, mais pas celui de la requête | **`405`**, rien n'est écrit | idem |
| absent, vide, ou réduit à `Arango::COMPRESS` | **tout le corps est pris** | **le corps est ignoré** |

Le `405` évite deux pièges : prendre tout le corps enregistrerait des champs que les autres verbes filtrent, et ne rien prendre viderait le document d'un `PUT`.

> ⚠ Un `DocumentsController` sans payload enregistre tout ce que le client envoie. Déclarez toujours `Arango::PAYLOAD` sur une route d'écriture.
>
> Une seule exception : un `POST` sans payload ignore la date `created` du corps, et le document porte la date du jour. Pour laisser le client la choisir, déclarez `created` dans le payload.

### Forme courte vs forme étendue

Pour un champ qui se contente d'un type, on écrit le type AQL directement :

```php
HttpMethod::ALL => [
    Prop::NAME  => AQLType::STRING ,
    Prop::EMAIL => AQLType::STRING ,
] ,
```

Pour un champ qui a besoin d'options supplémentaires (`DEFAULT`, `VALUE`, `ALTER`, `PAYLOAD`, ...), on passe à la forme tableau :

```php
HttpMethod::POST => [
    Prop::LEVEL  => [ Arango::TYPE => AQLType::INT , Arango::DEFAULT => 0 ] ,
    Prop::SYSTEM => [ Arango::VALUE => false ] ,    // valeur forcée — body ignoré
] ,
```

## Catalogue `AQLType`

L'enum [`AQLType`](../../../src/oihana/arango/controllers/enums/AQLType.php) déclare les types reconnus par `preparePayload`. Le type contrôle deux choses : l'extraction (quel `getParam*()` HTTP appeler) et le typage côté payload de sortie.

| `AQLType::*` | Sémantique | Extracteur HTTP utilisé |
|---|---|---|
| `STRING` | Chaîne de caractères | `getParamString` |
| `INT` | Entier | `getParamInt` |
| `INT_WITH_RANGE` | Entier borné par `MIN_RANGE` / `MAX_RANGE` | `getParamInt` + clamp |
| `FLOAT` | Réel | `getParamFloat` |
| `FLOAT_WITH_RANGE` | Réel borné | `getParamFloat` + clamp |
| `BOOL` | Booléen | `getParamBool` |
| `NULL` | `null` forcé | — |
| `DATE` | ISO 8601 | `getParamString` + validation date |
| `ARRAY` | Tableau plat | `getParamArray` |
| `OBJECT` | Objet libre (associatif) | `getParamArray` |
| `I18N` | Objet i18n typé (`{ fr: ... , en: ... }`) | `getParamArray` + `filterLanguages` |
| `PAYLOAD` | Sous-payload imbriqué (récursif) | `generatePayload` |
| `EDGE` | Référence à un vertex — stocké dans `$relations`, pas dans le payload | extracteur d'`_id`/`_key` |
| `JOIN` | Référence simple à un autre document | similaire à `EDGE` |
| `JOINS` | Tableau de références | similaire à `EDGE` (multiple) |
| `DOCUMENT` | Document complet imbriqué | recursive |
| `MODEL` | Délégué à un modèle nommé | resolve depuis le conteneur DI |
| `PATH` | Chemin AQL `<collection>/<key>` | validation handle |

> Note : l'enum vit sous `oihana\arango\controllers\enums\AQLType` (pas dans `db/enums/`). Ne pas confondre avec `Arango::TYPE` (la **clé de configuration** dans la définition de champ) qui *contient* une valeur `AQLType`.

## Clés de définition de champ

Quand un champ a besoin de plus que son type, on passe en forme tableau avec ces clés :

| Clé | Type | Rôle |
|---|---|---|
| `Arango::TYPE` | `AQLType::*` | Type du champ. Obligatoire si on est en forme tableau et qu'il n'y a pas de `Arango::VALUE`. |
| `Arango::VALUE` | `mixed` | Valeur **fixe**, ignore complètement le body, sur le document entier comme sur un `PATCH` d'une seule propriété. Un `null` est une valeur. Utile pour forcer un drapeau (`system: false` sur tout POST HTTP). |
| `Arango::DEFAULT` | `mixed` | Valeur de **fallback** si le champ est absent du body. Le body peut quand même fournir une valeur explicite. |
| `Arango::NAME` | `string` | Nom du paramètre HTTP si différent de la clé d'objet (rare). |
| `Arango::ALTER` | `callable\|array` | Transformation appliquée à la valeur extraite (lowercase, *trim*, *slugify*, custom...). |
| `Arango::PAYLOAD` | `array` | Sous-payload imbriqué pour les types `PAYLOAD`, `OBJECT`, `DOCUMENT`. |
| `Arango::SANITIZE` | `bool\|array` | Options de *sanitization* (suppression de caractères dangereux). |
| `FilterOption::MIN_RANGE` / `MAX_RANGE` | `int\|float` | Bornes pour `INT_WITH_RANGE` / `FLOAT_WITH_RANGE`. |

**`VALUE` vs `DEFAULT`** : `VALUE` ignore le body, `DEFAULT` n'agit que si le body ne fournit pas la clé. Distinction critique pour la sécurité — si on veut forcer un champ à `false` sur HTTP (par exemple un *flag* CLI-only), c'est `VALUE`, pas `DEFAULT`.

## Option globale `Arango::COMPRESS`

Au même niveau que `HttpMethod::ALL/POST/PATCH/PUT`, l'option `Arango::COMPRESS` contrôle si les valeurs `null` sont **strippées** du payload final :

```php
Arango::PAYLOAD =>
[
    Arango::COMPRESS => [ HttpMethod::PATCH ] ,     // strip nulls sur PATCH
    // ...
] ,
```

**Pourquoi c'est important sur PATCH** : sans `COMPRESS`, tout champ déclaré mais absent du body finit comme `null` dans le payload. L'AQL `UPDATE doc WITH { name: null, email: null }` écrase ces champs en base. La compression résout le problème en éliminant ces clés du payload final.

**Valeurs acceptées** :

- `false` ou absent — pas de compression (défaut).
- `true` — compression sur toutes les méthodes.
- `[ HttpMethod::PATCH ]` ou `[ HttpMethod::PATCH , HttpMethod::PUT ]` — compression uniquement sur ces méthodes.

En pratique : **toujours `[ HttpMethod::PATCH ]`** pour les contrôleurs CRUD standards. Une mise à jour partielle ne doit jamais écraser un champ absent du body.

## `Arango::KEEP_NULL` par champ — effacer une valeur en PATCH

`COMPRESS` strippe **tous** les `null`, ce qui est précisément ce qui garde un PATCH partiel — mais rend aussi un champ impossible à **effacer**. Comme un champ déclaré mais absent du body est de toute façon injecté à `null`, un `{ "field": null }` envoyé par le client est indistinguable de « champ non envoyé » et se fait stripper avec lui.

Marquez le champ avec `Arango::KEEP_NULL => true` dans sa définition de payload, et rendez sa règle de validation tolérante au `null` avec `Rules::NULLABLE`. Extrait complet d'une définition de contrôleur (conteneur DI) — `color` sur un terme de thésaurus, posable ou effaçable, validée en `#RRGGBB` quand non-null :

```php
use function oihana\validations\rules\helpers\max   ;
use function oihana\validations\rules\helpers\rules ;

use oihana\validations\enums\Rules ;

// ... à l'intérieur de la définition passée au DocumentsController ...

Arango::PAYLOAD =>
[
    Arango::COMPRESS => [ HttpMethod::PATCH ] ,
    HttpMethod::ALL  =>
    [
        // `color` peut être posée à une valeur ou effacée avec un null explicite.
        Prop::COLOR => [ Arango::TYPE => AQLType::STRING , Arango::KEEP_NULL => true ] ,
    ] ,
] ,

Arango::CUSTOM_RULES =>
[
    Prop::COLOR => CustomRules::COLOR ,   // validation '#RRGGBB' (ColorRule)
] ,

Arango::RULES =>
[
    HttpMethod::ALL =>
    [
        // `nullable` laisse passer un null explicite ; le `Prop::COLOR` final
        // active CustomRules::COLOR pour toute valeur non-null.
        Prop::COLOR => rules( Rules::NULLABLE , Rules::STRING , max( 7 ) , Prop::COLOR ) ,
    ] ,
] ,
```

L'exception s'applique **uniquement quand le client a réellement envoyé le champ** dans le body, si bien que les trois cas restent distincts :

| Body | Résultat |
|------|----------|
| `{ "color": "#7B1E3A" }` | valeur posée |
| `{ "color": null }` | valeur effacée (le `null` atteint l'update) |
| `{ }` (champ absent) | no-op (toujours strippé — un PATCH nu ne l'écrase jamais) |

Le test de présence dans le body respecte le nom de requête du champ, donc un `Arango::NAME` remappé est pris en compte. Sans `Rules::NULLABLE`, la règle de type/custom (ici `ColorRule`) rejette le `null` et l'effacement échoue en 422. Côté stockage, l'AQL `UPDATE` conserve le `null` par défaut (l'attribut est stocké à `null`) ; utilisez l'option d'écriture `keepNull: false` du modèle si vous voulez retirer physiquement l'attribut.

**Pour aller plus loin** — la moitié « validation » de cet exemple est détaillée dans la page [Rules](rules.md) : voir *La clé `Arango::RULES`* pour la composition `nullable` et le *pattern « final tag »* qui branche la `ColorRule`.

## Validation i18n pré-extraction

Les champs de type `AQLType::I18N` représentent un objet typé `{ fr: "...", en: "...", es: null, ... }`. Un client mal écrit peut envoyer une chaîne plate (`"description": "Bonjour"`) à la place — sans détection, cette chaîne se retrouve en base et casse toutes les requêtes de projection.

`enforceI18nShape()` est appelé **avant** `preparePayload()` et lève une 422 dès qu'un champ i18n n'a pas la forme objet attendue :

```php
// Réponse 422
{
    "errors":
    {
        "description": "must be an object with locale keys (fr, en, ...), not a flat string"
    }
}
```

C'est un *fail-fast* qui évite la corruption silencieuse de la base. Les contrôleurs `DocumentsControllerPost`/`Patch`/`Put` l'appellent automatiquement.

## Type `EDGE` — relations en sortie séparée

Quand un champ est typé `AQLType::EDGE`, il ne nomme pas une valeur du document mais **l'autre bout d'une arête**. La valeur extraite est donc rangée dans un tableau séparé, `$relations`, passé par référence :

```php
$payload = $this->preparePayload( $request , HttpMethod::POST , $init , $relations ) ;
// $relations = [ 'shelf' => [ ...sa déclaration , Arango::VALUE => 'shelves/12' ] ] — l'arête à écrire après le document
```

Le contrôleur retire ces champs du document, l'écrit, puis pose les arêtes. Une relation tient **une** arête : la nouvelle remplace l'ancienne, sauf avec `Arango::UNIQUE => false`, qui l'ajoute. À la suppression du document, ses arêtes partent avec lui, par le signal `afterDelete`.

### Ce que chaque verbe fait d'une relation

Un livre est rangé sur l'étagère `s1` :

| Corps envoyé | `PATCH` | `PUT` |
|---|---|---|
| `{ "title": "Dune" }` | le livre reste sur `s1` | le livre n'a plus d'étagère |
| `{ "title": "Dune" , "shelf": "s2" }` | il passe sur `s2` | il passe sur `s2` |
| `{ "title": "Dune" , "shelf": null }` | il n'a plus d'étagère | il n'a plus d'étagère |

Un `PATCH` ne touche que les relations que la requête nomme. `POST` et `PUT` écrivent le document entier : une relation qu'ils ne nomment pas prend son `Arango::DEFAULT`, ou n'a pas d'arête.

La date `modified` du document suit l'écriture, même quand seule la relation change : il n'y a rien à déclarer pour cela.

⚠ **L'autre bout n'est pas vérifié** : ArangoDB accepte une arête vers un document qui n'existe pas. Si ce cas compte, déclarez une [règle de validation](rules.md) sur le champ.

Côté modèle, le contrôleur donne ces relations à `insert()`, `update()` ou `replace()` sous la clé `Arango::RELATIONS` : voir [Écrire les liens d'un document en même temps que lui](../models/declaration.md#écrire-les-liens-dun-document-en-même-temps-que-lui--arangorelations).

Votre contrôleur peut y ajouter ses propres relations, d'un autre type, et s'en occuper dans `afterModelCall()`. Le modèle ne les écrit pas et ne les refuse pas : voir [Une relation d'un autre type](../models/declaration.md#une-relation-dun-autre-type).

Types apparentés : `JOIN` (référence simple sans collection d'arêtes), `JOINS` (plusieurs références).

## Récursivité — type `PAYLOAD` imbriqué

Pour les sous-objets structurés (adresse, coordonnées, métadonnées), on imbrique récursivement :

```php
HttpMethod::ALL => [
    Prop::ADDRESS =>
    [
        Arango::TYPE    => AQLType::PAYLOAD ,
        Arango::PAYLOAD =>
        [
            HttpMethod::ALL =>
            [
                Prop::STREET      => AQLType::STRING ,
                Prop::CITY        => AQLType::STRING ,
                Prop::POSTAL_CODE => AQLType::STRING ,
                Prop::COUNTRY     => AQLType::STRING ,
            ] ,
        ] ,
    ] ,
] ,
```

`generatePayload()` est appelé récursivement sur chaque sous-bloc. Les `AQLType::PAYLOAD` peuvent s'imbriquer arbitrairement profond.

## Exemple complet — `roles.php`

Définition annotée de la collection `roles`, qui couvre la plupart des cas réels :

```php
Arango::PAYLOAD =>
[
    // Strip nulls on PATCH so the update stays truly partial.
    Arango::COMPRESS => [ HttpMethod::PATCH ] ,

    HttpMethod::ALL =>
    [
        Prop::NAME        => AQLType::STRING ,
        Prop::DESCRIPTION => AQLType::I18N   ,   // validé par enforceI18nShape
        Prop::COLOR       => AQLType::STRING ,
    ] ,

    HttpMethod::POST =>
    [
        Prop::LEVEL => [ Arango::TYPE => AQLType::INT , Arango::DEFAULT => 0 ] ,

        // Flags CLI-only — HTTP creation force à false, peu importe le body.
        Prop::SYSTEM    => [ Arango::VALUE => false ] ,
        Prop::PROTECTED => [ Arango::VALUE => false ] ,
        Prop::DEFAULT   => [ Arango::VALUE => false ] ,
    ] ,

    HttpMethod::PATCH =>
    [
        // LEVEL est mutable en PATCH mais sans default (sinon UPDATE écraserait).
        Prop::LEVEL => AQLType::INT ,
    ] ,
] ,
```

Lecture :

- `POST /roles` accepte `name`, `description`, `color`, `level`. Les *flags* `system`, `protected`, `default` sont toujours `false`.
- `PATCH /roles/{id}` accepte `name`, `description`, `color`, `level`. Tout `null` est strippé. Les *flags* CLI-only ne sont **même pas dans la liste blanche** — un body `{ "system": true }` est silencieusement ignoré.
- Les types `STRING` et `I18N` sont validés par la couche [Rules](rules.md) pour la longueur, la regex, etc.

## Méthodes publiques de `PayloadsTrait`

Pour les cas avancés (extension, hook custom, tests), les méthodes publiques exposées :

| Méthode | Rôle |
|---|---|
| `hasPayload( array $init ) : bool` | Dit si des champs sont déclarés. `Arango::COMPRESS` seul ne compte pas. |
| `initializePayload( array $init ) : static` | Stocke la définition `Arango::PAYLOAD` dans `$this->payload`. Appelée au constructeur du contrôleur. |
| `preparePayload( ?Request , ?string $method , array $init , array &$relations ) : array` | Construit le payload depuis le body HTTP selon la définition. |
| `enforceI18nShape( ?Request , ?Response , ?string $method , array $init ) : ?Response` | Pré-validation : retourne une 422 si un champ i18n a une forme plate. |
| `validateI18nShape( ?Request , ?string $method , array $init ) : array` | Variante sans réponse : retourne `[]` ou `[ field => errorMsg ]`. Utile pour les tests. |
| `propertyPayload( Request , ?string $property , array &$relations ) : mixed` | Variante pour `PropertyController::patch` — extrait une seule propriété. |
| `generatePayload( Request , ?array $definitions , array $args , array &$relations , bool $throwable ) : array` | Cœur récursif. Rarement appelé directement — `preparePayload` est le point d'entrée standard. |

## Voir aussi

- [Vue d'ensemble des contrôleurs](README.md) — signature des verbes, hooks, traits d'injection.
- [Rules](rules.md) — validation appliquée au payload après préparation.
- [Skins](skins.md) — projection de la réponse (sortie, parallèle à l'entrée payload).
- [Modèles `Documents` et `Edges`](../models.md) — consommateur du payload (`insert`, `update`, `replace`).
- [Filtrage interne](../db/filter-internal.md) — pattern proche pour les conditions serveur-only.
- [Référence des enums](../enums.md) — `AQLType`, `Arango::*`, `HttpMethod::*`.
