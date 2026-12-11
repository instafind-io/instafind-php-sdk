<?php

declare(strict_types=1);

namespace Instafind\Sdk\Tests\Unit;

use Instafind\Sdk\Auth\StaticKey;
use Instafind\Sdk\ClientOptions;
use Instafind\Sdk\Exception\ApiException;
use Instafind\Sdk\Exception\DevelopmentIndexLimitException;
use Instafind\Sdk\Exception\IndexNotFoundException;
use Instafind\Sdk\Exception\InvalidSchemaException;
use Instafind\Sdk\Exception\MappingUpdateFailedException;
use Instafind\Sdk\Exception\ProductLimitReachedException;
use Instafind\Sdk\Exception\SchemaChangedException;
use Instafind\Sdk\Exception\WrongKeyEnvironmentException;
use Instafind\Sdk\Integration\DevelopmentInfo;
use Instafind\Sdk\IntegrationApi;
use Instafind\Sdk\Schema\FieldType;
use Instafind\Sdk\Schema\IndexSchema;
use Instafind\Sdk\Testing\MockTransport;
use Instafind\Sdk\Tests\Fixtures\RecordingSleeper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DevelopmentIndexesTest extends TestCase
{
    private const WEBSITE = 'a1a1a1a1-6f0e-4c3a-9a51-0d3c1c7a0002';

    private const INDEX = 'b5c1c9c8-6f0e-4c3a-9a51-0d3c1c7a0001';

    private const BASE_INDEX = 'c0c0c0c0-6f0e-4c3a-9a51-0d3c1c7a0003';

    private const BASE = 'https://platform.example/api/integration/v1';

    private MockTransport $transport;

    private RecordingSleeper $sleeper;

    private IntegrationApi $api;

    protected function setUp(): void
    {
        $this->transport = new MockTransport();
        $this->sleeper = new RecordingSleeper();
        $this->api = new IntegrationApi('https://platform.example', new StaticKey('ifd_secret'), new ClientOptions(transport: $this->transport, sleeper: $this->sleeper));
    }

    public function testEnsureCreates(): void
    {
        $this->transport->queueJson(201, ['data' => self::devIndex(), 'created' => true]);
        $schema = IndexSchema::fromFields(['id' => FieldType::Identifier, 'title' => FieldType::Title]);

        $result = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $schema, self::BASE_INDEX);

        $request = $this->transport->lastRequest();
        self::assertSame('PUT', $request->method());
        self::assertSame(self::BASE . '/websites/' . self::WEBSITE . '/development-indexes/nikos/el', $request->url());
        self::assertSame('{"base_index_id":"' . self::BASE_INDEX . '","fields":[{"field_id":"id","type":"identifier"},{"field_id":"title","type":"title"}]}', $request->body());
        self::assertTrue($request->isIdempotent());
        self::assertTrue($result->wasCreated());

        $index = $result->index();
        self::assertSame(self::INDEX, $index->id());
        self::assertSame('development', $index->environment());
        self::assertTrue($index->isDevelopment());
        $development = $index->development();
        self::assertNotNull($development);
        self::assertSame('nikos', $development->devName());
        self::assertSame(self::BASE_INDEX, $development->baseIndexId());
        self::assertSame(DevelopmentInfo::SETUP_PRODUCTION, $development->setup());
        self::assertSame('2026-12-11 09:00:00', $development->settingsCopiedAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-12-11 10:00:00', $development->lastUsedAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2027-01-10', $development->expiresAt()?->format('Y-m-d'));
        self::assertSame(12, $development->productCount());
        self::assertSame(20000, $development->productLimit());
        self::assertSame('nikos', $development->raw()['dev_name']);
    }

    public function testEnsureWithoutOptionsSendsNoBodyAndFindsTheIndex(): void
    {
        $this->transport->queueJson(200, ['data' => self::devIndex(), 'created' => false]);

        $result = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'staging', 'en');

        self::assertNull($this->transport->lastRequest()->body());
        self::assertStringEndsWith('/development-indexes/staging/en', $this->transport->lastRequest()->url());
        self::assertFalse($result->wasCreated());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badDevNames(): iterable
    {
        yield 'empty' => [''];
        yield 'upper case' => ['Nikos'];
        yield 'leading hyphen' => ['-nikos'];
        yield 'space' => ['nik os'];
        yield 'slash' => ['a/b'];
        yield 'too long' => [str_repeat('a', 33)];
        yield 'trailing newline' => ["nikos\n"];
        yield 'reserved with a trailing newline' => ["prod\n"];
        yield 'production' => ['production'];
        yield 'prod' => ['prod'];
        yield 'live' => ['live'];
    }

    #[DataProvider('badDevNames')]
    public function testEnsureRefusesADevNameTheApiWouldRefuse(string $devName): void
    {
        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, $devName, 'el');
            self::fail('No exception');
        } catch (\InvalidArgumentException) {
            self::assertSame([], $this->transport->requests());
        }
    }

    public function testEnsureAcceptsTheLongestDevName(): void
    {
        $this->transport->queueJson(200, ['data' => self::devIndex(), 'created' => false]);
        $this->api->ensureDevelopmentIndex(self::WEBSITE, '0' . str_repeat('a-', 15) . 'b', 'el');
        self::assertCount(1, $this->transport->requests());
    }

    public function testEnsureChecksTheLangcodeFirst(): void
    {
        $this->expectException(InvalidSchemaException::class);
        $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'fr');
    }

    public function testEnsureWaitsWhileAnotherRequestCreatesTheIndex(): void
    {
        $this->transport
            ->queueJson(409, ['error' => 'index_being_created', 'message' => 'Being created.'], ['retry-after' => '5'])
            ->queueJson(409, ['error' => 'index_being_created', 'message' => 'Being created.'])
            ->queueJson(409, ['error' => 'index_being_created', 'message' => 'Being created.'], ['retry-after' => '600'])
            ->queueJson(200, ['data' => self::devIndex(), 'created' => false]);

        $result = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el');

        self::assertFalse($result->wasCreated());
        self::assertCount(4, $this->transport->requests());
        // Retry-After, the default without one, and a long one capped.
        self::assertSame([5.0, 5.0, 30.0], $this->sleeper->sleeps);
    }

    public function testEnsureGivesUpAfterTwelveTries(): void
    {
        for ($i = 0; $i < IntegrationApi::ENSURE_ATTEMPTS; $i++) {
            $this->transport->queueJson(409, ['error' => 'index_being_created', 'message' => 'Being created.'], ['retry-after' => '2']);
        }

        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el');
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame('index_being_created', $e->errorCode());
            self::assertSame(409, $e->status());
            self::assertSame(2, $e->retryAfter());
            self::assertStringStartsWith('Being created. Still being created after 12 tries.', $e->getMessage());
            self::assertStringContainsString('about two minutes', $e->getMessage());
            self::assertInstanceOf(ApiException::class, $e->getPrevious());
        }
        self::assertCount(12, $this->transport->requests());
        self::assertCount(11, $this->sleeper->sleeps);
    }

    public function testEnsureRepeatsALostAnswer(): void
    {
        $this->transport->queueFailure()->queueJson(200, ['data' => self::devIndex(), 'created' => false]);

        $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el');

        self::assertCount(2, $this->transport->requests());
    }

    public function testTheLimitRefusalNamesWhatTakesThePlaces(): void
    {
        $this->transport->queueJson(409, [
            'error' => 'development_index_limit_reached',
            'message' => 'The website already has 3 development names.',
            'limit' => 3,
            'existing' => [
                ['dev_name' => 'nikos', 'langcode' => 'el', 'id' => 'i1', 'expires_at' => '2027-01-10T09:00:00.000000Z'],
                ['dev_name' => 'nikos', 'langcode' => 'en', 'id' => 'i2', 'expires_at' => '2027-01-10T09:00:00.000000Z'],
                ['dev_name' => 'staging', 'langcode' => 'el', 'id' => 'i3', 'expires_at' => null],
                ['dev_name' => 'maria', 'langcode' => 'el', 'id' => 'i4', 'expires_at' => '2027-01-02T09:00:00.000000Z'],
            ],
        ]);

        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, 'giorgos', 'el');
            self::fail('No exception');
        } catch (DevelopmentIndexLimitException $e) {
            self::assertSame(409, $e->status());
            self::assertSame('development_index_limit_reached', $e->errorCode());
            self::assertSame('The website already has 3 development names.', $e->getMessage());
            self::assertSame(3, $e->limit());
            self::assertSame(['nikos', 'staging', 'maria'], $e->devNames());
            $existing = $e->existing();
            self::assertCount(4, $existing);
            self::assertSame('i2', $existing[1]->id());
            self::assertSame('nikos', $existing[1]->devName());
            self::assertSame('en', $existing[1]->langcode());
            self::assertSame('2027-01-10', $existing[1]->expiresAt()?->format('Y-m-d'));
            self::assertNull($existing[2]->expiresAt());
            self::assertSame('i4', $existing[3]->raw()['id']);
        }
        self::assertCount(1, $this->transport->requests());
    }

    public function testTheLimitRefusalPrefersTheNamesTheApiSends(): void
    {
        $this->transport->queueJson(409, [
            'error' => 'development_index_limit_reached', 'limit' => 1,
            'dev_names' => ['staging'], 'existing' => [],
        ]);

        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el');
            self::fail('No exception');
        } catch (DevelopmentIndexLimitException $e) {
            self::assertSame(['staging'], $e->devNames());
            self::assertSame([], $e->existing());
        }
    }

    public function testTheOtherRefusalsArePlainApiExceptions(): void
    {
        $this->transport->queueJson(409, ['error' => 'ambiguous_production_index', 'message' => 'Several.', 'candidates' => [['id' => 'p1', 'name' => 'Shop', 'source' => 'api']]]);

        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el');
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame(ApiException::class, $e::class);
            self::assertSame('ambiguous_production_index', $e->errorCode());
            self::assertStringContainsString('"candidates":[{"id":"p1"', $e->body());
        }
        self::assertCount(1, $this->transport->requests());
    }

    public function testDevelopmentIndexes(): void
    {
        $this->transport->queueJson(200, ['data' => [self::devIndex(), self::devIndex(['id' => 'other', 'langcode' => 'en'])]]);

        $indexes = $this->api->developmentIndexes(self::WEBSITE);

        self::assertSame('GET', $this->transport->lastRequest()->method());
        self::assertSame(self::BASE . '/websites/' . self::WEBSITE . '/development-indexes', $this->transport->lastRequest()->url());
        self::assertCount(2, $indexes);
        self::assertSame('other', $indexes[1]->id());
        self::assertSame('nikos', $indexes[1]->development()?->devName());
    }

    public function testRefresh(): void
    {
        $this->transport->queueJson(200, [
            'data' => self::devIndex(),
            'copied' => ['merchandising_rules' => 12, 'campaigns' => 1, 'synonyms' => '3', 'odd' => 'x'],
            'fields_added' => ['color'],
            'reindex_recommended' => true,
        ]);

        $result = $this->api->refreshDevelopmentIndex(self::INDEX);

        $request = $this->transport->lastRequest();
        self::assertSame('POST', $request->method());
        self::assertSame(self::BASE . '/search-indices/' . self::INDEX . '/refresh-settings', $request->url());
        self::assertNull($request->body());
        self::assertTrue($request->isIdempotent());
        self::assertSame(self::INDEX, $result->index()->id());
        self::assertSame(['merchandising_rules' => 12, 'campaigns' => 1, 'synonyms' => 3], $result->copied());
        self::assertSame(['color'], $result->fieldsAdded());
        self::assertTrue($result->reindexRecommended());
        self::assertArrayHasKey('copied', $result->raw());
    }

    public function testARefreshWaitsOutAnotherRefreshOfTheIndex(): void
    {
        $this->transport
            ->queueJson(409, ['error' => 'index_locked', 'message' => 'Another refresh is running.'], ['retry-after' => '5'])
            ->queueJson(200, ['data' => self::devIndex(), 'copied' => [], 'fields_added' => [], 'reindex_recommended' => false]);

        $this->api->refreshDevelopmentIndex(self::INDEX);

        self::assertCount(2, $this->transport->requests());
        self::assertSame([5.0], $this->sleeper->sleeps);
    }

    public function testAPartialRefreshIsRunAgainAndKeepsWhatItAdded(): void
    {
        $this->transport
            ->queueJson(503, ['error' => 'mapping_update_failed', 'message' => 'Refused.', 'field_id' => 'color', 'fields_added' => ['size']], ['retry-after' => '30'])
            ->queueJson(200, ['data' => self::devIndex(), 'copied' => ['campaigns' => 1], 'fields_added' => ['color'], 'reindex_recommended' => false]);

        $result = $this->api->refreshDevelopmentIndex(self::INDEX);

        self::assertCount(2, $this->transport->requests());
        self::assertSame([30.0], $this->sleeper->sleeps);
        self::assertSame(['size', 'color'], $result->fieldsAdded());
        self::assertTrue($result->reindexRecommended());
        self::assertSame(['campaigns' => 1], $result->copied());
    }

    public function testAPartialRefreshThatKeepsFailing(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->transport->queueJson(503, ['error' => 'mapping_update_failed', 'message' => 'Refused.', 'field_id' => 'color', 'fields_added' => $i === 0 ? ['size'] : []], ['retry-after' => '1']);
        }

        try {
            $this->api->refreshDevelopmentIndex(self::INDEX);
            self::fail('No exception');
        } catch (MappingUpdateFailedException $e) {
            self::assertSame(503, $e->status());
            self::assertSame('color', $e->fieldId());
            self::assertSame([], $e->fieldsAdded());
        }
        self::assertCount(3, $this->transport->requests());
    }

    public function testARefreshOfAMissingIndex(): void
    {
        $this->transport->queueJson(404, ['error' => 'not_found', 'message' => 'Not found.']);

        $this->expectException(IndexNotFoundException::class);
        $this->api->refreshDevelopmentIndex(self::INDEX);
    }

    public function testAFieldTheSearchBackendRefuses(): void
    {
        $this->transport->queueJson(503, ['error' => 'mapping_update_failed', 'message' => 'Nothing was saved.', 'field_id' => 'color'], ['retry-after' => '60']);

        try {
            $this->api->addField(self::INDEX, 'color', FieldType::Color);
            self::fail('No exception');
        } catch (MappingUpdateFailedException $e) {
            self::assertSame('color', $e->fieldId());
            self::assertSame([], $e->fieldsAdded());
        }
    }

    public function testAnIndexDeletedDuringCreationNamesIt(): void
    {
        $this->transport->queueJson(409, ['error' => 'index_deleted_during_creation', 'message' => 'Deleted while being created.', 'id' => self::INDEX]);

        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el');
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame('index_deleted_during_creation', $e->errorCode());
            self::assertSame(self::INDEX, $e->decodedBody()['id'] ?? null);
        }
        self::assertCount(1, $this->transport->requests());
    }

    public function testRefreshFromAChosenBase(): void
    {
        $this->transport->queueJson(200, ['data' => self::devIndex(), 'copied' => [], 'fields_added' => [], 'reindex_recommended' => false]);

        $result = $this->api->refreshDevelopmentIndex(self::INDEX, self::BASE_INDEX);

        self::assertSame('{"base_index_id":"' . self::BASE_INDEX . '"}', $this->transport->lastRequest()->body());
        self::assertFalse($result->reindexRecommended());
    }

    public function testARefreshThatWouldChangeAFieldTypeIsRefused(): void
    {
        $this->transport->queueJson(409, [
            'error' => 'schema_changed', 'message' => 'Field types changed.',
            'differences' => [['field_id' => 'size', 'production_type' => 'size', 'development_type' => 'attribute']],
            'fields_added' => ['color'],
        ]);

        try {
            $this->api->refreshDevelopmentIndex(self::INDEX);
            self::fail('No exception');
        } catch (SchemaChangedException $e) {
            self::assertSame('schema_changed', $e->errorCode());
            $difference = $e->differences()[0];
            self::assertSame('size', $difference->fieldId());
            self::assertSame('size', $difference->productionType());
            self::assertSame('attribute', $difference->developmentType());
            self::assertSame('size', $difference->raw()['field_id']);
            self::assertSame(['color'], $e->fieldsAdded());
        }
    }

    public function testAProductionKeyIsRefusedOnEveryDevelopmentRoute(): void
    {
        $refusal = ['error' => 'wrong_key_environment', 'message' => 'This operation needs a development key.'];
        $this->transport->queueJson(403, $refusal)->queueJson(403, $refusal)->queueJson(403, $refusal)->queueJson(403, $refusal);

        $calls = [
            fn() => $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el'),
            fn() => $this->api->developmentIndexes(self::WEBSITE),
            fn() => $this->api->refreshDevelopmentIndex(self::INDEX),
            fn() => $this->api->deleteDevelopmentIndex(self::INDEX),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                self::fail('No exception');
            } catch (WrongKeyEnvironmentException $e) {
                self::assertSame(403, $e->status());
                self::assertSame('wrong_key_environment', $e->errorCode());
                self::assertSame('This operation needs a development key.', $e->getMessage());
                self::assertFalse($e->isRetryable());
            }
        }
        self::assertCount(4, $this->transport->requests());
    }

    public function testABaseThatIsNotAProductionIndexOfTheLanguage(): void
    {
        $this->transport->queueJson(422, ['error' => 'invalid_base_index', 'message' => "base_index_id must name one of the website's active production indexes in the requested language."]);

        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', null, 'not-production');
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame('invalid_base_index', $e->errorCode());
            self::assertStringStartsWith('base_index_id must name', $e->getMessage());
        }
    }

    public function testADifferenceOfAFieldTheIndexLacks(): void
    {
        $this->transport->queueJson(409, [
            'error' => 'schema_changed', 'message' => 'Changed.',
            'differences' => [['field_id' => 'code', 'production_type' => 'identifier', 'development_type' => null]],
        ]);

        try {
            $this->api->refreshDevelopmentIndex(self::INDEX);
            self::fail('No exception');
        } catch (SchemaChangedException $e) {
            self::assertSame('identifier', $e->differences()[0]->productionType());
            self::assertNull($e->differences()[0]->developmentType());
        }
    }

    public function testUnknownCountsAndLanguagesAreNull(): void
    {
        $this->transport
            ->queueJson(200, ['data' => self::devIndex(['development' => ['dev_name' => 'nikos', 'product_count' => null, 'product_limit' => 20000]])])
            ->queueJson(409, ['error' => 'development_index_limit_reached', 'limit' => 3, 'existing' => [['dev_name' => 'nikos', 'langcode' => null, 'id' => 'i1', 'expires_at' => null]]]);

        self::assertNull($this->api->index(self::INDEX)->development()?->productCount());
        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, 'maria', 'el');
            self::fail('No exception');
        } catch (DevelopmentIndexLimitException $e) {
            self::assertNull($e->existing()[0]->langcode());
        }
    }

    public function testDelete(): void
    {
        $this->transport->queueJson(202, ['deleted' => true, 'purge_in_seconds' => 120]);

        $this->api->deleteDevelopmentIndex(self::INDEX);

        self::assertSame('DELETE', $this->transport->lastRequest()->method());
        self::assertSame(self::BASE . '/search-indices/' . self::INDEX, $this->transport->lastRequest()->url());
    }

    public function testDeletingAnIndexTheKeyDoesNotReachIsAMissingIndex(): void
    {
        $this->transport->queueJson(404, ['error' => 'not_found', 'message' => 'Not found.']);

        $this->expectException(IndexNotFoundException::class);
        $this->api->deleteDevelopmentIndex(self::INDEX);
    }

    public function testAWriteAboveTheProductLimit(): void
    {
        $this->transport->queueJson(422, ['error' => 'product_limit_reached', 'message' => 'At most 20000 products.', 'limit' => 20000, 'stored' => 19990]);

        try {
            $this->api->upsertProducts(self::INDEX, [['id' => '1']]);
            self::fail('No exception');
        } catch (ProductLimitReachedException $e) {
            self::assertSame(422, $e->status());
            self::assertSame('At most 20000 products.', $e->getMessage());
            self::assertSame(20000, $e->limit());
            self::assertSame(19990, $e->stored());
            self::assertFalse($e->isRetryable());
        }
        self::assertCount(1, $this->transport->requests());
    }

    public function testAProductionIndexAndKey(): void
    {
        $this->transport
            ->queueJson(200, ['data' => ['id' => self::INDEX, 'environment' => 'production', 'development' => null]])
            ->queueJson(200, ['data' => ['id' => self::INDEX]])
            ->queueJson(200, ['data' => ['id' => 'k', 'environment' => 'development', 'prefix' => 'ifd_ab12']])
            ->queueJson(200, ['data' => ['id' => 'k']]);

        $production = $this->api->index(self::INDEX);
        self::assertSame('production', $production->environment());
        self::assertFalse($production->isDevelopment());
        self::assertNull($production->development());

        // An answer from before development indexes.
        $older = $this->api->index(self::INDEX);
        self::assertSame('production', $older->environment());
        self::assertNull($older->development());

        $key = $this->api->key();
        self::assertSame('development', $key->environment());
        self::assertTrue($key->isDevelopment());

        $olderKey = $this->api->key();
        self::assertSame('production', $olderKey->environment());
        self::assertFalse($olderKey->isDevelopment());
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private static function devIndex(array $overrides = []): array
    {
        return $overrides + [
            'id' => self::INDEX, 'name' => 'nikos / el', 'source' => 'api', 'lifecycle_state' => 'active', 'status' => 1,
            'langcode' => 'el', 'field_definitions' => [], 'environment' => 'development',
            'development' => [
                'dev_name' => 'nikos', 'base_index_id' => self::BASE_INDEX, 'setup' => 'production',
                'settings_copied_at' => '2026-12-11T09:00:00.000000Z', 'last_used_at' => '2026-12-11T10:00:00.000000Z',
                'expires_at' => '2027-01-10T09:00:00.000000Z', 'product_count' => 12, 'product_limit' => 20000,
            ],
        ];
    }
}
