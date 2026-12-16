<?php

declare(strict_types=1);

namespace Instafind\Sdk\Tests\Contract;

use Instafind\Sdk\Auth\StaticKey;
use Instafind\Sdk\ClientOptions;
use Instafind\Sdk\Http\Request;
use Instafind\Sdk\Http\Response;
use Instafind\Sdk\Integration\RefreshMode;
use Instafind\Sdk\IntegrationApi;
use Instafind\Sdk\PublicApi;
use Instafind\Sdk\Schema\FieldType;
use Instafind\Sdk\Schema\IndexSchema;
use Instafind\Sdk\Search\CampaignEvent;
use Instafind\Sdk\Search\FacetSort;
use Instafind\Sdk\Search\ProductSuggestionsQuery;
use Instafind\Sdk\Search\SearchContext;
use Instafind\Sdk\Search\SearchQuery;
use Instafind\Sdk\Search\SortOrder;
use Instafind\Sdk\Search\SuggestionFill;
use Instafind\Sdk\Testing\MockTransport;
use PHPUnit\Framework\TestCase;

/**
 * The SDK against the vendored OpenAPI document (openapi/instafind-v1.json,
 * a copy of the backend's docs/openapi/instafind-v1.json; refresh it with
 * scripts/update-openapi.sh):
 *
 * - every request the SDK sends is an operation of the document, with
 *   query parameters the operation declares;
 * - every operation of the document is one the SDK calls;
 * - the top-level response fields the typed objects read are in the
 *   document's schemas (nested fields are not checked).
 *
 * Where the document lags behind the backend, the gap is listed below and the
 * test fails once the document closes it, so the list stays true.
 */
final class OpenApiContractTest extends TestCase
{
    private const DOCUMENT = __DIR__ . '/../../openapi/instafind-v1.json';

    /**
     * Query parameters the SDK sends that the document does not declare yet,
     * per "METHOD path". The backend accepts them (SearchController,
     * CampaignSearchController).
     */
    private const UNDECLARED_PARAMETERS = [];

    /**
     * Response fields the SDK reads that a schema does not list yet. The
     * backend sends them.
     */
    private const UNDOCUMENTED_FIELDS = [];

    /**
     * The fields sendEverything() filters on (`brand[]=`, `price[]=`). Field
     * filters are open-ended, so the document cannot declare them.
     */
    private const FIELD_FILTERS = ['brand', 'price'];

    /** Schema => the fields the SDK's typed objects read. */
    private const FIELDS_READ = [
        'PublicSearchResponse' => ['results', 'banners', 'detected', 'merchandising', 'redirect', 'related', 'query_used', 'category_matches', 'applied', 'reason'],
        'ProductWriteResult' => ['successful', 'filtered', 'pending', 'failed', 'results', 'meta'],
        'SearchIndexResource' => ['id', 'name', 'name_override', 'source', 'lifecycle_state', 'rebuild', 'langcode', 'status', 'field_definitions', 'environment', 'development', 'created_at', 'updated_at'],
        'FieldDefinitionResource' => ['field_id', 'original_key', 'type', 'type_label', 'type_group', 'token', 'is_custom', 'split_delimiter', 'rebuild_pending', 'sample_values'],
        'StoredProduct' => ['product_uid', 'title', 'raw_data', 'processed_data', 'filtered', 'pending', 'updated_at'],
        'WebsiteResource' => ['id', 'slug', 'organization_id', 'name', 'domain', 'search_indices_count', 'created_at', 'updated_at'],
        'ContentSnippetPublicResource' => ['slug', 'name', 'content', 'placement', 'tags'],
        'DevelopmentIndexEnsured' => ['data', 'created'],
        'SearchBehaviorResource' => ['searchable', 'fallback_only'],
    ];

    /** @var array<string, mixed> */
    private static array $document = [];

    public static function setUpBeforeClass(): void
    {
        /** @var array<string, mixed> $document */
        $document = json_decode((string) file_get_contents(self::DOCUMENT), true, 512, JSON_THROW_ON_ERROR);
        self::$document = $document;
    }

    public function testEveryRequestIsAnOperationAndEveryOperationIsCalled(): void
    {
        $operations = self::operations();
        $called = [];

        foreach (self::sendEverything() as $request) {
            $parts = parse_url($request->url());
            self::assertIsArray($parts);
            $path = $parts['path'] ?? '';
            $operation = self::match($operations, $request->method(), $path);
            self::assertNotNull($operation, 'Not in the OpenAPI document: ' . $request->method() . ' ' . $path);
            $called[$operation['key']] = true;

            parse_str($parts['query'] ?? '', $query);
            $undeclared = self::gaps(self::UNDECLARED_PARAMETERS, $operation['key']);
            foreach (array_keys($query) as $name) {
                $name = (string) $name;
                $declared = in_array($name, $operation['parameters'], true) || in_array($name . '[]', $operation['parameters'], true);
                if ($declared) {
                    self::assertNotContains($name, $undeclared, "The document now declares $name on {$operation['key']}: remove it from UNDECLARED_PARAMETERS.");
                    continue;
                }
                if (in_array($name, self::FIELD_FILTERS, true) && is_array($query[$name]) && array_is_list($query[$name])) {
                    continue;
                }
                self::assertContains($name, $undeclared, "{$operation['key']} does not declare the query parameter $name.");
            }
        }

        $missing = array_diff(array_keys($operations), array_keys($called));
        self::assertSame([], array_values($missing), 'Operations of the document the SDK does not call.');
    }

    public function testTheFieldsTheSdkReadsAreInTheSchemas(): void
    {
        $schemas = self::dig(self::$document, 'components', 'schemas');
        self::assertIsArray($schemas);
        foreach (self::FIELDS_READ as $schema => $fields) {
            self::assertIsArray($schemas[$schema] ?? null, "The document has no schema $schema.");
            $properties = array_keys(is_array($schemas[$schema]['properties'] ?? null) ? $schemas[$schema]['properties'] : []);
            $gaps = self::gaps(self::UNDOCUMENTED_FIELDS, $schema);
            foreach ($fields as $field) {
                if (in_array($field, $properties, true)) {
                    self::assertNotContains($field, $gaps, "$schema now documents $field: remove it from UNDOCUMENTED_FIELDS.");
                } else {
                    self::assertContains($field, $gaps, "$schema has no field $field, which the SDK reads.");
                }
            }
        }
    }

    public function testTheKeyResponseHasWhatKeyInfoReads(): void
    {
        $schema = self::dig(self::$document, 'paths', '/api/integration/v1/key', 'get', 'responses', '200', 'content', 'application/json', 'schema', 'properties', 'data', 'properties');
        self::assertIsArray($schema);
        foreach (['id', 'kind', 'name', 'prefix', 'client', 'connected_url', 'website', 'scopes', 'all_indexes', 'search_index_ids', 'environment', 'expires_at', 'created_at'] as $field) {
            self::assertArrayHasKey($field, $schema);
        }
    }

    /**
     * StoredProductIdsPage and StoredProductId read an inline schema.
     */
    public function testTheStoredProductIdsResponseHasWhatThePageReads(): void
    {
        $schema = self::dig(self::$document, 'paths', '/api/integration/v1/search-indices/{index}/stored-product-ids', 'get', 'responses', '200', 'content', 'application/json', 'schema', 'properties');
        self::assertIsArray($schema);
        $item = self::dig($schema, 'data', 'items', 'properties');
        self::assertIsArray($item);
        self::assertSame('string', self::dig($item, 'product_uid', 'type'));
        self::assertSame('integer', self::dig($item, 'revision', 'type'));
        $meta = self::dig($schema, 'meta', 'properties');
        self::assertIsArray($meta);
        self::assertSame('integer', self::dig($meta, 'limit', 'type'));
        self::assertSame('boolean', self::dig($meta, 'has_more', 'type'));
        self::assertSame(['string', 'null'], self::dig($meta, 'next_after', 'type'));
    }

    /**
     * The development index objects read inline schemas: DevelopmentInfo,
     * SettingsRefreshResult and the refusals' bodies.
     */
    public function testTheDevelopmentIndexSchemasHaveWhatTheSdkReads(): void
    {
        $schemas = [
            'DevelopmentInfo' => [['components', 'schemas', 'SearchIndexResource', 'properties', 'development', 'properties'],
                ['dev_name', 'base_index_id', 'setup', 'settings_copied_at', 'last_used_at', 'expires_at', 'product_count', 'product_limit']],
            'SettingsRefreshResult' => [['paths', '/api/integration/v1/search-indices/{index}/refresh-settings', 'post', 'responses', '200', 'content', 'application/json', 'schema', 'properties'],
                ['data', 'copied', 'fields_added', 'reindex_recommended']],
            'SchemaDifference' => [['paths', '/api/integration/v1/search-indices/{index}/refresh-settings', 'post', 'responses', '409', 'content', 'application/json', 'schema', 'properties', 'differences', 'items', 'properties'],
                ['field_id', 'production_type', 'development_type']],
            'SchemaChangedException' => [['paths', '/api/integration/v1/search-indices/{index}/refresh-settings', 'post', 'responses', '409', 'content', 'application/json', 'schema', 'properties'],
                ['differences', 'fields_added']],
            'MappingUpdateFailedException' => [['paths', '/api/integration/v1/search-indices/{index}/refresh-settings', 'post', 'responses', '503', 'content', 'application/json', 'schema', 'properties'],
                ['field_id', 'fields_added']],
            'DevelopmentIndexLimitException' => [['paths', '/api/integration/v1/websites/{website}/development-indexes/{devName}/{langcode}', 'put', 'responses', '409', 'content', 'application/json', 'schema', 'properties'],
                ['limit', 'dev_names', 'existing']],
            'SearchBehaviors meta' => [['components', 'schemas', 'SearchBehaviorCollection', 'properties', 'meta', 'properties'],
                ['searchable_fields', 'facetable_fields', 'rangeable_fields', 'sortable_fields', 'rebuild_pending_fields', 'long_text_fields']],
            'DevelopmentIndexSlot' => [['paths', '/api/integration/v1/websites/{website}/development-indexes/{devName}/{langcode}', 'put', 'responses', '409', 'content', 'application/json', 'schema', 'properties', 'existing', 'items', 'properties'],
                ['dev_name', 'langcode', 'id', 'expires_at']],
        ];
        foreach ($schemas as $reader => [$path, $fields]) {
            $properties = self::dig(self::$document, ...$path);
            self::assertIsArray($properties, "The document has no schema for $reader.");
            foreach ($fields as $field) {
                self::assertArrayHasKey($field, $properties, "$reader reads $field, which the document does not have.");
            }
        }
        $index = self::dig(self::$document, 'paths', '/api/integration/v1/search-indices/{index}', 'delete', 'responses', '202');
        self::assertIsArray($index, 'DELETE search-indices/{index} does not answer 202.');
    }

    /**
     * Hit::id() reads `_id` from the hits of search (campaign and product
     * suggestions answer the same), of image search and from related products.
     */
    public function testEveryHitTheSdkReadsHasAnId(): void
    {
        $hits = [
            'PublicSearchResponse hits' => ['components', 'schemas', 'PublicSearchResponse', 'properties', 'results', 'oneOf', '0', 'properties', 'hits', 'properties', 'hits', 'items'],
            'PublicSearchResponse related' => ['components', 'schemas', 'PublicSearchResponse', 'properties', 'related', 'items'],
            'image search hits' => ['paths', '/api/public/v1/search/image', 'get', 'responses', '200', 'content', 'application/json', 'schema', 'oneOf', '0', 'properties', 'results', 'properties', 'hits', 'properties', 'hits', 'items'],
        ];
        foreach ($hits as $name => $path) {
            $schema = self::dig(self::$document, ...$path);
            self::assertIsArray($schema, "The document has no $name.");
            self::assertSame('string', self::dig($schema, 'properties', '_id', 'type'), "$name have no _id string.");
            self::assertContains('_id', is_array($schema['required'] ?? null) ? $schema['required'] : [], "$name do not require _id.");
        }
    }

    /**
     * Call every method of both APIs once, with every parameter the typed
     * builders can set.
     *
     * @return list<Request>
     */
    private static function sendEverything(): array
    {
        $transport = new MockTransport(static fn(Request $r): Response => match (true) {
            $r->method() === 'DELETE' => new Response(204),
            str_contains($r->url(), '/stored-product-ids') => new Response(200, [], '{"data":[],"meta":{"limit":10,"has_more":false,"next_after":null}}'),
            str_contains($r->url(), '/products/delete') => new Response(200, [], '{"successful":1,"filtered":0,"pending":0,"failed":0,"results":[{"id":"1","status":"ok"}]}'),
            default => new Response(200, [], '{"data":{}}'),
        });
        $options = new ClientOptions(transport: $transport);
        $public = new PublicApi('https://platform.example', $options);
        $integration = new IntegrationApi('https://platform.example', new StaticKey('ifk_x'), $options);
        $index = 'b5c1c9c8-6f0e-4c3a-9a51-0d3c1c7a0001';
        $website = 'a1a1a1a1-6f0e-4c3a-9a51-0d3c1c7a0002';

        $full = SearchQuery::text('shoe')->limit(10)->page(2)->sort('price', SortOrder::Desc)->context(SearchContext::Results)
            ->filter('brand', ['A'])->range('price', 1, 9)->facets(['brand'])->facetSize(5)->facetSort(FacetSort::Count)
            ->highlight()->strict()->browse()->categoryMatches(2)->sessionId('s')->ignoreDetected(['brand:A']);
        $campaign = SearchQuery::text()->limit(10)->page(2)->sort('price')->filter('brand', ['A'])->facets(['brand'])->facetSize(5)
            ->facetSort(FacetSort::Key)->strict()->sessionId('s');

        $public->search($index, $full);
        $public->searchMany($index, ['a' => $full]);
        $public->campaign($index, 'bf', $campaign);
        $public->campaignMany($index, 'bf', [$campaign]);
        $public->campaignEvent($index, 'bf', CampaignEvent::View);
        $public->productSuggestions($index, ProductSuggestionsQuery::forProducts(['1'])->limit(4)->fill(SuggestionFill::Category)->filter('brand', ['A']));
        $public->relatedEvent($index);
        $public->imageSearch($index, '1', SearchQuery::text()->limit(10)->page(2)->sort('price')->filter('brand', ['A']));
        $public->suggestions($index, 'sh');
        $public->snippets($index);
        $public->facetConfig($index);
        $public->keywords($index);

        $integration->key();
        $integration->website($website);
        $integration->createIndex($website, IndexSchema::fromFields(['id' => FieldType::Identifier]), 'el', 'x');
        $integration->index($index);
        $integration->fieldDefinitions($index);
        $integration->addField($index, 'colour', FieldType::Color);
        $integration->updateField($index, 'colour', ['type' => 'attribute']);
        $integration->searchBehaviors($index);
        $integration->putSearchBehaviors($index, []);
        $integration->putFilterValueTree($index, 'category', []);
        $integration->setCampaignPage($index, 'https://shop.example.com/campaign/{name}');
        $integration->setUpDefaultFilters($index, []);
        $integration->setUpDefaultTemplate($index, 'x');
        $integration->storedProducts($index, 1, 10, 'x');
        $integration->storedProduct($index, '1');
        $integration->storedProductIds($index, 'A1', 10);
        $integration->analytics($index, 7);
        $integration->summary($index);
        $integration->sendOrders($website, [['reference' => '1']]);
        $integration->forgetCustomer($website, str_repeat('a', 64));
        $integration->upsertProducts($index, [['id' => '1']], RefreshMode::WaitFor);
        $integration->upsertProduct($index, '1', ['id' => '1'], RefreshMode::Immediate);
        $integration->deleteProduct($index, '1');
        $integration->deleteProducts($index, ['1'], RefreshMode::WaitFor);
        $integration->ensureDevelopmentIndex($website, 'nikos', 'el', IndexSchema::fromFields(['id' => FieldType::Identifier]), $index);
        $integration->developmentIndexes($website);
        $integration->refreshDevelopmentIndex($index, $index);
        $integration->deleteDevelopmentIndex($index);

        return $transport->requests();
    }

    /**
     * @return array<string, array{key: string, method: string, regex: string, parameters: list<string>}>
     */
    private static function operations(): array
    {
        $out = [];
        $paths = self::dig(self::$document, 'paths');
        self::assertIsArray($paths);
        foreach ($paths as $path => $operations) {
            if (!is_array($operations)) {
                continue;
            }
            foreach ($operations as $method => $operation) {
                if (!in_array($method, ['get', 'post', 'put', 'patch', 'delete'], true) || !is_array($operation)) {
                    continue;
                }
                $parameters = [];
                foreach (is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [] as $parameter) {
                    if (is_array($parameter) && ($parameter['in'] ?? '') === 'query' && is_string($parameter['name'] ?? null)) {
                        $parameters[] = $parameter['name'];
                    }
                }
                $key = strtoupper($method) . ' ' . $path;
                $out[$key] = [
                    'key' => $key,
                    'method' => strtoupper($method),
                    'regex' => self::pathRegex((string) $path),
                    'parameters' => $parameters,
                ];
            }
        }

        return $out;
    }

    private static function pathRegex(string $path): string
    {
        return '#^' . preg_replace('#\\\\\{[^/]+\\\\\}#', '[^/]+', preg_quote($path, '#')) . '$#';
    }

    /**
     * The entries of a gap list for one operation or schema.
     *
     * @param array<string, list<string>> $list
     *
     * @return list<string>
     */
    private static function gaps(array $list, string $key): array
    {
        return $list[$key] ?? [];
    }

    /**
     * A value deep in the document, null when the path is not there.
     *
     * @param array<array-key, mixed> $data
     */
    private static function dig(array $data, string ...$keys): mixed
    {
        $value = $data;
        foreach ($keys as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }

        return $value;
    }

    /**
     * @param array<string, array{key: string, method: string, regex: string, parameters: list<string>}> $operations
     *
     * @return array{key: string, method: string, regex: string, parameters: list<string>}|null
     */
    private static function match(array $operations, string $method, string $path): ?array
    {
        foreach ($operations as $operation) {
            if ($operation['method'] === $method && preg_match($operation['regex'], $path) === 1) {
                return $operation;
            }
        }

        return null;
    }
}
