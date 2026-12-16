<?php

declare(strict_types=1);

namespace Instafind\Sdk\Testing;

use Instafind\Sdk\Http\Request;
use Instafind\Sdk\Http\Response;
use Instafind\Sdk\IntegrationApi;
use Instafind\Sdk\PublicApi;
use Instafind\Sdk\Schema\FieldType;
use Instafind\Sdk\Schema\IndexSchema;
use Instafind\Sdk\Support\Clock;
use Instafind\Sdk\Support\SystemClock;
use Instafind\Sdk\Transport\Transport;

/**
 * A stateful Instafind in memory, for tests of an application that uses the
 * SDK: no network, no key, no index to set up. Give it to both clients as
 * their transport:
 *
 *     $instafind = new InMemoryInstafind();
 *     $options = new ClientOptions(transport: $instafind);
 *     $integration = new IntegrationApi('https://instafind.test', new StaticKey('ifd_test'), $options);
 *     $public = new PublicApi('https://instafind.test', $options);
 *
 *     $index = $integration->ensureDevelopmentIndex(InMemoryInstafind::WEBSITE_ID, 'test', 'el', $schema)->index();
 *     $integration->upsertProducts($index->id(), [['id' => '1', 'title' => 'Red shoe']]);
 *     $public->search($index->id(), SearchQuery::text('shoe'))->total(); // 1
 *     $instafind->documents($index->id()); // ['1' => ['id' => '1', 'title' => 'Red shoe']]
 *
 * It answers as a development key of one website would be answered: the key,
 * the website, ensure, list, refresh and delete of development indexes, an
 * index, its field definitions (list, add), its search behaviours (read,
 * replace), product writes and deletes (single and bulk), stored products,
 * their ids and count, and public search.
 *
 * Search matches `q` as a case-insensitive substring of the searchable
 * fields' text (and of values of fields the index does not declare, such as
 * `id`). Fields with `fallback_only` are searched only when that finds
 * nothing: then every word of `q` must be in a searchable field, on whole
 * words in a fallback-only one. It
 * filters by exact value (or a `min-max` range on numbers), pages with
 * `limit` and `page` and sorts by `sort`/`order`. There is no ranking, no
 * fuzziness, no facets, no merchandising. Any other route answers 404
 * `route_not_supported`. Every write is searchable at once.
 *
 * Search behaviours start at the field type's defaults, as Instafind's: a
 * description field is searchable with `fallback_only`. A replace needs every
 * field of the index and each behaviour key but `fallback_only` and
 * `value_detection` (left out: kept as they were); it checks the values' types
 * and that `searchable` is on only where the type allows text search, not the
 * API's other rules.
 *
 * Without {@see self::withProductionIndex()} the website has no production
 * index, so an ensure needs the schema, as against a real website without
 * one. The credential is not checked. Production indexes are not reachable,
 * as to a real development key: their ids answer 404.
 */
final class InMemoryInstafind implements Transport
{
    public const WEBSITE_ID = '00000000-0000-4000-8000-000000000001';

    /** The search limit when a query sets none, as the API's. */
    private const DEFAULT_LIMIT = 7;

    private const IDLE_DAYS = 30;

    /** The behaviour every field type starts from: the backend's FieldType::baseSearchBehaviors(). */
    private const BASE_BEHAVIOR = [
        'searchable' => false,
        'fallback_only' => false,
        'fuzzy' => false,
        'facet' => false,
        'range' => false,
        'include_in_results' => true,
        'exact_match_boost' => 1.0,
        'partial_match_boost' => 0.5,
        'sort_label' => '',
        'value_detection' => null,
        'sortable' => false,
        'latin_spelling' => false,
    ];

    /** Per type, what differs from BASE_BEHAVIOR: the backend's FieldType::defaultSearchBehaviors(). */
    private const TYPE_BEHAVIORS = [
        'title' => ['searchable' => true, 'fuzzy' => true, 'exact_match_boost' => 10.0, 'partial_match_boost' => 5.0, 'latin_spelling' => true],
        'price' => ['range' => true],
        'sale_price' => ['range' => true],
        'brand' => ['searchable' => true, 'facet' => true, 'exact_match_boost' => 5.0, 'partial_match_boost' => 2.0, 'latin_spelling' => true],
        'category' => ['searchable' => true, 'facet' => true, 'exact_match_boost' => 2.0, 'partial_match_boost' => 1.0, 'latin_spelling' => true],
        'description' => ['searchable' => true, 'fallback_only' => true, 'fuzzy' => true, 'include_in_results' => false, 'partial_match_boost' => 0.3],
        'identifier' => ['searchable' => true, 'exact_match_boost' => 15.0, 'partial_match_boost' => 0.0],
        'sku' => ['searchable' => true, 'exact_match_boost' => 15.0, 'partial_match_boost' => 0.0],
        'attribute' => ['searchable' => true, 'latin_spelling' => true],
        'availability' => ['facet' => true],
        'boolean' => ['facet' => true],
        'size' => ['facet' => true],
        'barcode' => ['searchable' => true, 'exact_match_boost' => 15.0, 'partial_match_boost' => 0.0],
        'color' => ['searchable' => true, 'facet' => true, 'exact_match_boost' => 2.0, 'partial_match_boost' => 1.0, 'latin_spelling' => true],
        'mpn' => ['searchable' => true, 'exact_match_boost' => 12.0, 'partial_match_boost' => 0.0],
        'number' => ['range' => true],
    ];

    /** Types whose fields do not allow `searchable`: not FieldType::supportsTextSearch() in the backend. */
    private const NOT_TEXT_SEARCHABLE = ['price', 'sale_price', 'number', 'boolean', 'url', 'image', 'no_index'];

    private const FACETABLE = ['title', 'brand', 'category', 'color', 'attribute', 'size', 'availability', 'boolean', 'identifier', 'sku', 'mpn'];

    private const SORTABLE = ['price', 'sale_price', 'number', 'identifier', 'sku', 'mpn', 'availability', 'boolean', 'title', 'category', 'brand', 'color', 'attribute'];

    private const RANGEABLE = ['price', 'sale_price', 'number'];

    private const ANALYSED_TEXT = ['title', 'description', 'category', 'brand', 'color', 'attribute'];

    /** The search parameters that are never field filters: the backend's SearchFilterRequest::RESERVED. */
    private const RESERVED_SEARCH_PARAMS = [
        'id', 'q', 'context', 'limit', 'page', 'sort', 'order',
        'facet_size', 'facets', 'facet_sort', 'strict', 'browse', 'merchandising', 'highlight', 'ignore_detected', 'category_matches',
    ];

    private readonly Clock $clock;

    /**
     * Index id => the index.
     *
     * @var array<string, InMemoryIndex>
     */
    private array $indexes = [];

    /**
     * Langcode => the production index's id and fields.
     *
     * @var array<string, array{id: string, fields: list<array{field_id: string, type: string}>}>
     */
    private array $production = [];

    /** @var list<Request> */
    private array $requests = [];

    /**
     * @param int|null $productLimit the most products a development index holds, Instafind's
     *                               default; null for no limit
     * @param int|null $devNameLimit how many development names the website may have, Instafind's
     *                               default; null for no limit
     */
    public function __construct(
        private readonly string $websiteId = self::WEBSITE_ID,
        private readonly ?int $productLimit = 20000,
        private readonly ?int $devNameLimit = 3,
        ?Clock $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * Give the website a production index in a language: an ensure without a
     * schema then copies its fields, and a refresh compares against them.
     * Calling it again changes production's fields, for testing a refresh.
     */
    public function withProductionIndex(string $langcode, IndexSchema $schema): self
    {
        $this->production[$langcode] = [
            'id' => $this->production[$langcode]['id'] ?? self::uuid(),
            'fields' => $schema->fields(),
        ];

        return $this;
    }

    /** The id of the development index of a name and language, null when there is none. */
    public function indexId(string $devName, string $langcode): ?string
    {
        foreach ($this->indexes as $index) {
            if ($index->devName === $devName && $index->langcode === $langcode) {
                return $index->id;
            }
        }

        return null;
    }

    /**
     * The products an index holds, by product id, as they were written. A
     * numeric id is an int key, as PHP makes it.
     *
     * @return array<array-key, array<string, mixed>>
     */
    public function documents(string $indexId): array
    {
        return $this->indexes[$indexId]->products ?? [];
    }

    /**
     * Every request received, in order.
     *
     * @return list<Request>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    public function send(Request $request): Response
    {
        $this->requests[] = $request;

        return $this->handle($request);
    }

    public function sendMany(array $requests): array
    {
        $out = [];
        foreach ($requests as $key => $request) {
            $out[$key] = $this->send($request);
        }

        return $out;
    }

    // ---------------------------------------------------------------- routing

    private function handle(Request $request): Response
    {
        $parts = parse_url($request->url());
        $path = rtrim(is_array($parts) ? ($parts['path'] ?? '') : '', '/');
        // As the API reads it through PHP: dots and spaces in a top-level name become `_`.
        $query = [];
        parse_str(is_array($parts) ? ($parts['query'] ?? '') : '', $query);
        $body = null;
        if ($request->body() !== null && $request->body() !== '') {
            $decoded = json_decode($request->body(), true);
            if (!is_array($decoded)) {
                return self::error(400, 'invalid_json', 'The body is not JSON.');
            }
            $body = $decoded;
        }
        $method = $request->method();

        if ($method === 'GET' && $path === PublicApi::BASE_PATH . '/search') {
            return $this->search($query);
        }
        $base = IntegrationApi::BASE_PATH;
        if (!str_starts_with($path, $base . '/')) {
            return $this->unsupported($request);
        }
        $route = substr($path, strlen($base));

        if ($method === 'GET' && $route === '/key') {
            return $this->key();
        }
        if (preg_match('#^/websites/([^/]+)(/.*)?$#', $route, $m) === 1) {
            if (rawurldecode($m[1]) !== $this->websiteId) {
                return self::error(404, 'not_found', 'No such website.');
            }
            $rest = $m[2] ?? '';
            if ($method === 'GET' && $rest === '') {
                return self::json(200, ['data' => ['id' => $this->websiteId, 'slug' => 'in-memory', 'organization_id' => null, 'name' => 'In-memory website', 'domain' => 'localhost', 'search_indices_count' => count($this->production), 'created_at' => null, 'updated_at' => null]]);
            }
            if ($method === 'GET' && $rest === '/development-indexes') {
                return self::json(200, ['data' => array_values(array_map(fn(InMemoryIndex $i): array => $this->resource($i), $this->indexes))]);
            }
            if ($method === 'PUT' && preg_match('#^/development-indexes/([^/]+)/([^/]+)$#', $rest, $d) === 1) {
                return $this->ensure(rawurldecode($d[1]), rawurldecode($d[2]), $body ?? []);
            }

            return $this->unsupported($request);
        }
        if (preg_match('#^/search-indices/([^/]+)(/.*)?$#', $route, $m) === 1) {
            $id = rawurldecode($m[1]);
            if (!isset($this->indexes[$id])) {
                return self::error(404, 'not_found', 'Not found.');
            }

            return $this->forIndex($id, $method, $m[2] ?? '', $query, $body ?? [], $request);
        }

        return $this->unsupported($request);
    }

    /**
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $body
     */
    private function forIndex(string $id, string $method, string $rest, array $query, array $body, Request $request): Response
    {
        $this->indexes[$id]->lastUsedAt = $this->clock->now();

        return match (true) {
            $method === 'GET' && $rest === '' => self::json(200, ['data' => $this->resource($this->indexes[$id])]),
            $method === 'DELETE' && $rest === '' => $this->deleteIndex($id),
            $method === 'POST' && $rest === '/refresh-settings' => $this->refresh($id, $body),
            $method === 'GET' && $rest === '/field-definitions' => self::json(200, ['data' => array_values(array_map(self::fieldResource(...), $this->indexes[$id]->fields))]),
            $method === 'POST' && $rest === '/field-definitions' => $this->addField($id, $body),
            $method === 'GET' && $rest === '/search-behaviors' => self::json(200, $this->behaviorCollection($this->indexes[$id])),
            $method === 'PUT' && $rest === '/search-behaviors' => $this->putBehaviors($id, $body),
            $method === 'POST' && $rest === '/products' => $this->upsert($id, is_array($body['products'] ?? null) ? array_values($body['products']) : [], $query),
            $method === 'PUT' && str_starts_with($rest, '/products/') => $this->upsert($id, [[...$body, $this->identifier($id) => rawurldecode(substr($rest, strlen('/products/')))]], $query),
            $method === 'DELETE' && str_starts_with($rest, '/products/') => $this->deleteOne($id, rawurldecode(substr($rest, strlen('/products/')))),
            $method === 'POST' && $rest === '/products/delete' => $this->deleteMany($id, is_array($body['product_ids'] ?? null) ? array_values($body['product_ids']) : [], $query),
            $method === 'GET' && $rest === '/stored-products' => $this->storedProducts($id, $query),
            $method === 'GET' && str_starts_with($rest, '/stored-products/') => $this->storedProduct($id, rawurldecode(substr($rest, strlen('/stored-products/')))),
            $method === 'GET' && $rest === '/stored-product-ids' => $this->storedProductIds($id, $query),
            default => $this->unsupported($request),
        };
    }

    // ------------------------------------------------------------ credential

    private function key(): Response
    {
        return self::json(200, ['data' => [
            'id' => '00000000-0000-4000-8000-0000000000ff',
            'kind' => 'key',
            'name' => 'In-memory development key',
            'prefix' => 'ifd_inmemory',
            'client' => null,
            'connected_url' => null,
            'website' => ['id' => $this->websiteId, 'name' => 'In-memory website'],
            'scopes' => ['indexes:read', 'indexes:manage', 'products:read', 'products:write', 'products:delete'],
            'all_indexes' => true,
            'search_index_ids' => [],
            'environment' => 'development',
            'expires_at' => null,
            'created_at' => self::date(0),
        ]]);
    }

    // ---------------------------------------------------- development indexes

    /**
     * @param array<array-key, mixed> $body
     */
    private function ensure(string $devName, string $langcode, array $body): Response
    {
        if (preg_match(IntegrationApi::DEV_NAME_PATTERN, $devName) !== 1 || in_array($devName, ['production', 'prod', 'live'], true)) {
            return self::validation('dev_name', 'The development name is not valid.');
        }
        if (!in_array($langcode, IndexSchema::SUPPORTED_LANGCODES, true)) {
            return self::validation('langcode', 'The langcode is not supported.');
        }
        $existing = $this->indexId($devName, $langcode);
        if ($existing !== null) {
            $this->indexes[$existing]->lastUsedAt = $this->clock->now();

            return self::json(200, ['data' => $this->resource($this->indexes[$existing]), 'created' => false]);
        }

        $names = array_values(array_unique(array_map(static fn(InMemoryIndex $i): string => $i->devName, $this->indexes)));
        if ($this->devNameLimit !== null && !in_array($devName, $names, true) && count($names) >= $this->devNameLimit) {
            return self::json(409, [
                'error' => 'development_index_limit_reached',
                'message' => "The website already has {$this->devNameLimit} development names. Delete the indexes of one to make room.",
                'limit' => $this->devNameLimit,
                'dev_names' => $names,
                'existing' => array_values(array_map(fn(InMemoryIndex $i): array => ['dev_name' => $i->devName, 'langcode' => $i->langcode, 'id' => $i->id, 'expires_at' => self::date($i->lastUsedAt + self::IDLE_DAYS * 86400)], $this->indexes)),
            ]);
        }

        $baseId = is_string($body['base_index_id'] ?? null) ? $body['base_index_id'] : null;
        $production = $this->production[$langcode] ?? null;
        if ($baseId !== null && ($production === null || $production['id'] !== $baseId)) {
            return self::error(422, 'invalid_base_index', 'base_index_id must name one of the website\'s active production indexes in the requested language.');
        }
        if ($production !== null) {
            $fields = $production['fields'];
        } else {
            $fields = is_array($body['fields'] ?? null) ? array_values($body['fields']) : [];
            if ($fields === []) {
                return self::error(409, 'production_index_not_found', "The website has no production index in '$langcode'; send the fields to build one from them.");
            }
        }

        $now = $this->clock->now();
        $id = self::uuid();
        $this->indexes[$id] = new InMemoryIndex($id, $devName, $langcode, $production['id'] ?? null, $now, $production === null ? null : $now, $now);
        foreach ($fields as $field) {
            if (is_array($field) && is_string($field['field_id'] ?? null) && is_string($field['type'] ?? null)) {
                $this->indexes[$id]->fields[$field['field_id']] = self::field($field);
            }
        }

        return self::json(201, ['data' => $this->resource($this->indexes[$id]), 'created' => true]);
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function refresh(string $id, array $body): Response
    {
        $index = $this->indexes[$id];
        $production = $this->production[$index->langcode] ?? null;
        if ($production === null) {
            return self::error(409, 'production_index_not_found', "The website has no production index in '{$index->langcode}'.");
        }
        $baseId = is_string($body['base_index_id'] ?? null) ? $body['base_index_id'] : null;
        if ($baseId !== null && $baseId !== $production['id']) {
            return self::error(422, 'invalid_base_index', 'base_index_id must name one of the website\'s active production indexes in the requested language.');
        }

        $added = [];
        $differences = [];
        foreach ($production['fields'] as $field) {
            $own = $index->fields[$field['field_id']] ?? null;
            if ($own === null) {
                if (in_array($field['type'], [FieldType::Identifier->value, FieldType::Title->value], true)
                    && in_array($field['type'], array_column($index->fields, 'type'), true)) {
                    // An index has one identifier and one title: production has
                    // it under another field id. Only recreating resolves that.
                    return self::json(409, ['error' => 'schema_changed', 'message' => 'Production has its ' . $field['type'] . ' under another field id; delete the development index and create it again.', 'fields_added' => [], 'differences' => [
                        ['field_id' => $field['field_id'], 'production_type' => $field['type'], 'development_type' => null],
                    ]]);
                }
                $added[] = $field['field_id'];
            } elseif ($own['type'] !== $field['type']) {
                $differences[] = ['field_id' => $field['field_id'], 'production_type' => $field['type'], 'development_type' => $own['type']];
            }
        }
        if ($differences !== []) {
            // As Instafind: any type difference, products or not.
            return self::json(409, ['error' => 'schema_changed', 'message' => 'Field types differ from production; delete the development index and create it again.', 'fields_added' => [], 'differences' => $differences]);
        }
        foreach ($production['fields'] as $field) {
            if (in_array($field['field_id'], $added, true)) {
                $this->indexes[$id]->fields[$field['field_id']] = self::field($field);
            }
        }
        $this->indexes[$id]->baseIndexId = $production['id'];
        $this->indexes[$id]->settingsCopiedAt = $this->clock->now();

        return self::json(200, [
            'data' => $this->resource($this->indexes[$id]),
            'copied' => [],
            'fields_added' => $added,
            'reindex_recommended' => $added !== [],
        ]);
    }

    private function deleteIndex(string $id): Response
    {
        unset($this->indexes[$id]);

        return self::json(202, ['deleted' => true, 'purge_in_seconds' => 0]);
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private function addField(string $id, array $body): Response
    {
        $fieldId = $body['field_id'] ?? null;
        $type = $body['type'] ?? null;
        if (!is_string($fieldId) || $fieldId === '') {
            return self::validation('field_id', 'The field id is required.');
        }
        if (!is_string($type) || FieldType::tryFrom($type) === null) {
            return self::validation('type', 'The type is not valid.');
        }
        if (isset($this->indexes[$id]->fields[$fieldId])) {
            return self::validation('field_id', 'The field id has already been taken.');
        }
        $this->indexes[$id]->fields[$fieldId] = self::field($body);

        return self::json(201, ['data' => self::fieldResource($this->indexes[$id]->fields[$fieldId])]);
    }

    // ------------------------------------------------------ search behaviours

    /**
     * @param array<array-key, mixed> $body
     */
    private function putBehaviors(string $id, array $body): Response
    {
        $index = $this->indexes[$id];
        $behaviors = $body['behaviors'] ?? null;
        if (!is_array($behaviors)) {
            return self::validation('behaviors', 'The behaviors field is required.');
        }
        $given = array_map('strval', array_keys($behaviors));
        $missing = array_diff(array_keys($index->fields), $given);
        if ($missing !== []) {
            return self::validation('behaviors', 'Missing behaviors for fields: ' . implode(', ', $missing));
        }
        $unknown = array_diff($given, array_map('strval', array_keys($index->fields)));
        if ($unknown !== []) {
            return self::validation('behaviors', 'Unknown field IDs provided: ' . implode(', ', $unknown));
        }

        $written = [];
        foreach ($behaviors as $fieldId => $behavior) {
            $fieldId = (string) $fieldId;
            $key = 'behaviors.' . $fieldId;
            if (!is_array($behavior)) {
                return self::validation($key, 'The behavior must be an object.');
            }
            $extra = array_diff(array_map('strval', array_keys($behavior)), array_keys(self::BASE_BEHAVIOR));
            if ($extra !== []) {
                return self::validation($key, 'Unknown behavior keys: ' . implode(', ', $extra));
            }
            $current = $this->behavior($index, $fieldId);
            foreach (self::BASE_BEHAVIOR as $name => $default) {
                $optional = in_array($name, ['fallback_only', 'value_detection'], true);
                if (!array_key_exists($name, $behavior)) {
                    if ($optional) {
                        continue;
                    }

                    return self::validation("$key.$name", "The $key.$name field is required.");
                }
                $value = $behavior[$name];
                $valid = match (true) {
                    is_bool($default) => is_bool($value),
                    is_float($default) => (is_int($value) || is_float($value)) && $value >= 0 && $value <= 100,
                    $name === 'sort_label' => $value === null || (is_string($value) && mb_strlen($value) <= 50),
                    default => $value === null || is_array($value),
                };
                if (!$valid) {
                    return self::validation("$key.$name", "The $key.$name field is not valid.");
                }
                $current[$name] = is_int($value) ? (float) $value : $value;
            }
            if ($current['searchable'] === true && in_array($index->fields[$fieldId]['type'], self::NOT_TEXT_SEARCHABLE, true)) {
                return self::validation('behaviors', "Search is not available for fields: $fieldId");
            }
            $written[$fieldId] = $current;
        }
        $index->behaviors = $written;

        return self::json(200, ['message' => 'Search behaviors updated successfully', 'data' => $this->behaviorCollection($index)]);
    }

    /**
     * A field's behaviour: as last written, else its type's defaults.
     *
     * @return array<string, mixed>
     */
    private function behavior(InMemoryIndex $index, string $fieldId): array
    {
        $type = $index->fields[$fieldId]['type'] ?? '';

        return $index->behaviors[$fieldId] ?? [...self::BASE_BEHAVIOR, ...(self::TYPE_BEHAVIORS[$type] ?? [])];
    }

    /**
     * @return array<string, mixed>
     */
    private function behaviorCollection(InMemoryIndex $index): array
    {
        $data = [];
        $where = static fn(array $types): array => array_map('strval', array_keys(array_filter($index->fields, static fn(array $f): bool => in_array($f['type'], $types, true))));
        foreach (array_keys($index->fields) as $fieldId) {
            $data[(string) $fieldId] = $this->behavior($index, (string) $fieldId);
        }

        return [
            'data' => (object) $data,
            'meta' => [
                'field_count' => count($data),
                'sortable_fields' => $where(self::SORTABLE),
                'facetable_fields' => $where(self::FACETABLE),
                'rangeable_fields' => $where(self::RANGEABLE),
                'rebuild_pending_fields' => [],
                'long_text_fields' => $where([FieldType::Description->value]),
                'searchable_fields' => $where(array_diff(array_map(static fn(FieldType $t): string => $t->value, FieldType::cases()), self::NOT_TEXT_SEARCHABLE)),
                'latin_spelling_fields' => $index->langcode === 'el' ? $where(self::ANALYSED_TEXT) : null,
                'rebuild_pending_behaviors' => (object) [],
            ],
        ];
    }

    // --------------------------------------------------------------- products

    /**
     * @param list<mixed>             $products
     * @param array<array-key, mixed> $query
     */
    private function upsert(string $id, array $products, array $query): Response
    {
        if ($products === []) {
            return self::validation('products', 'Send at least one product.');
        }
        $identifier = $this->identifier($id);
        $results = [];
        $writes = [];
        $seen = [];
        foreach ($products as $product) {
            $uid = is_array($product) ? $product[$identifier] ?? null : null;
            $uid = is_string($uid) || is_int($uid) ? trim((string) $uid) : '';
            if (!is_array($product) || $uid === '') {
                $results[] = ['id' => $uid, 'status' => 'error', 'reason' => "The product has no $identifier."];
                continue;
            }
            if (isset($seen[$uid])) {
                // Nothing is stored, as Instafind refuses the whole request.
                return self::json(422, ['error' => 'duplicate_product_ids', 'message' => "The product id $uid appears more than once."]);
            }
            $seen[$uid] = true;
            $undeclared = null;
            foreach (array_keys($product) as $field) {
                if ((string) $field !== $identifier && !isset($this->indexes[$id]->fields[(string) $field])) {
                    $undeclared = (string) $field;
                    break;
                }
            }
            if ($undeclared !== null) {
                // As Instafind: the product is rejected inside the 200, naming the first such field.
                $results[] = ['id' => $uid, 'status' => 'error', 'reason' => 'unknown_field: ' . $undeclared];
                continue;
            }
            /** @var array<string, mixed> $product */
            $writes[$uid] = $product;
            $results[] = ['id' => $uid, 'status' => 'ok', 'reason' => null];
        }

        $stored = count($this->indexes[$id]->products);
        $new = count(array_diff_key($writes, $this->indexes[$id]->products));
        if ($this->productLimit !== null && $stored + $new > $this->productLimit) {
            return self::json(422, [
                'error' => 'product_limit_reached',
                'message' => "A development index holds at most {$this->productLimit} products; it holds $stored.",
                'limit' => $this->productLimit,
                'stored' => $stored,
            ]);
        }
        foreach ($writes as $uid => $product) {
            $this->indexes[$id]->products[$uid] = $product;
            $this->indexes[$id]->revisions[$uid] = ($this->indexes[$id]->revisions[$uid] ?? 0) + 1;
        }

        return self::json(200, self::writeAnswer($results, $query));
    }

    private function deleteOne(string $id, string $uid): Response
    {
        if (!isset($this->indexes[$id]->products[$uid])) {
            return self::error(404, 'product_not_found', 'The index holds no product by that id.');
        }
        unset($this->indexes[$id]->products[$uid], $this->indexes[$id]->revisions[$uid]);

        return self::json(200, self::writeAnswer([['id' => $uid, 'status' => 'ok', 'reason' => null]], []));
    }

    /**
     * @param list<mixed>             $ids
     * @param array<array-key, mixed> $query
     */
    private function deleteMany(string $id, array $ids, array $query): Response
    {
        $results = [];
        foreach ($ids as $uid) {
            $uid = is_string($uid) || is_int($uid) ? trim((string) $uid) : '';
            if ($uid === '') {
                $results[] = ['id' => $uid, 'status' => 'error', 'reason' => 'The product id is empty.'];
                continue;
            }
            unset($this->indexes[$id]->products[$uid], $this->indexes[$id]->revisions[$uid]);
            $results[] = ['id' => $uid, 'status' => 'ok', 'reason' => null];
        }

        return self::json(200, self::writeAnswer($results, $query));
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private function storedProducts(string $id, array $query): Response
    {
        $page = max(1, self::intParam($query, 'page', 1));
        $perPage = min(100, max(1, self::intParam($query, 'per_page', 50)));
        $search = is_string($query['search'] ?? null) ? mb_strtolower($query['search']) : '';
        $products = $this->indexes[$id]->products;
        if ($search !== '') {
            $products = array_filter($products, static fn(array $p, int|string $uid): bool => str_contains(mb_strtolower((string) $uid), $search) || self::matchesText($p, $search), ARRAY_FILTER_USE_BOTH);
        }
        $total = count($products);
        $slice = array_slice($products, ($page - 1) * $perPage, $perPage, true);

        return self::json(200, [
            'data' => array_map(fn(int|string $uid): array => $this->storedResource($id, (string) $uid), array_keys($slice)),
            'meta' => ['current_page' => $page, 'per_page' => $perPage, 'total' => $total, 'total_pages' => (int) ceil($total / $perPage)],
        ]);
    }

    private function storedProduct(string $id, string $uid): Response
    {
        if (!isset($this->indexes[$id]->products[$uid])) {
            return self::error(404, 'product_not_found', 'The index holds no product by that id.');
        }

        return self::json(200, ['data' => $this->storedResource($id, $uid)]);
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private function storedProductIds(string $id, array $query): Response
    {
        $limit = min(IntegrationApi::MAX_ID_PAGE, max(1, self::intParam($query, 'limit', 1000)));
        $after = is_string($query['after'] ?? null) ? $query['after'] : null;
        $ids = array_map('strval', array_keys($this->indexes[$id]->products));
        sort($ids, SORT_STRING);
        if ($after !== null) {
            $ids = array_values(array_filter($ids, static fn(string $uid): bool => strcmp($uid, $after) > 0));
        }
        $page = array_slice($ids, 0, $limit);
        $hasMore = count($ids) > $limit;

        return self::json(200, [
            'data' => array_map(fn(string $uid): array => ['product_uid' => $uid, 'revision' => $this->indexes[$id]->revisions[$uid] ?? 1], $page),
            'meta' => ['limit' => $limit, 'has_more' => $hasMore, 'next_after' => $hasMore ? $page[count($page) - 1] : null],
        ]);
    }

    // ----------------------------------------------------------------- search

    /**
     * @param array<array-key, mixed> $query
     */
    private function search(array $query): Response
    {
        $id = is_string($query['id'] ?? null) ? $query['id'] : '';
        if (!isset($this->indexes[$id])) {
            return self::error(404, 'index_not_found', 'No such index, or one that is not serving search.');
        }
        $text = is_string($query['q'] ?? null) ? mb_strtolower(trim($query['q'])) : '';
        $limit = min(100, max(0, self::intParam($query, 'limit', self::DEFAULT_LIMIT)));
        $page = max(1, self::intParam($query, 'page', 1));

        $filters = [];
        $ignored = [];
        foreach ($query as $name => $values) {
            $name = (string) $name;
            if (in_array($name, self::RESERVED_SEARCH_PARAMS, true)) {
                continue;
            }
            if (!isset($this->indexes[$id]->fields[$name])) {
                $ignored[] = ['param' => $name, 'reason' => 'unknown_field'];
                continue;
            }
            $filters[$name] = array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', is_array($values) ? array_values($values) : [$values]);
        }

        // Fields not searched in the first pass: not searchable, or fallback-only.
        $index = $this->indexes[$id];
        $skipped = [];
        $fallback = [];
        foreach (array_keys($index->fields) as $fieldId) {
            $behavior = $this->behavior($index, (string) $fieldId);
            if ($behavior['searchable'] !== true || $behavior['fallback_only'] === true) {
                $skipped[] = (string) $fieldId;
            }
            if ($behavior['searchable'] === true && $behavior['fallback_only'] === true) {
                $fallback[] = (string) $fieldId;
            }
        }

        $searched = static fn(array $product): array => array_diff_key($product, array_flip($skipped));
        $hits = $this->hits($index, $filters, static fn(array $product): bool => $text === '' || self::matchesText($searched($product), $text));
        $words = self::words($text);
        if ($hits === [] && $words !== [] && $fallback !== []) {
            // As the backend's fallback: every word is searched in the other
            // searchable fields and, on whole words, in the fallback ones.
            $hits = $this->hits($index, $filters, static function (array $product) use ($words, $searched, $fallback): bool {
                $whole = self::words(self::text(array_intersect_key($product, array_flip($fallback))));
                foreach ($words as $word) {
                    if (!in_array($word, $whole, true) && !self::matchesText($searched($product), $word)) {
                        return false;
                    }
                }

                return true;
            });
        }

        $sort = is_string($query['sort'] ?? null) ? $query['sort'] : '';
        if ($sort !== '') {
            $direction = ($query['order'] ?? 'asc') === 'desc' ? -1 : 1;
            usort($hits, static function (array $a, array $b) use ($sort, $direction): int {
                $x = $a['_source'][$sort] ?? null;
                $y = $b['_source'][$sort] ?? null;

                return $direction * (is_numeric($x) && is_numeric($y) ? ((float) $x <=> (float) $y) : strcmp(is_scalar($x) ? (string) $x : '', is_scalar($y) ? (string) $y : ''));
            });
        }

        return self::json(200, [
            'results' => ['hits' => [
                'total' => ['value' => count($hits), 'relation' => 'eq'],
                'hits' => array_slice($hits, ($page - 1) * $limit, $limit),
            ], 'aggregations' => []],
            'banners' => [],
            'detected' => [],
            'merchandising' => ['facet_ordering' => [], 'promoted' => []],
            'redirect' => null,
            'related' => [],
            'query_used' => null,
            'category_matches' => [],
            'applied' => ['filters' => array_keys($filters), 'ignored' => $ignored],
        ]);
    }

    /**
     * @param array<string, list<string>>              $filters
     * @param \Closure(array<array-key, mixed>): bool $matches
     *
     * @return list<array{_id: string, _source: array<string, mixed>}>
     */
    private function hits(InMemoryIndex $index, array $filters, \Closure $matches): array
    {
        $hits = [];
        foreach ($index->products as $uid => $product) {
            if (!$matches($product)) {
                continue;
            }
            foreach ($filters as $field => $values) {
                if (!self::matchesFilter($product[$field] ?? null, $values)) {
                    continue 2;
                }
            }
            $hits[] = ['_id' => (string) $uid, '_source' => $product];
        }

        return $hits;
    }

    /**
     * The text values of a product, nested ones too, joined by spaces.
     *
     * @param array<array-key, mixed> $values
     */
    private static function text(array $values): string
    {
        $out = '';
        foreach ($values as $value) {
            if (is_string($value)) {
                $out .= ' ' . $value;
            } elseif (is_array($value)) {
                $out .= ' ' . self::text($value);
            }
        }

        return $out;
    }

    /**
     * The lowercased words of a text: runs of letters and digits.
     *
     * @return list<string>
     */
    private static function words(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY);

        return $words === false ? [] : array_values(array_unique($words));
    }

    /**
     * @param array<array-key, mixed> $product
     */
    private static function matchesText(array $product, string $text): bool
    {
        foreach ($product as $value) {
            if (is_string($value) && str_contains(mb_strtolower($value), $text)) {
                return true;
            }
            if (is_array($value) && self::matchesText($value, $text)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $values
     */
    private static function matchesFilter(mixed $field, array $values): bool
    {
        $own = is_array($field) ? array_values($field) : [$field];
        foreach ($own as $item) {
            if (!is_scalar($item)) {
                continue;
            }
            $item = is_bool($item) ? ($item ? '1' : '0') : (string) $item;
            foreach ($values as $value) {
                if ($item === $value) {
                    return true;
                }
                if (is_numeric($item) && preg_match('/^([0-9.]*)-([0-9.]*)$/', $value, $range) === 1 && ($range[1] !== '' || $range[2] !== '')
                    && ($range[1] === '' || (float) $item >= (float) $range[1]) && ($range[2] === '' || (float) $item <= (float) $range[2])) {
                    return true;
                }
            }
        }

        return false;
    }

    // --------------------------------------------------------------- answers

    /**
     * @return array<string, mixed>
     */
    private function resource(InMemoryIndex $index): array
    {
        return [
            'id' => $index->id,
            'name' => $index->devName . ' / ' . $index->langcode,
            'name_override' => null,
            'source' => 'api',
            'lifecycle_state' => 'active',
            'status' => 1,
            'rebuild' => null,
            'langcode' => $index->langcode,
            'field_definitions' => array_values(array_map(self::fieldResource(...), $index->fields)),
            'environment' => 'development',
            'development' => [
                'dev_name' => $index->devName,
                'base_index_id' => $index->baseIndexId,
                'setup' => $index->baseIndexId === null ? 'defaults' : 'production',
                'settings_copied_at' => $index->settingsCopiedAt === null ? null : self::date($index->settingsCopiedAt),
                'last_used_at' => self::date($index->lastUsedAt),
                'expires_at' => self::date($index->lastUsedAt + self::IDLE_DAYS * 86400),
                'product_count' => count($index->products),
                'product_limit' => $this->productLimit,
            ],
            'created_at' => self::date($index->createdAt),
            'updated_at' => self::date($index->createdAt),
        ];
    }

    /**
     * @param array{field_id: string, type: string, token: ?string, split_delimiter: ?string} $field
     *
     * @return array<string, mixed>
     */
    private static function fieldResource(array $field): array
    {
        return [
            'field_id' => $field['field_id'],
            'original_key' => null,
            'type' => $field['type'],
            'type_label' => ucfirst(str_replace('_', ' ', $field['type'])),
            'type_group' => 'custom',
            'token' => $field['token'],
            'is_custom' => true,
            'split_delimiter' => $field['split_delimiter'],
            'rebuild_pending' => false,
            'sample_values' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function storedResource(string $id, string $uid): array
    {
        $product = $this->indexes[$id]->products[$uid];
        $title = null;
        foreach ($this->indexes[$id]->fields as $field) {
            if ($field['type'] === FieldType::Title->value && is_string($product[$field['field_id']] ?? null)) {
                $title = $product[$field['field_id']];
                break;
            }
        }

        return ['product_uid' => $uid, 'title' => $title, 'raw_data' => $product, 'processed_data' => $product, 'filtered' => false, 'pending' => false, 'updated_at' => self::date($this->clock->now())];
    }

    /**
     * @param list<array{id: string, status: string, reason: ?string}> $results
     * @param array<array-key, mixed>                                   $query
     *
     * @return array<string, mixed>
     */
    private static function writeAnswer(array $results, array $query): array
    {
        $ok = count(array_filter($results, static fn(array $r): bool => $r['status'] === 'ok'));

        return [
            'successful' => $ok,
            'filtered' => 0,
            'pending' => 0,
            'failed' => count($results) - $ok,
            'results' => $results,
            'meta' => ['duration_ms' => 0, 'es_duration_ms' => 0, 'refresh_policy' => is_string($query['refresh'] ?? null) ? $query['refresh'] : 'false'],
        ];
    }

    /** The field products are keyed by: the identifier field, else `id`. */
    private function identifier(string $id): string
    {
        foreach ($this->indexes[$id]->fields as $field) {
            if ($field['type'] === FieldType::Identifier->value) {
                return $field['field_id'];
            }
        }

        return 'id';
    }

    /**
     * @param array<array-key, mixed> $field
     *
     * @return array{field_id: string, type: string, token: ?string, split_delimiter: ?string}
     */
    private static function field(array $field): array
    {
        return [
            'field_id' => is_string($field['field_id'] ?? null) ? $field['field_id'] : '',
            'type' => is_string($field['type'] ?? null) ? $field['type'] : FieldType::Attribute->value,
            'token' => is_string($field['token'] ?? null) ? $field['token'] : null,
            'split_delimiter' => is_string($field['split_delimiter'] ?? null) ? $field['split_delimiter'] : null,
        ];
    }

    private function unsupported(Request $request): Response
    {
        return self::error(404, 'route_not_supported', 'InMemoryInstafind does not answer ' . $request->method() . ' ' . $request->url() . '.');
    }

    /**
     * @param array<array-key, mixed> $query
     */
    private static function intParam(array $query, string $name, int $default): int
    {
        $value = $query[$name] ?? null;

        return is_string($value) && is_numeric($value) ? (int) $value : $default;
    }

    private static function validation(string $field, string $message): Response
    {
        return self::json(422, ['message' => $message, 'errors' => [$field => [$message]]]);
    }

    private static function error(int $status, string $code, string $message): Response
    {
        return self::json($status, ['error' => $code, 'message' => $message]);
    }

    /**
     * @param array<array-key, mixed> $body
     */
    private static function json(int $status, array $body): Response
    {
        return new Response($status, ['content-type' => 'application/json'], (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION));
    }

    private static function date(int $timestamp): string
    {
        return gmdate('Y-m-d\TH:i:s.000000\Z', $timestamp);
    }

    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
