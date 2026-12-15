<?php

declare(strict_types=1);

namespace Instafind\Sdk;

use Instafind\Sdk\Auth\Credential;
use Instafind\Sdk\Exception\ApiException;
use Instafind\Sdk\Exception\DevelopmentIndexLimitException;
use Instafind\Sdk\Exception\IndexNotFoundException;
use Instafind\Sdk\Exception\InstafindException;
use Instafind\Sdk\Exception\InvalidSchemaException;
use Instafind\Sdk\Exception\MappingUpdateFailedException;
use Instafind\Sdk\Exception\SchemaChangedException;
use Instafind\Sdk\Exception\WrongKeyEnvironmentException;
use Instafind\Sdk\Http\ApiClient;
use Instafind\Sdk\Http\Request;
use Instafind\Sdk\Http\RetryPolicy;
use Instafind\Sdk\Indexing\BulkListener;
use Instafind\Sdk\Indexing\BulkLoader;
use Instafind\Sdk\Indexing\BulkResult;
use Instafind\Sdk\Integration\Analytics;
use Instafind\Sdk\Integration\BulkWriteResult;
use Instafind\Sdk\Integration\DefaultFiltersResult;
use Instafind\Sdk\Integration\DefaultTemplateResult;
use Instafind\Sdk\Integration\DevelopmentIndexResult;
use Instafind\Sdk\Integration\FieldDefinition;
use Instafind\Sdk\Integration\IndexSummary;
use Instafind\Sdk\Integration\KeyInfo;
use Instafind\Sdk\Integration\OrdersResult;
use Instafind\Sdk\Integration\RefreshMode;
use Instafind\Sdk\Integration\SearchBehaviors;
use Instafind\Sdk\Integration\SearchIndex;
use Instafind\Sdk\Integration\SettingsRefreshResult;
use Instafind\Sdk\Integration\StoredProduct;
use Instafind\Sdk\Integration\StoredProductId;
use Instafind\Sdk\Integration\StoredProductIdsPage;
use Instafind\Sdk\Integration\StoredProductsPage;
use Instafind\Sdk\Integration\Website;
use Instafind\Sdk\Schema\FieldType;
use Instafind\Sdk\Schema\IndexSchema;
use Instafind\Sdk\Support\Data;
use Instafind\Sdk\Support\Sleeper;

/**
 * Instafind's integration API (`/api/integration/v1`): indexes, their
 * settings, products, orders and analytics, with a site API key or an OAuth
 * connection as credential.
 *
 * Temporary answers (429, 503, the "wait and retry" 409s) are repeated up to
 * three times; {@see ClientOptions} changes that. Requests time out after 30
 * seconds by default.
 *
 * On the routes of one index, an index the credential cannot reach (deleted,
 * being deleted, outside its grant) throws {@see IndexNotFoundException}.
 */
final class IntegrationApi
{
    public const BASE_PATH = '/api/integration/v1';

    public const DEFAULT_TIMEOUT = 30.0;

    /** The most products one write takes. */
    public const MAX_BATCH = 500;

    /** The most orders one call takes. */
    public const MAX_ORDERS = 100;

    /** The most ids one page of {@see self::storedProductIds()} holds. */
    public const MAX_ID_PAGE = 5000;

    /**
     * What a development name may be: lower-case letters, digits and hyphens,
     * up to 32, starting with a letter or digit. `production`, `prod` and
     * `live` are refused.
     */
    public const DEV_NAME_PATTERN = '/^[a-z0-9][a-z0-9-]{0,31}\z/';

    /** How often {@see self::ensureDevelopmentIndex()} asks while another request creates the index. */
    public const ENSURE_ATTEMPTS = 12;

    private const RESERVED_DEV_NAMES = ['production', 'prod', 'live'];

    /** Seconds between ensures when the answer has no Retry-After. */
    private const ENSURE_DELAY = 5;

    /** The longest Retry-After an ensure waits out. */
    private const ENSURE_MAX_DELAY = 30;

    private readonly ApiClient $api;

    private readonly Sleeper $sleeper;

    private readonly RetryPolicy $retryPolicy;

    public function __construct(string $baseUrl, Credential $credential, ?ClientOptions $options = null)
    {
        $options ??= new ClientOptions();
        $this->sleeper = $options->sleeper();
        $this->retryPolicy = $options->retryPolicy(new RetryPolicy());
        $this->api = new ApiClient(
            $baseUrl,
            $options->transport(),
            $options->userAgent(),
            $this->retryPolicy,
            $options->timeout(self::DEFAULT_TIMEOUT),
            $credential,
            $this->sleeper,
        );
    }

    // ------------------------------------------------------------ credential

    /**
     * What the credential is: website, scopes, index grant, expiry.
     *
     * @throws InstafindException
     */
    public function key(): KeyInfo
    {
        return new KeyInfo(Data::map($this->get('/key'), 'data'));
    }

    /**
     * @throws InstafindException
     */
    public function website(string $websiteId): Website
    {
        return new Website(Data::map($this->get('/websites/' . rawurlencode($websiteId)), 'data'));
    }

    // ---------------------------------------------------------------- indexes

    /**
     * Create an API-sourced index. Needs `indexes:manage` on a key that covers
     * all indexes. Not idempotent and never repeated by the SDK: after a
     * timeout, look for the index in Instafind before trying again.
     *
     * @throws InvalidSchemaException on a langcode Instafind has no analyser for
     * @throws InstafindException
     */
    public function createIndex(string $websiteId, IndexSchema $schema, string $langcode, ?string $name = null): SearchIndex
    {
        IndexSchema::assertSupportedLangcode($langcode);
        $body = ['langcode' => $langcode, 'fields' => $schema->fields()];
        if ($name !== null) {
            $body['name'] = $name;
        }
        $request = $this->api->request('POST', self::BASE_PATH . '/websites/' . rawurlencode($websiteId) . '/search-indices', [], $body, null, false);

        return new SearchIndex(Data::map($this->api->send($request, RetryPolicy::none()), 'data'));
    }

    /**
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function index(string $indexId): SearchIndex
    {
        return new SearchIndex(Data::map($this->forIndex($indexId, 'GET', ''), 'data'));
    }

    /**
     * @return list<FieldDefinition>
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function fieldDefinitions(string $indexId): array
    {
        return array_map(static fn(array $f): FieldDefinition => new FieldDefinition($f), Data::maps($this->forIndex($indexId, 'GET', '/field-definitions'), 'data'));
    }

    /**
     * Add a field to an index. Products may carry it once this returns.
     *
     * @throws InvalidSchemaException on a field id the API would refuse
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function addField(string $indexId, string $fieldId, FieldType $type, ?string $token = null): FieldDefinition
    {
        IndexSchema::assertFieldId($fieldId);
        $body = ['field_id' => $fieldId, 'type' => $type->value];
        if ($token !== null) {
            $body['token'] = $token;
        }

        return new FieldDefinition(Data::map($this->forIndex($indexId, 'POST', '/field-definitions', $body), 'data'));
    }

    /**
     * Change a field: `type`, `token`, `split_delimiter`. A type change waits
     * for a rebuild of the index ({@see FieldDefinition::isRebuildPending()}).
     * An unknown field answers a plain {@see ApiException} (404 `http_404`).
     *
     * @param array{type?: string, token?: string|null, split_delimiter?: string|null} $changes
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function updateField(string $indexId, string $fieldId, array $changes): FieldDefinition
    {
        return new FieldDefinition(Data::map($this->forIndex($indexId, 'PUT', '/field-definitions/' . rawurlencode($fieldId), $changes), 'data'));
    }

    /**
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function searchBehaviors(string $indexId): SearchBehaviors
    {
        return new SearchBehaviors($this->forIndex($indexId, 'GET', '/search-behaviors'));
    }

    /**
     * Replace the search behaviours. The API needs every field of the index,
     * in the shape {@see SearchBehaviors::all()} returns: read them, change
     * what you need, send them all back. To search a field only when the
     * others find nothing, set its `fallback_only` (with `searchable` true).
     *
     * @param array<string, array<string, mixed>> $behaviors field id => behaviour
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function putSearchBehaviors(string $indexId, array $behaviors): SearchBehaviors
    {
        return new SearchBehaviors(Data::map($this->forIndex($indexId, 'PUT', '/search-behaviors', ['behaviors' => $behaviors]), 'data'));
    }

    /**
     * Replace what the values of a filter stand for: their names and parents
     * (a category tree). At most 5000 nodes.
     *
     * @param list<array{value: string, label: string, parent?: string|null}> $nodes
     *
     * @return int the nodes stored
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function putFilterValueTree(string $indexId, string $fieldId, array $nodes): int
    {
        return Data::int(Data::map($this->forIndex($indexId, 'PUT', '/filter-value-trees/' . rawurlencode($fieldId), ['nodes' => $nodes]), 'data'), 'nodes');
    }

    /**
     * Where the shop's campaign pages are: an https address with `{name}` for
     * the campaign. It cannot be cleared, only replaced. Needs `indexes:manage`.
     *
     * @throws \InvalidArgumentException on an empty address
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function setCampaignPage(string $indexId, string $url): void
    {
        if (trim($url) === '') {
            throw new \InvalidArgumentException('Give the campaign page address; it cannot be cleared.');
        }
        $this->forIndex($indexId, 'PUT', '/campaign-page', ['campaign_page_url' => $url]);
    }

    /**
     * Propose the index's Filters tab: these fields, in this order, with
     * these names. Instafind keeps those the products make worth showing,
     * once the catalogue is in, and never replaces a saved tab.
     *
     * @param list<array{field_id: string, label?: string}> $filters at most 50
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function setUpDefaultFilters(string $indexId, array $filters): DefaultFiltersResult
    {
        return new DefaultFiltersResult(Data::map($this->forIndex($indexId, 'POST', '/default-filters', ['filters' => $filters], true), 'data'));
    }

    /**
     * Propose the templates of the results page and the live search. A view
     * Instafind already has set up stays as it is.
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function setUpDefaultTemplate(string $indexId, ?string $results = null, ?string $liveSearch = null): DefaultTemplateResult
    {
        if ($results === null && $liveSearch === null) {
            throw new \InvalidArgumentException('Send the results template, the live search template or both.');
        }
        $body = array_filter(['results' => $results, 'live_search' => $liveSearch], static fn(?string $t): bool => $t !== null);

        return new DefaultTemplateResult(Data::map($this->forIndex($indexId, 'POST', '/default-template', $body, true), 'data'));
    }

    // --------------------------------------------------------- stored products

    /**
     * A page of what the index holds. Pages end at the 10,000th product: to
     * list every product id, use {@see self::eachStoredProductId()}.
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function storedProducts(string $indexId, int $page = 1, int $perPage = 50, ?string $search = null): StoredProductsPage
    {
        if ($page < 1 || $perPage < 1 || $perPage > 100) {
            throw new \InvalidArgumentException('Pages start at 1 and hold 1 to 100 products.');
        }

        return new StoredProductsPage($this->forIndex($indexId, 'GET', '/stored-products', null, null, ['page' => $page, 'per_page' => $perPage, 'search' => $search]));
    }

    /**
     * One page of the product ids an API-sourced index holds, with their
     * revisions, ordered by id in byte order. `$after` is the cursor: the
     * {@see StoredProductIdsPage::nextAfter()} of the page before. Needs
     * `products:read`; another kind of index answers 409
     * `index_not_api_sourced`.
     *
     * @throws \InvalidArgumentException on a limit outside 1 to 5000 or an empty `$after` (pass null for the first page)
     * @throws IndexNotFoundException
     * @throws ApiException `unexpected_response` on an answer without `meta.has_more`, with `has_more` but no
     *         `next_after`, or with an item without a `product_uid` or a whole-number `revision`
     * @throws InstafindException
     */
    public function storedProductIds(string $indexId, ?string $after = null, int $limit = 1000): StoredProductIdsPage
    {
        if ($limit < 1 || $limit > self::MAX_ID_PAGE) {
            throw new \InvalidArgumentException('A page holds 1 to ' . self::MAX_ID_PAGE . ' ids.');
        }
        if ($after === '') {
            throw new \InvalidArgumentException('An empty cursor would read the first page again; pass null for the first page.');
        }

        $data = $this->forIndex($indexId, 'GET', '/stored-product-ids', null, null, ['after' => $after, 'limit' => $limit]);
        $meta = $data['meta'] ?? null;
        if (!is_array($data['data'] ?? null) || !is_array($meta) || !is_bool($meta['has_more'] ?? null)) {
            // Without has_more, a page cut short would look like the last one.
            throw self::unexpected('a page of product ids without data, meta or meta.has_more', $data);
        }
        if ($meta['has_more'] && (!is_string($meta['next_after'] ?? null) || $meta['next_after'] === '')) {
            throw self::unexpected('more product ids to follow but no cursor for them', $data);
        }
        foreach ($data['data'] as $item) {
            if (!is_array($item) || !is_string($item['product_uid'] ?? null) || $item['product_uid'] === '' || !self::isWholeNumber($item['revision'] ?? null)) {
                // A dropped item would leave a product out of a reconcile.
                throw self::unexpected('a product id item without a product_uid or an integer revision', $data);
            }
        }

        return new StoredProductIdsPage($data);
    }

    /**
     * Every product id the index holds, page by page as the loop asks for
     * them, so memory stays constant however large the index is. Ids written
     * or deleted during the walk may or may not show up: to reconcile, compare
     * against what the shop publishes once the walk has finished.
     *
     * @return \Generator<int, StoredProductId, mixed, void>
     *
     * @throws \InvalidArgumentException on a page size outside 1 to 5000, before anything is sent
     * @throws IndexNotFoundException while iterating
     * @throws InstafindException while iterating
     */
    public function eachStoredProductId(string $indexId, int $pageSize = self::MAX_ID_PAGE): \Generator
    {
        if ($pageSize < 1 || $pageSize > self::MAX_ID_PAGE) {
            throw new \InvalidArgumentException('A page holds 1 to ' . self::MAX_ID_PAGE . ' ids.');
        }

        return $this->walkStoredProductIds($indexId, $pageSize);
    }

    /**
     * One product as the index holds it, null when it holds none by that id.
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function storedProduct(string $indexId, string $productId): ?StoredProduct
    {
        try {
            return new StoredProduct(Data::map($this->forIndex($indexId, 'GET', '/stored-products/' . rawurlencode($productId)), 'data'));
        } catch (ApiException $e) {
            if ($e->errorCode() === 'product_not_found') {
                return null;
            }
            throw $e;
        }
    }

    /**
     * How many products the index holds (its durable store; search catches
     * up within seconds).
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function countProducts(string $indexId): int
    {
        return $this->storedProducts($indexId, 1, 1)->total();
    }

    // ---------------------------------------------------- development indexes

    /**
     * Find or create the development index of a development name in one
     * language, with a development key (`ifd_…`). A new index gets the setup
     * of the website's production index in that language (fields, synonyms,
     * rules, campaigns, widget), never its products. Safe to repeat: the
     * identity is in the URL, so the SDK repeats it after a lost answer, and
     * while another request is creating the same index it waits (up to
     * {@see self::ENSURE_ATTEMPTS} tries, honouring Retry-After). A creation
     * abandoned by a crashed request clears after about two minutes.
     * Instafind takes up to 30 ensures a minute per website; above that it
     * answers 429, which the SDK repeats after Retry-After like any 429.
     *
     * {@see DevelopmentIndexResult::wasCreated()} can be false for an index
     * this call created, when the first answer was lost and the repeated
     * request found it. Decide whether to load products from
     * `index()->development()?->productCount() === 0`, not from wasCreated().
     *
     * `$schema` is used only when the website has no production index in the
     * language: the index is then built from these fields. `$baseIndexId`
     * picks the production index when there are several
     * (409 `ambiguous_production_index`).
     *
     * @throws \InvalidArgumentException on a development name the API would refuse
     * @throws InvalidSchemaException on a langcode Instafind has no analyser for
     * @throws DevelopmentIndexLimitException when the website has no place for another development name
     * @throws WrongKeyEnvironmentException with a production key
     * @throws ApiException `index_being_created` still after every try; `ambiguous_production_index`
     *         (send `$baseIndexId`; `candidates` in the body); `production_index_not_found` (send `$schema`);
     *         422 `invalid_base_index` (`$baseIndexId` is not an active production index of the website in
     *         the language); 422 `base_index_has_no_identifier`; 409 `index_deleted_during_creation`
     *         (the index was deleted while being created; its `id` is in {@see ApiException::decodedBody()};
     *         ensure again); 503 `development_indexes_disabled` …
     * @throws InstafindException
     */
    public function ensureDevelopmentIndex(string $websiteId, string $devName, string $langcode, ?IndexSchema $schema = null, ?string $baseIndexId = null): DevelopmentIndexResult
    {
        self::assertDevName($devName);
        IndexSchema::assertSupportedLangcode($langcode);
        $body = [];
        if ($baseIndexId !== null) {
            $body['base_index_id'] = $baseIndexId;
        }
        if ($schema !== null) {
            $body['fields'] = $schema->fields();
        }
        $path = self::BASE_PATH . '/websites/' . rawurlencode($websiteId) . '/development-indexes/' . rawurlencode($devName) . '/' . rawurlencode($langcode);
        $request = $this->api->request('PUT', $path, [], $body === [] ? null : $body, null, true);

        for ($attempt = 1; ; $attempt++) {
            try {
                return new DevelopmentIndexResult(self::map($this->api->send($request)));
            } catch (ApiException $e) {
                if ($e->errorCode() !== 'index_being_created') {
                    throw $e;
                }
                if ($attempt >= self::ENSURE_ATTEMPTS) {
                    throw new ApiException(
                        $e->getMessage() . ' Still being created after ' . self::ENSURE_ATTEMPTS . ' tries. A creation abandoned by a failed request clears after about two minutes; try again then.',
                        $e->status(),
                        $e->errorCode(),
                        $e->retryAfter(),
                        $e->body(),
                        $e,
                    );
                }
                $retryAfter = $e->retryAfter();
                $this->sleeper->sleep((float) ($retryAfter !== null && $retryAfter > 0 ? min($retryAfter, self::ENSURE_MAX_DELAY) : self::ENSURE_DELAY));
            }
        }
    }

    /**
     * The website's development indexes, of every development name (the key
     * is shared by the team). Indexes being deleted are left out.
     *
     * @return list<SearchIndex>
     *
     * @throws WrongKeyEnvironmentException with a production key
     * @throws InstafindException
     */
    public function developmentIndexes(string $websiteId): array
    {
        return array_map(static fn(array $i): SearchIndex => new SearchIndex($i), Data::maps($this->get('/websites/' . rawurlencode($websiteId) . '/development-indexes'), 'data'));
    }

    /**
     * Copy production's setup to a development index again. Fields are
     * merged: production's new fields are added, the index's own are kept.
     * `$baseIndexId` picks the production index when the one it was copied
     * from is gone and there are several.
     *
     * The SDK repeats it after a lost answer, and the repeat finds nothing
     * left to change: it can report no added fields and
     * {@see SettingsRefreshResult::reindexRecommended()} false although the
     * first call changed fields. Write the products again after any refresh
     * that added fields, or when in doubt.
     *
     * While another refresh of the index runs, or the index is busy with
     * another operation, Instafind answers 409 `index_locked` with Retry-After; the SDK waits and repeats it like any
     * temporary answer ({@see ClientOptions} retry policy), then throws it.
     *
     * A 503 `mapping_update_failed` is a partial refresh: some fields were
     * added, the rules and settings not copied. The SDK runs the refresh
     * again under the same retry policy, which is safe (it adds only what is
     * missing), and the result's {@see SettingsRefreshResult::fieldsAdded()}
     * includes the fields the failed attempts added.
     *
     * @throws SchemaChangedException when a field's type differs between production and the index, or
     *         production has its identifier or title under another field id; nothing was changed but
     *         its fieldsAdded(): delete the index and ensure it again
     * @throws MappingUpdateFailedException when the search backend still refuses a field after the
     *         retries: the refresh is partial; run it again later, then write the products again
     * @throws WrongKeyEnvironmentException with a production key on a production index
     * @throws IndexNotFoundException for an index the key does not reach: with a development key,
     *         every production index
     * @throws ApiException 422 `invalid_base_index`, 409 `production_index_not_found`,
     *         `ambiguous_production_index`, `rebuild_in_progress`, `index_locked` once the retries are spent …
     * @throws InstafindException
     */
    public function refreshDevelopmentIndex(string $indexId, ?string $baseIndexId = null): SettingsRefreshResult
    {
        $body = $baseIndexId === null ? null : ['base_index_id' => $baseIndexId];
        $request = $this->api->request('POST', self::BASE_PATH . '/search-indices/' . rawurlencode($indexId) . '/refresh-settings', [], $body, null, true);

        // The client's retry loop, run here so that what a partial attempt
        // added is not lost from the result.
        $added = [];
        for ($attempt = 1; ; $attempt++) {
            try {
                $data = $this->sendForIndex($indexId, $request, RetryPolicy::none());
                break;
            } catch (InstafindException $e) {
                if ($e instanceof MappingUpdateFailedException) {
                    $added = [...$added, ...$e->fieldsAdded()];
                }
                $delay = $this->retryPolicy->delayBeforeRetry($e, $request, $attempt);
                if ($delay === null) {
                    throw $e;
                }
                $this->sleeper->sleep($delay);
            }
        }
        if ($added !== []) {
            $data['fields_added'] = array_values(array_unique([...$added, ...Data::strings($data, 'fields_added')]));
            $data['reindex_recommended'] = true;
        }

        return new SettingsRefreshResult($data);
    }

    /**
     * Delete a development index and its products. Its place is free at once.
     * A production index cannot be deleted with a key: to a development key
     * it does not exist ({@see IndexNotFoundException}), and a production key
     * is refused ({@see WrongKeyEnvironmentException}). After a lost answer
     * the SDK repeats the request, so an {@see IndexNotFoundException} can
     * also mean the first one went through.
     *
     * @throws WrongKeyEnvironmentException with a production key: no key deletes a production index
     * @throws IndexNotFoundException for an index the key does not reach: with a development key,
     *         every production index
     * @throws InstafindException
     */
    public function deleteDevelopmentIndex(string $indexId): void
    {
        $this->forIndex($indexId, 'DELETE', '');
    }

    // ---------------------------------------------------------------- reports

    /**
     * Search analytics of the last `$days` days (1–30). Needs `analytics:read`.
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function analytics(string $indexId, int $days = 7): Analytics
    {
        if ($days < 1 || $days > 30) {
            throw new \InvalidArgumentException('Analytics cover 1 to 30 days.');
        }
        $data = $this->forIndex($indexId, 'GET', '/analytics', null, null, ['days' => $days]);

        // The answer is not wrapped in `data`; accept it if it ever is.
        return new Analytics(Data::map($data, 'data') !== [] ? Data::map($data, 'data') : $data);
    }

    /**
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function summary(string $indexId): IndexSummary
    {
        $data = $this->forIndex($indexId, 'GET', '/summary');

        return new IndexSummary(Data::map($data, 'data') !== [] ? Data::map($data, 'data') : $data);
    }

    // ----------------------------------------------------------------- orders

    /**
     * Send up to 100 orders, for the revenue reports. Needs `orders:write` on
     * a key covering all of the website's indexes. Orders are keyed by their
     * reference, so sending one again updates it.
     *
     * @param list<array<string, mixed>> $orders
     *
     * @throws InstafindException
     */
    public function sendOrders(string $websiteId, array $orders): OrdersResult
    {
        if ($orders === [] || count($orders) > self::MAX_ORDERS) {
            throw new \InvalidArgumentException('Send 1 to ' . self::MAX_ORDERS . ' orders per call.');
        }
        $request = $this->api->request('POST', self::BASE_PATH . '/websites/' . rawurlencode($websiteId) . '/orders', [], ['orders' => $orders], null, true);

        return new OrdersResult(self::map($this->api->send($request)));
    }

    /**
     * Remove a customer key from every order of the website, for an erasure
     * request. The orders stay. Needs `orders:write`.
     *
     * @return int how many orders carried the key
     *
     * @throws InstafindException
     */
    public function forgetCustomer(string $websiteId, string $customerKey): int
    {
        $path = self::BASE_PATH . '/websites/' . rawurlencode($websiteId) . '/orders/customers/' . rawurlencode($customerKey);

        return Data::int($this->api->send($this->api->request('DELETE', $path)), 'forgotten_orders');
    }

    // --------------------------------------------------------------- products

    /**
     * Write up to 500 products (insert or replace, by their identifier field).
     * Durable when this returns; searchable within seconds, or before it
     * returns with {@see RefreshMode::WaitFor}. An upsert, so the SDK repeats
     * it after a lost answer.
     *
     * @param list<array<string, mixed>> $products
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function upsertProducts(string $indexId, array $products, ?RefreshMode $refresh = null): BulkWriteResult
    {
        if ($products === [] || count($products) > self::MAX_BATCH) {
            throw new \InvalidArgumentException('Write 1 to ' . self::MAX_BATCH . ' products per call; BulkLoader batches more.');
        }

        return new BulkWriteResult($this->forIndex($indexId, 'POST', '/products', ['products' => $products], true, ['refresh' => $refresh?->value]));
    }

    /**
     * Write one product under this id.
     *
     * @param array<string, mixed> $product
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function upsertProduct(string $indexId, string $productId, array $product, ?RefreshMode $refresh = null): BulkWriteResult
    {
        if ($product === []) {
            throw new \InvalidArgumentException('A product needs at least one field.');
        }

        return new BulkWriteResult($this->forIndex($indexId, 'PUT', '/products/' . rawurlencode($productId), $product, null, ['refresh' => $refresh?->value]));
    }

    /**
     * Delete one product. One the index never held is not an error.
     *
     * @throws IndexNotFoundException
     * @throws InstafindException
     */
    public function deleteProduct(string $indexId, string $productId): void
    {
        try {
            $this->forIndex($indexId, 'DELETE', '/products/' . rawurlencode($productId));
        } catch (ApiException $e) {
            if ($e->errorCode() !== 'product_not_found') {
                throw $e;
            }
        }
    }

    /**
     * Delete any number of products of an API-sourced index, in requests of
     * up to 500 ids. An id the index never held counts as deleted. Ids are
     * trimmed as Instafind trims them (spaces, tabs, line breaks and
     * vertical tab at either end; nothing else, so a zero-width space stays
     * part of the id) and repeated ones are sent once. An empty list sends
     * nothing. Needs `products:delete`.
     * Products are gone from search within seconds; `$refresh` applies to the
     * last request only, so {@see RefreshMode::WaitFor} returns once all are.
     * If that last request is refused and the listener carries on, nothing
     * waited.
     *
     * The answer of each request is the one {@see self::upsertProducts()}
     * gets, summed in a {@see BulkResult}: ids rejected inside a 200 are in
     * {@see BulkResult::errors()}. Without a listener, the first refused
     * request throws; with one, {@see BulkListener::batchFailed()} decides,
     * as with the {@see BulkLoader}. Temporary answers (429, 503) and lost
     * answers are repeated like every idempotent request. A 200 whose
     * `results` are missing, or whose counts do not add up to the ids sent,
     * is refused as {@see ApiException} `unexpected_response`, never counted
     * as a clean request.
     *
     * @param array<int|string> $productIds integer ids are sent as strings
     *
     * @throws \InvalidArgumentException before anything is sent, on an id that
     *         is neither a string nor an int, is empty after trimming, is not
     *         valid UTF-8 or holds a NUL byte
     * @throws IndexNotFoundException
     * @throws InstafindException the first refused request, unless the listener carries on
     */
    public function deleteProducts(string $indexId, array $productIds, ?RefreshMode $refresh = null, ?BulkListener $listener = null): BulkResult
    {
        $ids = [];
        foreach ($productIds as $raw) {
            $ids[$id = self::productIdToDelete($raw)] = $id;
        }

        $result = BulkResult::empty();
        $chunks = array_chunk(array_values($ids), self::MAX_BATCH);
        $last = array_key_last($chunks);
        foreach ($chunks as $i => $chunk) {
            $query = ['refresh' => $i === $last ? $refresh?->value : null];
            try {
                $result = $result->withWrite(self::readDeleteAnswer($this->forIndex($indexId, 'POST', '/products/delete', ['product_ids' => $chunk], true, $query), count($chunk)), count($chunk));
            } catch (InstafindException $e) {
                if ($listener === null || !$listener->batchFailed(count($chunk), $e)) {
                    throw $e;
                }
                $result = $result->withFailedBatch(count($chunk), $e);
            }
            $listener?->batchLoaded(count($chunk), $result);
        }

        return $result;
    }

    /**
     * Stream any number of products into an index in batches of up to 500.
     */
    public function bulkLoader(int $batchSize = self::MAX_BATCH, bool $waitForFinalBatch = true): BulkLoader
    {
        return new BulkLoader($this, $batchSize, $waitForFinalBatch);
    }

    // --------------------------------------------------------------- plumbing

    private static function assertDevName(string $devName): void
    {
        if (preg_match(self::DEV_NAME_PATTERN, $devName) !== 1) {
            throw new \InvalidArgumentException("'$devName' is not a development name: use up to 32 lower-case letters, digits and hyphens, starting with a letter or digit.");
        }
        if (in_array($devName, self::RESERVED_DEV_NAMES, true)) {
            throw new \InvalidArgumentException("'$devName' cannot be a development name.");
        }
    }

    /**
     * A bulk delete's answer, refused unless it accounts for every id: an
     * unreadable 200 must not pass as "deleted nothing, no errors".
     *
     * @param array<string, mixed> $data
     */
    private static function readDeleteAnswer(array $data, int $sent): BulkWriteResult
    {
        $write = new BulkWriteResult($data);
        // The backend's WriteResult::total(): one status per id. A delete
        // never reports `filtered`, but it is part of the total.
        $total = $write->successful() + $write->filtered() + $write->pending() + $write->failed();
        if (!is_array($data['results'] ?? null) || count($write->results()) !== $sent || $total !== $sent || count($write->errors()) !== $write->failed()) {
            throw self::unexpected("an answer to a delete of $sent ids that does not account for them", $data);
        }

        return $write;
    }

    /**
     * An integer, or a float without a fraction: a revision above
     * PHP_INT_MAX decodes as a float on 32-bit PHP.
     */
    private static function isWholeNumber(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value);
    }

    /**
     * A 2xx answer the SDK cannot rely on.
     *
     * @param array<array-key, mixed> $data
     */
    private static function unexpected(string $what, array $data): ApiException
    {
        return new ApiException("Instafind sent $what.", 200, ApiException::UNEXPECTED_RESPONSE, null, (string) json_encode($data));
    }

    /**
     * An id as Instafind keys it: PHP's default trim(), as the backend's
     * CanonicalProductId does, so ids that differ only there are one.
     */
    private static function productIdToDelete(mixed $raw): string
    {
        if (!is_string($raw) && !is_int($raw)) {
            throw new \InvalidArgumentException('A product id is a string or an int, not ' . get_debug_type($raw) . '.');
        }
        $raw = (string) $raw;
        if (str_contains($raw, "\0")) {
            throw new \InvalidArgumentException('A product id cannot hold a NUL byte.');
        }
        if (preg_match('//u', $raw) !== 1) {
            throw new \InvalidArgumentException('A product id must be valid UTF-8.');
        }
        $id = trim($raw);
        if ($id === '') {
            throw new \InvalidArgumentException('A product id cannot be empty.');
        }

        return $id;
    }

    /**
     * @return \Generator<int, StoredProductId, mixed, void>
     */
    private function walkStoredProductIds(string $indexId, int $pageSize): \Generator
    {
        $after = null;
        do {
            $page = $this->storedProductIds($indexId, $after, $pageSize);
            foreach ($page->ids() as $id) {
                yield $id;
            }
            if (!$page->hasMore()) {
                return;
            }
            // storedProductIds() refused a has_more page without a cursor.
            $next = (string) $page->nextAfter();
            if ($after !== null && strcmp($next, $after) <= 0) {
                // Ids come in byte order, so the cursor only moves forward; one
                // that stays or goes back (A, B, A) would walk forever.
                throw self::unexpected('a cursor that does not move forward', $page->raw());
            }
            $after = $next;
        } while (true);
    }

    /**
     * @return array<string, mixed>
     */
    private function get(string $path): array
    {
        return self::map($this->api->send($this->api->request('GET', self::BASE_PATH . $path)));
    }

    /**
     * A call on one index's route: its plain `not_found` means the index.
     *
     * @param array<array-key, mixed>|null $json
     * @param array<string, mixed>         $query
     *
     * @return array<string, mixed>
     */
    private function forIndex(string $indexId, string $method, string $path, ?array $json = null, ?bool $idempotent = null, array $query = []): array
    {
        return $this->sendForIndex($indexId, $this->api->request($method, self::BASE_PATH . '/search-indices/' . rawurlencode($indexId) . $path, $query, $json, null, $idempotent));
    }

    /**
     * @return array<string, mixed>
     */
    private function sendForIndex(string $indexId, Request $request, ?RetryPolicy $retryPolicy = null): array
    {
        try {
            return self::map($this->api->send($request, $retryPolicy));
        } catch (ApiException $e) {
            if ($e->status() === 404 && $e->errorCode() === 'not_found') {
                // The integration API answers a plain `not_found` for an
                // index outside the credential's grant or already gone.
                throw new IndexNotFoundException("Instafind has no index $indexId for this credential: " . $e->getMessage(), 404, 'index_not_found', $e->retryAfter(), $e->body(), $e);
            }
            throw $e;
        }
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<string, mixed>
     */
    private static function map(array $data): array
    {
        /** @var array<string, mixed> */
        return array_is_list($data) ? [] : $data;
    }
}
