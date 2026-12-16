<?php

declare(strict_types=1);

namespace Instafind\Sdk\Tests\Unit;

use Instafind\Sdk\Auth\StaticKey;
use Instafind\Sdk\ClientOptions;
use Instafind\Sdk\Exception\ApiException;
use Instafind\Sdk\Exception\IndexNotFoundException;
use Instafind\Sdk\Exception\InstafindException;
use Instafind\Sdk\Exception\InvalidSchemaException;
use Instafind\Sdk\Exception\TransportException;
use Instafind\Sdk\Http\Request;
use Instafind\Sdk\Http\Response;
use Instafind\Sdk\Indexing\BulkListener;
use Instafind\Sdk\Indexing\BulkResult;
use Instafind\Sdk\Integration\RefreshMode;
use Instafind\Sdk\Integration\StoredProductId;
use Instafind\Sdk\IntegrationApi;
use Instafind\Sdk\Schema\FieldType;
use Instafind\Sdk\Schema\IndexSchema;
use Instafind\Sdk\Testing\MockTransport;
use Instafind\Sdk\Tests\Fixtures\RecordingSleeper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class IntegrationApiTest extends TestCase
{
    private const INDEX = 'b5c1c9c8-6f0e-4c3a-9a51-0d3c1c7a0001';

    private const WEBSITE = 'a1a1a1a1-6f0e-4c3a-9a51-0d3c1c7a0002';

    private const BASE = 'https://platform.example/api/integration/v1';

    private MockTransport $transport;

    private IntegrationApi $api;

    protected function setUp(): void
    {
        $this->transport = new MockTransport();
        $this->api = new IntegrationApi('https://platform.example', new StaticKey('ifk_secret'), new ClientOptions(transport: $this->transport, sleeper: new RecordingSleeper()));
    }

    public function testKey(): void
    {
        $this->transport->queueJson(200, ['data' => [
            'id' => 'k1', 'kind' => 'connection', 'name' => 'Shop', 'prefix' => null,
            'client' => ['client_id' => 'woo', 'name' => 'Instafind for WooCommerce'], 'connected_url' => 'https://shop.example/',
            'website' => ['id' => self::WEBSITE, 'name' => 'Shop'], 'scopes' => ['indexes:read', 'products:write'],
            'all_indexes' => false, 'search_index_ids' => [self::INDEX], 'expires_at' => null, 'created_at' => '2026-11-01T10:00:00+00:00',
        ]]);

        $key = $this->api->key();

        self::assertSame(self::BASE . '/key', $this->transport->lastRequest()->url());
        self::assertSame('Bearer ifk_secret', $this->transport->lastRequest()->header('Authorization'));
        self::assertSame(IntegrationApi::DEFAULT_TIMEOUT, $this->transport->lastRequest()->timeout());
        self::assertSame('connection', $key->kind());
        self::assertSame('woo', $key->clientId());
        self::assertSame(self::WEBSITE, $key->websiteId());
        self::assertTrue($key->hasScope('products:write'));
        self::assertFalse($key->hasScope('orders:write'));
        self::assertTrue($key->coversIndex(self::INDEX));
        self::assertFalse($key->coversIndex('other'));
        self::assertNull($key->expiresAt());
        self::assertSame('2026-11-01', $key->createdAt()?->format('Y-m-d'));
    }

    public function testCreateIndexIsNeverRepeated(): void
    {
        $this->transport->queueJson(503, ['error' => 'index_creation_failed'], ['retry-after' => '30']);
        $schema = IndexSchema::fromFields(['id' => FieldType::Identifier, 'title' => FieldType::Title]);

        try {
            $this->api->createIndex(self::WEBSITE, $schema, 'el', 'Shop EL');
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame('index_creation_failed', $e->errorCode());
        }
        self::assertCount(1, $this->transport->requests());
        $request = $this->transport->lastRequest();
        self::assertSame(self::BASE . '/websites/' . self::WEBSITE . '/search-indices', $request->url());
        self::assertSame('{"langcode":"el","fields":[{"field_id":"id","type":"identifier"},{"field_id":"title","type":"title"}],"name":"Shop EL"}', $request->body());
    }

    public function testCreateIndexChecksTheLangcodeFirst(): void
    {
        $this->expectException(InvalidSchemaException::class);
        $this->api->createIndex(self::WEBSITE, IndexSchema::fromFields(['id' => 'identifier']), 'fr');
    }

    public function testIndex(): void
    {
        $this->transport->queueJson(200, ['data' => [
            'id' => self::INDEX, 'name' => 'Shop', 'source' => 'api', 'lifecycle_state' => 'active', 'status' => 1, 'rebuild' => null, 'langcode' => 'el',
            'field_definitions' => [['field_id' => 'w', 'type' => 'number', 'is_custom' => true, 'rebuild_pending' => false, 'sample_values' => ['1', 2]]],
            'created_at' => '2026-11-01T10:00:00Z',
        ]]);

        $index = $this->api->index(self::INDEX);

        self::assertTrue($index->isActive());
        self::assertTrue($index->isEnabled());
        self::assertNull($index->rebuild());
        self::assertSame(FieldType::Number, $index->fieldDefinitions()[0]->fieldType());
        self::assertSame(['1', '2'], $index->fieldDefinitions()[0]->sampleValues());
    }

    public function testAPlainNotFoundOnAnIndexRouteMeansTheIndex(): void
    {
        $this->transport->queueJson(404, ['error' => 'not_found', 'message' => 'Not found.']);

        try {
            $this->api->index(self::INDEX);
            self::fail('No exception');
        } catch (IndexNotFoundException $e) {
            self::assertSame('index_not_found', $e->errorCode());
        }
    }

    public function testAPlainNotFoundElsewhereStaysAnApiException(): void
    {
        $this->transport->queueJson(404, ['error' => 'not_found']);

        try {
            $this->api->website(self::WEBSITE);
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertNotInstanceOf(IndexNotFoundException::class, $e);
        }
    }

    public function testAMissingIndexOnFieldAndTreeRoutesMeansTheIndex(): void
    {
        $calls = [
            fn() => $this->api->updateField(self::INDEX, 'colour', ['type' => 'attribute']),
            fn() => $this->api->putFilterValueTree(self::INDEX, 'category', []),
        ];
        foreach ($calls as $call) {
            $this->transport->queueJson(404, ['error' => 'not_found', 'message' => 'Not found.']);
            try {
                $call();
                self::fail('No exception');
            } catch (IndexNotFoundException $e) {
                self::assertSame('index_not_found', $e->errorCode());
            }
        }
    }

    public function testAnUnknownFieldStaysAnApiException(): void
    {
        $this->transport->queueJson(404, ['message' => "Field 'colour' not found."]);

        try {
            $this->api->updateField(self::INDEX, 'colour', ['type' => 'attribute']);
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertNotInstanceOf(IndexNotFoundException::class, $e);
            self::assertSame('http_404', $e->errorCode());
        }
    }

    public function testBehaviorsOfAnIndexWithoutFieldsOrWithNumericFieldIds(): void
    {
        $this->transport->queue(new Response(200, ['content-type' => 'application/json'], '{"data":{},"meta":{"searchable_fields":[]}}'));
        $this->transport->queue(new Response(200, ['content-type' => 'application/json'], '{"data":[],"meta":{"searchable_fields":[]}}'));
        $this->transport->queue(new Response(200, ['content-type' => 'application/json'], '{"message":"ok","data":{"data":{},"meta":{}}}'));
        $this->transport->queue(new Response(200, ['content-type' => 'application/json'], '{"data":{"0":{"searchable":true},"1":{"facet":true}},"meta":{}}'));

        $empty = [
            $this->api->searchBehaviors(self::INDEX)->all(),
            $this->api->searchBehaviors(self::INDEX)->all(),
            $this->api->putSearchBehaviors(self::INDEX, [])->all(),
        ];
        self::assertSame([[], [], []], $empty);
        $numeric = $this->api->searchBehaviors(self::INDEX);
        self::assertCount(2, $numeric->all());
        self::assertSame(['facet' => true], $numeric->forField('1'));
    }

    public function testFallbackOnlyFields(): void
    {
        $this->transport->queueJson(200, ['data' => [
            'title' => ['searchable' => true, 'fallback_only' => false],
            'body' => ['searchable' => true, 'fallback_only' => true],
            'notes' => ['searchable' => false, 'fallback_only' => true],
            'brand' => ['searchable' => true],
        ], 'meta' => ['searchable_fields' => ['title', 'body', 'notes', 'brand']]]);

        $behaviors = $this->api->searchBehaviors(self::INDEX);

        self::assertSame(['body'], $behaviors->fallbackOnlyFields());
        self::assertTrue($behaviors->isFallbackOnly('body'));
        self::assertFalse($behaviors->isFallbackOnly('notes'));
        self::assertFalse($behaviors->isFallbackOnly('brand'));
        self::assertFalse($behaviors->isFallbackOnly('missing'));

        $this->transport->queueJson(200, ['data' => ['0' => ['searchable' => true], '1' => ['searchable' => true, 'fallback_only' => true]], 'meta' => []]);
        $numeric = $this->api->searchBehaviors(self::INDEX);
        self::assertSame(['1'], $numeric->fallbackOnlyFields());
        self::assertTrue($numeric->isFallbackOnly('1'));
    }

    public function testACampaignPageCannotBeCleared(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->api->setCampaignPage(self::INDEX, ' ');
    }

    public function testFieldsAndBehaviors(): void
    {
        $this->transport->queueJson(201, ['message' => 'Custom field created successfully', 'data' => ['field_id' => 'colour', 'type' => 'color']]);
        $this->transport->queueJson(200, ['message' => 'ok', 'data' => ['field_id' => 'colour', 'type' => 'attribute', 'rebuild_pending' => true]]);
        $this->transport->queueJson(200, ['data' => ['title' => ['searchable' => true]], 'meta' => ['searchable_fields' => ['title'], 'facetable_fields' => []]]);
        $this->transport->queueJson(200, ['message' => 'ok', 'data' => ['data' => ['title' => ['searchable' => false]], 'meta' => ['searchable_fields' => []]]]);
        $this->transport->queueJson(200, ['data' => ['field_id' => 'category', 'nodes' => 2]]);

        self::assertSame('color', $this->api->addField(self::INDEX, 'colour', FieldType::Color)->type());
        self::assertSame('{"field_id":"colour","type":"color"}', $this->transport->lastRequest()->body());
        self::assertTrue($this->api->updateField(self::INDEX, 'colour', ['type' => 'attribute'])->isRebuildPending());
        self::assertSame(self::BASE . '/search-indices/' . self::INDEX . '/field-definitions/colour', $this->transport->lastRequest()->url());
        $behaviors = $this->api->searchBehaviors(self::INDEX);
        self::assertSame(['title'], $behaviors->searchableFields());
        self::assertSame(['searchable' => true], $behaviors->forField('title'));
        self::assertSame([], $this->api->putSearchBehaviors(self::INDEX, ['title' => ['searchable' => false]])->searchableFields());
        self::assertSame('{"behaviors":{"title":{"searchable":false}}}', $this->transport->lastRequest()->body());
        self::assertSame(2, $this->api->putFilterValueTree(self::INDEX, 'category', [['value' => 'a', 'label' => 'A'], ['value' => 'b', 'label' => 'B', 'parent' => 'a']]));
    }

    public function testAddFieldChecksTheIdFirst(): void
    {
        $this->expectException(InvalidSchemaException::class);
        $this->api->addField(self::INDEX, 'Bad Id', FieldType::Attribute);
    }

    public function testShopSetup(): void
    {
        $this->transport->queueJson(200, ['data' => ['campaign_page_url' => 'https://shop.example/c/{name}']]);
        $this->transport->queueJson(200, ['data' => ['applied' => false, 'reason' => 'no_products', 'sidebar' => [], 'modal' => []]]);
        $this->transport->queueJson(200, ['data' => ['results' => 'applied', 'live_search' => 'not_sent']]);

        $this->api->setCampaignPage(self::INDEX, 'https://shop.example/c/{name}');
        self::assertSame('PUT', $this->transport->lastRequest()->method());
        self::assertSame('{"campaign_page_url":"https://shop.example/c/{name}"}', $this->transport->lastRequest()->body());

        $filters = $this->api->setUpDefaultFilters(self::INDEX, [['field_id' => 'brand', 'label' => 'Brand']]);
        self::assertFalse($filters->isApplied());
        self::assertSame('no_products', $filters->reason());

        $template = $this->api->setUpDefaultTemplate(self::INDEX, '<div>{{title}}</div>');
        self::assertSame('applied', $template->results());
        self::assertSame('not_sent', $template->liveSearch());
        self::assertSame('{"results":"<div>{{title}}</div>"}', $this->transport->lastRequest()->body());
    }

    public function testStoredProducts(): void
    {
        $this->transport->queueJson(200, ['data' => [['product_uid' => 'p1', 'title' => 'One', 'raw_data' => ['id' => 'p1'], 'processed_data' => null, 'filtered' => true, 'pending' => false, 'updated_at' => '2026-11-27T12:00:00Z']], 'meta' => ['current_page' => 2, 'per_page' => 1, 'total' => 9, 'total_pages' => 9]]);
        $this->transport->queueJson(404, ['error' => 'product_not_found']);
        $this->transport->queueJson(200, ['data' => [], 'meta' => ['total' => 1234]]);

        $page = $this->api->storedProducts(self::INDEX, 2, 1, 'one');
        self::assertSame(self::BASE . '/search-indices/' . self::INDEX . '/stored-products?page=2&per_page=1&search=one', $this->transport->lastRequest()->url());
        self::assertTrue($page->hasMore());
        self::assertSame(9, $page->total());
        $product = $page->products()[0];
        self::assertSame('p1', $product->productId());
        self::assertTrue($product->isFiltered());
        self::assertSame(['id' => 'p1'], $product->rawData());
        self::assertNull($product->processedData());
        self::assertSame('12:00', $product->updatedAt()?->format('H:i'));

        self::assertNull($this->api->storedProduct(self::INDEX, 'a/b'));
        self::assertSame(self::BASE . '/search-indices/' . self::INDEX . '/stored-products/a%2Fb', $this->transport->lastRequest()->url());

        self::assertSame(1234, $this->api->countProducts(self::INDEX));
        self::assertStringEndsWith('?page=1&per_page=1', $this->transport->lastRequest()->url());
    }

    public function testStoredProductIds(): void
    {
        $this->transport->queueJson(200, ['data' => [['product_uid' => 'A1', 'revision' => 123], ['product_uid' => 'B2', 'revision' => 7]], 'meta' => ['limit' => 2, 'has_more' => true, 'next_after' => 'B2']]);

        $page = $this->api->storedProductIds(self::INDEX, 'a/b', 2);

        self::assertSame(self::BASE . '/search-indices/' . self::INDEX . '/stored-product-ids?after=a%2Fb&limit=2', $this->transport->lastRequest()->url());
        self::assertSame('GET', $this->transport->lastRequest()->method());
        self::assertSame(['A1', 'B2'], array_map(static fn(StoredProductId $id): string => $id->productId(), $page->ids()));
        self::assertSame(123, $page->ids()[0]->revision());
        self::assertSame(2, $page->limit());
        self::assertTrue($page->hasMore());
        self::assertSame('B2', $page->nextAfter());
        self::assertSame(['product_uid' => 'A1', 'revision' => 123], $page->ids()[0]->raw());

        $this->transport->queueJson(200, ['data' => [], 'meta' => ['limit' => 1000, 'has_more' => false, 'next_after' => null]]);
        $last = $this->api->storedProductIds(self::INDEX);
        self::assertSame(self::BASE . '/search-indices/' . self::INDEX . '/stored-product-ids?limit=1000', $this->transport->lastRequest()->url());
        self::assertSame([], $last->ids());
        self::assertFalse($last->hasMore());
        self::assertNull($last->nextAfter());
    }

    public function testStoredProductIdsLimits(): void
    {
        foreach ([0, 5001] as $limit) {
            try {
                $this->api->storedProductIds(self::INDEX, null, $limit);
                self::fail("A limit of $limit was sent.");
            } catch (\InvalidArgumentException) {
            }
        }
        try {
            $this->api->eachStoredProductId(self::INDEX, 5001);
            self::fail('A page size of 5001 was accepted.');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame([], $this->transport->requests());
    }

    public function testEachStoredProductIdWalksEveryPage(): void
    {
        $this->transport->queueJson(200, ['data' => [['product_uid' => 'A1', 'revision' => 1], ['product_uid' => 'A2', 'revision' => 2]], 'meta' => ['limit' => 2, 'has_more' => true, 'next_after' => 'A2']]);
        $this->transport->queueJson(200, ['data' => [['product_uid' => 'B1', 'revision' => 3], ['product_uid' => 'B2', 'revision' => 4]], 'meta' => ['limit' => 2, 'has_more' => true, 'next_after' => 'B2']]);
        $this->transport->queueJson(200, ['data' => [['product_uid' => 'C1', 'revision' => 5]], 'meta' => ['limit' => 2, 'has_more' => false, 'next_after' => null]]);

        $walk = $this->api->eachStoredProductId(self::INDEX, 2);
        self::assertSame([], $this->transport->requests(), 'nothing is sent before the loop asks');

        $ids = [];
        foreach ($walk as $id) {
            $ids[] = $id->productId();
        }

        self::assertSame(['A1', 'A2', 'B1', 'B2', 'C1'], $ids);
        $urls = array_map(static fn(Request $r): string => $r->url(), $this->transport->requests());
        $base = self::BASE . '/search-indices/' . self::INDEX . '/stored-product-ids?';
        self::assertSame([$base . 'limit=2', $base . 'after=A2&limit=2', $base . 'after=B2&limit=2'], $urls);
    }

    public function testEachStoredProductIdOfAnEmptyIndex(): void
    {
        $this->transport->queueJson(200, ['data' => [], 'meta' => ['limit' => 5000, 'has_more' => false, 'next_after' => null]]);

        self::assertSame([], iterator_to_array($this->api->eachStoredProductId(self::INDEX), false));
        self::assertCount(1, $this->transport->requests());
        self::assertStringEndsWith('/stored-product-ids?limit=5000', $this->transport->lastRequest()->url());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function missingCursors(): iterable
    {
        yield 'null' => [null];
        yield 'empty' => [''];
        yield 'not a string' => [7];
        yield 'absent' => ['absent'];
    }

    /**
     * A broken page is the server's fault: unexpected_response, never the
     * \InvalidArgumentException of a caller's empty cursor.
     */
    #[DataProvider('missingCursors')]
    public function testHasMoreWithoutACursorIsAnUnexpectedResponse(mixed $nextAfter): void
    {
        $meta = ['limit' => 1, 'has_more' => true, 'next_after' => $nextAfter];
        if ($nextAfter === 'absent') {
            unset($meta['next_after']);
        }
        $page = ['data' => [['product_uid' => 'A1', 'revision' => 1]], 'meta' => $meta];

        foreach ([
            fn() => $this->api->storedProductIds(self::INDEX, null, 1),
            fn() => iterator_to_array($this->api->eachStoredProductId(self::INDEX, 1), false),
        ] as $call) {
            $this->transport->queueJson(200, $page);
            try {
                $call();
                self::fail('The page was accepted.');
            } catch (ApiException $e) {
                self::assertSame(ApiException::UNEXPECTED_RESPONSE, $e->errorCode());
            }
        }
        self::assertCount(2, $this->transport->requests(), 'the walk stops at the broken page');
    }

    public function testTheLastPageNeedsNoCursor(): void
    {
        $this->transport->queueJson(200, ['data' => [['product_uid' => 'A1', 'revision' => 1]], 'meta' => ['limit' => 1, 'has_more' => false, 'next_after' => 'A1']]);

        $walk = iterator_to_array($this->api->eachStoredProductId(self::INDEX, 1), false);
        self::assertCount(1, $walk);
        self::assertCount(1, $this->transport->requests());

        $this->transport->queueJson(200, ['data' => [], 'meta' => ['limit' => 1, 'has_more' => false, 'next_after' => 'A1']]);
        self::assertNull($this->api->storedProductIds(self::INDEX)->nextAfter(), 'no cursor on the last page');
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function cursorsThatDoNotMoveForward(): iterable
    {
        yield 'the same twice' => [['A1', 'A1']];
        yield 'a cycle' => [['A1', 'B2', 'A1']];
        yield 'backwards in byte order' => [['b', 'B']];
    }

    /**
     * @param list<string> $cursors
     */
    #[DataProvider('cursorsThatDoNotMoveForward')]
    public function testEachStoredProductIdStopsOnACursorThatDoesNotMoveForward(array $cursors): void
    {
        foreach ($cursors as $cursor) {
            $this->transport->queueJson(200, ['data' => [['product_uid' => $cursor, 'revision' => 1]], 'meta' => ['limit' => 1, 'has_more' => true, 'next_after' => $cursor]]);
        }

        try {
            iterator_to_array($this->api->eachStoredProductId(self::INDEX, 1), false);
            self::fail('The walk did not stop.');
        } catch (ApiException $e) {
            self::assertSame(ApiException::UNEXPECTED_RESPONSE, $e->errorCode());
            self::assertStringContainsString('does not move forward', $e->getMessage());
        }
        self::assertCount(count($cursors), $this->transport->requests(), 'it stops at the first page that goes back');
    }

    public function testAWholeNumberFloatRevisionIsAccepted(): void
    {
        // An integer above PHP_INT_MAX decodes as a float on 32-bit PHP.
        $this->transport->queue(new Response(200, ['content-type' => 'application/json'], '{"data":[{"product_uid":"A1","revision":3.0},{"product_uid":"B2","revision":1e30}],"meta":{"limit":2,"has_more":false,"next_after":null}}'));

        $ids = $this->api->storedProductIds(self::INDEX)->ids();
        self::assertSame(3, $ids[0]->revision());
        self::assertSame(PHP_INT_MAX, $ids[1]->revision());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function pagesWithoutHasMore(): iterable
    {
        yield 'no meta' => [['data' => [['product_uid' => 'A1', 'revision' => 1]]]];
        yield 'no has_more' => [['data' => [['product_uid' => 'A1', 'revision' => 1]], 'meta' => ['limit' => 1000, 'next_after' => null]]];
        yield 'has_more not a boolean' => [['data' => [], 'meta' => ['has_more' => 'false']]];
        yield 'no data' => [['meta' => ['has_more' => false, 'next_after' => null]]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('pagesWithoutHasMore')]
    public function testAPageWithoutHasMoreIsNotTakenAsTheLast(array $body): void
    {
        $this->transport->queueJson(200, $body);
        try {
            iterator_to_array($this->api->eachStoredProductId(self::INDEX), false);
            self::fail('The walk ended silently.');
        } catch (ApiException $e) {
            self::assertSame(ApiException::UNEXPECTED_RESPONSE, $e->errorCode());
        }

        $this->transport->queueJson(200, $body);
        $this->expectException(ApiException::class);
        $this->api->storedProductIds(self::INDEX);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableIdItems(): iterable
    {
        yield 'not an object' => ['A1'];
        yield 'no product_uid' => [['revision' => 1]];
        yield 'empty product_uid' => [['product_uid' => '', 'revision' => 1]];
        yield 'numeric product_uid' => [['product_uid' => 7, 'revision' => 1]];
        yield 'no revision' => [['product_uid' => 'B2']];
        yield 'string revision' => [['product_uid' => 'B2', 'revision' => '3']];
        yield 'float revision' => [['product_uid' => 'B2', 'revision' => 3.5]];
        yield 'null revision' => [['product_uid' => 'B2', 'revision' => null]];
    }

    #[DataProvider('unusableIdItems')]
    public function testAnIdItemWithoutAProductUidOrRevisionIsRefused(mixed $item): void
    {
        $this->transport->queueJson(200, ['data' => [['product_uid' => 'A1', 'revision' => 1], $item], 'meta' => ['limit' => 1000, 'has_more' => false, 'next_after' => null]]);

        try {
            $this->api->storedProductIds(self::INDEX);
            self::fail('The item was accepted.');
        } catch (ApiException $e) {
            self::assertSame(ApiException::UNEXPECTED_RESPONSE, $e->errorCode());
        }
    }

    public function testAnEmptyCursorIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        try {
            $this->api->storedProductIds(self::INDEX, '');
        } finally {
            self::assertSame([], $this->transport->requests());
        }
    }

    public function testStoredProductIdsErrors(): void
    {
        $this->transport->queueJson(409, ['error' => 'index_not_api_sourced', 'message' => 'This index is not API-sourced.']);
        try {
            iterator_to_array($this->api->eachStoredProductId(self::INDEX), false);
            self::fail('A 409 was not thrown.');
        } catch (ApiException $e) {
            self::assertSame('index_not_api_sourced', $e->errorCode());
            self::assertSame(409, $e->status());
        }

        $this->transport->queueJson(404, ['error' => 'not_found']);
        $this->expectException(IndexNotFoundException::class);
        $this->api->storedProductIds(self::INDEX);
    }

    public function testStoredProductIdsAreRepeatedOn503(): void
    {
        $this->transport->queueJson(503, ['error' => 'service_unavailable'], ['retry-after' => '1']);
        $this->transport->queueJson(200, ['data' => [['product_uid' => 'A1', 'revision' => 1]], 'meta' => ['limit' => 1000, 'has_more' => false, 'next_after' => null]]);

        self::assertCount(1, $this->api->storedProductIds(self::INDEX)->ids());
        self::assertCount(2, $this->transport->requests());
    }

    public function testDeleteProducts(): void
    {
        $this->transport->queueJson(200, ['successful' => 2, 'filtered' => 0, 'pending' => 0, 'failed' => 0, 'results' => [['id' => 'A1', 'status' => 'ok'], ['id' => '7', 'status' => 'ok']], 'meta' => ['duration_ms' => 3, 'refresh_policy' => 'none']]);

        $result = $this->api->deleteProducts(self::INDEX, ['A1', 7, 'A1']);

        self::assertSame('POST', $this->transport->lastRequest()->method());
        self::assertSame(self::BASE . '/search-indices/' . self::INDEX . '/products/delete', $this->transport->lastRequest()->url());
        self::assertSame('{"product_ids":["A1","7"]}', $this->transport->lastRequest()->body());
        self::assertSame(2, $result->successful());
        self::assertSame(2, $result->sent());
        self::assertSame(1, $result->batches());
        self::assertTrue($result->isClean());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function unreadableDeleteAnswers(): iterable
    {
        yield 'empty object' => [[]];
        yield 'no results' => [['successful' => 2, 'filtered' => 0, 'pending' => 0, 'failed' => 0]];
        yield 'counts short of the ids' => [['successful' => 1, 'filtered' => 0, 'pending' => 0, 'failed' => 0, 'results' => [['id' => 'A1', 'status' => 'ok']]]];
        yield 'counts over the ids' => [['successful' => 2, 'filtered' => 0, 'pending' => 1, 'failed' => 0, 'results' => [['id' => 'A1', 'status' => 'ok'], ['id' => 'B2', 'status' => 'ok']]]];
        yield 'counts right, results empty' => [['successful' => 2, 'filtered' => 0, 'pending' => 0, 'failed' => 0, 'results' => []]];
        yield 'counts right, results short' => [['successful' => 2, 'filtered' => 0, 'pending' => 0, 'failed' => 0, 'results' => [['id' => 'A1', 'status' => 'ok']]]];
        yield 'non-object results' => [['successful' => 2, 'filtered' => 0, 'pending' => 0, 'failed' => 0, 'results' => ['A1', 'B2']]];
        yield 'failed without its errors' => [['successful' => 1, 'filtered' => 0, 'pending' => 0, 'failed' => 1, 'results' => [['id' => 'A1', 'status' => 'ok'], ['id' => 'B2', 'status' => 'ok']]]];
        yield 'errors without failed' => [['successful' => 2, 'filtered' => 0, 'pending' => 0, 'failed' => 0, 'results' => [['id' => 'A1', 'status' => 'ok'], ['id' => 'B2', 'status' => 'error', 'reason' => 'invalid_id']]]];
        yield 'filtered on top of the ids' => [['successful' => 2, 'filtered' => 1, 'pending' => 0, 'failed' => 0, 'results' => [['id' => 'A1', 'status' => 'ok'], ['id' => 'B2', 'status' => 'ok']]]];
    }

    /**
     * @param array<string, mixed> $body
     */
    #[DataProvider('unreadableDeleteAnswers')]
    public function testAnUnreadableDeleteAnswerIsNotACleanRun(array $body): void
    {
        $this->transport->queueJson(200, $body);
        try {
            $this->api->deleteProducts(self::INDEX, ['A1', 'B2']);
            self::fail('The answer passed as clean.');
        } catch (ApiException $e) {
            self::assertSame(ApiException::UNEXPECTED_RESPONSE, $e->errorCode());
        }

        // With a listener that carries on, it counts as a refused batch.
        $this->transport->queueJson(200, $body);
        $listener = new class implements BulkListener {
            public function batchLoaded(int $documents, BulkResult $running): void {}

            public function batchFailed(int $documents, InstafindException $failure): bool
            {
                return true;
            }
        };
        $result = $this->api->deleteProducts(self::INDEX, ['A1', 'B2'], listener: $listener);
        self::assertFalse($result->isClean());
        self::assertSame(2, $result->failed());
    }

    /**
     * A bulk delete's 200 as the backend builds it: one result per id.
     *
     * @param list<string>          $ok
     * @param array<string, string> $errors id => reason
     * @param array<string, string> $pending id => reason
     *
     * @return array<string, mixed>
     */
    private static function deleteAnswer(array $ok, array $errors = [], array $pending = []): array
    {
        $results = [];
        foreach ($errors as $id => $reason) {
            $results[] = ['id' => (string) $id, 'status' => 'error', 'reason' => $reason];
        }
        foreach ($ok as $id) {
            $results[] = ['id' => $id, 'status' => 'ok'];
        }
        foreach ($pending as $id => $reason) {
            $results[] = ['id' => (string) $id, 'status' => 'pending', 'reason' => $reason];
        }

        return ['successful' => count($ok), 'filtered' => 0, 'pending' => count($pending), 'failed' => count($errors), 'results' => $results, 'meta' => ['duration_ms' => 1, 'refresh_policy' => 'none']];
    }

    public function testADeleteAnswerWithPendingAndRejectedIdsAddsUp(): void
    {
        $this->transport->queueJson(200, self::deleteAnswer(['A1'], ['B2' => 'invalid_id'], ['C3' => 'search unreachable']));

        $result = $this->api->deleteProducts(self::INDEX, ['A1', 'B2', 'C3']);

        self::assertSame([1, 1, 1], [$result->successful(), $result->pending(), $result->failed()]);
        self::assertSame('invalid_id', $result->errors()[0]->reason());
    }

    public function testDeletingNoProductsSendsNothing(): void
    {
        $result = $this->api->deleteProducts(self::INDEX, []);

        self::assertSame([], $this->transport->requests());
        self::assertSame(0, $result->batches());
        self::assertTrue($result->isClean());
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function unusableIds(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace only' => [" \t\n\r\x0B "];
        yield 'true' => [true];
        yield 'float' => [1.0];
        yield 'null' => [null];
        yield 'array' => [['A1']];
        yield 'NUL byte' => ["A\0B"];
        yield 'invalid UTF-8' => ["A\xC3"];
    }

    #[DataProvider('unusableIds')]
    public function testDeleteProductsRefusesAnUnusableIdBeforeSendingAnything(mixed $id): void
    {
        // 600 good ids first: the bad one sits in the second chunk, yet the
        // first chunk is not sent either.
        $ids = [...array_map(static fn(int $i): string => 'p' . $i, range(1, 600)), $id];
        try {
            /** @phpstan-ignore argument.type */
            $this->api->deleteProducts(self::INDEX, $ids);
            self::fail('The id was accepted.');
        } catch (\InvalidArgumentException) {
        }
        self::assertSame([], $this->transport->requests());
    }

    public function testDeleteProductsTrimsLikeInstafindBeforeDeduplicating(): void
    {
        $this->transport->queueJson(200, self::deleteAnswer(['A1', "B2\u{200B}", 'B2']));

        $this->api->deleteProducts(self::INDEX, ['A1', "A1\n", " A1\t", "\x0BA1\r", "B2\u{200B}", 'B2']);

        // A zero-width space is not trimmed: "B2\u{200B}" is another product.
        self::assertSame(['product_ids' => ['A1', "B2\u{200B}", 'B2']], json_decode((string) $this->transport->lastRequest()->body(), true));
    }

    /**
     * @return list<int>
     */
    private function deleteAndCountChunks(int $count): array
    {
        $transport = new MockTransport(static function (Request $request): Response {
            /** @var array{product_ids: list<string>} $body */
            $body = json_decode((string) $request->body(), true);
            $results = array_map(static fn(string $id): array => ['id' => $id, 'status' => 'ok'], $body['product_ids']);

            return new Response(200, [], (string) json_encode(['successful' => count($results), 'filtered' => 0, 'pending' => 0, 'failed' => 0, 'results' => $results]));
        });
        $api = new IntegrationApi('https://platform.example', new StaticKey('ifk_x'), new ClientOptions(transport: $transport, sleeper: new RecordingSleeper()));

        $result = $api->deleteProducts(self::INDEX, array_map(static fn(int $i): string => 'p' . $i, range(1, $count)));
        self::assertSame($count, $result->successful());
        self::assertSame($count, $result->sent());

        return array_map(static function (Request $r): int {
            /** @var array{product_ids: list<string>} $body */
            $body = json_decode((string) $r->body(), true);

            return count($body['product_ids']);
        }, $transport->requests());
    }

    public function testDeleteProductsInChunksOf500(): void
    {
        self::assertSame([500], $this->deleteAndCountChunks(500));
        self::assertSame([500, 1], $this->deleteAndCountChunks(501));
        self::assertSame([500, 500, 200], $this->deleteAndCountChunks(1200));
    }

    public function testDeleteProductsSumsTheChunksAndTheirRejections(): void
    {
        $this->transport->queueJson(200, self::deleteAnswer(array_map(static fn(int $i): string => 'p' . $i, range(2, 500)), ['p1' => 'locked']));
        $this->transport->queueJson(200, self::deleteAnswer(['p501']));

        $result = $this->api->deleteProducts(self::INDEX, array_map(static fn(int $i): string => 'p' . $i, range(1, 501)), RefreshMode::WaitFor);

        self::assertSame(500, $result->successful());
        self::assertSame(1, $result->failed());
        self::assertSame(2, $result->batches());
        $urls = array_map(static fn(Request $r): string => $r->url(), $this->transport->requests());
        $url = self::BASE . '/search-indices/' . self::INDEX . '/products/delete';
        self::assertSame([$url, $url . '?refresh=wait_for'], $urls, 'only the last request waits');
        self::assertSame('locked', $result->errors()[0]->reason());
        self::assertFalse($result->isClean());
    }

    public function testDeleteProductsRepeatsTemporaryAndLostAnswers(): void
    {
        $this->transport->queueJson(429, ['error' => 'rate_limited'], ['retry-after' => '1']);
        $this->transport->queueFailure();
        $this->transport->queueJson(200, self::deleteAnswer(['A1']));

        self::assertSame(1, $this->api->deleteProducts(self::INDEX, ['A1'])->successful());
        self::assertCount(3, $this->transport->requests());
    }

    public function testDeleteProductsThrowsTheFirstRefusalWithoutAListener(): void
    {
        $this->transport->queueJson(409, ['error' => 'index_not_api_sourced']);

        try {
            $this->api->deleteProducts(self::INDEX, array_map(static fn(int $i): string => 'p' . $i, range(1, 501)));
            self::fail('The refusal was not thrown.');
        } catch (ApiException $e) {
            self::assertSame('index_not_api_sourced', $e->errorCode());
        }
        self::assertCount(1, $this->transport->requests(), 'nothing is sent after the refusal');

        $this->transport->queueJson(404, ['error' => 'not_found']);
        $this->expectException(IndexNotFoundException::class);
        $this->api->deleteProducts(self::INDEX, ['A1']);
    }

    public function testDeleteProductsCarriesOnWhenTheListenerSaysSo(): void
    {
        $this->transport->queueJson(422, ['error' => 'validation_failed']);
        $this->transport->queueJson(200, self::deleteAnswer(['p501']));
        $listener = new class implements BulkListener {
            /** @var list<int> */
            public array $loaded = [];

            /** @var list<int> */
            public array $failed = [];

            public function batchLoaded(int $documents, BulkResult $running): void
            {
                $this->loaded[] = $documents;
            }

            public function batchFailed(int $documents, InstafindException $failure): bool
            {
                $this->failed[] = $documents;

                return true;
            }
        };

        $result = $this->api->deleteProducts(self::INDEX, array_map(static fn(int $i): string => 'p' . $i, range(1, 501)), listener: $listener);

        self::assertSame([500], $listener->failed);
        self::assertSame([500, 1], $listener->loaded);
        self::assertSame(1, $result->successful());
        self::assertSame(500, $result->failed());
        self::assertCount(1, $result->failures());
        self::assertSame(501, $result->sent());
    }

    public function testReports(): void
    {
        $this->transport->queueJson(200, ['search_index_id' => self::INDEX, 'window' => ['days' => 14, 'start_at' => '2026-11-13T00:00:00Z', 'end_at' => '2026-11-27T00:00:00Z'], 'summary' => ['searches' => 10], 'top_popular_queries' => [['query' => 'shoes']]]);
        $this->transport->queueJson(200, ['search_index_id' => self::INDEX, 'merchandising_rules' => ['active' => 2, 'total' => 3], 'campaigns' => ['live' => 1, 'total' => 4], 'content_snippets' => ['active' => 0, 'total' => 1], 'synonyms' => 7, 'hidden_searches' => 0]);

        $analytics = $this->api->analytics(self::INDEX, 14);
        self::assertStringEndsWith('/analytics?days=14', $this->transport->lastRequest()->url());
        self::assertSame(14, $analytics->days());
        self::assertSame('2026-11-13', $analytics->startAt()?->format('Y-m-d'));
        self::assertSame(['searches' => 10], $analytics->summary());
        self::assertSame([['query' => 'shoes']], $analytics->section('top_popular_queries'));

        $summary = $this->api->summary(self::INDEX);
        self::assertSame(2, $summary->activeMerchandisingRules());
        self::assertSame(4, $summary->campaigns());
        self::assertSame(7, $summary->synonyms());
    }

    public function testOrders(): void
    {
        $this->transport->queueFailure();
        $this->transport->queueJson(200, ['accepted' => 1, 'stale' => 0, 'failed' => 1, 'results' => [['reference' => '1001', 'status' => 'ok'], ['reference' => '1002', 'status' => 'error', 'reason' => 'currency']]]);
        $this->transport->queueJson(200, ['forgotten_orders' => 3]);

        $result = $this->api->sendOrders(self::WEBSITE, [['reference' => '1001'], ['reference' => '1002']]);
        self::assertCount(2, $this->transport->requests(), 'orders are keyed by reference, so a lost answer is repeated');
        self::assertFalse($result->isClean());
        self::assertSame('1002', $result->errors()[0]->reference());
        self::assertSame('currency', $result->errors()[0]->reason());

        $key = str_repeat('a', 64);
        self::assertSame(3, $this->api->forgetCustomer(self::WEBSITE, $key));
        self::assertSame('DELETE', $this->transport->lastRequest()->method());
        self::assertSame(self::BASE . '/websites/' . self::WEBSITE . '/orders/customers/' . $key, $this->transport->lastRequest()->url());
    }

    public function testProducts(): void
    {
        $this->transport->queueJson(200, ['successful' => 1, 'filtered' => 0, 'pending' => 0, 'failed' => 1, 'results' => [['id' => '1', 'status' => 'ok'], ['id' => '2', 'status' => 'error', 'reason' => 'unknown_field: colour']], 'meta' => ['duration_ms' => 12, 'es_duration_ms' => 5, 'refresh_policy' => 'async']]);
        $this->transport->queueJson(200, ['successful' => 1, 'filtered' => 0, 'pending' => 0, 'failed' => 0, 'results' => [['id' => 'x/1', 'status' => 'ok']], 'meta' => []]);
        $this->transport->queue(new Response(204));
        $this->transport->queueJson(404, ['error' => 'product_not_found']);

        $write = $this->api->upsertProducts(self::INDEX, [['id' => '1'], ['id' => '2', 'colour' => 'red']], RefreshMode::WaitFor);
        self::assertSame(self::BASE . '/search-indices/' . self::INDEX . '/products?refresh=wait_for', $this->transport->lastRequest()->url());
        self::assertSame(1, $write->failed());
        self::assertFalse($write->isClean());
        self::assertSame('unknown_field: colour', $write->errors()[0]->reason());
        self::assertSame('async', $write->refreshPolicy());

        self::assertTrue($this->api->upsertProduct(self::INDEX, 'x/1', ['id' => 'x/1'])->isClean());
        self::assertSame(self::BASE . '/search-indices/' . self::INDEX . '/products/x%2F1', $this->transport->lastRequest()->url());

        $this->api->deleteProduct(self::INDEX, 'x/1');
        $this->api->deleteProduct(self::INDEX, 'gone');
        self::assertSame('DELETE', $this->transport->lastRequest()->method());
    }

    public function testAProductWriteIsRepeatedAfterALostAnswer(): void
    {
        $this->transport->queue(new TransportException('timeout'));
        $this->transport->queueJson(200, ['successful' => 1, 'failed' => 0, 'results' => []]);

        self::assertSame(1, $this->api->upsertProducts(self::INDEX, [['id' => '1']])->successful());
        self::assertCount(2, $this->transport->requests());
    }

    public function testBatchLimits(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->api->upsertProducts(self::INDEX, array_fill(0, 501, ['id' => 'x']));
    }
}
