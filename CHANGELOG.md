# Changelog

All notable changes to the Instafind PHP SDK. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the SDK uses
[Semantic Versioning](https://semver.org/): everything not marked `@internal`
is public API. Changes are written as files in `changelog.d/`, never here:
`scripts/release.sh` moves them in.

## [Unreleased]

## [1.5.0] - 2026-12-17

### Added

- `Widget\PageQuery` reads and writes a page address the way the Instafind
  widget does: a filter with several values repeats its name
  (`brand=Asics&brand=Nike`), which PHP's `$_GET` cuts down to the last value.
  Servers that render the widget's results read the raw query string with
  `PageQuery::fromString()` and build their page and sort links with
  `with()` / `toString()`. It also reads `brand[]=` and `brand[0]=`, and
  drops empty and repeated values.

## [1.4.0] - 2026-12-16

### Added

- Search behaviours carry `fallback_only`: a searchable field with it is
  searched only when the other searchable fields find nothing, on whole words
  without typos. Description fields have it by default. `SearchBehaviors`
  gains `fallbackOnlyFields()`, `isFallbackOnly()` and `longTextFields()`
  (the description fields, matched on whole words without typos), and the README explains
  how to change it with `putSearchBehaviors()`.
- `InMemoryInstafind` reads and replaces search behaviours, starting from the
  field types' defaults.

### Changed

- `InMemoryInstafind` search follows the search behaviours, as Instafind does:
  fields that are not searchable (URLs, images, prices, numbers by default) no
  longer match the search text, and `fallback_only` fields, descriptions by
  default, match only when nothing else does, on whole words.

## [1.3.0] - 2026-12-11

### Added

- Development indexes: `IntegrationApi::ensureDevelopmentIndex()` finds or creates a developer's or a staging server's index of a website by name and language, with the setup of the production index; `developmentIndexes()`, `refreshDevelopmentIndex()` (copies production's setup again) and `deleteDevelopmentIndex()`. They need a development key (`ifd_…`). `ensureDevelopmentIndex()` waits by itself while another request creates the same index.
- `SearchIndex::environment()`, `isDevelopment()` and `development()` (`DevelopmentInfo`: development name, base index, expiry, product count and limit); `KeyInfo::environment()` and `isDevelopment()`.
- `DevelopmentIndexLimitException` (`limit()`, `devNames()`, `existing()`), `SchemaChangedException` (`differences()`, `fieldsAdded()`), `ProductLimitReachedException` (`limit()`, `stored()`), `WrongKeyEnvironmentException` and `MappingUpdateFailedException` (`fieldId()`, `fieldsAdded()`), thrown for the API's `development_index_limit_reached`, `schema_changed`, `product_limit_reached`, `wrong_key_environment` and `mapping_update_failed`.
- `Testing\InMemoryInstafind`: a stateful in-memory Instafind as a `Transport`, for an application's tests without network or key. It answers development indexes, fields, product writes and deletes (rejecting undeclared fields as Instafind does), stored products and their ids, and public search, with Instafind's default limits.

## [1.2.0] - 2026-12-01

### Added

- `IntegrationApi::storedProductIds()` lists the product ids of an API-sourced index with their revisions, a page of up to 5000 at a time (`StoredProductIdsPage`, `StoredProductId`), and `eachStoredProductId()` walks every page lazily, past the 10,000 products `storedProducts()` reaches. Needs the backend's `GET …/stored-product-ids`.
- `IntegrationApi::deleteProducts()` deletes any number of products in requests of 500 and sums them in a `BulkResult`, with the `BulkListener` of the bulk loader. Needs the backend's `POST …/products/delete`.
- The README shows how to reconcile an index with your catalogue.

## [1.1.0] - 2026-11-30

### Added

- `Hit::id()`: the product's id (its document id) on every hit of search, campaign, product suggestions and image search, and on related products, whichever fields the index includes in results. Null when the backend does not send it yet.

## [1.0.0] - 2026-11-27

### Added

- `IntegrationApi` for `/api/integration/v1`:
  - credential and website: `key()`, `website()`
  - indexes and their settings: `createIndex()` (never repeated), `index()`, `fieldDefinitions()`, `addField()`, `updateField()`, `searchBehaviors()`, `putSearchBehaviors()`, `putFilterValueTree()`, `setCampaignPage()`, `setUpDefaultFilters()`, `setUpDefaultTemplate()`
  - what an index holds: `storedProducts()`, `storedProduct()`, `countProducts()`
  - reports: `analytics()`, `summary()`
  - orders: `sendOrders()`, `forgetCustomer()`
  - products: `upsertProducts()` (up to 500, with an optional `RefreshMode`), `upsertProduct()`, `deleteProduct()` (idempotent)
- Typed answers with `raw()`: `KeyInfo`, `Website`, `SearchIndex`, `FieldDefinition`, `SearchBehaviors`, `StoredProductsPage`, `StoredProduct`, `Analytics`, `IndexSummary`, `OrdersResult`, `BulkWriteResult` with per-product `ProductWriteResult`.
- `BulkLoader` streams any number of products in batches of up to 500; only the last batch waits until it is searchable. It counts rejections inside a 200 with refused batches in `BulkResult`, and a `BulkListener` can report progress and carry on past a refused batch.
- `IndexSchema` and the `FieldType` enum (including `number`) check field ids, types, the single identifier and the langcode before an index is created.
- On the routes of one index, a 404 `not_found` throws `IndexNotFoundException`.
- The README: install through the GitHub `vcs` repository, search, the integration API, the bulk loader, "Connect to Instafind", transports, errors, testing, and the stability rules.
- A contract test against a copy of the backend's OpenAPI document (`openapi/instafind-v1.json`, refreshed with `scripts/update-openapi.sh`). It checks that every request the SDK sends is a documented operation with declared parameters, that every operation is covered, and that the top-level response fields the typed objects read are in the schemas.
- `PublicApi` for `/api/public/v1`: `search()`, parallel `searchMany()`, `searchUrl()`, `campaign()` and `campaignMany()`, `campaignEvent()`, `productSuggestions()`, `relatedEvent()`, `imageSearch()`, `suggestions()`, `snippets()`, `facetConfig()` and `keywords()`. No retries and a 5-second timeout by default, for storefront pages.
- Immutable query builders `SearchQuery` and `ProductSuggestionsQuery`, and enums for every closed set of values (`SearchContext`, `SortOrder`, `FacetSort`, `CampaignEvent`, `RelatedEvent`, `SuggestionFill`, `SnippetPlacement`, `KeywordDisplayMode`).
- Typed, immutable answers with `raw()`: `SearchResult` (hits, facets, ranges, banners, redirect, corrections, category matches, ignored filters), `CampaignResult` with `Campaign`, `FacetConfig`, `Snippet`, `Suggestion`, `Keyword`.
- `ClientOptions` to choose the transport, User-Agent, retry policy, timeout and sleeper.
- A 404 `index_not_found` throws `IndexNotFoundException`, on every route.
- Transports: `CurlTransport` (the default, parallel requests with curl_multi), `Psr18Transport` for any PSR-18 client, `WordPressTransport` over the WordPress HTTP API, and `Testing\MockTransport` for tests.
- Credentials: `StaticKey` for site API keys, and "Connect to Instafind" with OAuth 2.1 and PKCE: `OAuthClient` (discovery, authorize URL, code exchange, refresh, revoke) and `OAuthConnection`, which renews the access token behind the lock of a host-provided `TokenStore`.
- Errors as exceptions under `InstafindException`: `ApiException` (status, error code, retryable, Retry-After), `IndexNotFoundException`, `TransportException`, `InvalidSchemaException`.
- `RetryPolicy`: temporary answers (429, 503, the "wait and retry" 409s) and unanswered idempotent requests are repeated.
- Every request sends `User-Agent: instafind-php-sdk/<version> (<integration>/<version>; <site>)` from `UserAgent` and `Sdk::VERSION`.

[Unreleased]: https://github.com/instafind-io/instafind-php-sdk/compare/v1.5.0...HEAD
[1.5.0]: https://github.com/instafind-io/instafind-php-sdk/compare/v1.4.0...v1.5.0
[1.4.0]: https://github.com/instafind-io/instafind-php-sdk/compare/v1.3.0...v1.4.0
[1.3.0]: https://github.com/instafind-io/instafind-php-sdk/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/instafind-io/instafind-php-sdk/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/instafind-io/instafind-php-sdk/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/instafind-io/instafind-php-sdk/releases/tag/v1.0.0
