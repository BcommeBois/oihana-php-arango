# Référence des enums

Un *enum*, dans cette documentation, est une classe qui ne contient que des constantes. `Traversal`, par exemple, contient les trois sens d'un lien. La bibliothèque en compte plus de cent. Cette page dit à quoi sert chacun, et où trouver l'explication complète.

**En bref :**

- pour déclarer un modèle et s'en servir, les premières sections suffisent ;
- les listes courtes, dont on choisit une valeur, sont données en entier ;
- des longues, cette page cite les constantes les plus utiles. Le nom de la classe mène à la liste complète, dans le code.

| Ce que je veux faire | La section |
|---|---|
| Dire ce qu'un modèle contient et ce qu'il rend | [Déclarer un modèle](#déclarer-un-modèle) |
| Filtrer, compter, regrouper | [Lire et filtrer](#lire-et-filtrer) |
| Créer, modifier, ranger dans une liste | [Écrire](#écrire) |
| Suivre les liens entre les documents | [Relier](#relier) |
| Chercher un mot dans un texte | [Chercher](#chercher) |
| Servir un modèle par HTTP | [Exposer par un contrôleur](#exposer-par-un-contrôleur) |
| Se connecter, créer un index, lancer une commande | [Administrer la base](#administrer-la-base) |
| Composer une requête soi-même | [Écrire une requête AQL](#écrire-une-requête-aql) |

## Pourquoi une constante plutôt qu'un texte

**La situation.** On déclare les champs qu'un client peut trier, et une lettre manque.

| Ce que j'écris | Ce qui se passe |
|---|---|
| `'sortble' => [ 'name' ]` | Aucune erreur. La clé est ignorée, et `?sort=name` aussi. Seule la commande [`doctor`](commands/arangodb.md#les-notes) le signale. |
| La même faute dans la constante : `SORTBLE` | PHP s'arrête : `Undefined constant oihana\arango\db\enums\AQL::SORTBLE`. |

Une constante n'est rien d'autre que son texte : `AQL::SORTABLE` vaut `'sortable'`. Les deux écritures sont donc acceptées partout, mais seule la constante signale une faute de frappe, et votre éditeur la complète pour vous.

## Lister les constantes d'une classe

**La situation.** Un écran d'administration propose un menu avec les sens possibles d'un lien. Plutôt que de les recopier, on les demande à la classe :

```php
use oihana\arango\db\enums\Traversal ;

Traversal::getConstantKeys()     ; // [ 'ANY' , 'INBOUND' , 'OUTBOUND' ]
Traversal::includes( 'INBOUND' ) ; // true
Traversal::includes( 'SIDE' )    ; // false
```

| La méthode | Ce qu'elle rend |
|---|---|
| `getAll()` | Les constantes, sous la forme nom => valeur. |
| `getConstantKeys()` | Les noms. |
| `getConstantValues()` | Les valeurs, dans l'ordre de la classe. |
| `enums()` | Les valeurs, triées et sans doublon. |
| `includes( $value )` | `true` si la valeur existe. |
| `get( $value , $default )` | La valeur si elle existe, sinon `$default`. |
| `validate( $value )` | Rien. Si la valeur n'existe pas, une `ConstantException` : `Invalid constant : "SIDE"`. |

### Les pièges

- **`includes()` compare la valeur, pas le nom.** `Filter::DATETIME` vaut `'dateTime'` : `Filter::includes( 'dateTime' )` répond `true`, et `Filter::includes( 'DATETIME' )` répond `false`.
- **Les majuscules comptent.** `Traversal::includes( 'inbound' )` répond `false`.
- **Quelques classes contiennent aussi un tableau**, comme `Filter::PROJECTED` ou `Facet::TYPES`. `getAll()` le rend avec le reste : ne mettez pas son résultat tel quel dans un menu.

Ces méthodes viennent de `ConstantsTrait`, dans la bibliothèque [`oihana/php-reflect`](getting-started/dependencies.md#oihanaphp-reflect). Vos propres classes de constantes peuvent l'employer aussi.

## Déclarer un modèle

### `AQL`

C'est le vocabulaire commun de la bibliothèque : les clés d'un modèle, d'une relation ou d'une requête. `Arango` contient **toutes** les clés d'`AQL`, et y ajoute celles des appels et des contrôleurs. `Arango::FIELDS` et `AQL::FIELDS` sont la même clé : n'importer qu'`Arango` suffit.

| Enum | À quoi il sert | Les plus utiles |
|---|---|---|
| [`AQL`](../../src/oihana/arango/db/enums/AQL.php) | Les clés d'une déclaration : voir [toutes les clés, par usage](models/declaration.md#toutes-les-clés-par-usage) | `AQL::COLLECTION`, `AQL::DATABASE`, `AQL::FIELDS`, `AQL::FILTERS`, `AQL::FACETS`, `AQL::SORTABLE`, `AQL::EDGES`, `AQL::JOINS`, `AQL::SCHEMA` |
| [`Arango`](../../src/oihana/arango/enums/Arango.php) | Les mêmes, et les options d'un appel : voir [les réglages communs](models/reading.md#les-réglages-communs) | `Arango::KEY`, `Arango::VALUE`, `Arango::CONDITIONS`, `Arango::BINDS`, `Arango::LIMIT`, `Arango::OFFSET`, `Arango::SORT`, `Arango::SKIN`, `Arango::ACTIVE` |

### Les champs, et ce qu'on peut en demander

Quatre noms se ressemblent. Le tableau les place dans une même déclaration :

```php
use oihana\arango\db\enums\AQL ;
use oihana\arango\enums\Field ;
use oihana\arango\enums\Filter ;
use oihana\arango\models\enums\Facet ;
use oihana\arango\models\enums\filters\FilterType ;

[
    AQL::FIELDS  => [ 'created' => [ Field::FILTER => Filter::DATETIME ] ] , // comment le champ est rendu
    AQL::FILTERS => [ 'created' => FilterType::DATE ] ,                      // ce que ?filter= y compare
    AQL::FACETS  => [ 'city' => [ Facet::TYPE => Facet::FIELD ] ] ,          // ce que ?facets= en fait
]
```

| Enum | À quoi il sert | Les plus utiles |
|---|---|---|
| [`Field`](../../src/oihana/arango/enums/Field.php) | Les options d'un champ : voir [la projection](projection.md) et [les champs conditionnels](db/conditional-fields.md) | `Field::FILTER`, `Field::NAME`, `Field::FIELDS`, `Field::SKINS`, `Field::REQUIRES`, `Field::WHEN`, `Field::ELSE`, `Field::NULLABLE` |
| [`Filter`](../../src/oihana/arango/enums/Filter.php) | La façon de rendre un champ : voir [chaque traitement](db/helpers.md) | le tableau suivant |
| [`FilterType`](../../src/oihana/arango/models/enums/filters/FilterType.php) | Le type d'un champ que `?filter=` accepte : voir [les types de filtres](db/filter.md#types-de-filtres) | `FilterType::STRING`, `FilterType::NUMBER`, `FilterType::DATE`, `FilterType::BOOL`, `FilterType::ARRAY`, `FilterType::GEO`, `FilterType::VIRTUAL` : c'est la liste entière |
| [`Facet`](../../src/oihana/arango/models/enums/Facet.php) | Le type et les options d'une facette : voir [le catalogue des facettes](db/facets.md#catalogue-des-types-de-facettes) | `Facet::TYPE`, `Facet::FIELD`, `Facet::IN`, `Facet::EDGE`, `Facet::JOIN`, `Facet::OP`, `Facet::PROPERTY` |
| [`Bound`](../../src/oihana/arango/models/enums/Bound.php) | Les options d'une borne : voir [déclarer les bornes](db/bounds.md#déclaration-côté-modèle) | `Bound::PROPERTY`, `Bound::MIN`, `Bound::MAX`, `Bound::IGNORE`, `Bound::POSITIVE`, `Bound::REQUIRES`, `Bound::VALUE` : c'est la liste entière |

Les traitements de `Filter` que l'on déclare le plus :

| Constante | Ce que rend le champ |
|---|---|
| `Filter::DEFAULT` | la valeur, telle qu'elle est rangée |
| `Filter::BOOL`, `Filter::NUMBER` | la valeur, convertie en booléen ou en nombre |
| `Filter::DATETIME` | une date au format ISO 8601 |
| `Filter::TRANSLATE` | le texte dans la langue demandée |
| `Filter::URL` | l'adresse du document |
| `Filter::ID` | la clé du document |
| `Filter::ARRAY`, `Filter::ARRAY_COUNT` | une liste, ou le nombre de ses éléments |
| `Filter::DOCUMENT` | un sous-document, avec ses propres champs |
| `Filter::MAP` | une liste de sous-documents, avec leurs propres champs |
| `Filter::EDGE`, `Filter::EDGES`, `Filter::EDGES_COUNT` | un document relié, tous les documents reliés, ou leur nombre |
| `Filter::JOIN`, `Filter::JOINS`, `Filter::JOINS_COUNT` | un document désigné par sa clé, tous ceux d'une liste de clés, ou le nombre de ces clés |
| `Filter::WRAP` | le document relié, rangé sous une clé : voir [envelopper la référence](edges-joins-projection.md#envelopper-la-référence-sous-une-clé--filterwrap) |

### Les listes dont on choisit une valeur

| Enum | Où le mettre | Les valeurs |
|---|---|---|
| [`Hydration`](../../src/oihana/arango/db/enums/Hydration.php) | `AQL::HYDRATION` | `Hydration::CONSTRUCTOR`, par défaut : les sous-documents restent des tableaux.<br>`Hydration::REFLECTION` : ils deviennent des objets. Voir [les deux façons](models/declaration.md#des-objets-jusque-dans-les-sous-documents--aqlhydration). |
| [`AggregatablePolicy`](../../src/oihana/arango/models/enums/AggregatablePolicy.php) | `AQL::AGGREGATABLE_POLICY` | Pour une somme ou un maximum sur un champ non déclaré.<br>`AggregatablePolicy::DROP`, par défaut : écarté.<br>`AggregatablePolicy::STRICT` : refusé, avec une erreur.<br>`AggregatablePolicy::OPEN` : accepté. Voir [les champs agrégeables](db/grouping.md#restreindre-les-champs-agrégeables). |

## Lire et filtrer

| Enum | À quoi il sert | Les plus utiles |
|---|---|---|
| [`FilterParam`](../../src/oihana/arango/models/enums/filters/FilterParam.php) | Les clés d'un filtre : voir [les filtres](db/filter.md#en-php) | `FilterParam::KEY`, `FilterParam::OP`, `FilterParam::VAL`, `FilterParam::ALT`, `FilterParam::MIN`, `FilterParam::MAX`, `FilterParam::QUANT`, `FilterParam::MATCH` |
| [`FilterComparator`](../../src/oihana/arango/models/enums/filters/FilterComparator.php) | L'opérateur d'un filtre ou d'une facette : voir [les opérateurs](db/filter.md#opérateurs) | `FilterComparator::EQ`, `FilterComparator::NE`, `FilterComparator::GT`, `FilterComparator::GE`, `FilterComparator::LT`, `FilterComparator::LE`, `FilterComparator::IN`, `FilterComparator::BETWEEN`, `FilterComparator::LIKE`, `FilterComparator::CONTAINS`, `FilterComparator::SW` |
| [`FilterArrayComparator`](../../src/oihana/arango/models/enums/filters/FilterArrayComparator.php) | Le même opérateur, sur les éléments d'une liste : voir [les filtres sur tableau](db/filter.md#filtres-sur-tableau) | `FilterArrayComparator::ANY_EQ`, `FilterArrayComparator::ALL_GE`, `FilterArrayComparator::NONE_IN` |
| [`FilterFunction`](../../src/oihana/arango/models/enums/filters/FilterFunction.php) | Les transformations de `alt` : voir [le catalogue](db/filter.md#catalogue-par-catégorie) | `FilterFunction::LOWER`, `FilterFunction::TRIM`, `FilterFunction::LENGTH`, `FilterFunction::DATE_YEAR`, `FilterFunction::ROUND` |
| [`Group`](../../src/oihana/arango/models/enums/Group.php) | Les clés d'un regroupement : voir [regrouper](db/grouping.md#côté-modèle) | `Group::BY`, `Group::COUNT`, `Group::AGG`, `Group::ALT`, `Group::SORT` |
| [`CursorField`](../../src/oihana/arango/clients/cursor/enums/CursorField.php) | Les options de lecture d'un long résultat : voir [les options de curseur](models/reading.md#les-options-de-curseur--arangocursor_options) | `CursorField::BATCH_SIZE`, `CursorField::TTL`, `CursorField::MEMORY_LIMIT`, `CursorField::MAX_RUNTIME`, `CursorField::STREAM` |

### Les listes dont on choisit une valeur

| Enum | Où le mettre | Les valeurs |
|---|---|---|
| [`FilterLogic`](../../src/oihana/arango/models/enums/filters/FilterLogic.php) | Au début d'un groupe de conditions | `FilterLogic::AND` : toutes.<br>`FilterLogic::OR` : au moins une.<br>`FilterLogic::NOT` : le contraire d'une condition, une seule à la fois. Voir [les conditions complexes](db/filter.md#conditions-complexes). |
| [`FilterQuantifier`](../../src/oihana/arango/models/enums/filters/FilterQuantifier.php) | `FilterParam::QUANT` | `FilterQuantifier::ANY`, par défaut : au moins un élément.<br>`FilterQuantifier::ALL` : tous.<br>`FilterQuantifier::NONE` : aucun.<br>Pour « au moins trois », écrivez le nombre : `3`. Voir [la clé `quant`](db/filter.md#quantificateurs-sur-tableaux--clé-quant). |
| [`FilterMatch`](../../src/oihana/arango/models/enums/filters/FilterMatch.php) | Dans `FilterParam::MATCH`, pour combiner les conditions d'un même élément | `FilterMatch::ALL` : toutes.<br>`FilterMatch::ANY` : au moins une.<br>`FilterMatch::NONE` : aucune. |
| [`FilterDate`](../../src/oihana/arango/models/enums/filters/FilterDate.php) | `FilterParam::VAL`, sur un champ `FilterType::DATE` | `FilterDate::NOW` : maintenant.<br>`FilterDate::YESTERDAY` : hier.<br>`FilterDate::TOMORROW` : demain.<br>`FilterDate::CURRENT_TIMESTAMP` : maintenant, en millisecondes.<br>Les autres constantes de la classe ne sont pas des valeurs de filtre. |
| [`GeoFilterParam`](../../src/oihana/arango/models/enums/filters/GeoFilterParam.php) | Dans le point d'un filtre `distance` | `GeoFilterParam::LAT`, `GeoFilterParam::LNG`, `GeoFilterParam::LON` : les noms courts de `latitude` et de `longitude`. Voir [l'opérateur `distance`](db/filter.md#opérateur-distance-géolocalisation). |
| [`FacetAggregator`](../../src/oihana/arango/models/enums/facets/FacetAggregator.php) | `Facet::AGG`, `Group::FUNC` | `FacetAggregator::COUNT`, `FacetAggregator::SUM`, `FacetAggregator::AVG`, `FacetAggregator::MIN`, `FacetAggregator::MAX`. Voir [l'agrégat sur les documents liés](db/facets.md#facetedge_aggregate--facetjoin_aggregate--agrégat-sur-les-documents-liés). |
| [`ArrayComparator`](../../src/oihana/arango/db/enums/ArrayComparator.php) | `Arango::MATCH`, avec `exist()` | `ArrayComparator::ALL` : toutes les clés données existent.<br>`ArrayComparator::ANY` : au moins une.<br>`ArrayComparator::NONE` : aucune. Voir [`exist()`](models/reading.md#exist--savoir-si-un-document-existe). |

## Écrire

| Enum | Où le mettre | Les valeurs |
|---|---|---|
| [`Clause`](../../src/oihana/arango/db/enums/Clause.php) | `Arango::RETURN` | `Clause::NEW`, par défaut : le document après l'écriture.<br>`Clause::OLD` : le document d'avant.<br>`Clause::WITH_STATUS` : le document, et ce qui lui est arrivé. Voir [`upsert()`](models/writing.md#upsert--créer-ou-modifier).<br>`Clause::CURRENT` et `Clause::OPTIONS` servent à écrire une requête. |
| [`UpsertType`](../../src/oihana/arango/db/enums/UpsertType.php) | Il se lit dans la réponse de `Clause::WITH_STATUS` | `UpsertType::INSERT` : créé.<br>`UpsertType::UPDATE` : modifié.<br>`UpsertType::REPLACE` : remplacé. |
| [`OverwriteMode`](../../src/oihana/arango/db/enums/OverwriteMode.php) | `overwriteMode`, dans les options d'une création, quand la clé existe déjà | `OverwriteMode::CONFLICT`, par défaut : une erreur.<br>`OverwriteMode::IGNORE` : le document est gardé tel quel.<br>`OverwriteMode::UPDATE` : il est complété.<br>`OverwriteMode::REPLACE` : il est remplacé. Voir [`insert()`](models/writing.md#insert--créer-un-document). |
| [`ArrayMode`](../../src/oihana/arango/models/enums/ArrayMode.php) | `AQL::ARRAYS`, `Arango::MODE` | `ArrayMode::LIST`, par défaut : les doublons sont permis.<br>`ArrayMode::SET` : chaque valeur une seule fois.<br>`ArrayMode::SORTED_SET` : une seule fois, et dans l'ordre des valeurs. Voir [les modes](db/arrays.md#modes-dordre-arraymode). |
| [`Side`](../../src/oihana/arango/models/enums/Side.php) | `Arango::SIDE`, avec `arrayInsert()` | `Side::RIGHT`, par défaut : à la fin de la liste.<br>`Side::LEFT` : au début. Voir [`arrayInsert`](db/arrays.md#arrayinsert). |

## Relier

| Enum | Où le mettre | Les valeurs |
|---|---|---|
| [`Traversal`](../../src/oihana/arango/db/enums/Traversal.php) | `AQL::DIRECTION`, et les méthodes d'un modèle `Edges` | `Traversal::OUTBOUND` : du départ vers l'arrivée.<br>`Traversal::INBOUND` : de l'arrivée vers le départ.<br>`Traversal::ANY` : les deux. Voir [choisir le sens](models/edges.md#choisir-le-sens). |
| [`Purge`](../../src/oihana/arango/models/enums/Purge.php) | `AQL::PURGE` | `Purge::OUTBOUND` : supprimer le départ d'un lien supprime aussi l'arrivée.<br>`Purge::INBOUND` : supprimer l'arrivée supprime aussi le départ.<br>`Purge::BOTH` : les deux. Voir [la purge dirigée](lifecycle-signals-cascade.md#couche-2--purge-dirigée-des-documents-liés-purge). |
| [`Scope`](../../src/oihana/arango/enums/Scope.php) | `Field::SCOPE`, sur un champ d'une relation | `Scope::VERTEX`, par défaut : le champ est lu sur le document relié.<br>`Scope::EDGE` : il est lu sur le lien lui-même. Voir [les propriétés du lien](edges-joins-projection.md#projeter-les-propriétés-de-ledge--fieldscope). |

⚠ **`Purge` et `Traversal` ont des valeurs communes, pas le même effet.** `Purge::OUTBOUND` supprime des documents ; `Traversal::OUTBOUND` ne fait que choisir un sens.

## Chercher

| Enum | À quoi il sert | Les plus utiles |
|---|---|---|
| [`Search`](../../src/oihana/arango/models/enums/Search.php) | Les options d'une recherche, sur le modèle ou sur un champ : voir [les options par champ](db/search/per-field-options.md) | `Search::NAME`, `Search::FIELDS`, `Search::ANALYZER`, `Search::BOOST`, `Search::FUZZY`, `Search::EXACT`, `Search::PHRASE`, `Search::OPERATOR`, `Search::ACROSS`, `Search::ACCENT` |
| [`BuiltinAnalyzer`](../../src/oihana/arango/clients/analyzer/enums/BuiltinAnalyzer.php) | Les analyzers fournis par ArangoDB : voir [les analyzers intégrés](db/analyzers.md#les-analyzers-intégrés) | `BuiltinAnalyzer::IDENTITY`, `BuiltinAnalyzer::TEXT_FR`, `BuiltinAnalyzer::TEXT_EN` |
| [`FederatedSearchParam`](../../src/oihana/arango/search/enums/FederatedSearchParam.php) | Les clés d'une recherche dans plusieurs collections : voir [la configuration](db/search/federated.md#configuration) | `FederatedSearchParam::VIEW`, `FederatedSearchParam::MODELS`, `FederatedSearchParam::SEARCHABLE`, `FederatedSearchParam::REQUIRES`, `FederatedSearchParam::SKIN` |

### Les listes dont on choisit une valeur

| Enum | Où le mettre | Les valeurs |
|---|---|---|
| [`Logic`](../../src/oihana/arango/db/enums/Logic.php) | `Search::OPERATOR` | `Logic::AND` : chaque mot doit être trouvé.<br>`Logic::OR`, par défaut : avec une View, un seul mot suffit ; sans View, le texte est cherché d'un bloc. Voir [exiger tous les mots](db/search/README.md#exiger-tous-les-mots-dun-terme-searchoperator).<br>`Logic::NOT` sert à écrire une requête. |
| [`AnalyzerFeature`](../../src/oihana/arango/clients/analyzer/enums/AnalyzerFeature.php) | Les options d'un analyzer que l'on crée | `AnalyzerFeature::FREQUENCY` et `AnalyzerFeature::NORM` : classer par pertinence.<br>`AnalyzerFeature::POSITION` : chercher une expression exacte.<br>`AnalyzerFeature::OFFSET` : retrouver la place d'un mot dans le texte. Voir [ce qu'elles débloquent](db/analyzers.md#les-features--ce-quelles-débloquent). |
| [`CaseFolding`](../../src/oihana/arango/clients/analyzer/enums/CaseFolding.php) | La casse d'un analyzer | `CaseFolding::LOWER`, par défaut : en minuscules.<br>`CaseFolding::UPPER` : en majuscules.<br>`CaseFolding::NONE` : inchangée. |
| [`StreamType`](../../src/oihana/arango/clients/analyzer/enums/StreamType.php) | La façon dont un analyzer `ngram` découpe un mot | `StreamType::BINARY`, par défaut : par octet.<br>`StreamType::UTF8` : par caractère, ce qu'il faut pour un texte accentué. |
| [`ViewType`](../../src/oihana/arango/clients/view/enums/ViewType.php) | Il se lit sur une View | `ViewType::ARANGOSEARCH` : une View ordinaire.<br>`ViewType::SEARCH_ALIAS` : une View qui réunit des index de plusieurs collections. |
| [`StoreValues`](../../src/oihana/arango/clients/view/enums/StoreValues.php) | `storeValues`, sur une View | `StoreValues::NONE`, par défaut.<br>`StoreValues::ID` : la View garde l'identifiant du document. Voir [les paramètres](clients/arangosearch.md#paramètres-arangosearchlink). |
| [`Compression`](../../src/oihana/arango/clients/view/enums/Compression.php) | La compression des valeurs gardées par une View | `Compression::LZ4`, par défaut.<br>`Compression::NONE` : aucune. |
| [`ConsolidationPolicyType`](../../src/oihana/arango/clients/view/enums/ConsolidationPolicyType.php) | La façon dont une View réunit ses fichiers | `ConsolidationPolicyType::TIER`, par défaut : par groupes de taille voisine.<br>`ConsolidationPolicyType::BYTES_ACCUM` : selon leur taille totale. |

## Exposer par un contrôleur

`Arango` donne aussi les clés d'un contrôleur : `Arango::PAYLOAD`, `Arango::RULES`, `Arango::CUSTOM_RULES`, `Arango::SKINS`, `Arango::SKIN_DEFAULT`, `Arango::ARGS`, `Arango::AUTHORIZER`… Voir [les contrôleurs](controllers/README.md).

| Enum | À quoi il sert | Les plus utiles |
|---|---|---|
| [`AQLType`](../../src/oihana/arango/controllers/enums/AQLType.php) | Le type d'un champ reçu par HTTP : voir [le catalogue](controllers/payloads.md#catalogue-aqltype) | `AQLType::STRING`, `AQLType::INT`, `AQLType::FLOAT`, `AQLType::BOOL`, `AQLType::DATE`, `AQLType::ARRAY`, `AQLType::I18N`, `AQLType::EDGE`, `AQLType::PAYLOAD` |
| [`ModelOperation`](../../src/oihana/arango/controllers/enums/ModelOperation.php) | L'appel qu'un contrôleur prépare, à lire dans `Arango::OPERATION` : voir [savoir quel appel on sert](controllers/README.md#savoir-quel-appel-on-est-en-train-de-servir-arangooperation) | `ModelOperation::LIST`, `ModelOperation::GET`, `ModelOperation::INSERT`, `ModelOperation::UPDATE`, `ModelOperation::REPLACE`, `ModelOperation::DELETE`, `ModelOperation::COUNT`, `ModelOperation::EXIST`, `ModelOperation::LAST`, `ModelOperation::TRAVERSE`, `ModelOperation::TRAVERSE_FIRST` : c'est la liste entière |

Deux autres viennent des bibliothèques dont celle-ci dépend : `Skin` (`oihana\controllers\enums`), pour [les skins](controllers/skins.md#catalogue-des-skins-canoniques), et `HttpMethod` (`oihana\enums\http`), pour [les règles par méthode](controllers/rules.md).

## Administrer la base

### La connexion

| Enum | Où le mettre | Les valeurs |
|---|---|---|
| [`ArangoConfig`](../../src/oihana/arango/db/enums/ArangoConfig.php) | La configuration d'`ArangoDB` : voir [les clés](db/quickstart.md#configuration--clés-arangoconfig) | `ArangoConfig::ENDPOINT`, `ArangoConfig::DATABASE`, `ArangoConfig::USER`, `ArangoConfig::PASSWORD`, `ArangoConfig::TYPE`, `ArangoConfig::CONNECTION`, `ArangoConfig::TIMEOUT`, `ArangoConfig::BATCH_SIZE`, `ArangoConfig::MAX_RUNTIME`, `ArangoConfig::ENCRYPT`, `ArangoConfig::LAZY` |
| [`AuthType`](../../src/oihana/arango/clients/enums/AuthType.php) | `ArangoConfig::TYPE` | `AuthType::BASIC`, par défaut : un nom et un mot de passe.<br>`AuthType::JWT` : un jeton. Voir [l'authentification](clients/resilience.md#authentification). |
| [`ConnectionMode`](../../src/oihana/arango/clients/enums/ConnectionMode.php) | `ArangoConfig::CONNECTION` | `ConnectionMode::KEEP_ALIVE`, par défaut : la connexion est gardée d'une requête à l'autre.<br>`ConnectionMode::CLOSE` : elle est fermée à chaque fois. Voir [le mode de connexion](clients/resilience.md#mode-de-connexion-et-keep-alive). |
| [`ServerMode`](../../src/oihana/arango/clients/enums/ServerMode.php) | Il se lit dans la réponse d'`availability()` | `ServerMode::DEFAULT` : le serveur lit et écrit.<br>`ServerMode::READONLY` : il refuse les écritures. |
| [`ErrorCode`](../../src/oihana/arango/clients/exceptions/enums/ErrorCode.php) | Le numéro d'une erreur du serveur : voir [la gestion des erreurs](clients/documents.md#gestion-des-erreurs) | Par exemple `ErrorCode::ARANGO_DOCUMENT_NOT_FOUND` (1202), `ErrorCode::ARANGO_UNIQUE_CONSTRAINT_VIOLATED` (1210) ou `ErrorCode::ARANGO_CONFLICT` (1200). |

### Les collections et les index

| Enum | Où le mettre | Les valeurs |
|---|---|---|
| [`CollectionType`](../../src/oihana/arango/clients/collection/enums/CollectionType.php) | `AQL::TYPE` | `CollectionType::DOCUMENT` : des documents.<br>`CollectionType::EDGE` : des liens. `Documents` et `Edges` donnent déjà le bon. |
| [`OnDuplicate`](../../src/oihana/arango/clients/collection/enums/OnDuplicate.php) | `onDuplicate`, pour un import | `OnDuplicate::ERROR`, par défaut : la ligne est refusée.<br>`OnDuplicate::IGNORE` : elle est passée.<br>`OnDuplicate::UPDATE` : elle complète le document.<br>`OnDuplicate::REPLACE` : elle le remplace. Voir [l'import en masse](clients/documents.md#import-en-masse-json-lines). |
| [`TransactionStatus`](../../src/oihana/arango/clients/transaction/enums/TransactionStatus.php) | Il se lit sur une transaction | `TransactionStatus::RUNNING` : en cours.<br>`TransactionStatus::COMMITTED` : validée.<br>`TransactionStatus::ABORTED` : annulée. Voir [inspecter une transaction](clients/transactions.md#inspecter-et-récupérer-une-transaction). |
| [`IndexType`](../../src/oihana/arango/db/enums/IndexType.php) | Le type d'un index : voir [choisir un type d'index](indexes.md#choisir-un-type-dindex) | `IndexType::PERSISTENT`, `IndexType::TTL`, `IndexType::GEO`, `IndexType::INVERTED`, `IndexType::MDI`, `IndexType::MDI_PREFIXED`, `IndexType::VECTOR` |
| [`FaithParam`](../../src/oihana/arango/db/enums/FaithParam.php) | Les paramètres d'un index vectoriel | `FaithParam::DIMENSION`, `FaithParam::METRIC`, `FaithParam::N_LISTS`, `FaithParam::DEFAULT_N_PROBE`, `FaithParam::FACTORY`, `FaithParam::TRAINING_ITERATIONS`. Voir [la recherche par similarité](indexes.md#recherche-par-similarité--vector). |
| [`VectorMetric`](../../src/oihana/arango/db/enums/VectorMetric.php) | `FaithParam::METRIC` | `VectorMetric::COSINE` : l'angle entre deux vecteurs.<br>`VectorMetric::L2` : leur distance.<br>`VectorMetric::INNER_PRODUCT` : l'angle et la longueur. |

Il existe un second `IndexType`, dans `oihana\arango\clients\collection\indexes\enums`. C'est celui du [client](clients/indexes.md#lenum-indextype) : il connaît aussi les index que le serveur crée seul (`PRIMARY`, `EDGE`) et l'ancien `FULLTEXT`. Les valeurs communes sont identiques.

Les clés d'un index (`IndexOptions::FIELDS`, `IndexOptions::UNIQUE`…) sont des constantes de la classe d'options elle-même : voir [les options d'index](options.md#options-dindex--optionsindexes).

### Les commandes

| Enum | À quoi il sert | Les plus utiles |
|---|---|---|
| [`ArangoAction`](../../src/oihana/arango/commands/enums/ArangoAction.php) | Les actions de la commande `arangodb` : voir [les actions](commands/arangodb.md#actions-disponibles) | `ArangoAction::DUMP`, `ArangoAction::RESTORE`, `ArangoAction::DOCTOR`, `ArangoAction::MIGRATE`, `ArangoAction::VIEWS`, `ArangoAction::ANALYZERS`, `ArangoAction::COLLECTIONS` |
| [`ArangoCommandParam`](../../src/oihana/arango/commands/enums/ArangoCommandParam.php) | Les clés de sa déclaration : voir [le câblage](commands/arangodb.md#câblage-di) | `ArangoCommandParam::DIRECTORY`, `ArangoCommandParam::MODELS`, `ArangoCommandParam::ANALYZERS`, `ArangoCommandParam::MIGRATIONS_PATH`, `ArangoCommandParam::RETENTION` |
| [`DocumentsCommandAction`](../../src/oihana/arango/commands/enums/DocumentsCommandAction.php) | Les actions de la commande d'une collection : voir [`DocumentsCommand`](commands.md#documentscommand) | `DocumentsCommandAction::LIST`, `DocumentsCommandAction::GET`, `DocumentsCommandAction::INSERT`, `DocumentsCommandAction::DELETE`, `DocumentsCommandAction::HARVEST` |
| [`DocumentsCommandParam`](../../src/oihana/arango/commands/enums/DocumentsCommandParam.php) | Les clés de sa déclaration | `DocumentsCommandParam::DOCUMENTS`, `DocumentsCommandParam::ACTIONS`, `DocumentsCommandParam::SKIN` |
| [`DocumentsCommandOption`](../../src/oihana/arango/commands/enums/DocumentsCommandOption.php) | Son option propre | `DocumentsCommandOption::OPTIMIZED` : `--optimized`, pour `count`. |

### Ce que disent les contrôles

| Enum | Où le lire | Les valeurs |
|---|---|---|
| [`DiffStatus`](../../src/oihana/arango/db/enums/DiffStatus.php) | Le rapport de `doctor`, `views` et `analyzers` : voir [les statuts](commands/arangodb.md#statuts-du-rapport) | `DiffStatus::IN_SYNC` : conforme à la déclaration.<br>`DiffStatus::MISSING` : absent du serveur.<br>`DiffStatus::DRIFTED` : différent.<br>`DiffStatus::INVALID` : impossible à comparer.<br>`DiffStatus::UNREACHABLE` : le serveur ne répond pas. |
| [`DiffKind`](../../src/oihana/arango/db/enums/DiffKind.php) | Le même rapport | `DiffKind::COLLECTION`, `DiffKind::INDEXES`, `DiffKind::VIEW`, `DiffKind::ANALYZER`, `DiffKind::SCHEMA` : ce qui est comparé. |
| [`MigrationStatus`](../../src/oihana/arango/migrations/enums/MigrationStatus.php) | Le suivi des migrations : voir [le suivi en base](commands/arangodb.md#le-suivi-en-base) | `MigrationStatus::ACTIVE` : commencée, pas finie.<br>`MigrationStatus::COMPLETED` : réussie.<br>`MigrationStatus::FAILED` : échouée. |
| [`MigrationKind`](../../src/oihana/arango/migrations/enums/MigrationKind.php) | Le même suivi | `MigrationKind::MIGRATE` : une migration.<br>`MigrationKind::DOCTOR` : une réparation de `doctor`. |
| [`Statistic`](../../src/oihana/arango/db/enums/Statistic.php) | Les mesures d'une requête, par exemple `Statistic::EXECUTION_TIME` ou `Statistic::SCANNED_FULL` | Voir [profiler une requête](db/explain-and-profiling.md#lobjet-executionstats). |
| [`Extra`](../../src/oihana/arango/db/enums/Extra.php) | Ce que le serveur ajoute à un résultat : voir [les métadonnées](db/quickstart.md#métadonnées-du-cursor) | `Extra::STATS`, `Extra::PROFILE`, `Extra::PLAN`, `Extra::WARNINGS` |
| [`Node`](../../src/oihana/arango/db/enums/Node.php) | Les mesures d'une étape de la requête | `Node::ID`, `Node::CALLS`, `Node::ITEMS`, `Node::RUNTIME` |

## Écrire une requête AQL

Les modèles écrivent leurs requêtes eux-mêmes. Ces *enums* servent quand vous en [composez une](aql/aql-building-queries.md) avec les fonctions de la bibliothèque.

| Enum | À quoi il sert | Les plus utiles |
|---|---|---|
| [`Operation`](../../src/oihana/arango/db/enums/Operation.php) | Les opérations d'AQL : voir [les opérations](aql/aql-operations.md) | `Operation::FOR`, `Operation::FILTER`, `Operation::SORT`, `Operation::LIMIT`, `Operation::RETURN` |
| [`Comparator`](../../src/oihana/arango/db/enums/Comparator.php) | Les comparaisons : voir [les opérateurs](aql/aql-operators.md#comparaison-simple) | `Comparator::EQUAL`, `Comparator::NOT_EQUAL`, `Comparator::GREATER_THAN`, `Comparator::LESS_THAN`, `Comparator::IN`, `Comparator::LIKE`, `Comparator::MATCH` |
| [`Operator`](../../src/oihana/arango/db/enums/Operator.php) | Les autres mots d'une requête | `Operator::DISTINCT`, `Operator::INTO`, `Operator::KEEP`, `Operator::WITH_COUNT`, `Operator::AT_LEAST`, `Operator::RANGE` |
| [`DateUnit`](../../src/oihana/arango/db/enums/DateUnit.php) | L'unité d'un calcul de date : voir [l'arithmétique des dates](aql/aql-functions-dates.md#arithmétique) | `DateUnit::YEAR`, `DateUnit::MONTH`, `DateUnit::DAY`, `DateUnit::HOUR`, `DateUnit::MINUTE`, `DateUnit::SECOND`, `DateUnit::MILLISECOND` |
| [`DateFormat`](../../src/oihana/arango/db/enums/DateFormat.php) | Les morceaux d'un format de date | `DateFormat::YEAR_PADDED` (`%yyyy`), `DateFormat::MONTH_PADDED` (`%mm`), `DateFormat::DAY_PADDED` (`%dd`), `DateFormat::HOUR_PADDED` (`%hh`), `DateFormat::MINUTE_PADDED` (`%ii`), `DateFormat::SECOND_PADDED` (`%ss`) |
| [`WeekDay`](../../src/oihana/arango/db/enums/WeekDay.php) | Le numéro d'un jour, comme le donne AQL | De `WeekDay::SUNDAY` (0) à `WeekDay::SATURDAY` (6) |

### Les listes dont on choisit une valeur

| Enum | Où le mettre | Les valeurs |
|---|---|---|
| [`CollectionOption`](../../src/oihana/arango/db/enums/options/CollectionOption.php) | `method`, dans `CollectOptions` | La façon de regrouper : `CollectionOption::HASH` ou `CollectionOption::SORTED`. Malgré son nom, il ne règle pas une collection. |
| [`TraversalOption`](../../src/oihana/arango/db/enums/options/TraversalOption.php) | Les clés de [`TraversalOptions`](options.md#options-par-opération) | `TraversalOption::ORDER`, `TraversalOption::UNIQUE_VERTICES`, `TraversalOption::UNIQUE_EDGES`, `TraversalOption::PARALLELISM`… |
| [`TraversalOrder`](../../src/oihana/arango/db/enums/options/TraversalOrder.php) | `TraversalOption::ORDER` | `TraversalOrder::DFS`, par défaut : une branche entière, puis la suivante.<br>`TraversalOrder::BFS` : les voisins d'abord, puis les leurs.<br>`TraversalOrder::WEIGHTED` : selon le poids des liens. |
| [`TraversalUniqueVertices`](../../src/oihana/arango/db/enums/options/TraversalUniqueVertices.php) | `TraversalOption::UNIQUE_VERTICES` | `TraversalUniqueVertices::NONE` : un document peut revenir.<br>`TraversalUniqueVertices::PATH` : une seule fois par chemin.<br>`TraversalUniqueVertices::GLOBAL` : une seule fois en tout. |
| [`TraversalUniqueEdges`](../../src/oihana/arango/db/enums/options/TraversalUniqueEdges.php) | `TraversalOption::UNIQUE_EDGES` | `TraversalUniqueEdges::PATH` : un lien est suivi une seule fois par chemin.<br>`TraversalUniqueEdges::NONE` : il peut l'être plusieurs fois. |
| [`PercentileMethod`](../../src/oihana/arango/db/enums/PercentileMethod.php) | [`percentile()`](aql/aql-functions-numerics.md#agrégation-sur-tableau) | `PercentileMethod::RANK`, par défaut : une valeur de la liste.<br>`PercentileMethod::INTERPOLATION` : une valeur calculée entre deux. |
| [`SearchScorer`](../../src/oihana/arango/db/enums/SearchScorer.php) | [`aqlScoredSearch()`](aql/aql-operations.md#aqlscoredsearch--recherche-classée-par-pertinence-sur-une-view) | `SearchScorer::BM25` ou `SearchScorer::TFIDF` : les deux calculs de pertinence. |
| [`ConditionOptimization`](../../src/oihana/arango/db/enums/ConditionOptimization.php) | Les options d'[`aqlSearch()`](aql/aql-operations.md#aqlsearch) | `ConditionOptimization::AUTO`, par défaut : le serveur simplifie les conditions.<br>`ConditionOptimization::NONE` : il les prend telles quelles. |
| [`CountApproximate`](../../src/oihana/arango/db/enums/CountApproximate.php) | Les mêmes options | `CountApproximate::EXACT`, par défaut : le total exact.<br>`CountApproximate::COST` : une estimation, plus rapide. |
| [`VectorSearchOption`](../../src/oihana/arango/db/enums/VectorSearchOption.php) | Une recherche par similarité | `VectorSearchOption::N_PROBE` : le nombre de groupes où chercher. |

## Les listes internes

La bibliothèque s'en sert pour elle-même. Vous n'avez pas à les employer : elles sont là pour que vous les reconnaissiez en lisant le code.

| Enum | Ce qu'il contient |
|---|---|
| [`ArangoRoute`](../../src/oihana/arango/clients/enums/ArangoRoute.php), [`CollectionRoute`](../../src/oihana/arango/clients/collection/enums/CollectionRoute.php) | Les adresses de l'API d'ArangoDB. |
| [`AnalyzerField`](../../src/oihana/arango/clients/analyzer/enums/AnalyzerField.php), [`AnalyzerType`](../../src/oihana/arango/clients/analyzer/enums/AnalyzerType.php), [`CollectionField`](../../src/oihana/arango/clients/collection/enums/CollectionField.php), [`DocumentField`](../../src/oihana/arango/clients/document/enums/DocumentField.php), [`ErrorField`](../../src/oihana/arango/clients/exceptions/enums/ErrorField.php), [`ExplainField`](../../src/oihana/arango/db/enums/ExplainField.php), [`ImportField`](../../src/oihana/arango/clients/collection/enums/ImportField.php), [`IndexField`](../../src/oihana/arango/clients/collection/indexes/enums/IndexField.php), [`ViewField`](../../src/oihana/arango/clients/view/enums/ViewField.php) | Les noms des champs échangés avec le serveur. |
| [`ArrayFunction`](../../src/oihana/arango/db/enums/functions/ArrayFunction.php), [`BitFunction`](../../src/oihana/arango/db/enums/functions/BitFunction.php), [`CastingFunction`](../../src/oihana/arango/db/enums/functions/CastingFunction.php), [`CheckFunction`](../../src/oihana/arango/db/enums/functions/CheckFunction.php), [`DateFunction`](../../src/oihana/arango/db/enums/functions/DateFunction.php), [`DocumentFunction`](../../src/oihana/arango/db/enums/functions/DocumentFunction.php), [`GeoFunction`](../../src/oihana/arango/db/enums/functions/GeoFunction.php), [`MiscFunction`](../../src/oihana/arango/db/enums/functions/MiscFunction.php), [`NumericFunction`](../../src/oihana/arango/db/enums/functions/NumericFunction.php), [`SearchFunction`](../../src/oihana/arango/db/enums/functions/SearchFunction.php), [`StringFunction`](../../src/oihana/arango/db/enums/functions/StringFunction.php) | Les noms des fonctions d'AQL. Employez plutôt les fonctions PHP qui les écrivent, comme [`dateAdd()`](aql/aql-functions-dates.md#arithmétique). |
| [`RelationalFunction`](../../src/oihana/arango/db/enums/functions/RelationalFunction.php) | Les noms des fonctions PHP de comparaison. |
| [`Edge`](../../src/oihana/arango/enums/Edge.php) | Les noms des deux bouts d'un lien. |
| [`EmptyObject`](../../src/oihana/arango/db/enums/EmptyObject.php) | L'objet vide, tel qu'il s'écrit en AQL. |
| [`FacetParam`](../../src/oihana/arango/controllers/enums/FacetParam.php), [`GroupParam`](../../src/oihana/arango/controllers/enums/GroupParam.php) | Les mots qu'un client écrit dans l'adresse. En PHP, employez `Facet` et `Group`. |
| [`FilterLookup`](../../src/oihana/arango/models/enums/filters/FilterLookup.php) | La longueur à partir de laquelle une liste de valeurs est cherchée autrement. |
| [`ReadAccess`](../../src/oihana/arango/models/enums/ReadAccess.php) | La réponse du contrôle des permissions sur un champ. |
| [`ArchivePattern`](../../src/oihana/arango/commands/enums/ArchivePattern.php), [`CompiledMasking`](../../src/oihana/arango/commands/enums/CompiledMasking.php), [`PreservedCollection`](../../src/oihana/arango/commands/enums/PreservedCollection.php) | Le nom d'une archive, la forme des règles de masquage, le nom des collections mises de côté. |
| [`ArangoConfigTrait`](../../src/oihana/arango/db/enums/traits/ArangoConfigTrait.php), [`IndexOptionsTrait`](../../src/oihana/arango/db/enums/traits/IndexOptionsTrait.php), [`QueryOptionsTrait`](../../src/oihana/arango/db/enums/traits/QueryOptionsTrait.php), [`DocumentsCommandParamTrait`](../../src/oihana/arango/commands/enums/traits/DocumentsCommandParamTrait.php) | Des constantes partagées entre plusieurs classes. |

## Voir aussi

- [Déclarer un modèle](models/declaration.md) — les clés d'`AQL`, une par une, avec ce qu'elles attendent.
- [Référence des options AQL](options.md) — les options de chaque opération, et celles des index.
- [Construire une requête AQL pas à pas](aql/aql-building-queries.md) — `Operation`, `Comparator` et `Traversal` dans une vraie requête.
