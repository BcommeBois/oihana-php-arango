# Upgrading

What to do when moving a project from one version of **oihana/php-arango** to the next.

The [CHANGELOG](CHANGELOG.md) tells the whole story of every release, in the order things happened.
This file answers a narrower question: *I am upgrading — what breaks, and what do I have to do about
it?* It starts at 1.6.0; for earlier versions, read the "Backward compatibility" paragraphs inside
the CHANGELOG entries.

## [Unreleased]

### 🚨 Breaking

#### 1. A model without `AQL::AGGREGATABLE` serves no aggregate

`?group={"agg":…}`, and `Group::AGG` in code, took any field of a model that declared no list. Such an aggregate now
leaves the answer, without an error. For each model whose clients, or whose code, aggregate :

```php
AQL::AGGREGATABLE => [ 'amount' , 'speed.value' ] , // the fields one may aggregate
```

- a model that already declares `AQL::AGGREGATABLE` has nothing to do ;
- a dimension and a count stay when an aggregate leaves ; **alone, a dropped aggregate leaves an ordinary list of
  documents** ;
- `AQL::AGGREGATABLE_POLICY => AggregatablePolicy::OPEN` keeps the former rule. Only for a model that hides nothing :
  `Field::REQUIRES` does not protect what is below an aggregated field.

A raw `Arango::COLLECT` spec does not change.

#### 2. A complex facet without `AQL::FIELDS` reads no sub-field

`EDGE_COMPLEX`, `JOIN_COMPLEX` and `ARRAY_COMPLEX` took any sub-field the request named. They now answer `400` to a
sub-field they do not declare. For each one, name what a request may read :

```php
'numbers' => [ Facet::TYPE => Facet::EDGE_COMPLEX , AQL::EDGE => 'livestocks_has_numbers' , AQL::FIELDS => [ 'value' , 'kind' ] ] ,
```

- a CSV text works too ; a path (`address.city`) is written whole ;
- `AQL::MODEL` names the target model of an edge or a join : its `Field::REQUIRES` then protect the sub-fields. An
  `ARRAY_COMPLEX` facet follows those of its own model, without anything to add.

#### 3. `FilterFunction::DATE_TIMEZONE` is removed

The `alt` function `dateTimezone` read no field. Remove it from the `alt` declarations, and from the requests, which now
answer `400`. To convert a date, use `dateLocalToUTC` or `dateUTCToLocal`. The helper `dateTimezone()` does not change.

#### 4. `existByKey()` takes the key of a document

Its first argument was read as the name of an attribute. It is now the `_key` of the document, as its name says, and the
`Arango::KEY` and `Arango::VALUE` of its init are ignored. To look for a value in another attribute, use `exist()` :

```php
$model->existByKey( 'email' , [ Arango::VALUE => 'john@example.com' ] ) ;            // before
$model->exist( [ Arango::KEY => 'email' , Arango::VALUE => 'john@example.com' ] ) ;  // now
```

#### 5. A group by an undeclared field is refused

`?groupBy=`, `?group={"by":…}`, and `Group::BY` in code, dropped a field that `AQL::GROUPABLE` does not declare. They now
answer `400`, and the message names the field. Declare the fields one may group by, or remove the others from the requests :

```php
AQL::GROUPABLE => [ 'category' => 'category' , 'year' => 'created' ] , // name in the request => field
```

- one undeclared field refuses the whole request, even beside a declared one ;
- a plain list is accepted : `[ 'category' ]` says the same as `[ 'category' => 'category' ]`, and `[ 'address.city' ]` the same as
  `[ 'address_city' => 'address.city' ]` ;
- a list written before this version opened nothing, and now opens its fields : read those you have ;
- a declared field closed by `Field::REQUIRES` is still dropped without an error ;
- a count or an aggregate without `by` does not change.

### ⚠️ Behaviour changes

#### 1. A filter through a relation may answer differently

A filter through a join or an edge now reads the relation as the projection reads it (see the
CHANGELOG). Nothing to change in a declaration ; but a request may return other documents than
before :

- **more**, through a list join (`Filter::JOINS`) : it found nothing before ;
- **fewer**, through a join declaring `Arango::CONDITIONS`, an edge declaring `AQL::WHERE` or
  `AQL::PRUNE` : the documents they mask no longer retain their parent ;
- **other ones**, through a relation declaring `Arango::SOURCE` or `Arango::PROPERTY`, or an edge
  declaring a depth : the filter now compares the anchored value, and walks the declared depth.

A vertex reached by two edges is counted once under `quant: atleast`. A test that asserted the old
answer asserted the defect : read the new one against the projection of the same relation.

#### 2. A second traversal depth may draw its own bind name

`aqlTraversalRange()` keeps `@minDepth` / `@maxDepth` while they are free or bound to the same depth.
A second traversal with another depth, in the same binds, now draws `@minDepth_<n>` instead of raising
a `BindException`. Code that read the depth back from `$binds[ 'minDepth' ]` after building two such
traversals should read the name the AQL carries.

#### 3. A vertex read through an edge is read with its own model

`getVertices()` and its variants applied the schema (when the vertex had none), the hydration mode and
the alters of the `Edges` model. They now apply those of the vertex model. Check :

- **the vertex models that declare `AQL::ALTERS`** : they now apply to a vertex too. A traversal projects
  every field of the model, so an alter that reads the database again does it for each vertex ;
- **the `Edges` models that declare `AQL::SCHEMA`, `AQL::ALTERS` or `AQL::HYDRATION`** : these describe
  the edges only. What was meant for the vertices moves to the vertex model (`AQL::FROM`, `AQL::TO`) ;
- **the calls that give an `AQL::SCHEMA`** : it was ignored when the vertex had a model, it now wins ;
- **the subclasses of `Edges` that override `getDocuments()`** to intercept the vertices : they override
  `readVertices()` instead.

#### 4. A name of `?group=` that is not an identifier is refused

The count and the aggregates of a grouped list take a name made of letters, digits and underscores, which does
not start with a digit. Any other name answers `400`. ArangoDB already refused most of them ; one case answered
`200` and no longer does : an ill-formed name on an aggregate that was dropped (unknown function, field not
allowed). Check :

- **the clients that build `?group=`** : `total_ht`, not `total-ht` ;
- **the code that calls `aqlCollect()`, `aqlAssignments()` or `aqlWindow()`** : the names it gives follow the
  same rule, and a `ValidationException` says which one does not.

#### 5. A migration that did not complete runs again, or stops `migrate`

A failed or interrupted migration counted as applied. **Before upgrading, look for one on each database** (`migrations`
is the default name of the tracking collection) :

```aql
FOR m IN migrations
  FILTER m.additionalType == "UpdateAction" AND m.actionStatus != "completed"
  RETURN KEEP( m , "_key" , "actionStatus" , "startTime" , "error" )
```

An empty answer : nothing to do. Otherwise, check the data of each migration it lists :

- `failed` : the next `migrate` runs it again. If it is old, or cannot run twice, see first what it would change today ;
- `active` : `migrate` stops, with exit code 1. Once checked, `migrate --forget=<version>` makes it pending, and the
  next `migrate` runs it ;
- the data are right and the migration must not run again : set `actionStatus` to `completed` on its row.

#### 6. An edge to a deleted document leaves the answers

A relation no longer serves, counts, filters on or groups by a document that is gone (see the CHANGELOG). Nothing to
change in a declaration ; but on a base that holds such edges :

- a single relation answers another document, or `null`, where it answered an object whose fields were all `null` ;
- a list is shorter, and a count smaller ; a facet no longer has a row for the value `null` because of them ;
- a filter such as `{"key":"groups[*].name","op":"ne",…}` no longer retains a document by an edge that leads nowhere.

Code that skipped the empty objects by hand still works. The edges themselves stay in the base : purge them there.

The AQL of every traversal gains a `FILTER <vertex> != null` : a test that compares it word for word has to follow.

#### 7. Two models that lead to each other through their joins

A join now projects the relations of its target model. Two models whose joins lead to each other are refused with an
`UnexpectedValueException`, where the server refused the query : pin the `AQL::FIELDS` or the `AQL::SKIN` of one of them.

#### 8. `doctor` fails on a class that does not exist

`doctor`, with or without `--apply`, exits on 1 when an `AQL::SCHEMA` names a class PHP cannot find. A deployment that
stops on that code stops there. Run `doctor` once before : correct each name it gives, or remove the `AQL::SCHEMA` of a
model whose documents are plain objects on purpose. The notes it now prints change no exit code.

A script of your own that calls the `doctor` action without `ArangoCommand` declares the `edges` option in its input.

#### 9. A facet that cannot be read answers `400`

A facet dropped in silence answered a `200` and a list wider than asked. Check **the clients that build `?facets=`** :

- a facet the model does not declare, an unknown operator or aggregator, an object without `val`, a value of the wrong
  shape : `400` ;
- `"a,b,-c"` : one of `a` and `b`, and not `c`. It used to depend on the order of the values.

And **the declarations of the facets** : an unknown operator, aggregator, direction or `alt` function was a line
in the log, or the default. It now raises its exception, a `500`, as soon as a request uses the facet : look for
`prepareFacets failed` in the log first.

#### 10. A filter that cannot be read answers `400`

Check **the clients that build `?filter=`** :

- **a boolean** is `true` or `false`, without quotes : `"true"`, `1` and a missing `val` answer `400`. `null` finds the
  documents without a value, where it found the false ones ;
- **a timezone** (`tz`, or an `alt`) is a known name, with its capitals : `Europe/Paris` ;
- **a distance** has a complete point and a radius, all numbers. A document without coordinates no longer answers.

The parameters `group`, `groupBy`, `bounds` and `facetCounts` written with brackets answer `400` as well.

Two answers change without an error : a search with an empty word, or with `%` or `_`, finds fewer documents ; the
`count` of a bound that declares `Bound::MAX` or `Bound::IGNORE` alone is smaller. A test that compares the AQL of a
`distance` filter, or of the count of a bound, word for word has to follow.

#### 11. A Casbin rule that cannot be removed throws

`removePolicy()`, `removePolicies()` and `removeFilteredPolicy()` throw a `Casbin\Exceptions\CasbinException` when the
database refuses or does not answer. With `CasbinPolicySync`, the exception leaves the `delete()` that started it, and a
controller answers `500` :

- **a permission or a policy** : nothing is deleted, the same request can be sent again ;
- **an edge, a role, a user or a service** : it is already deleted, only its rules remain. Rebuild the rules from the graph.

Check the code that calls these methods outside a controller, a command for example : it has to catch the exception, or to
stop. A field is also loaded as it is stored, with its spaces : a rule written by hand with a space around a value no
longer matches.

#### 12. `upsert()`, `repsert()` and `truncate()` emit their signals

They emit `beforeUpsert` / `afterUpsert` and `beforeTruncate` / `afterTruncate`, and invalidate the services of
`Arango::INVALIDATES`. Check two things :

- **a listener that throws** now stops these calls, as it stops the other writes ;
- **a `truncate()` inside a transaction** invalidates the caches before the commit : invalidate them again after it.

#### 13. A tolerant search answers more documents

`Search::FUZZY` compares the analyzed word, no longer the word as it was typed. On a field with a text Analyzer, a
mistyped word with a capital or an accent now finds its documents, and the stems are compared : more documents answer,
some of them unrelated, mostly for the short words. Declare `Search::FUZZY_MIN` to leave those exact.

A field searched through an Analyzer that cuts a word in several pieces, such as `ngram`, no longer tolerates an edit
under this Analyzer. The others of the same field still do.

#### 14. `exist()` counts the values found, not the documents

Nothing changes when one document at most holds each value, as with `_key`. On another attribute, a value several documents
hold now answers `true`, and no longer hides a missing one. Code that read `false` as « held more than once » must count
the documents instead.

#### 15. `last()` follows the request, and `count()` the scope of its route

- `last()` of a model honours `active`, the facets, the filter, the search and the conditions it is given, as `list()`
  does. `GET …/last` hands them over : on an activable model, it no longer returns an inactive document by default.
- `beforeModelCall()` now receives `Arango::ARGS`, `Arango::BINDS`, `Arango::CONDITIONS`, `Arango::LANG` and
  `Arango::DEFAULT_LANG` for a count. A hook that skipped its scope when the placeholders were absent now applies it : the
  number may be lower, and a hook that answers `404` for an unknown parent does so on `…/count` too.
- `get()` of a controller honours `Arango::ACTIVE` of its init. It only read the request.
- An unknown cursor option throws on `last()` and `exist()`, as on the other reads.

#### 16. The default variables of a model reach every read

`AQL::BINDS` of a model reached `get()` and the traversals only. The values given to a read still win ; nothing changes for a
model that does not declare any. A read that relied on the refusal of a missing variable now runs with the default.

#### 17. `getStats()`, `getProfile()` and `getExtra()` of a model speak of that model

They answered for the last query of the connection, whichever model ran it. They now answer for the last query of the model
they are called on. Code that ran a query through one model, or through the façade, and read its statistics on another
model must read them where the query ran : on that model, or on `getDatabase()`.

#### 18. A locked field answers no parameter, whatever its name

`Field::REQUIRES` was looked up under the name a parameter asked for. It is now looked up on the attribute the parameter
reads, under every name and in every skin. Nothing opens ; without the right, some requests now find nothing, or leave a
group, a bound or a sort out. Check these three declarations :

- **an attribute served twice**, open under one name and locked under another : it is locked for every parameter. If the
  open name is meant, remove the lock ;
- **an object or a list that holds a locked field** : grouping by it, aggregating it or comparing its value is refused.
  Declare the open sub-field instead (`address.zip`). Its presence, its number of elements and an `alt` `pluck` of an open
  sub-field still work ;
- **a condition (`Field::WHEN`, `Field::ELSE`, `Field::WHERE`) or a relation** that reads the attribute of a field locked
  under another name : the field that carries it now leaves the answer, as it did under the same name.

In code : `FilterTrait::matchFieldsAuthorized()` takes the projections of the model (`modelProjections()`) in place of its
fields. A filter written as a callable is gated on the presence of its attribute only : if it reads a value, call
`isReadAuthorized()`. See `wiki/en/projection.md`.

#### 19. The locks of a linked document count too

A parameter that reads a related document follows the `Field::REQUIRES` of its model. Nothing opens ; check these points :

- **a facet or a bound on a relation** only names a collection, which leads to no lock. Name the model beside it
  (`AQL::MODEL => 'staff.model'`) if it holds a locked field. Without it, nothing changes ;
- **a scope built with `compileVertexPredicate()`** in a hook now follows the locks of the two ends of the edges. If it
  must read a field the caller may not, write its AQL by hand, or give no authorizer. To count one end only, pass the
  direction as the new fourth argument ;
- **a group by a relation** : a `Field::REQUIRES` written on the dimension no longer replaces the lock of the relation
  definition, nor those of the related model. They all count ;
- **`Filter::JOINS_COUNT`** leaves the answer with the locked join that reads the same references ;
- **`Arango::CONDITIONS` of a join** : in a filter, the third argument now holds `Arango::AUTHORIZER` when the request
  has one, and nothing else. A condition that skips its scope without an authorizer now applies it there too.

In code : a class that overrides `prepareFacetEdge()`, `prepareFacetJoin()`, `prepareSimpleConditions()` or
`compileVertexPredicate()` must accept their new optional last argument.

#### 20. A relation no longer serves what the related model locks

The fields a relation declares (`AQL::FIELDS`, `AQL::SKIN_FIELDS`) follow every `Field::REQUIRES` of the related model, at
any depth and in every skin. Nothing opens ; without the right, some relations now serve less. Check these points :

- **an object or a list that holds a locked field**, served as a whole (`'address' => []`) : it leaves the answer. Declare
  the open sub-fields (`Filter::DOCUMENT` or `Filter::MAP`, with `Field::FIELDS`) and only the locked ones leave ;
- **a condition** (`Field::WHEN`, `Field::ELSE`, `Field::WHERE`) that compares a locked field : the field that carries it
  leaves the answer ;
- **`AQL::PROPERTY` of an edge** that names a locked field : the relation gives `null`, or an empty list ;
- **a relation left without any field**, by the permissions or by the skin, gives an empty object when the related model
  holds a locked field, where it gave the whole document.

To open a field through one relation on purpose, declare `Field::SELF_REQUIRES` on it, or on the relation beside
`AQL::PROPERTY`. See `wiki/en/edges-joins-projection.md`.

#### 21. A document that holds a locked field is no longer served as a whole

A model that declares no field for the requested skin serves the stored document. If one of its fields is locked
(`Field::REQUIRES`), in any skin, a caller without the right now receives an empty object, with the relations open to
them. Declare the open fields of that skin to serve them. A property route is not concerned, unless the property itself is
locked. See `wiki/en/projection.md`.

#### 22. The operations on the elements of a list follow its lock

For a caller who may not read the whole list, `ArrayPropertyController` no longer answers the stored one after a write :
it answers `null`, or the elements without their locked fields. `hasItem()` answers `404`. The write itself does not
change. A client that shows the list after a write needs the right to read it. See `wiki/en/controllers/README.md`.

#### 23. `EdgesController` ignores a body nothing declares

`POST` stored the whole body on the link. It now stores the fields of `Arango::PAYLOAD`, and none without it. For each
edges controller whose clients send fields, declare them :

```php
new EdgesController( $container ,
[
    EdgesController::EDGES => Models::USER_HAS_ROLES ,
    Arango::PAYLOAD        => [ HttpMethod::POST => [ 'since' => AQLType::STRING ] ] ,
]) ;
```

A controller whose clients send no body has nothing to do. `insertEdge()`, called in code, does not change. See
`wiki/en/controllers/README.md`.

#### 24. A verb `Arango::PAYLOAD` does not cover answers `405`

It took the whole body. For each controller that declares a payload, check that every write verb of its routes is covered,
by itself or through `HttpMethod::ALL`. An empty list (`HttpMethod::PATCH => []`) opens the verb without taking any
field. A documents controller without any payload does not change. See `wiki/en/controllers/payloads.md`.

#### 25. `fillable` is removed

The list was never applied to a write. Remove `'fillable'` from the models : left there, it is ignored. **If you relied on
it, your routes accept more than you think** : declare the fields in the `Arango::PAYLOAD` of the controller. The unused
`prepareDocument()` leaves with it.

#### 26. A `PATCH` keeps the relations it does not name

A field of type `AQLType::EDGE` absent from the body removed its edge. It now leaves it, and its `Arango::DEFAULT` only
applies to `POST` and `PUT`. A client that relied on the absence to remove an edge sends `null`. See
`wiki/en/controllers/payloads.md`.

#### 27. `Arango::TOUCH` leaves the `EDGE` relations

It never dated anything there : remove it from the declarations of type `AQLType::EDGE`. Left there, it is ignored.

#### 28. `deleteEdge()` refuses to empty a collection

Without `$from`, `$to` nor `AQL::FILTER`, it throws an `InvalidArgumentException`. Call `truncate()` to delete every edge.
It also reads `AQL::OPERATOR` and `AQL::DOC_REF`, which it ignored : check the calls that give them.

#### 29. `arrayMove()` does not add an absent value

It leaves the document as it is, its `modified` date included, and `PATCH …/{property}/{value}` answers `404`. To add an
element at a given place, add it first with `arrayInsert()`, then move it. In a list with duplicates, only the first one
moves. See `wiki/en/db/arrays.md`.

#### 30. A replaced document keeps `created`

`replace()`, `repsert()` and `PUT` removed it when the new document had none. It now stays. A write that must leave no
date passes `Arango::TOUCH => false` : it then stamps no `modified` either. The dates already lost do not come back. See
`wiki/en/models/writing.md`.

#### 31. A maximum no longer answers the documents without a value

A filter or a facet that only gives a maximum (`lt`, `le`, a `between` without `min`) kept every document where the value is
missing. The lists it filters are now **shorter**, and so are their totals and their counts. The negation of such a filter
gains the documents it lost.

- A client that relied on it to find the missing values asks for them : `{"key":"width","val":null}`.
- To keep both, write a group : `["or",{"key":"width","op":"le","val":1000},{"key":"width","val":null}]`.
- A test that compares the AQL of these operators has to follow : `(doc.x > null && doc.x <= @v)`.

See `wiki/en/db/filter.md`.

#### 32. `aqlValue()` escapes the backslashes

`aqlValue()` and `aqlDocument()` left a backslash as it is. They now escape it, so that the text comes back as it was.

- A code that doubled its backslashes to work around it writes them once.
- An expression that starts and ends with a text, `'a' < 'b'`, is no longer taken for code : declare it in
  `AQL::RAW_VALUES` or `AQL::RAW_KEYS`.
- `INF` and `NAN` throw an `UnsupportedOperationException`.
- To keep `'123'` or `doc.name` a text, prefer `aqlString()` to `betweenQuotes()`, which escapes nothing.

See `wiki/en/db/helpers.md`.

#### 33. The log of a list that fails holds no value

A list or a federated search that fails logs the files, the lines and the functions, starting with the error itself. The
`args` of each call are gone : a script that read the searched text or the filters there finds them no more.

The logs already written still hold these values, and may have to be purged. See `wiki/en/clients/resilience.md`.

#### 34. A response that cannot be read raises an error 502

A response of ArangoDB that is cut, empty or not JSON gave `null`, read as an empty list or an empty document. It now
raises an `HttpException` with the code `502`. So does `new Cursor()` on a response without `result`.

A direct call to a route that does not answer JSON must say so, otherwise it raises this error :

```php
$client->request( 'GET' , '/_admin/metrics/v2' , headers : [ 'Accept' => 'text/plain' ] )->raw ;
```

The same goes for an asynchronous call (`x-arango-async`), whose response is empty. The responses to `HEAD`, the `204` and
the `304` stay readable without a body.

#### 35. Several endpoints : the next one is tried when one cannot be reached

Nothing to do. With several `endpoints`, a server that is down no longer raises an error as long as another one answers. An
application that did this itself may drop its code. See `wiki/en/clients/resilience.md`.

#### 36. `doctor --apply`, `analyzers --sync` and `views --sync` fail when something is left

They ended on 0 while an index, an analyzer or a View was not created. They now end on 1 as soon as something is left :

- `doctor --apply` : an index the server refuses. Also, in a run that creates another index of the same collection, a drifted
  index without `--force`, or an index nothing declares : such a run ended on 0, and the next one on 1 ;
- `analyzers --sync` : a creation that fails, or a drifted analyzer without `--force` ;
- `views --sync` : a creation or an update that fails, or an invalid declaration.

A script that chains them with `&&` now stops there : read what the command says and correct it, or add `|| true` where
the rest must go on. The report modes (`--diff`, `doctor` alone) do not change.

In PHP, `$report->applied` still tells that something was done. To know whether everything is, read `$report->settled()`.

#### 37. Only the account that made an archive reads it

A dump writes its archive in `0600`, where the umask used to decide, `0644` most of the time. A script that copies the
archives with another account no longer reads them : run it with the account of the dump, or give the archive back the
permissions it needs once the dump is over. The archives already there keep theirs : `chmod 600` them if they hold
personal data in clear.

#### 38. The password is no longer among the arguments of the tools

`getArangoDumpArguments()` and `getArangoRestoreArguments()` leave the password out : `arangoDump()` and `arangoRestore()`
give it on the standard input, and the tool prints one more line, « Please specify a password ». A class that overrides
`runProcess()` receives it as a third parameter, `?string $password`, and must hand it over.

`--password` typed on the command line of the console is still among the arguments of the console : keep the password in the
configuration.

#### 39. A masking rule on an unknown collection stops the dump

`clients.email` where the collection is `customers` was ignored, and the emails left in clear. The dump now stops before it
starts, with the name of the rule, and so does `--dry-run` : run it once per profile that masks. The rules need the list of
the collections, so the HTTP API must answer. The default rules (`*`) need no list.

A rule that finds no value is a warning, and the dump goes on. An archive made before may hold data in clear : check the
ones that were shared.

#### 40. A restore keeps the archive

`restore` deleted the archive it had restored, when it was not encrypted. The archives now stay in the directory of the
dumps : clean it with `dump --prune`, or delete the file yourself. `restore --last`, run twice, restores the same archive
twice, where it used to take the previous one.

#### 41. A facet through a relation compares the type it receives

A `Facet::EDGE` or `Facet::JOIN` facet turned every value into a text. ArangoDB ranks the numbers before the texts, so
`{"area":{"op":"le","val":100}}` answered every document. A number is now compared to a number, a boolean to a boolean, as
in a `Facet::FIELD` facet.

- A field that keeps digits in a text, a zip code for example, no longer answers a number : send `{"zip":"97400"}`, not
  `{"zip":97400}`.
- `_key`, `_id`, `_rev`, `_from` and `_to` are not concerned : a number sent for one of them is still read as a text.
- A negative number is a value : `{"level":-2}` asks for the level −2, where it was read as an exclusion. On a field that
  holds texts, exclude with the text `"-2"`. On a key, `-1234` still excludes.
- A facet that turned the field into a text to make up for this, `Facet::ALT => 'toString'` for example, now compares that
  text to a number, and answers nothing : remove the `Facet::ALT`, or send a text.

#### 42. A deleted permission leaves the rule another one still gives

Two permissions may write the same rule. Deleting one took the rule away from a subject that held the other. The rule now
stays as long as one of them gives it : to remove a right, delete, or detach, every permission that writes it.

#### 43. A traversal with a minimum depth and no maximum is refused

`aqlTraversal()` and `aqlTraversalRange()` wrote `3..`, which ArangoDB does not read : the query already failed. They now
throw an `UnexpectedValueException`. A maximum alone, which failed too, starts at the first level.

#### 44. `Arango::OMIT_WHEN` holds for the document an `upsert()` creates

It only applied to the update. The attributes it names are now left out of the document created as well, and an empty list
keeps the `null` values, as in `insert()`. Without the option, nothing changes.

#### 45. A question on the existence of an object may throw

`collectionExists()`, `viewExists()` and `analyzerExists()`, of a model or of `ArangoDB`, throw an `ArangoException` when the
server does not answer or refuses the account. `false` now means that the object does not exist. A script that ran on after
a `false` stops : this is the point. Catch the exception where going on is right.

#### 46. `migrate --down` refuses a migration without its file

Nothing is rolled back, and the command ends on 1. Put the file back, or run `migrate --forget=<version>` to drop its
tracking row without undoing anything.

#### 47. The sync of a View detaches the collections nothing declares

`viewSync()`, `views --sync` and `doctor --apply` remove the link of a collection the declaration does not name. Run
`views --diff` first : it lists them as « linked on the server but not declared ». Two models on two collections cannot
share one View, each sync would detach the collection of the other : give each its own.

#### 48. An interrupted command ends with the code of the signal

130 on `Ctrl+C`, 143 on `kill`. A script that reads the exit code of `command:arangodb` may meet them.

#### 49. A result received in several batches is read once

A second read of the same cursor, or a second `getResult()` for the same query, answered the last batch only. It now throws
a `RuntimeException`. Keep the array of the first read. A result that fits in one batch is still read again.

#### 50. 27 values of `Filter` are gone

`CAST`, `CAST_CHAR`, `CAST_DOUBLE_PRECISION`, `CAST_FLOAT`, `CAST_INT`, `CAST_NUMERIC`, `CAST_TINY_INT`, `CONCAT`, `DATE`, `FILTER`,
`FLOAT`, `IMAGE`, `LOWER`, `MEDIA_SOURCE`, `MEDIA_THUMBNAIL`, `MEDIA_URL`, `PERMISSIONS`, `PHOTOS`, `PRECISION`, `SCALE`, `STRING`,
`THESAURUS_IMAGE`, `THESAURUS_URL`, `TYPE`, `UPPER`, `URL_API`, `VALUE`. No projection applied them : `Filter::DEFAULT` gives the same
answer. For the effect their name promised, use `Filter::DATETIME`, `Filter::NUMBER` or `Field::ALTERS` (`[ 'upper' ]`).

#### 51. The client has no `create`, `reconnect` nor `debug` option

In a configuration array, the three keys are ignored : remove them when convenient. The constants of `ArangoConfig` and
`ClientOptions`, the properties and the named arguments of `new ClientOptions()` are gone : code that names them fails.

#### 52. `insert()` and `insertEdge()` apply `Arango::OPTIONS`

The options were ignored. Read again what your insertions give : `overwriteMode : "ignore"`, for example, now keeps the
document that exists, and `insert()` returns `null`.

#### 53. A condition that holds an "or" applies whole

Among several conditions, `aqlFilter()` puts between parentheses one that holds an "or" (`doc.x == 1 || doc.y == 1`) or a
choice (`a ? b : c`). A read, a write or a deletion that took such a condition without its own parentheses may find **fewer**
documents than before : those it no longer finds did not meet its other conditions. Nothing to change in a declaration ; a test
that compares the text of such a query reads the parentheses.

`aqlPrune()` does the same with the stop conditions of a traversal, which may then walk **further** than before.

#### 54. `Arango::IN` never reads more than the names it gives

A name the skin does not serve, or that no field declares, brought the whole document. Only this name comes now. Check two
points :

- **a property route called with a skin that does not serve the property** : the value comes as the model declares it, as with
  the skin that serves it. A relation declared with `Filter::EDGE` or `Filter::JOIN` gives an object where it gave a list, and
  `Field::ALTERS` applies ;
- **code that passes `Arango::IN`, then reads another property of the document** : it is no longer there. Name every property
  you read. An empty name gives an empty document.

See `wiki/en/projection.md`.

#### 55. The conditions of a controller reach the writes of a list

A condition that `beforeModelCall()`, or the init of the controller, gives to an `ArrayPropertyController` was read by the
existence probe only. The five writes now carry it too, in their own `FILTER`.

- a document that leaves the scope between the probe and the write is no longer written ;
- `addItem()`, `removeItem()`, `reorderItems()`, and a `moveItem()` by value, answered `200` with an empty result when the write
  matched no document. They now answer `404`, and `afterArrayWrite()` does not run ;
- in code, `arrayInsert()`, `arrayMove()`, `arrayRemove()`, `arrayReorder()` and `arrayUpdate()` read `Arango::CONDITIONS` and
  `Arango::BINDS`, which they ignored. A call that already gives them must give conditions the document meets.

#### 56. A write no longer reads the query string

`POST`, `PATCH` and `PUT` took a field of `Arango::PAYLOAD` from the query string first, then from the body. They now read the
body only. A client that gives a value to write in the URL (`PATCH /books/12?pages=900`) must send it in the body : left in the
URL, it is ignored without an error. `ControllerParam::PARAMS_STRATEGY` no longer acts on a payload, and the reads do not change.
See `wiki/en/controllers/payloads.md`.

#### 57. The `afterDelete` signal of `deleteEdge()` carries a list

It carried the first removed edge, or `null`. It now carries the list of every removed edge, empty when there is none, like
the signal of `deleteEdges()`. A listener connected to the `afterDelete` of an `Edges` model that reads `$notice->data->_from`
has to go through the list. `CasbinPolicySync` and `UserMaxLevelResolver` already do. What the method returns does not change.

#### 58. `delete()` returns a list when one value deletes several documents

`$books->delete( [ Arango::KEY => 'shelf' , Arango::VALUE => 's1' ] )` deletes every book of the shelf. It returned the first one,
and gave it alone to the `afterDelete` signal. When it deletes several documents, it now returns their list, and the signal carries
it. Code that reads `$deleted->_key` or `$notice->data->_key` after such a call has to go through the list. A deletion by `_key`,
or by any unique attribute, does not change. The edges left by the previous deletions are not removed :
`command:arangodb doctor --edges` counts them.

#### 59. `?near=` orders the lists by distance

`DocumentsController` ignored `?near=`. It now reads it. Check the clients that send it already :

- without a `?sort=`, their list is now ordered from the nearest to the farthest, before the default sort of the model and of the
  controller. This needs the key of the point in `AQL::SORTABLE` ; otherwise, the order does not change ;
- a `?near=` that is not a JSON object answers `400`.

In code, `Arango::NEAR` without `Arango::SORT` also comes before `AQL::SORT_DEFAULT`. A controller that read `?near=` itself, in
`beforeModelCall()`, can drop that code.

#### 60. A `Facet::LIST_FIELD_SORTED` facet orders the list and keeps the other conditions

Only the models that declare this type of facet are concerned. When a request asks for it :

- the conditions written after it apply : another facet, the filter, the search, `Arango::CONDITIONS`. They were ignored, so a list,
  a count or a bound can now be smaller ;
- without a `?sort=`, and with two values or more, the documents that hold the first value asked for come first, before the
  default sort of the model and of the controller. To keep the default order, declare `Facet::LIST_FIELD` instead : it keeps the
  same documents.

A subclass that calls or overrides `prepareFacetIn()` or `prepareFacetListField()` drops the last parameter, `$sortable`.

#### 61. The facet counts and the bounds follow `Field::WHERE`

Only the models that declare `Field::WHERE` on a list, and count or measure that list, are concerned :

- the counts and the bounds no longer include the elements the response leaves out ;
- when the condition reads a variable (`aqlBindRef( 'regions' )`), `facetCounts()` and `bounds()` need it in `AQL::BINDS`, as
  `list()` does, whatever the skin. Without it, the query fails. `DocumentsController` gives the three calls the same variables ;
- a `Facet::FIELD` facet or a bound on the list itself, or on the object that holds it, is no longer answered.

#### 62. The filters and the facets follow `Field::WHERE`

Only the models that declare `Field::WHERE` on a list, and filter that list, are concerned :

- a filter or a facet no longer finds a document by an element the response leaves out. `none`, `all` and a number of elements
  are answered on the visible elements too ;
- a filter written in your code follows the condition as the one of a client does. To read every element, write a raw
  condition (`AQL::CONDITIONS`) ;
- when the condition reads a variable (`aqlBindRef( 'regions' )`), every call that filters the list needs it in `AQL::BINDS` : `count()` as
  well as `list()`, and the calls on another model whose filter goes through a relation to this one. Without it, the query fails ;
- a filter or a facet that compares the object holding the list answers `false`. Testing its presence still works.

A subclass that overrides `prepareFacetIn()`, `prepareFacetList()`, `prepareFacetListField()`, `prepareFacetListFieldSorted()`,
`facetInRank()` or `prepareFacetField()` adds the last parameter, `array $init = []`. One that overrides `prepareFilterArray()` or
`buildMatchCondition()` adds `?string $stored = null`.

#### 63. The sort, the grouping and the simple search follow `Field::WHERE`

Only the models that declare `Field::WHERE` on a list, and sort, group or search on that list, are concerned :

- the order of `?sort=` and `?near=`, the groups, the aggregates and `?search=` no longer depend on an element the response leaves out ;
- when the condition reads a variable (`aqlBindRef( 'regions' )`), the calls that sort, group or search on the list need it in `AQL::BINDS`.
  This includes the default sort and the tiebreaker of the model, even in a skin that does not show the list. Without it, the query fails ;
- a sort, a group or an aggregate on the object that holds the list is left out. So is a search field, and a search left with no field
  finds nothing ;
- a computed aggregate (`AggregateExpression`) still reads what its `compile()` writes.

#### 64. A search through a View leaves out the lists restricted by `Field::WHERE`

Only the models that declare `Field::WHERE` on a list, and search that list through `AQL::VIEW`, are concerned. Their `?search=` no longer
finds a document by any element of the list, **visible or hidden**, because the index of a View cannot tell them apart. When the View
searches no other field, the search finds nothing.

To find the documents by a visible element, use a filter on the list (`?filter=`). There is nothing to do on the server : the View keeps its
definition, and `viewDiff()` reports no change.

#### 65. `update()`, `updateDate()`, `replace()` and `get()` refuse an attribute without its value

Only the calls that give `Arango::KEY` with an attribute other than `_key`, `_id` and `_rev` are concerned. When `Arango::VALUE` is missing or
`null`, they throw an `InvalidArgumentException` instead of matching every document that does not have the attribute :

```php
$users->get( [ Arango::KEY => 'email' , Arango::VALUE => $email ] ) ; // throws when $email is null
```

Check the value before the call when it may be `null`. To find the documents that do not have an attribute, use `list()` with a filter or a
condition ; to change them, pass the keys found to `updateMany()`.

#### 66. `update()`, `replace()` and `updateDate()` return a list when one value writes several documents

`$users->update( [ Arango::KEY => 'city' , Arango::VALUE => 'Lyon' , … ] )` writes every user of the city. It returned the first one, and gave
it alone to the `afterUpdate` signal. When it writes several documents, it now returns their list, and the signal carries it ; `replace()` and
`updateDate()` do the same, the latter without a signal. A write by `_key`, or by any unique attribute, does not change. Three things to check :

- code that reads `$user->_key` after such a call, or `$notice->data->_key` in a listener, has to go through the list ;
- the relations given with the write (`Arango::RELATIONS`) are now written for every document, not for the first one only ;
- the three methods are declared `null|array|object`. A subclass that overrides one of them as `?object` and returns the result of the parent
  has to widen its own return type.

#### 67. The writes of an embedded array refuse an attribute without its value, and return a list when it is shared

Only the calls of `arrayInsert()`, `arrayRemove()`, `arrayMove()`, `arrayReorder()` and `arrayUpdate()` that give `Arango::KEY` with an attribute
other than `_key`, `_id` and `_rev` are concerned. Three things to check :

- when `Arango::OWNER` is missing or `null`, they throw an `InvalidArgumentException` instead of writing every document that does not have the
  attribute. `arrayContains()` throws it too. Check the value before the call when it may be `null` ;
- when several documents hold the value, the method returns their list instead of the first one, and the `afterUpdate` signal carries it. Code
  that reads `$playlist->_key` after such a call, or `$notice->data->_key` in a listener, has to go through the list. In an
  `ArrayPropertyController`, `afterArrayWrite()` runs once for each document written ;
- the five methods are declared `null|array|object`. A subclass that overrides one of them as `?object` and returns the result of the parent
  has to widen its own return type.

#### 68. A document created with its own `created` date keeps it

`insert()`, `insertEdge()`, and the creation made by `upsert()` and `repsert()`, replaced the `created` of the document with the present moment.
They now keep it. Four things to check :

- a document copied from another one, with its `created` still in it, keeps the date of the original. Remove it to date the copy :
  `Arango::REMOVE_KEYS => [ 'created' ]` ;
- a route whose `Arango::PAYLOAD` declares `created` for `POST` now lets the client choose that date. Remove the field from the payload if it must
  not. Without a payload, the `created` of the body is ignored ;
- the date is stored as it is given. A `created` written in another form than `2024-05-12T00:00:00.000Z`, or in local time, was replaced ; it is now
  compared as a text with the others when a list is sorted ;
- the documents already stored do not change. The next write that gives their `created` corrects it.

#### 69. `oihana/php-core` is updated with the library

The reads call `formatDates()`, a function that `oihana/php-core` gained on 2027-01-01. With an older copy of that package, `list()`, `count()` and
`last()` stop on `Call to undefined function oihana\core\date\formatDates()`, even without a filter.

The models of edges and `doctor` call `dependencyName()`, which the package gained the same day, after `formatDates()`. With an older copy, a model of
edges whose `AQL::FROM` or `AQL::TO` is not found is no longer built, and stops on `Call to undefined function`.

`composer update` updates both. `composer update oihana/php-arango` alone does not : `dev-main` accepts the copy already installed. Name the two
packages :

```bash
composer update oihana/php-arango oihana/php-core
```

#### 70. The counter of an embedded array is its length, whatever the write

Only the models that declare `Arango::COUNTER` in `AQL::ARRAYS` are concerned. `insert()`, `update()`, `updateMany()`, `replace()`, `upsert()` and
`repsert()` now set the counter when they give the array. Two things to check :

- a counter given by hand along with the array is replaced by the length of the array. Code that kept another number there, such as a total that
  lives elsewhere, needs an attribute of its own ;
- the documents already stored do not change, and some of their counters may be wrong. The next write of the array corrects them, or this query :

```aql
FOR doc IN posts
    FILTER IS_ARRAY( doc.tags ) AND doc.numberOfTags != LENGTH( doc.tags )
    UPDATE doc WITH { numberOfTags : LENGTH( doc.tags ) } IN posts
```

#### 71. `insert()` with an `overwriteMode` keeps the creation date, and the arrays

Only the calls of `insert()` and `insertEdge()` that give `overwriteMode : "update"` or `"replace"` in `Arango::OPTIONS` are concerned, when the
document already exists :

- it keeps its `created`, which was replaced with the present moment. Give a `created` in the document to change it ;
- with `"update"`, it keeps the arrays of `AQL::ARRAYS` that the new document does not give. They were emptied, with their counters. To empty one,
  give it : `'tags' => []`.

The dates and the elements already lost are not restored.

#### 72. `Arango::ACTIVE` also reads `true` and `false`

Only the models that declare `Arango::ACTIVABLE` are concerned. `Arango::ACTIVE => true` found the documents whose `active` is `1`, and now finds
`true` as well ; `false` finds `0` and `false`. Two things to check :

- a collection that holds both forms answers more documents. The controllers ask for the active documents by default, so their lists are concerned ;
- the `@active` variable of the query now holds a list. A condition of yours that reads it, such as `doc.shop.active == @active`, becomes
  `doc.shop.active IN @active`, and a variable of your own needs another name.

#### 73. `Arango::PREFIX` declares the name it gives to the document

`get()`, `exist()`, `update()`, `replace()`, `delete()` and the methods of the embedded arrays failed with a `404` as soon as `Arango::PREFIX`
held another name than `doc`. They now write `LET user = doc` themselves. If you wrote it by hand in the `Arango::VARIABLES` of a `get()`,
remove it : the server refuses a variable assigned twice.

#### 74. `AQL::DOC_REF` names the vertex in the whole query

`getVertices()` and `hasOutboundVertex()` needed `AQL::DOC_REF` and `AQL::VERTEX_REF` together, and `countVertices()` read the second alone.
One of the two is now enough in these methods and their neighbours, and `AQL::VERTEX_REF` is read when both are given.

If a `getVertices()` gave `AQL::DOC_REF` the name of the **edge** to return the edges, write `AQL::RETURN => 'edge'` instead : it now fails, or
returns the vertices when `AQL::VERTEX_REF` is given too.

#### 75. `injectFilter()` takes every form of `alt`

Nothing to do for a call. A class that overrides `injectFilter()` from a parent that uses `InjectFilterTrait` gives its `$alt` the same type, or PHP
refuses the class : `null|string|array|AltChain $alt = null` in place of `?string $alt = null`.

#### 76. `Arango::RELATIONS` is written, or refused, where it was left out in silence

Look for the calls that give `Arango::RELATIONS` to one of these :

- `upsert()` and `repsert()` now write the edges. By default, the new edge replaces those the document had under the same name : give
  `Arango::UNIQUE => false` to add one, or take the option out to write none ;
- `upsert()` and `repsert()` with an `Arango::RETURN` that does not give the document back throw an `UnexpectedValueException`, once the document is
  written : keep `Clause::NEW`, or `Clause::WITH_STATUS` with `Arango::RAW => true` ;
- a relation without `Arango::TYPE` is now an edge, whatever the method ;
- a relation of another type is neither written nor refused, as before : code that carries its own relations has nothing to change ;
- `updateMany()` throws an `InvalidArgumentException` for an edge, before it writes anything : call `update()` for each document, or write the edges with their model.

#### 77. `Arango::FACETS` is refused when it is not an array

A call written in PHP that gives facets as a JSON text, an object, a number or a boolean now throws a `RequestValidationException`, of code `400`.
They were left out in silence, and the call answered every document.

Look for `Arango::FACETS => '…'` and for facets read with `json_decode( $json )` : give an array, `json_decode( $json , true )`. `null` and an
empty array still choose nothing, and `?facets=` in a URL does not change.

#### 78. `Arango::OFFSET` skips without a limit

`Arango::OFFSET` given without `Arango::LIMIT`, or with a limit of `0`, was left out in silence : the read returned every document. It now returns those
that follow. This holds for `list()`, `stream()`, `getVertices()` and its shortcuts, `aqlLimit()`, and `?limit=0&offset=20` in a URL.

Look for the calls that give an offset and no limit : take the offset out to keep every document. Beside it :

- a negative offset skips nothing, and keeps the limit. It used to drop the limit, and every document was read ;
- `foundRows()`, and the `total` of a list served over HTTP, count every document when an offset is given alone ;
- the cursor option `stream` is refused with an offset alone, as it is with a limit.

#### 79. `insert()` reads `Arango::TOUCH`

`Arango::TOUCH => false` given to `insert()` or `insertEdge()` was left out in silence : `modified` was replaced by the present moment, and `created` was
added when it was missing. No date is written now, and the document keeps the ones it gives, as with `repsert()`.

Look for the calls of `insert()` and `insertEdge()` that give `Arango::TOUCH => false` : take it out to keep the dates of the write, or give both dates
in the document. Without the key, nothing changes. See `wiki/en/models/writing.md`.

#### 80. `bounds()` and `facetCounts()` read the cursor options

`Arango::CURSOR_OPTIONS`, `Arango::PROFILE` and `Arango::DEBUG` were left out in silence by `bounds()`, `facetCounts()` and `facetCount()`. They now work
as in `list()`. A ceiling stops the query when it is reached, and an option that is unknown, or of the wrong type, throws a `ValidationException`. A model
declared with `Arango::DEBUG` also writes these queries in its log.

`DocumentsController` gives these methods the options of its list : a ceiling a hook adds there now applies to the counts and to the bounds too. Without
these keys, nothing changes. See `wiki/en/models/reading.md`.

#### 81. A `?near=` that is not a whole point is refused

A point without a `key`, without one of its coordinates, or with a coordinate that is not a number, was left out in silence : the list came back in its
usual order. It now answers `400`, as the `distance` filter does. In code, `Arango::NEAR` given as a JSON text or as an object throws the same
`RequestValidationException` : give an array.

Check the clients that send `?near=` : the coordinates are numbers, `48.85` and not `"48.85"`, and nothing is sent when the position is not known. An
empty `?near=`, and a `key` that is not sortable, do not change. See `wiki/en/db/sort.md`.

#### 82. A call that gives nothing to write no longer tells its listeners

`insert()`, `update()` and `replace()` without a document, `upsert()` and `repsert()` without one of their parts, and `deleteEdges()` with an empty list
told the listeners of `before…` of a write, then threw an `InvalidArgumentException`. They now throw it first, with the same message.

Check two cases : a listener of `before…` that also counted these failed calls no longer sees them, and a listener that refuses a write with its own
exception is no longer asked when there is nothing to write. A complete call does not change. See `wiki/en/lifecycle-signals-cascade.md`.

#### 83. The links of a deleted document are removed before the usual listeners are told

The model of the links listens to `afterDelete` with the priority `50` (`Edges::DELETE_VERTEX_PRIORITY`), and no longer `0`. A listener that fails no longer
leaves links to a document that is gone.

Check the listeners of `afterDelete` that read the links of the deleted document, or the documents a `Purge` removes : they no longer exist when a listener
of priority `0` is called. Read them in `beforeDelete`, or give the listener a priority above `50`. An application that connects `Edges::ON_DELETE_VERTEX`
itself gives the constant as the priority. See `wiki/en/lifecycle-signals-cascade.md`.

#### 84. The links of `Arango::RELATIONS` are replaced in another order

The new link is written first, and the former ones are removed next : a write that fails no longer leaves the document without link. Run `composer update`,
or `composer dump-autoload` : a function is added, `replaceEdge()`.

Check the listeners of the models of links :

- `afterInsert` is told of the new link before `afterDelete` is told of the former one. When `afterInsert` is called, both are stored.
- A link that already exists is kept : giving `editor` to a user who already has it tells no listener, and the dates of the link do not change.
- When a unique index allows a single link per document, the former one still goes first. The listeners of `beforeInsert` are then told twice of the new link.

See `wiki/en/models/declaration.md`.

## 1.9.0 → 1.10.0 - 2026-10-17

### 🚨 Breaking

#### 1. `IndexOptions::STORED_VALUE` is removed

**Before.** `IndexOptions::STORED_VALUE` (and `QueryOptions::STORED_VALUE`) was `'storedValue'`. The
property it was meant to fill is `storedValues` : declared through it, the stored values were dropped
in silence and the index was created without them.

**Now.** Use `IndexOptions::STORED_VALUES` (`'storedValues'`). A caller still naming the old constant
fails to compile — which it should : it never filled anything. An index created that way has no
stored values on the server ; `doctor` reports the difference once the declaration is fixed, and
`doctor --apply --force` rebuilds the index.

#### 2. `MDIIndexOptions` and `VectorIndexOptions` send only what is declared

`prefixFields`, `storedValues` and `estimates` (`MDIIndexOptions`), `storedValues`, `sparse` and
`parallelism` (`VectorIndexOptions`) are no longer sent with a default. `VectorIndexOptions` has no
`geoJson` property any more. `MDIIndexOptions::$fieldValueTypes` defaults to `'double'`. A
multi-dimensional index declared through the class could not be created before ; nothing to migrate.
Code reading `$options->prefixFields` (or one of the others) before setting it now reads an
uninitialized property : set it first, or read it through `jsonSerialize()`.

#### 3. Signatures a subclass may have to follow

- `ArangoTrait::createIndex()` takes `IndexDefinition|IndexOptions|array` ; an override narrower than
  that no longer compiles.
- `FilteredScopeTrait::buildFilteredScope()` takes a third parameter, `bool $forcible = false`.
- The models gain `$indexHint`, `$forceIndexHint`, `initializeIndexHint()` and `indexHintOptions()`
  (`IndexHintTrait`) : a subclass declaring a member of the same name with another type must rename it.

### Nothing to do

- `AQL::INDEX_HINT` / `AQL::FORCE_INDEX_HINT` are opt-in : a model declaring neither builds the same
  queries as before, to the character.
- `ForOptions::$indexHint` and `UpsertOptions::$indexHint` accept a list too ; a string still works.

## 1.8.1 → 1.9.0 - 2026-10-12

1.8.0 and 1.8.1 carried no breaking change. 1.9.0 carries three, all of the same kind : a filter
that could not be read used to be **dropped** — and a dropped filter answers the whole collection,
in `200`, with nothing to tell it from a real answer. It is now **refused**, with a sentence saying
what to write instead. A fourth comes with `oihana/php-controllers` and closes the first of the
two silences § 14.5 of 1.7.0 left open : a `?filter=` whose JSON is malformed.

### 🚨 Breaking

#### 1. A filter the model cannot read is refused

**Before.** When the filter handed to a model had a shape no filter reads, `prepareFilter()`
answered `null` : no clause, no error, every document. That covered a filter left as a JSON string
(`Arango::FILTER => '{"key":"active","val":true}'`), a Mongo-style `{"age":{"$gte":30}}`, a mistyped
`{"agee":1}`, and the `{"logic":"or","conditions":[…]}` form the wiki used to teach — a form this
library never compiled. Inside an `and`, such a child **vanished and loosened the group**.
`["not", a, b]` and `["not", {"agee":1}]` compiled AQL the server refused ; a scalar member, or an
unknown operator such as `xor`, raised a `TypeError` no controller catches.

**Now.** Every shape that cannot be read answers a `RequestValidationException` (`400`) :

| sent | refusal |
| :--- | :--- |
| an object speaking no filter grammar | `The filter {"agee"} speaks no filter grammar : name the field with "key" — … — or write a group as a list — ["and"\|"or"\|"not", …].` |
| neither an object nor a list | `A filter is a segment {"key":…} or a group ["and"\|"or"\|"not", …] : string given.` |
| `["and"]`, `["or"]`, `["not"]` | `The filter group "or" holds no condition.` |
| `["xor", …]` | `Unknown filter group operator "xor" — expected one of: and, not, or.` |
| `["not", a, b]` | `The filter group "not" takes a single condition : negate several with ["not", ["and", …]] or ["not", ["or", …]].` |

Still « no filter » : an absent `Arango::FILTER`, `null`, `[]` (`?filter=[]`, `?filter={}`), and the
init of an unfiltered read — its `limit`, `offset`, raw `AQL::CONDITIONS`.

**What to do.**

1. **Grep your clients** for `"logic"` / `"conditions"` in a `?filter=` and rewrite each group as a
   list : `{"logic":"or","conditions":[a,b]}` becomes `["or", a, b]`.
2. **Grep your own code** for `Arango::FILTER =>` followed by a string : decode it first, the model
   takes an array.
3. **Rewrite every `["not", a, b]`** as `["not", ["and", a, b]]` or `["not", ["or", a, b]]` — whichever
   you meant ; the old form never reached a result.
4. A page that builds its filter from checkboxes and sends `["or"]` when none is checked now gets a
   `400` : send no filter instead.
5. **Direct callers** of `prepareFilter()` keep its contract. What *is* a filter now goes through
   the new protected `compileFilter()`, which is strict ; `prepareFilterConditions()` refuses an
   unreadable group or member instead of answering `null`.

#### 2. A server-side scope no filter can read is refused when it is injected

**Before.** `InjectFilterTrait::injectFilterGroup()` stored whatever group it was handed, to be merged
later with the caller's filter. `injectFilterGroup( $init , 'not' , [ $a , $b ] )` compiled `(a ! b)` ;
an unknown operator or an unreadable operand reached the compiler — which, since § 1, refuses it as
the **caller's** fault (`400`), for a scope the host built.

**Now.** It is refused at injection with a plain `ValidationException` (`500`, the host's fault),
before anything is merged.

**What to do.**

1. **Read every `injectFilterGroup()` call** in your controllers : the operator is a `FilterLogic`
   constant ; a `not` takes **one** operand — nest a group to negate several ; every operand is a
   segment built with `FilterParam` keys, or a nested group.
2. An empty operand list still injects nothing — nothing to do there.

#### 3. A refused filter leaves a traversal or a concept scheme as a `400`, not a `500`

**Before.** `TraversalController` (its four routes) and `ConceptSchemeController::get()` caught no
exception : a refusal left the method, and Slim's error handler — which relays the code of **its own**
`HttpException` only — answered `500`. An undeclared filter key, every refusal of § 1, and the
malformed `?filter=` of § 4 all came back as server errors on these routes. `?prune=` degraded a
malformed predicate to « no prune » and answered the whole sub-tree.

**Now.** Both controllers answer like the document controllers : `fail()` with
`HttpStatusCode::fromException()` — the client status the exception carries, `500` otherwise.
`?prune=` follows `?filter=` : what is not JSON, or is JSON but neither an object nor a list, is
refused (`The prune parameter is not valid JSON.`) ; absent, empty or `null` still mean no prune.

**What to do.**

1. **If your application's error handler** logged or reshaped the exceptions of these routes, they no
   longer reach it : they are answered by the controller, like every document route's.
2. **Check the `?prune=` your clients send** to `getChildren` / `getDescendants`.

#### 4. A `?filter=` or a `?facets=` that is not JSON is refused (`oihana/php-controllers`)

**Before.** The reader of `oihana/php-controllers` logged a `warning` and returned nothing : the whole
collection came back. A parameter declared as a facet through `ControllerParam::PARAMS` — `?id=abc`,
an identifier left unquoted — was dropped without even a warning.

**Now.** With `oihana/php-controllers` at `0b32f93` or later, it answers `Error400` :
`The filter parameter is not valid JSON.`, `The filter parameter must be a JSON object or list, int given.`,
`The facets parameter is not valid JSON.`, `The id parameter is not valid JSON.` An **empty**
parameter — a form field left blank — and the JSON `null` still mean « no filter ». A single JSON
value in a declared facet parameter (`?id=12`) is still read.

**What to do.**

1. **Update `oihana/php-controllers`.** On the document controllers the refusal travels through the
   capability overlay of `oihana/php-auth` (`prepareFilterBase()`) unchanged.
2. **Quote string identifiers** in declared facet parameters : `?id="abc"`, not `?id=abc`.

### Worth knowing

- **`Arango::CURSOR_OPTIONS`** is new : `list()`, `get()`, `count()` and `stream()` take a caller's
  `batchSize`, `ttl`, `memoryLimit`, `maxRuntime` and `stream`. Nothing changes without the key ; with
  it, anything outside the five — or of the wrong type — is refused.
- **`Arango::PROFILE`** is now honoured by `count()` and `stream()`.
- **After a `stream()`**, the total and the profile stay readable, like after a `list()` ; an
  abandoned stream closes its server cursor (`DELETE`) instead of letting it live until its `ttl`.
  `ArangoDB::getCursor()` no longer answers `null` after a stream.
- The second silence of § 14.5 remains : a `?sort=` on an unsortable key is ignored.

## 1.6.0 → 1.7.0 - 2026-10-07

Fourteen breaking changes. The first two are on the same key — `AQL::DIRECTION`, read by the edge
surfaces — and both refuse a **declaration** that could not be honoured and was being half-honoured
in silence. The third is of another kind: no declaration is refused, but one that was already there
starts meaning something better. The fourth refuses a **request**, and only one that 1.6.0 already
refused everywhere else. The fifth and sixth refuse nothing at all: a filter that was being dropped
now applies, so a listing that answered everything starts answering the question. The seventh is not
about behaviour at all — two names move to another package, and nothing they do changes. The eighth
refuses a call that could only ever have produced an unusable query, the ninth stops a count
from answering on records it should never have counted, the tenth makes "at least n" mean it, the
eleventh makes a nested `match` test what it says, the twelfth lets a nested `geo` filter at
all, and the thirteenth makes an unfilled range mean "no constraint". The fourteenth is the one a
client will notice: a `?filter=` key the model does not declare is **refused** with a `400`, where it
was dropped and the whole list came back. Two of them change a signature, and only for direct
callers of the filter builders.

### 🚨 Breaking

#### 1. A traversal direction that is not a `Traversal` keyword is refused

**Before.** The edge surfaces read the direction through `Traversal::get()`, whose contract is to
fall back on its default when it does not recognise a value. So `AQL::DIRECTION => 'OUTBOUD'`
compiled to `OUTBOUND`, silently. On a relation actually reached `INBOUND` that is an empty
projection in `200` — indistinguishable from "this relation has no vertices".

**Now.** An unrecognised keyword throws a `ConstantException`, the same way a linked facet already
refused one.

**What to do.**

1. **Grep your model declarations** for `AQL::DIRECTION` and check every value against
   `Traversal::INBOUND` / `OUTBOUND` / `ANY`. The keywords are **upper-case**: `'outbound'` is
   refused too.
2. A declaration that says nothing, or says `null`, still means `OUTBOUND` — nothing to do.
3. A declaration that says nothing, or says `null`, still means `OUTBOUND`. A **request** naming an unknown key is another matter since 1.7.0 — see § 14.

#### 2. `Traversal::ANY` is refused on a projected relation whose two ends differ

**Before.** `ANY` walks the edge both ways, but the three places resolving the reached vertex model
picked it with a binary ternary — so `ANY` landed on the `_to` end. On a relation whose ends are two
different collections, the far side's vertices came back projected with the near side's fields, and
gated by the near side's `Field::REQUIRES`.

**Now.** When `ANY` cannot designate a single reached model, the projection throws an
`UnexpectedValueException` naming the edge collection.

**What to do.**

1. **Grep for `AQL::DIRECTION => Traversal::ANY`** in your `AQL::EDGES` definitions, in the nested
   ones, and in the edge configs your hierarchical filters walk.
2. On a **self-referential** relation — both ends on the same collection, a thesaurus,
   `user_follows` — there is nothing to do: it still resolves, on the same end as before.
3. Everywhere else, replace it with `Traversal::INBOUND` or `Traversal::OUTBOUND` — or declare two
   relations, one per direction, each projecting its own model.
4. ⚠ An edge model wiring **one** end only is refused with `ANY` as well: nothing declares what
   comes back from the other side. Wire both ends, or declare an oriented direction.
5. **Linked facets are not concerned.** A facet declares an edge *collection*, not a model, so it
   has nothing to resolve — `Traversal::ANY` stays unrestricted there.

#### 3. Sorting on a translated field now follows `?lang=`

**Before.** A sortable entry aiming at a **root** field declared `Filter::TRANSLATE` compiled to
`SORT doc.alternateName` — the whole translations object. ArangoDB does order objects (by attribute
count, then keys and values), so the listing was stable and reproducible; it simply had no relation
to the text on screen. A document holding one translation came before a document holding two,
whatever either of them said.

**Now.** As soon as a language is in play — `?lang=` on the request, or a fallback declared through
`Arango::DEFAULT_LANG` — the same entry orders on that locale:
`SORT NOT_NULL(doc.alternateName["fr"], …)`. Nothing else about the declaration changed; the
library reads the `Filter::TRANSLATE` that was already in `AQL::FIELDS`.

**What to do.**

1. **Grep your `AQL::SORTABLE` declarations** for entries whose resolved path is a **root** field
   also declared `Filter::TRANSLATE` in `AQL::FIELDS` — typically the indexed shorthand
   `AQL::SORTABLE => [ 'alternateName' ]`. Those are the ones that move. An entry aiming at
   `'alternateName.fr'` — a locale written into the path — is **not** detected as multilingual and
   is untouched.
2. **In almost every case this is the order you wanted**, and there is nothing to do beyond
   declaring `Field::ELSE`: without it, a document carrying no translation at all orders on `null`,
   which puts it at the **front** of the listing. See `wiki/en/db/sort.md`, "Sorting a multilingual
   label".
3. **Without `?lang=` and with no fallback declared anywhere, nothing moves** — the expression is
   the stored path, byte for byte as before. A project that never sends `?lang=` is not concerned.
4. There is deliberately **no opt-out**. Ordering a listing by the shape of a translations object is
   not a behaviour worth preserving a switch for; if you truly need the old order, sort on another
   field.

#### 4. A malformed request is refused on a nested key too, not only at the root

**Before.** 1.6.0 stopped folding an unusable operator back onto equality and started answering
`400` (see *1.5.0 → 1.6.0*, breaking change 3). On a **dotted** key that refusal never arrived: the
hierarchical walk caught it with everything else and dropped the filter, so the query ran without
it and answered the whole collection.

```
?filter={"key":"name","op":"zzz"}          → 400, naming the accepted codes
?filter={"key":"address.city","op":"zzz"}  → every customer, in 200
```

**Now.** Both answer `400`. The refusal is relayed out of the nested walk instead of being turned
into a dropped filter.

**What to do.**

1. **Nothing, if you already did the 1.6.0 pass.** The accepted operators are unchanged and the
   rules are the same at every depth — this only makes the depths agree. If your front-end sends
   only valid operators, no request moves.
2. **If you skipped that pass**, do it now over your *nested* keys as well: the function forms
   (`sw`, `nsw`, `ew`, `new`, `contains`, `ncontains`, `regex`, `nregex`) apply to `string` filters
   only, `between` to `string`, `number` and `date`, `distance` to `geo`. Everything else was
   already refused on a flat key, so a nested key is the only place a bad operator can still be
   hiding in your logs as a `200`.
3. **Watch for a request you did not know was malformed.** This is the uncomfortable half: a call
   that has been answering `200` for a while may have been answering it *because* its filter was
   being dropped. It now answers `400` — the surface did not break, the request was always wrong.
   The same applies to the other refusals reachable through a nested path: an unusable `quant`, an
   `atLeast.<op>` of the wrong shape, and `quant: all` with no condition to satisfy.

**What does not move.** A consumer's own custom leaf callable that throws is still caught, logged
and resolved to `null` — that is a server-side fault, not something a caller can fix, and refusing
the whole request over it would take a surface down. Only refusals built for the caller are relayed.

#### 5. Naming an object in a filter key now filters instead of being ignored

**Before.** A filter key ending on a `Filter::DOCUMENT` named no field, so the library looked for
one inside the object, found none and **dropped the filter**. The query ran without it:

```
?filter={"key":"resolution","val":null}   → every ticket, in 200
```

**Now.** The comparison bears on the location itself, and the same call answers only the tickets
whose `resolution` is absent or `null`:

```
?filter={"key":"resolution","val":null}   → doc.resolution == @value
```

**What to do.**

1. **Grep your front-end for a filter key that names a declared `Filter::DOCUMENT` with nothing
   after it** — `{"key":"<object>"}` rather than `{"key":"<object>.<field>"}`. Those calls used to
   return the whole collection and now return a subset. The result changes for the better, but it
   changes: a page that looked complete was complete because the filter was being ignored.
2. **Nothing to declare.** The behaviour comes from the `Filter::DOCUMENT` you already declare; no
   new key, no opt-in.
3. **Nothing else moves.** Filtering *inside* the object is untouched at any depth
   (`resolution.closedAt`, `resolution.audit.by`), and a scalar, an edge or a join named last keep
   exactly the behaviour they had.

**What "present" means.** AQL reads a missing attribute as `null`, so `== null` selects both the
document with no attribute at all and the one storing an explicit `null`. An **empty object** `{}`
counts as *present* — the test bears on the location, not on its contents.

**Two things that are deliberately refused.** A function-form operator on an object (`sw`, `ew`,
`contains`, `regex`, `between`) answers `400` rather than being folded into equality — it means
nothing there. And `quant` is inert on an object, as it already is on a scalar key.

**Still ignored, on purpose: an array named last.** `attachments[*]` with no sub-field keeps being
dropped. "The slot is absent" and "the list is empty" are two different questions and both deserve
an answer; that is a separate change, not this one.

#### 6. Naming a list of objects in a filter key now counts it instead of being ignored

**Before.** A filter key ending on a `Filter::ARRAY_EXPANSION` — the list named with its `[*]` and
nothing after it — named no field, so the filter was **dropped** and the query ran without it:

```
?filter={"key":"attachments[*]"}                  → every ticket, in 200
?filter={"key":"attachments[*]","quant":"none"}   → every ticket, in 200
```

**Now.** The list is counted, through the same `quant` key the relations use:

```
{"key":"attachments[*]"}                  → LENGTH(doc.attachments[*]) > 0    at least one
{"key":"attachments[*]","quant":"none"}   → LENGTH(doc.attachments[*]) == 0   none
{"key":"attachments[*]","quant":3}        → LENGTH(doc.attachments[*]) >= 3   at least three
{"key":"attachments[*]","quant":"all"}    → 400 — nothing to satisfy
```

**What to do.**

1. **Grep your front-end for a filter key naming a declared `Filter::ARRAY_EXPANSION` with nothing
   after the `[*]`.** Those calls used to return the whole collection and now return a subset. The
   result changes for the better, but it changes: a page that looked complete was complete because
   the filter was being ignored.
2. **Nothing to declare.** The behaviour comes from the `Filter::ARRAY_EXPANSION` you already
   declare; no new key, no opt-in.
3. **If you were sending `quant: "all"` on such a key**, it now answers `400`. It always meant
   "every element satisfies the condition", and with no condition there was nothing for it to mean.

**What "none" selects.** Every shape of emptiness at once: the empty list, the absent attribute, an
explicit `null`, and a value that is not a list. The caller asks one question and never has to know
which of those the record holds.

**What does not move.**

- **Filtering the elements** — `attachments[*].name`, `resolution.steps[*].dueAt` — is untouched at
  any depth.
- **A `match` on the list** — `{"key":"attachments[*]","match":{…}}` — keeps its behaviour and its
  per-sub-field permission gates. It is a multi-field test on the elements, not a count.
- **The list named without its `[*]`** — `{"key":"attachments"}` — keeps being dropped by the strict
  notation rule. That rule is what catches the caller who forgot the marker, and it is deliberately
  left standing rather than given a second meaning.

#### 7. `DefaultLangTrait` and `isLanguageCode()` moved to `oihana/php-controllers`

**Before.** Both lived here:

```php
use oihana\arango\traits\DefaultLangTrait;
use function oihana\arango\db\helpers\isLanguageCode;
```

**Now.** Both live in `oihana/php-controllers`:

```php
use oihana\controllers\traits\DefaultLangTrait;
use function oihana\controllers\helpers\isLanguageCode;
```

**Why.** Neither is an ArangoDB notion. `defaultLang` is the locale answered when a request asked
for none, and it belongs beside the two things that already frame it in that package —
`LanguagesTrait`, the set a request may ask for, and `PrepareLang`, what it did ask. A consumer
wiring a fallback locale should not have to depend on a database driver to get one.

**What to do.**

1. **Change the two `use` statements**, nothing else. Same trait, same helper, same behaviour, same
   `'defaultLang'` key — a configuration file does not move a character.
2. **No dependency to add.** `oihana/php-arango` already required `oihana/php-controllers`, so the
   classes are on your autoloader already. Run `composer update oihana/php-controllers`.
3. **⚠ If you read the key as `DefaultLangTrait::DEFAULT_LANG`**, that is a **fatal error** since
   PHP 8.4 — a trait constant cannot be accessed directly, and it was one here too. Read it through
   the class that uses the trait (`MyModel::DEFAULT_LANG`) or write the literal `'defaultLang'`.

**What stays here.** `assertLanguageCode()` does not move. Its job is the part that *is* an ArangoDB
concern: deciding who to blame — a `400` for a tag typed into a `?lang=`, a `500` for one declared
in code — and the `400` it raises is this package's own exception type. It now reads the predicate
from `php-controllers`, so there is one regex and not two.

#### 8. Calling `prepareFilter()` with an `alt` and no binds map is refused

**Before.** `prepareFilter( $init )` — with the `$binds` argument omitted — accepted an `alt` chain
and returned an AQL string. The chain's parameters were bound into a map the caller never received,
so the string declared placeholders nothing could fill. Handed to a server, it was refused whole.

**Now.** That call throws a `ValidationException` naming the wiring mistake, rather than returning a
query that cannot run.

**What to do.**

1. **Pass your binds by reference**, as every documented example already does:
   `$model->prepareFilter( $init , $binds )`. That is the only change, and if you were already
   doing it — which you were, or your queries would not have been running — nothing moves.
2. **A filter with no `alt` is unaffected.** The refusal is specific to a chain that has parameters
   to bind and nowhere to put them.
3. **A chain your own code declares through `trustedAlt()` is unaffected too.** It interpolates its
   parameters rather than binding them, so it needs no map.

**Why it is worth a refusal rather than a fix in silence.** This is the missing half of a guard that
already existed: `alterExpression()` refuses a request-supplied chain that arrives with no binder,
so that a reading point forgetting to supply one cannot reopen the hole quietly. It could not catch
the case where a binder *is* supplied but writes into nothing. Adding this half turned up a second
occurrence in the date filter within seconds of being written.

#### 9. An `alt` chain on a list-declared key is compiled against the list

**Before.** `{"key":"tags","val":3,"op":"ge","alt":"count"}` compiled to `COUNT(doc.tags) >= @v`.
`COUNT()` is defined on strings as well as arrays, so a record storing `"backend"` under a
list-declared key answered **7** and was counted among the heavily tagged ones — while
`{"val":0,"op":"eq","alt":"count"}`, *which records have no tags*, left that record **out**.

**Now.** The chain is compiled against a list-or-nothing form,
`COUNT((IS_ARRAY(doc.tags) ? doc.tags : [])) >= @v`. A value that is not a list becomes an empty
list and counts `0`.

**What to do.**

1. **Nothing, if your data matches your declarations.** A real list passes through the guard
   untouched, so every well-formed record answers exactly what it answered before — for every
   function of the catalogue, not just `count`.
2. **Expect malformed records to move**, in both directions: they drop out of "at least N" answers
   and appear in "none" answers. That is the fix. If a listing's totals shift, it is telling you
   which records store something other than a list under a key you declared as one.
3. **Nothing to declare, no opt-in.** The behaviour follows the `FilterType::ARRAY` you already
   declare.

⚠ **If you match on the emitted AQL** — in a test, a log assertion or an `EXPLAIN` snapshot — the
shape of the key changes for these filters, even though the answer does not.

**What does not move.**

- **The `at` index** — `{"key":"tags","at":0,"alt":"upper"}` still compiles `UPPER(doc.tags[0])`.
- **The comparison itself** — `{"key":"tags","val":["a","b"]}`, `quant`, and the `atLeast` forms
  still compare `doc.tags`. Only the key an `alt` chain wraps is expanded.
- **A `count` on a key declared as a string** still counts characters, which is what it means there.
- **An `alt` that only wraps the value** (`alt:{val:…}`) leaves the key alone.

#### 10. `quant: <n>` on a list of values now counts the elements that match

**Before.** `{"key":"ratings","op":"ge","val":4,"quant":3}` compiled to
`doc.ratings AT LEAST (3) >= @v`. ArangoDB answers `true` to that operator whenever the array holds
**fewer than `n` elements**, whatever they are, so the filter returned every record with fewer than
three ratings — the opposite of the question:

```
A: [5,4,4,2]  → 3 ratings >= 4   kept, correctly
C: [4,4]      → 2 ratings        kept, wrongly (list shorter than 3)
```

**Now.** It compiles to `doc.ratings[? AT LEAST (3) FILTER CURRENT >= @v]`, the same operator arrays
of objects have always used, which counts the elements that actually match.

**What to do.**

1. **Expect "at least n" listings to shrink**, and to become right. Anything that looked plausible
   before was including records too short to qualify.
2. **Nothing to declare, no opt-in**, and no change to how you write the filter.
3. **The legacy alias `op: ["atLeast.<cmp>", n]` moves with it** — same fix, same shape.

**What does not move.** `any`, `all` and `none` return exactly the same rows as before; they were
correct in either spelling and were aligned only so that one key does not produce two shapes. The
`at` index form is unchanged, and an `alt` chain in front of a quantifier still compiles.

⚠ **If you match on the emitted AQL** — a test, a log assertion, an `EXPLAIN` snapshot — the shape
changes for scalar arrays, including for the three quantifiers whose answers do not.

#### 11. A `match` behind an object now tests the elements instead of counting them

**Before.** `{"key":"resolution.steps[*]","match":{"label":"review"}}` compiled to
`LENGTH(doc.resolution.steps[*]) > 0`. The `match` was not refused, it was **replaced**: the answer
listed every record carrying at least one step, rather than those carrying a step that matches.

**Now.** It compiles the same condition the root spelling has always compiled,
`LENGTH(doc.resolution.steps[* FILTER CURRENT.label == @v]) > 0`, against the reference the object
traversal reached.

**What to do.**

1. **Expect those listings to shrink**, and to become right. Anything nested that used a `match`
   behind an object was answering a broader question than it asked.
2. **Nothing to declare, no opt-in**, and no change to how the filter is written — the root
   spelling is untouched, and the nested one now matches it.
3. **Two refusals become reachable in depth**, both of which the root already applied: a `match`
   naming a sub-field the caller may not read now neutralises the predicate to `false`, and one
   naming a sub-field the model never declared is refused by name.

**Why this is listed as breaking even though the old answer was nobody's question.** The caller sent
a perfectly valid `match`. They did nothing wrong, and their page changes — which is the only test
that matters here, and the same one that put breaking changes 5 and 6 on this list.

**What does not move.** `quant` **without** a `match` keeps the cardinality it was given one release
ago; a terminal sub-field (`resolution.steps[*].label`) always compiled correctly and is untouched;
and the root spelling is unchanged in every respect.

#### 12. A `geo` field inside a sub-record can now be filtered by distance

**Before.** `{"key":"address.geo","op":"distance","val":{…},"max":5000}` was dropped — the query
ran without the clause, so the listing came back unfiltered. Only the root spelling,
`{"key":"geo",…}`, ever worked.

**Now.** It compiles the same condition against the reference the object traversal reached:

```
FILTER DISTANCE(doc.address.geo.latitude, doc.address.geo.longitude, @lat, @lng) <= @max
```

**What to do.**

1. **Expect those listings to shrink**, and to become right. A nested `geo` filter was returning
   everything.
2. **Nothing to declare, no opt-in.** The behaviour comes from the `FilterType::GEO` you already
   declare, at whatever depth you declare it.
3. **Permissions are unchanged.** A locked `geo` neutralised to `false` at both depths before this
   change and still does — the gate runs before the handler lookup, so the defect only ever touched
   the authorised case.

**A second, smaller change in the same filter.** `prepareFilterGeo()` returned an **empty string**
for an operator it cannot honour and for a value that is not a point. It now returns `null`. Both
mean "no clause", and only `null` behaves like one: an empty string travels through the composition
as though it were a condition and reaches the server as `FILTER  RETURN`.

- **If you call `prepareFilterGeo()` directly**, its return type is now `?string`. Through
  `prepareFilter()` — which already returned `?string` — nothing changes for you.
- **A valid point with no radius still yields the empty string**, because that one comes from the
  builder shared with `between`. It is being decided separately.

#### 13. An unfilled range expresses no constraint, and emits no clause

**Before.** A "from … to …" widget left blank produced one of three wrong answers, depending on how
the front-end serialised the empty fields:

```
{"key":"price","op":"between"}                        → ''  → FILTER  RETURN → 500
{"key":"price","op":"between","min":null,"max":null}  → the products with NO price, in 200
{"key":"created","op":"between"}                      → >= NOW && <= NOW → never any rows
```

**Now.** All three emit **no clause**: the filter is dropped, which is what the `AND` context has
always done with it.

**What to do.**

1. **Nothing, if your front-end omits empty bounds** — that case simply stops failing.
2. **⚠ Check any listing that sends `min`/`max` as `null`.** It was answering with the records that
   have no value in that field, and will now be unfiltered on that criterion. The page changes, and
   the old one was not answering the question asked.
3. **Nothing to declare, no opt-in.**

**Signatures.** `buildBetweenClauses()`, `prepareFilterBetween()`, `prepareFilterString()`,
`prepareFilterNumber()` and `prepareFilterDate()` now return `?string` instead of `string`. If you
call any of them **directly**, widen the type you receive. Through `prepareFilter()` — which already
returned `?string` — nothing changes.

**What does not move.**

- **A filled range still constrains**, at both ends or at one: `{"min":10}` stays
  `doc.price >= @min`, and `{"min":10,"max":null}` stays the same one-sided comparison.
- **The date "until now" default is kept** where it means something. `{"min":"2024-01-01"}` still
  compiles `>= @min && <= DATE_ISO8601(DATE_NOW())`. It only stops applying when there is no real
  bound at all.
- **The `AND` composition is unchanged** — it was the reference the rest was aligned on.

---

#### 14. A `?filter=` key the model does not declare is refused — and so is every way around it

**Before.** A segment naming a key absent from `AQL::FILTERS`, at the root or at any depth of a
dotted path, was logged as a warning and **dropped**: the query left without it and the whole
collection came back in `200`. Inside an `and`, the unknown child vanished and loosened the group.
The reasoning was that an unknown key "returns more results, never a wrong one" — wrong as soon as a
`limit` truncates: asked for one document by code with `limit=1`, the surface answered the first
document of the file, labelled as the one asked for. Three side doors did the same: a path going on
under a scalar key (`code.id` where `code` is a string) fell on a `null`; the direct list form
(`attachments[*].zzz`) compiled an unchecked `CURRENT.zzz == @v` and answered an empty page; and a
`match` naming an undeclared sub-field raised a `RuntimeException` the API turned into a `500`.

**Now.** Every one of these answers a `RequestValidationException` — `400` — naming the fault, and the
same sentence at every depth:

| The request says | `400` |
|---|---|
| a key the level does not declare | `The filter key "country" is not filterable at "address".` |
| a segment with `val` or `op` but no `key` | `A filter segment names no key.` |
| the `[*]` marker against the type | `The filter key "employee" is a list : write it "employee[*]".` |
| a path going on under a scalar | `The filter key "code" is not an object : write it "code".` |
| a sub-field a list does not declare, direct form or `match` | `The filter key "zzz" is not filterable at "attachments[*]".` |
| a filter on a model declaring no `AQL::FILTERS` | the key named, or `No filter is accepted here : the model declares no filterable key.` |

A **declared** key the library cannot compile — an entry that is neither a `FilterType` constant, a
callable, nor an array carrying `AQL::TYPE`, or a leaf type no handler compiles — is the model's fault
and raises a plain `ValidationException` (`500`) naming the declaration. `null` now means "no
condition" and nothing else: an init that carries no filter, or a bound with neither `min` nor `max`.
A list declared without sub-filters stays free, in the direct form as in the `match`.

**What to do.**

1. **Read every `?filter=` your clients send** against the keys each model declares. A key that was
   silently dropped answers `400` from now on — the first request tells you, not the forty-second row.
2. **Read every filter your own controllers inject** (`injectFilter()`, or a segment built by hand)
   against the model it is injected into. An undeclared one used to **widen** the read in silence —
   the scope evaporated; it now fails loud. Declare the key as a real `FilterType`, never
   `FilterType::VIRTUAL`, which emits no predicate and would drop the scope again.
3. **Check your declarations' shape**: every `AQL::FILTERS` entry is a `FilterType` constant, a
   callable, or an array with `AQL::TYPE` (and `AQL::FILTERS` for its leaves). A dotted key declared
   flat (`'alternateName.fr' => FilterType::STRING`) is never found — a dotted key is read as a path:
   declare the root as a `Filter::DOCUMENT` with its leaves.
4. **Direct callers of `parseFilterSegment()`**: it returns a `FilterPath` and never `null` any more;
   it throws instead. **Direct callers of `buildCombinedInlineFilter()`**: an optional fifth argument,
   `at`, names the list for the refusal message; nothing changes without it.
5. Two silences remain, and are not this library's: a `?filter=` whose JSON is malformed is dropped
   by the controller layer, and a `?sort=` on an unsortable key is ignored (see `AQL::SORT_TIEBREAK`).

## 1.5.0 → 1.6.0 - 2026-08-24

Four breaking changes. Three are about **telling a caller that their request was not understood**
instead of quietly answering something else; the fourth stops a projection from rewriting an
identifier. None changes a signature: no override in a consuming project has to be rewritten.

### 🚨 Breaking

#### 1. An `alt` function the catalogue does not carry is refused

**Before.** The name of an `alt` transform was looked up in `FilterFunction`, and when it was not
there the transformation simply vanished: the comparison ran on the raw field. Asking for ISO week
34 with a mistyped `iw` compiled to `doc.startDate == @v` — and no date is ever equal to `34`. The
caller got an empty page, in `200`, with nothing to tell "the collection is empty" from "you
mistyped the function".

**Now.** The name is checked at every link of the chain, and an unknown one fails the query.

**What to do.**

1. **Grep your model declarations** for `Field::ALTERS`, `Field::WHEN` and `Facet::ALT`, and check
   every function name against the catalogue. A typo that used to pass unremarked will now fail the
   query on first deployment. The real names are `dateIsoWeek`, `dateYear`, `dateMonth`, `lower`,
   `trim`, … — spelled in full.
2. **Check the `alt` values your own front-end sends**, if it builds `?filter=`, `?group=` or
   `?facets=` from a list of its own.
3. Nothing else. A valid chain compiles exactly as before, byte for byte.

**One position is not checked, on purpose.** In `["trim","lowr","lower"]` the second element is read
as a *parameter* of `trim` — exactly as it is in the legitimate `["trim","-"]` ("strip dashes"). The
two notations are indistinguishable there. Write such a chain with its links nested —
`["trim",["substring",0,3],"lower"]` — and every link is checked again.

#### 2. A malformed request answers `400` instead of `500`

**Before.** Every refusal this library writes answered `500 Internal Server Error`, including the
ones caused by the caller: a mistyped `quant`, an unsupported operator inside a `match`, an unknown
facet aggregator. The message was already right — several of them enumerate the accepted values —
only the status disagreed.

**Now.** A refusal the caller can act on answers `400 Bad Request`. The message and the response
body are unchanged; only the status moves.

Concerned: an unknown `quant` (filter and traversal) or one below 1, an `all` with no leaf
condition, an unsupported operator inside a `match`, a `match` value that is not a scalar, an unsafe
sub-field name coming from the URL, an unknown `alt` or one missing its operand, an unknown facet
aggregator, and an aggregate outside the whitelist under `AggregatablePolicy::STRICT`.

**Still `500`, deliberately:** a fault in your own declaration or wiring — an invalid position key,
an `alt` declared in your model that does not exist, a reading point handing a request chain to the
engine with no binder. No URL will ever fix those.

**What to do.**

1. **Your tests.** Any test asserting `500` on a deliberately malformed request will turn red.
   That is the change; update the expectation.
2. **Your error handling.** If a middleware, a logger or an alert behaves differently on `4xx` and
   `5xx`, these refusals move from one bucket to the other. A rule logging `5xx` as `error` will go
   quiet on them.
3. **Retries.** Clients and gateways commonly replay a `500` and never a `400`. A malformed request
   that used to be replayed will now fail once — which is the correct behaviour, but it changes what
   your logs look like.
4. **Monitoring.** Your `5xx` rate will drop after deployment. It is a reclassification, not an
   improvement; note it next to the graph so nobody reads it as one.
5. **Your API documentation.** Every endpoint accepting `?filter=`, `?facets=`, `?group=` or
   `?sort=` should now document `400`.

**In PHP, nothing breaks.** The new `RequestValidationException` **extends** the `ValidationException`
every existing `catch` already names. If you want to tell the two apart, catch the new type first.

#### 3. An operator the filter cannot honour is refused

**Before.** An `op` the filter could not translate became an **equality**, in silence. Two mistakes
landed there:

- a code that does not exist — `zzz`, `GT` with the wrong case, `>` instead of `gt`, `sw ` with a
  trailing space ;
- a code that exists but not for that field — `sw` means "starts with", which is meaningful on text
  and meaningless on a number.

```
?filter={"key":"price","op":"sw","val":12}      ← "prices starting with 12"
→ doc.price == 12                                ← "prices equal to 12"
```

A handful of plausible rows, in `200`, answering a question nobody asked. The second case is the
dangerous one: an empty page gets noticed, a wrong page does not.

**Now.** Both are refused with a `400`, naming the refused code and listing what is accepted. The
same applies to the two array forms — `?quant=` and `atLeast.<op>` — and an operator handed as a
list of the wrong shape, which used to raise a PHP `TypeError`.

**What to do.**

1. **Check the operators your front-end sends.** The accepted spellings are lowercase names, not
   AQL symbols: `gt`, not `>` or `GT`.
2. **Check where you use a function form.** `sw`, `nsw`, `ew`, `new`, `contains`, `ncontains`,
   `regex` and `nregex` apply to `string` filters only; `between` to `string`, `number` and `date`;
   `distance` to `geo`. The twelve plain comparators (`eq`, `ne`, `gt`, `ge`, `lt`, `le`, `in`,
   `nin`, `like`, `nlike`, `match`, `nmatch`) apply everywhere.
3. **Nothing else.** An absent `op` still means `eq`, and so does an empty one — an unfilled
   `<select>` submits an empty string, and that keeps meaning "no operator".

**How much this is likely to affect you:** applying the fix turned red exactly the 39 combinations a
new test matrix had pinned as degrading, and **nothing else in the library's 5000 essays**. Nothing
depended on the old behaviour there, which is the best available signal that little consumer code
does either.

#### 4. A projected id is no longer converted to a number

**Before.** `Filter::ID` projects the document key under a public name, and it did so through
`TO_NUMBER(doc._key)`. An ArangoDB key **is** a string, and that conversion never fails — it returns
`0`. Measured on a real server:

| `_key` | before | after |
|---|---|---|
| `"007"` | `7` | `"007"` |
| `"1234"` | `1234` | `"1234"` |
| `"abc-42"` | `0` | `"abc-42"` |
| `"t9"` | `0` | `"t9"` |

The damage was **identity**, not precision: four documents came back carrying three identifiers,
with nothing in the response saying so, and a client indexing or de-duplicating on id silently lost
rows. Purely numeric keys were hit too — a zero-padded `"007"` came back as `7`, which no longer
addresses anything, and a key above 2^53 lost precision.

**Now.** The projected id is the key, as a string.

**What to do.**

1. **Anything comparing an id with `===` against a number breaks.** `id === 7` becomes
   `id === "007"`. Front-end code, caches keyed by id, and fixtures are the usual places.
2. **Check your sorts.** A column sorted on a projected id now sorts as text: `"10"` comes before
   `"9"`. If you need numeric order, sort on a numeric field rather than on the key.
3. **Your JSON schemas / OpenAPI** should declare the id as a string.

#### `assertAttributeName()` takes a second parameter

`assertAttributeName( mixed $value , bool $fromRequest = false )`. The default keeps the previous
behaviour, so existing calls are unaffected. Pass `fromRequest: true` where the name you are
guarding came from the wire, so the caller is told they wrote something the API cannot read.

### ✨ New, and optional

Nothing below is required. Both are additive; a project that ignores them behaves exactly as before.

#### Knowing which model call a lifecycle hook is serving

`beforeModelCall()` and `afterModelCall()` are shared by every verb, and one HTTP request runs
several model calls through them: a `PATCH` reaches `beforeModelCall()` **three times** — the
existence probe, the write, then the read that hands the document back — and `getMethod()` answers
`PATCH` to all three.

Each call now announces itself in the init:

```php
protected function beforeModelCall( ?Request $request , array &$init ) : void
{
    parent::beforeModelCall( $request , $init ) ;

    if ( ( $init[ Arango::OPERATION ] ?? null ) === ModelOperation::INSERT )
    {
        // The real insertion — not the read that hands the document back right after.
    }
}
```

If your controllers sniff the shape of `$init` to work out what they are serving — testing for the
absence of a target key, or of `Arango::DOC` — that guesswork can now be replaced by the
announcement. See `wiki/en/controllers/README.md` for how many times each hook runs, per verb.

#### Computed aggregates

An entry of `Arango::AGGREGATABLE` may hold an `AggregateExpression` instead of a path, so an
aggregate can read more than one place in the document — the sum of a slice of an array, the sum of
a difference between two arrays. See `wiki/en/db/grouping.md`.

#### A sort that resolved to nothing now falls back on the model's default

**Nothing to do.** A request whose every sort criterion was dropped — an unlisted key, a key refused
by a permission, an empty `?sort=` — used to leave the query with no `SORT` at all. It now applies
`AQL::SORT_DEFAULT`, as though no sort had been asked for. The refused key is still never honoured,
and a model declaring no default still answers unordered.

Two things to know if you had met the old behaviour :

1. **A listing that came back in an arbitrary order now comes back ordered.** That is the point : an
   unordered answer cannot be paginated safely. If a caller worked around it by re-sorting client
   side, that work is now redundant, not wrong.
2. **A test asserting an empty `SORT` clause on a model that declares a default** will turn red —
   and it is asserting the defect. See `wiki/en/db/sort.md`.

### How to check your project

- [ ] `Field::ALTERS`, `Field::WHEN`, `Facet::ALT`: every function name spelled in full and present
      in the catalogue
- [ ] comparisons and caches keyed on a projected id, which is now a string (`"007"`, not `7`)
- [ ] the `op` values your front-end sends: lowercase names (`gt`), never AQL symbols (`>`), and
      function forms (`sw`, `contains`, `regex`, …) only on `string` filters
- [ ] tests asserting `500` on a malformed request
- [ ] middlewares, loggers and alerts that branch on `4xx` vs `5xx`
- [ ] retry policies, client-side or at the gateway
- [ ] dashboards and thresholds based on the `5xx` rate
- [ ] OpenAPI / route documentation: `400` on every endpoint taking `?filter=`, `?facets=`,
      `?group=` or `?sort=`
- [ ] code inspecting an exception **message** to work out its nature — it can now read the type or
      the status instead
