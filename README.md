# Instafind PHP SDK

The official PHP client for Instafind: public search (`/api/public/v1`) and the
integration API (`/api/integration/v1`). It needs PHP 8.1 or newer and
`ext-json`, and has no required libraries. Requests go out with cURL by
default (which needs `ext-curl`), through any PSR-18 client, or through
WordPress.

## Install

The package is not on Packagist. Add the repository to your `composer.json`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/instafind-io/instafind-php-sdk" }
    ],
    "require": {
        "instafind/php-sdk": "^1.0"
    }
}
```

Until `v1.0.0` is tagged, pin a commit of `main` instead:
`"instafind/php-sdk": "dev-main#<commit sha>"`.

## Search

```php
use Instafind\Sdk\ClientOptions;
use Instafind\Sdk\Http\UserAgent;
use Instafind\Sdk\PublicApi;
use Instafind\Sdk\Search\SearchQuery;
use Instafind\Sdk\Search\SortOrder;

$search = new PublicApi('https://platform.instafind.io', new ClientOptions(
    userAgent: new UserAgent('my-shop-module', '1.4.0', 'https://shop.example.com/'),
));

$result = $search->search($indexId, SearchQuery::text('running shoes')
    ->limit(24)
    ->page(2)
    ->filter('brand', ['Asics', 'Nike'])
    ->range('price', 50, 120)
    ->sort('price', SortOrder::Asc));

if ($redirect = $result->redirect()) {      // before any output
    header('Location: ' . $redirect->url());
    exit;
}
echo $result->total();
foreach ($result->hits() as $hit) {
    echo $hit->id(), ' ', $hit->get('title'), ' ', $hit->get('price'), "\n";
}
foreach ($result->facet('brand')?->buckets() ?? [] as $bucket) {
    echo $bucket->value(), ' (', $bucket->count(), ")\n";
}
```

Several searches run in parallel, for example the sections of a page. One
failing does not fail the others:

```php
$results = $search->searchMany($indexId, [
    'new' => SearchQuery::text()->filter('category', ['new'])->limit(8),
    'sale' => SearchQuery::text()->filter('category', ['sale'])->limit(8),
], timeout: 2.0);

foreach ($results as $section => $result) {
    if ($result instanceof \Instafind\Sdk\Exception\InstafindException) {
        continue; // show the section without products
    }
    // $result is a SearchResult
}
```

`$hit->id()` is the product's id (its document id, the id
`$result->promoted()` names), whichever fields the index includes in results.
Related products (`$result->related()`), campaign, product-suggestion and
image-search hits are `Hit` objects too. An answer from a backend older than
the one that sends ids gives null.

The public API also has `campaign()`, `productSuggestions()` (with a
`ProductSuggestionsQuery`), `imageSearch()`, `suggestions()`, `snippets()`,
`facetConfig()`, `keywords()`, and the `campaignEvent()` and `relatedEvent()`
calls. By default it doesn't retry and times out after 5 seconds, because a
storefront page should not wait. Each method takes its own `$timeout` too.

### Rendering the widget's results on the server

When your page renders the results itself and the widget only shows the
filters, read the filters from the page address the way the widget writes
it. A filter with several values repeats its name
(`?q=shoes&brand=Asics&brand=Nike&price=10-50`), and PHP's `$_GET` keeps only
the last one, so read the raw query string with `PageQuery`:

```php
use Instafind\Sdk\Widget\PageQuery;

$page = PageQuery::fromString($_SERVER['QUERY_STRING'] ?? '');
$query = SearchQuery::text($page->first('q') ?? '');
foreach ($page->without('q', 'page', 'sort', 'order')->all() as $field => $values) {
    $query = $query->filter($field, $values); // a range arrives as one `min-max` value
}

// Links back to the page, in the form the widget reads:
$next = '?' . $page->with('page', 2)->toString();
```

It also reads `brand[]=` and `brand[0]=` as `brand`, and drops empty and
repeated values. Which names are filters is the page's call: leave out its
own parameters and tracking tags (`utm_*`, `gclid` …) before filtering.

## Integration API

With a site API key (`ifk_…`):

```php
use Instafind\Sdk\Auth\StaticKey;
use Instafind\Sdk\IntegrationApi;
use Instafind\Sdk\Schema\FieldType;
use Instafind\Sdk\Schema\IndexSchema;

$api = new IntegrationApi('https://platform.instafind.io', new StaticKey($apiKey));

$key = $api->key();                       // website, scopes, index grant, expiry
$schema = IndexSchema::fromFields([       // checked before anything is sent
    'id' => FieldType::Identifier,
    'title' => FieldType::Title,
    'price' => FieldType::Price,
    'categories' => FieldType::Category,
]);
$index = $api->createIndex($key->websiteId(), $schema, 'el', 'Shop (Greek)');

$write = $api->upsertProducts($index->id(), [
    ['id' => '1', 'title' => 'Shoe', 'price' => 89.9, 'categories' => ['Shoes']],
]);
foreach ($write->errors() as $error) {   // rejections arrive inside a 200
    echo $error->id(), ': ', $error->reason(), "\n";
}
```

To load a whole catalogue, use the bulk loader. It sends batches of up to 500
products, and only the last batch waits until its products are searchable:

```php
$result = $api->bulkLoader()->load($index->id(), $products); // any iterable, a generator too
printf("%d successful, %d rejected in %d batches\n", $result->successful(), $result->failed(), $result->batches());
```

Pass a `BulkListener` to report progress and to carry on past a refused batch.

### Reconcile an index with your catalogue

Products you stop publishing stay in the index until you delete them. To
clean up, list every id the index holds, compare with what you publish, and
delete the difference. `eachStoredProductId()` walks the whole index a page
at a time (constant memory, any size; `storedProducts()` stops at the
10,000th product), and `deleteProducts()` takes any number of ids and sends
them 500 at a time:

```php
// 1. Every id the index holds. Both need an API-sourced index.
$held = [];
foreach ($api->eachStoredProductId($indexId) as $stored) {
    $held[$stored->productId()] = true;
}

// 2. What you publish, read only now that the walk has finished: a product
//    added during the walk is then in your list and never deleted. Trim the
//    ids as Instafind does (PHP's trim()): the index holds "SKU-1 " as
//    "SKU-1", and an untrimmed id would look stale and be deleted.
$published = array_flip(array_map('trim', $shop->publishedProductIds()));

// 3. The difference, with a brake: refuse to delete more than a share of the
//    index you choose, so an empty or broken export cannot wipe it.
$stale = array_map('strval', array_keys(array_diff_key($held, $published)));
if (count($stale) > 0.2 * count($held)) {
    throw new RuntimeException(count($stale) . ' of ' . count($held) . ' products would go; check the export first.');
}

// 4. Re-check right before deleting: a product republished since step 2
//    must stay. Ask the shop about these ids only, not the whole catalogue
//    (matching its ids trimmed, as in step 2), and trim what it answers.
$stale = array_values(array_diff($stale, array_map('trim', $shop->publishedAmong($stale))));
$result = $api->deleteProducts($indexId, $stale);
printf("%d deleted, %d refused\n", $result->successful() + $result->pending(), $result->failed());
```

The delete is not atomic with your catalogue: a product republished between
step 4 and the delete is still deleted. Keep step 4 next to the delete, and
let the shop's next write of that product (an upsert re-adds it) or the next
reconcile run put it back. An id the index no longer holds counts as deleted,
so running this twice is safe. For a catalogue too large for one array,
compare in sorted order: the walk yields ids in byte order (`strcmp`).

The integration API also covers fields, search behaviours, filter value trees,
the campaign page, default filters and templates, stored products, analytics,
the index summary, orders and customer erasure. See `IntegrationApi` for the
full list.

### Search behaviours

Each field has a behaviour: whether it is searched (`searchable`), a filter
(`facet`), a range, sortable, returned in the hits, and its boosts. A
searchable field with `fallback_only` is searched only when the other
searchable fields find nothing, and then on whole words, without typos.
Description fields have it by default; every other type starts without it.
Use it for long text that should rescue a search with no hits without
crowding out title and brand matches.

The API replaces all behaviours at once, so read them, change what you need
and send them all back:

```php
$behaviors = $api->searchBehaviors($indexId);
$behaviors->fallbackOnlyFields();      // ['description']
$behaviors->isFallbackOnly('title');   // false

$all = $behaviors->all();
$all['description']['fallback_only'] = false; // search it with the other fields
$all['material']['fallback_only'] = true;     // only when nothing else matches
$api->putSearchBehaviors($indexId, $all);
```

`fallback_only` has no effect while `searchable` is false: switching a field
off stops its search either way. `longTextFields()` lists the description
fields, which are matched on whole words without typos even when they are not
fallback-only. `searchableFields()` lists the fields whose
type allows search, whether it is on or not; `all()` says which are on.

### Development indexes

A developer working on a site's integration gets their own indexes, found or
created by name, instead of index ids copied into `.env`. They need the site's
development key (`ifd_…`), which reaches only development indexes: never a
production index, and a production key never reaches a development index.

```php
$api = new IntegrationApi('https://platform.instafind.io', new StaticKey($developmentKey));
$key = $api->key();                       // $key->isDevelopment() === true

// "nikos / el": created on the first call, found on every later one. A new
// index gets the setup of the site's production index in that language
// (fields, synonyms, rules, campaigns, widget), never its products.
$result = $api->ensureDevelopmentIndex($key->websiteId(), 'nikos', 'el', $schema);
$index = $result->index();
$result->wasCreated();
$index->development()->expiresAt();       // deleted after 30 days without use
$index->development()->productLimit();    // 20,000 by default

$api->upsertProducts($index->id(), $products); // as on any index
```

- The development name (`nikos`, or `staging` for a staging server) is up to
  32 lower-case letters, digits and hyphens. `IntegrationApi::DEV_NAME_PATTERN`
  is the rule; `production`, `prod` and `live` are refused.
- `$schema` is used only when the site has no production index in the
  language yet: the index is then built from it. With several production
  indexes in the language (409 `ambiguous_production_index`, with the
  `candidates` in the body), pass the one to copy as `$baseIndexId`; one that
  is not an active production index of the site in that language answers 422
  `invalid_base_index`.
- The development calls need a development key: a production key gets
  `WrongKeyEnvironmentException`. A development key does not see production
  indexes at all (`IndexNotFoundException`), so it can never refresh from,
  write to or delete one by mistake.
- `ensureDevelopmentIndex()` is safe to repeat, and waits by itself while
  another request is creating the same index. If it still gives up
  (`index_being_created`), a creation abandoned by a failed request clears
  after about two minutes; try again then. Instafind takes up to 30 ensures
  a minute per site; the SDK waits out a 429 like any other.
- `wasCreated()` can be `false` for an index the call did create, when its
  first answer was lost and the SDK's repeat found the index. Decide whether
  to load products from `$index->development()?->productCount() === 0`, not
  from `wasCreated()`.
- A site has room for 3 development names by default. A name that has an
  index may always add another language. At the limit,
  `DevelopmentIndexLimitException` says the `limit()` and what takes the
  places (`devNames()`, `existing()`), so you can tell the developer what to
  delete.
- A write that would take an index above its product limit is refused whole
  with `ProductLimitReachedException` (`limit()`, `stored()`).

`developmentIndexes($websiteId)` lists the site's development indexes of every
name, and `deleteDevelopmentIndex($indexId)` deletes one. To copy production's
setup again (new synonyms, rules, fields). After a lost answer the SDK repeats
the refresh (and waits out `index_locked` while another refresh or operation
holds the index), and the repeat finds nothing left to change, so it can report
no added fields and no reindex although the first call changed them: when
in doubt, write the products again.

If the search backend refuses a field midway (503 `mapping_update_failed`),
the refresh is partial: some fields were added, the rules and settings not
copied. The SDK runs it again by itself, which is safe, and the result's
`fieldsAdded()` includes what the failed attempts added. If it still fails,
`MappingUpdateFailedException` says which field (`fieldId()`): run the
refresh again later.

```php
use Instafind\Sdk\Exception\SchemaChangedException;

try {
    $refresh = $api->refreshDevelopmentIndex($index->id());
    $refresh->fieldsAdded();             // production's new fields; the index's own stay
    if ($refresh->reindexRecommended() || $refresh->fieldsAdded() !== []) {
        // write the products again: they were shaped with the old setup
    }
} catch (SchemaChangedException $e) {
    // A field's type differs from production's (with or without products).
    // Nothing changed beyond $e->fieldsAdded(): delete the index, ensure it
    // again, write the products.
    foreach ($e->differences() as $d) {
        echo $d->fieldId(), ': ', $d->developmentType(), ' → ', $d->productionType(), "\n";
    }
}
```

## Connect to Instafind (OAuth)

Instead of a key, a shop can connect with OAuth 2.1 and PKCE. Your module
stores the connection by implementing `TokenStore` (for example in a database
row with an atomic lock). The SDK does the rest: discovery, the authorize URL,
the code exchange, refreshing early behind the lock, and revoking.

```php
use Instafind\Sdk\Auth\OAuth\OAuthClient;
use Instafind\Sdk\Auth\OAuth\OAuthConnection;
use Instafind\Sdk\Transport\CurlTransport;

$transport = new CurlTransport();
$server = OAuthClient::discover('https://platform.instafind.io', $transport);
$oauth = new OAuthClient($server, $clientId, $transport);

// 1. Send the shop manager to Instafind; keep $request in the session.
$request = $oauth->authorize('https://shop.example.com/instafind/callback', ['indexes:manage', 'products:write']);
header('Location: ' . $request->url());

// 2. On the callback:
$state = $_GET['state'] ?? null;
$code = $_GET['code'] ?? null;
if (!is_string($state) || !is_string($code) || !$request->matchesState($state)) {
    exit('Invalid state');
}
$tokens = $oauth->exchangeCode($code, $request);
$connection = new OAuthConnection($yourTokenStore, $transport);
$connection->connect($server, $clientId, $tokens);

// 3. From then on the connection is the credential:
$api = new IntegrationApi('https://platform.instafind.io', $connection);
```

## Transports

- `CurlTransport` is the default. It sends parallel requests with `curl_multi`.
- `Psr18Transport` works with any PSR-18 client and needs `psr/http-client`
  and `psr/http-factory`. Its requests run one after another, and timeouts are
  set on the client. For an OAuth connection the client needs a timeout of at
  most 8 seconds (Guzzle's default is none): a token refresh that hangs longer
  can get the connection revoked. If other calls need longer, give the
  connection's transport a separate client with that timeout.
- `WordPressTransport` uses `wp_remote_request()`, and the Requests library for
  parallel calls. Single requests get WordPress's proxy, CA bundle and filters
  (`pre_http_request`, `http_request_args`); parallel ones get the CA bundle
  but skip those filters, and on a site with a proxy or blocked external
  requests they run one after another through `wp_remote_request()`.

```php
use Instafind\Sdk\ClientOptions;
use Instafind\Sdk\Http\UserAgent;
use Instafind\Sdk\Transport\WordPressTransport;

$userAgent = new UserAgent('my-plugin', '2.0.1', home_url('/'));
$options = new ClientOptions(transport: new WordPressTransport(), userAgent: $userAgent);
```

Every request sends
`User-Agent: instafind-php-sdk/<version> (<integration>/<version>; <site>)`,
which Instafind shows on the API key's activity.

## Errors

Every failure of a request extends `Instafind\Sdk\Exception\InstafindException`:

| Exception | When |
|---|---|
| `ApiException` | Instafind answered with an error. It has `status()`, `errorCode()` (the API's `error`, such as `index_locked`), `isRetryable()`, `retryAfter()` and `body()`. |
| `IndexNotFoundException` | A 404 for an index this caller cannot reach (deleted, being deleted, not in the key's grant, or of the other environment). It extends `ApiException`. |
| `DevelopmentIndexLimitException` | The site has no room for another development name: `limit()`, `devNames()`, `existing()`. It extends `ApiException`. |
| `SchemaChangedException` | A refresh of a development index found a field whose type changed on production: `differences()`. It extends `ApiException`. |
| `WrongKeyEnvironmentException` | The operation needs the other kind of key (403 `wrong_key_environment`): development indexes need a development key, creating a production index or sending orders a production key. It extends `ApiException`. |
| `MappingUpdateFailedException` | The search backend refused a field (503 `mapping_update_failed`), after the SDK's retries: `fieldId()`, and `fieldsAdded()` for a partial refresh of a development index. It extends `ApiException`. |
| `ProductLimitReachedException` | A write would take a development index above its product limit: `limit()`, `stored()`. It extends `ApiException`. |
| `TransportException` | No answer arrived: DNS, refused connection, TLS, timeout. |
| `InvalidSchemaException` | An index schema breaks a rule of the API. Nothing was sent. |

Mistakes in the calling code are PHP's own exceptions and are not meant to be
caught: `\InvalidArgumentException` for an argument out of range (a limit over
100, more than 500 products in one `upsertProducts()` call, an empty product id, a bad
`UserAgent` part) and `\LogicException` for a transport that cannot run here
(`CurlTransport` without `ext-curl`, `WordPressTransport` outside WordPress).

On the integration API, the SDK repeats temporary answers itself: 429, 503,
and the "wait and retry" 409s, honouring `Retry-After`. It also repeats
idempotent requests that got no answer. It never repeats `createIndex()`. Change
this with `ClientOptions(retryPolicy: new RetryPolicy(...))`.

## Testing your integration

`Instafind\Sdk\Testing\MockTransport` answers from a queue and records every
request:

```php
use Instafind\Sdk\Auth\StaticKey;
use Instafind\Sdk\ClientOptions;
use Instafind\Sdk\IntegrationApi;
use Instafind\Sdk\Testing\MockTransport;

$transport = (new MockTransport())->queueJson(200, ['data' => ['id' => 'k1', 'scopes' => ['products:write']]]);
$api = new IntegrationApi('https://platform.example', new StaticKey('ifk_test'), new ClientOptions(transport: $transport));

$api->key();
$transport->lastRequest()->url(); // https://platform.example/api/integration/v1/key
```

### Testing without Instafind

`Instafind\Sdk\Testing\InMemoryInstafind` is a stateful stand-in for Instafind,
for an application's test suite and CI: no network, no key, no index to set up.
It keeps the indexes and products your code writes, and public search finds
them.

```php
use Instafind\Sdk\PublicApi;
use Instafind\Sdk\Search\SearchQuery;
use Instafind\Sdk\Testing\InMemoryInstafind;

$instafind = new InMemoryInstafind();
$options = new ClientOptions(transport: $instafind);
$api = new IntegrationApi('https://instafind.test', new StaticKey('ifd_test'), $options);
$public = new PublicApi('https://instafind.test', $options);

$index = $api->ensureDevelopmentIndex(InMemoryInstafind::WEBSITE_ID, 'test', 'el', $schema)->index();
$api->upsertProducts($index->id(), [['id' => 'A1', 'title' => 'Red shoe', 'brand' => 'Asics']]);

$public->search($index->id(), SearchQuery::text('shoe'))->total();                     // 1
$public->search($index->id(), SearchQuery::text()->filter('brand', ['Nike']))->total(); // 0
$instafind->documents($index->id());       // ['A1' => ['id' => 'A1', 'title' => 'Red shoe', 'brand' => 'Asics']]
$instafind->indexId('test', 'el');         // the id, null before the ensure
$instafind->requests();                    // every request, in order
```

It answers as Instafind answers a development key: the key, ensure, list,
refresh and delete of development indexes, an index, its fields and its search
behaviours, product writes and deletes (one and bulk), stored products and
their ids, and public search. Search matches the text as a case-insensitive
substring of the searchable fields; fields with `fallback_only` are searched
only when that finds nothing, and then on whole words. It filters by exact
value (or a range on numbers), with paging and sorting; it does no ranking,
typo tolerance, facets or merchandising. Any other route answers 404
`route_not_supported`.

- Limits are Instafind's defaults: 20,000 products per index and 3
  development names. `new InMemoryInstafind(productLimit: 2, devNameLimit: 1)`
  makes them small enough to test what your code does at them; `null` turns
  one off.
- As Instafind, it rejects a product with a field the index does not declare
  (`unknown_field: <the first such field>` inside the 200).
- Without a production index, an ensure needs the schema, as against a real
  site without one. `withProductionIndex('el', $schema)` gives the site one:
  an ensure without a schema then copies its fields, and calling it again with
  other fields lets you test a refresh.
- Search behaviours start at Instafind's defaults for each field type. A
  replace needs every field and every key, except `fallback_only` and
  `value_detection`, which keep their value when left out.
- Pass a `Clock` to control the dates it reports.

## Stability

The SDK follows [Semantic Versioning](https://semver.org/). Everything not
marked `@internal` is public API. SDK 1.x speaks the API's `public/v1` and
`integration/v1`; an API v2 will be SDK 2.0. In 1.x:

- Response objects are built by the SDK only, so their constructors are
  `@internal`. New fields and accessors arrive in minor versions. Result
  classes are `final`.
- Parameter names are part of the API, because PHP has named arguments.
- Input values from a closed set are enums (`SortOrder`, `RefreshMode`,
  `FieldType` …). Values the API sends back are strings, so a new value on the
  server does not break your code.
- The interfaces you implement are frozen: `Transport`, `Credential`,
  `TokenStore`, `ConnectionObserver`, `BulkListener`, `Sleeper` and `Clock`.
- Dates are `DateTimeImmutable`.

Every release is listed in [CHANGELOG.md](CHANGELOG.md).

## Licence

MIT, see [LICENSE](LICENSE).
