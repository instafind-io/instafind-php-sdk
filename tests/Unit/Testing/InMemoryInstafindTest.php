<?php

declare(strict_types=1);

namespace Instafind\Sdk\Tests\Unit\Testing;

use Instafind\Sdk\Auth\StaticKey;
use Instafind\Sdk\ClientOptions;
use Instafind\Sdk\Exception\ApiException;
use Instafind\Sdk\Exception\DevelopmentIndexLimitException;
use Instafind\Sdk\Exception\IndexNotFoundException;
use Instafind\Sdk\Exception\ProductLimitReachedException;
use Instafind\Sdk\Exception\SchemaChangedException;
use Instafind\Sdk\Integration\DevelopmentInfo;
use Instafind\Sdk\IntegrationApi;
use Instafind\Sdk\PublicApi;
use Instafind\Sdk\Schema\FieldType;
use Instafind\Sdk\Schema\IndexSchema;
use Instafind\Sdk\Search\SearchQuery;
use Instafind\Sdk\Search\SortOrder;
use Instafind\Sdk\Testing\InMemoryInstafind;
use Instafind\Sdk\Tests\Fixtures\FakeClock;
use Instafind\Sdk\Tests\Fixtures\RecordingSleeper;
use PHPUnit\Framework\TestCase;

final class InMemoryInstafindTest extends TestCase
{
    private const WEBSITE = InMemoryInstafind::WEBSITE_ID;

    private InMemoryInstafind $instafind;

    private IntegrationApi $api;

    private PublicApi $public;

    private IndexSchema $schema;

    protected function setUp(): void
    {
        $this->use(new InMemoryInstafind());
        $this->schema = IndexSchema::fromFields([
            'sku' => FieldType::Identifier,
            'title' => FieldType::Title,
            'brand' => FieldType::Brand,
            'price' => FieldType::Price,
            'tags' => FieldType::Attribute,
        ]);
    }

    public function testTheKeyIsADevelopmentKeyOfTheWebsite(): void
    {
        $key = $this->api->key();

        self::assertTrue($key->isDevelopment());
        self::assertSame(self::WEBSITE, $key->websiteId());
        self::assertTrue($key->hasScope('products:write'));
        self::assertFalse($key->hasScope('orders:write'));
        self::assertSame(self::WEBSITE, $this->api->website(self::WEBSITE)->id());
    }

    public function testEnsureCreatesOnceAndFindsAfterwards(): void
    {
        $first = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema);
        $second = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el');
        $english = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'en', $this->schema);

        self::assertTrue($first->wasCreated());
        self::assertFalse($second->wasCreated());
        self::assertTrue($english->wasCreated());
        self::assertSame($first->index()->id(), $second->index()->id());
        self::assertNotSame($first->index()->id(), $english->index()->id());
        self::assertSame($first->index()->id(), $this->instafind->indexId('nikos', 'el'));
        self::assertNull($this->instafind->indexId('maria', 'el'));

        $index = $this->api->index($first->index()->id());
        self::assertSame('nikos / el', $index->name());
        self::assertTrue($index->isActive());
        self::assertTrue($index->isDevelopment());
        $development = $index->development();
        self::assertNotNull($development);
        self::assertSame(DevelopmentInfo::SETUP_DEFAULTS, $development->setup());
        self::assertNull($development->baseIndexId());
        self::assertSame(20000, $development->productLimit());
        self::assertSame(['sku', 'title', 'brand', 'price', 'tags'], array_map(static fn($f): string => $f->fieldId(), $index->fieldDefinitions()));
        self::assertCount(2, $this->api->developmentIndexes(self::WEBSITE));
    }

    public function testEnsureWithoutASchemaNeedsAProductionIndex(): void
    {
        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el');
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame('production_index_not_found', $e->errorCode());
        }

        $this->instafind->withProductionIndex('el', $this->schema);
        $index = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el')->index();

        $development = $index->development();
        self::assertNotNull($development);
        self::assertSame(DevelopmentInfo::SETUP_PRODUCTION, $development->setup());
        self::assertNotNull($development->baseIndexId());
        self::assertNotNull($development->settingsCopiedAt());
        self::assertCount(5, $index->fieldDefinitions());
    }

    public function testEnsureRefusesAnotherWebsiteAndABaseThatIsNotProduction(): void
    {
        try {
            $this->api->ensureDevelopmentIndex('other-website', 'nikos', 'el', $this->schema);
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame(404, $e->status());
        }

        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema, 'not-a-base');
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame(422, $e->status());
        }
    }

    public function testTheLimitCountsDevelopmentNames(): void
    {
        $this->use(new InMemoryInstafind(devNameLimit: 2));
        $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema);
        $this->api->ensureDevelopmentIndex(self::WEBSITE, 'staging', 'el', $this->schema);
        // A name with an index may add a language.
        $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'en', $this->schema);

        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, 'maria', 'el', $this->schema);
            self::fail('No exception');
        } catch (DevelopmentIndexLimitException $e) {
            self::assertSame(2, $e->limit());
            self::assertSame(['nikos', 'staging'], $e->devNames());
            self::assertCount(3, $e->existing());
            self::assertNotNull($e->existing()[0]->expiresAt());
        }

        // Deleting a name's indexes frees its place.
        $this->api->deleteDevelopmentIndex((string) $this->instafind->indexId('staging', 'el'));
        self::assertTrue($this->api->ensureDevelopmentIndex(self::WEBSITE, 'maria', 'el', $this->schema)->wasCreated());
    }

    public function testDelete(): void
    {
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema)->index()->id();
        $this->api->upsertProducts($id, [['sku' => '1', 'title' => 'Shoe']]);

        $this->api->deleteDevelopmentIndex($id);

        self::assertSame([], $this->api->developmentIndexes(self::WEBSITE));
        self::assertSame([], $this->instafind->documents($id));
        $this->expectException(IndexNotFoundException::class);
        $this->api->index($id);
    }

    public function testFields(): void
    {
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema)->index()->id();

        $field = $this->api->addField($id, 'colour', FieldType::Color);

        self::assertSame('colour', $field->fieldId());
        self::assertSame(FieldType::Color, $field->fieldType());
        self::assertCount(6, $this->api->fieldDefinitions($id));
        try {
            $this->api->addField($id, 'colour', FieldType::Color);
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame(422, $e->status());
        }
    }

    public function testRefreshAddsProductionsFieldsAndKeepsTheIndexsOwn(): void
    {
        $this->instafind->withProductionIndex('el', IndexSchema::fromFields(['sku' => FieldType::Identifier, 'title' => FieldType::Title]));
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el')->index()->id();
        $this->api->addField($id, 'local', FieldType::Attribute);
        $this->instafind->withProductionIndex('el', IndexSchema::fromFields(['sku' => FieldType::Identifier, 'title' => FieldType::Title, 'brand' => FieldType::Brand]));

        $result = $this->api->refreshDevelopmentIndex($id);

        self::assertSame(['brand'], $result->fieldsAdded());
        self::assertTrue($result->reindexRecommended());
        self::assertSame(['sku', 'title', 'local', 'brand'], array_map(static fn($f): string => $f->fieldId(), $result->index()->fieldDefinitions()));
        self::assertFalse($this->api->refreshDevelopmentIndex($id)->reindexRecommended());
    }

    public function testRefreshRefusesAChangedTypeWithOrWithoutProducts(): void
    {
        $this->instafind->withProductionIndex('el', IndexSchema::fromFields(['sku' => FieldType::Identifier, 'size' => FieldType::Attribute]));
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el')->index()->id();
        $this->instafind->withProductionIndex('el', IndexSchema::fromFields(['sku' => FieldType::Identifier, 'size' => FieldType::Size]));
        $this->api->upsertProducts($id, [['sku' => '1', 'size' => 'XL']]);

        try {
            $this->api->refreshDevelopmentIndex($id);
            self::fail('No exception');
        } catch (SchemaChangedException $e) {
            self::assertSame('size', $e->differences()[0]->fieldId());
            self::assertSame('size', $e->differences()[0]->productionType());
            self::assertSame('attribute', $e->differences()[0]->developmentType());
        }

        // Without products too; nothing changes.
        $this->api->deleteProducts($id, ['1']);
        try {
            $this->api->refreshDevelopmentIndex($id);
            self::fail('No exception');
        } catch (SchemaChangedException $e) {
            self::assertSame('size', $e->differences()[0]->fieldId());
        }
        self::assertSame('attribute', $this->api->fieldDefinitions($id)[1]->type());
    }

    public function testRefreshWithoutAProductionIndex(): void
    {
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema)->index()->id();

        try {
            $this->api->refreshDevelopmentIndex($id);
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame(409, $e->status());
            self::assertSame('production_index_not_found', $e->errorCode());
        }
    }

    public function testProductsAreWrittenStoredAndDeleted(): void
    {
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema)->index()->id();

        $write = $this->api->upsertProducts($id, [['sku' => 'b', 'title' => 'Blue shoe'], ['sku' => 'a', 'title' => 'Red shoe'], ['title' => 'No sku']]);
        self::assertSame(2, $write->successful());
        self::assertSame(1, $write->failed());
        self::assertSame('b', $write->results()[0]->id());

        $this->api->upsertProduct($id, '7', ['title' => 'Hat']);
        self::assertSame(['b', 'a', 7], array_keys($this->instafind->documents($id)));
        self::assertSame(['title' => 'Hat', 'sku' => '7'], $this->instafind->documents($id)[7]);

        self::assertSame(3, $this->api->countProducts($id));
        $page = $this->api->storedProducts($id, 1, 2);
        self::assertSame(3, $page->total());
        self::assertSame(2, $page->totalPages());
        self::assertSame('Blue shoe', $page->products()[0]->title());
        self::assertSame(['a'], array_map(static fn($p): string => $p->productId(), $this->api->storedProducts($id, 1, 10, 'red')->products()));
        self::assertSame('Red shoe', $this->api->storedProduct($id, 'a')?->rawData()['title'] ?? null);
        self::assertNull($this->api->storedProduct($id, 'missing'));

        $ids = iterator_to_array($this->api->eachStoredProductId($id, 2), false);
        self::assertSame(['7', 'a', 'b'], array_map(static fn($i): string => $i->productId(), $ids));

        // A write again is a new revision.
        $this->api->upsertProducts($id, [['sku' => 'a', 'title' => 'Red shoe 2']]);
        self::assertSame(2, $this->api->storedProductIds($id)->ids()[1]->revision());

        $this->api->deleteProduct($id, 'b');
        $this->api->deleteProduct($id, 'never');
        $deleted = $this->api->deleteProducts($id, ['a', 7, 'never']);
        self::assertSame(3, $deleted->successful());
        self::assertSame([], $this->instafind->documents($id));
    }

    public function testTheProductLimitRefusesNewProductsWhole(): void
    {
        $this->use(new InMemoryInstafind(productLimit: 2));
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema)->index()->id();
        $this->api->upsertProducts($id, [['sku' => '1'], ['sku' => '2']]);

        try {
            $this->api->upsertProducts($id, [['sku' => '2', 'title' => 'Updated'], ['sku' => '3']]);
            self::fail('No exception');
        } catch (ProductLimitReachedException $e) {
            self::assertSame(2, $e->limit());
            self::assertSame(2, $e->stored());
        }
        self::assertSame([1, 2], array_keys($this->instafind->documents($id)));
        self::assertArrayNotHasKey('title', $this->instafind->documents($id)[2]);

        // Updates of stored products pass.
        $this->api->upsertProducts($id, [['sku' => '2', 'title' => 'Updated']]);
        self::assertSame('Updated', $this->instafind->documents($id)[2]['title']);
    }

    public function testSearch(): void
    {
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema)->index()->id();
        $this->api->upsertProducts($id, [
            ['sku' => '1', 'title' => 'Red running shoe', 'brand' => 'Asics', 'price' => 90, 'tags' => ['sale', 'new']],
            ['sku' => '2', 'title' => 'Blue trail SHOE', 'brand' => 'Nike', 'price' => 120],
            ['sku' => '3', 'title' => 'Wool hat', 'brand' => 'Asics', 'price' => 20, 'tags' => ['sale']],
        ]);

        $result = $this->public->search($id, SearchQuery::text('Shoe'));
        self::assertSame(2, $result->total());
        self::assertSame(['1', '2'], array_map(static fn($h): ?string => $h->id(), $result->hits()));
        self::assertSame('Asics', $result->hits()[0]->source()['brand']);

        self::assertSame(['3'], self::ids($this->public->search($id, SearchQuery::text('hat'))));
        self::assertSame(['1', '3'], self::ids($this->public->search($id, SearchQuery::text()->filter('brand', ['Asics']))));
        self::assertSame(['3'], self::ids($this->public->search($id, SearchQuery::text()->filter('brand', ['Asics'])->range('price', null, 50))));
        self::assertSame(['1', '3'], self::ids($this->public->search($id, SearchQuery::text()->filter('tags', ['sale']))));
        self::assertSame(['2', '1', '3'], self::ids($this->public->search($id, SearchQuery::text()->sort('price', SortOrder::Desc))));

        $paged = $this->public->search($id, SearchQuery::text()->limit(2)->page(2));
        self::assertSame(3, $paged->total());
        self::assertSame(['3'], self::ids($paged));

        $ignored = $this->public->search($id, SearchQuery::text()->filter('colour', ['red']));
        self::assertSame(3, $ignored->total());
        self::assertSame('colour', $ignored->ignoredFilters()[0]->param());

        $many = $this->public->searchMany($id, ['a' => SearchQuery::text('wool'), 'b' => SearchQuery::text('nothing')]);
        self::assertSame(1, self::searchResult($many['a'])->total());
        self::assertSame(0, self::searchResult($many['b'])->total());

        $this->expectException(IndexNotFoundException::class);
        $this->public->search('missing', SearchQuery::text('x'));
    }

    public function testSearchBehaviorsStartAtTheTypeDefaults(): void
    {
        $schema = IndexSchema::fromFields(['sku' => FieldType::Identifier, 'title' => FieldType::Title, 'body' => FieldType::Description, 'price' => FieldType::Price]);
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $schema)->index()->id();

        $behaviors = $this->api->searchBehaviors($id);

        self::assertSame(['sku', 'title', 'body', 'price'], array_keys($behaviors->all()));
        self::assertSame(['body'], $behaviors->fallbackOnlyFields());
        self::assertSame(['searchable' => true, 'fallback_only' => true, 'fuzzy' => true, 'include_in_results' => false], array_intersect_key($behaviors->forField('body') ?? [], array_flip(['searchable', 'fallback_only', 'fuzzy', 'include_in_results'])));
        self::assertFalse(($behaviors->forField('title') ?? [])['fallback_only']);
        self::assertSame(['sku', 'title', 'body'], $behaviors->searchableFields());
        self::assertSame(['price'], $behaviors->rangeableFields());
        self::assertSame(['body'], $behaviors->longTextFields());
        self::assertSame(['sku', 'title', 'price'], $behaviors->sortableFields());
    }

    public function testFallbackOnlyIsWrittenAndKept(): void
    {
        $schema = IndexSchema::fromFields(['sku' => FieldType::Identifier, 'title' => FieldType::Title, 'body' => FieldType::Description, 'tags' => FieldType::Attribute]);
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $schema)->index()->id();
        $all = $this->api->searchBehaviors($id)->all();

        $all['body']['fallback_only'] = false;
        $all['tags']['fallback_only'] = true;
        $written = $this->api->putSearchBehaviors($id, $all);
        self::assertSame(['tags'], $written->fallbackOnlyFields());

        // Left out, it keeps what is stored.
        unset($all['tags']['fallback_only']);
        $all['title']['fuzzy'] = false;
        $this->api->putSearchBehaviors($id, $all);
        $read = $this->api->searchBehaviors($id);
        self::assertSame(['tags'], $read->fallbackOnlyFields());
        self::assertFalse(($read->forField('title') ?? [])['fuzzy']);

        // Switched off, a field is not searched, fallback-only or not.
        $all['tags']['searchable'] = false;
        self::assertSame([], $this->api->putSearchBehaviors($id, $all)->fallbackOnlyFields());
    }

    public function testPutSearchBehaviorsIsValidated(): void
    {
        $schema = IndexSchema::fromFields(['sku' => FieldType::Identifier, 'price' => FieldType::Price]);
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $schema)->index()->id();
        $all = $this->api->searchBehaviors($id)->all();

        $refused = [
            'missing field' => ['sku' => $all['sku']],
            'unknown field' => [...$all, 'colour' => $all['sku']],
            'unknown key' => [...$all, 'sku' => [...$all['sku'], 'when_searched' => 'fallback']],
            'not a bool' => [...$all, 'sku' => [...$all['sku'], 'fallback_only' => 'yes']],
            'missing key' => [...$all, 'sku' => array_diff_key($all['sku'], ['fuzzy' => true])],
            'boost too high' => [...$all, 'sku' => [...$all['sku'], 'exact_match_boost' => 101]],
            'type not searchable' => [...$all, 'price' => [...$all['price'], 'searchable' => true]],
        ];
        foreach ($refused as $case => $behaviors) {
            try {
                $this->api->putSearchBehaviors($id, $behaviors);
                self::fail("$case was accepted");
            } catch (ApiException $e) {
                self::assertSame(422, $e->status(), $case);
            }
        }
        self::assertSame($all, $this->api->searchBehaviors($id)->all());
    }

    public function testSearchFollowsTheBehaviors(): void
    {
        $schema = IndexSchema::fromFields(['sku' => FieldType::Identifier, 'title' => FieldType::Title, 'body' => FieldType::Description, 'url' => FieldType::Url]);
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $schema)->index()->id();
        $this->api->upsertProducts($id, [
            ['sku' => '1', 'title' => 'Red shoe', 'body' => 'Leather upper, rubber sole.', 'url' => 'https://shop.test/red-shoe'],
            ['sku' => '2', 'title' => 'Rubber boot', 'body' => 'Waterproof boot for rain.', 'url' => 'https://shop.test/boot'],
            ['sku' => '3', 'title' => 'Wool hat', 'body' => 'Warm wool, hand knitted.', 'url' => 'https://shop.test/hat'],
        ]);

        // The title matches: the description, fallback-only, is not searched.
        self::assertSame(['2'], self::ids($this->public->search($id, SearchQuery::text('rubber'))));
        // Nothing else matches: the description is, on whole words.
        self::assertSame(['1'], self::ids($this->public->search($id, SearchQuery::text('leather sole'))));
        self::assertSame([], self::ids($this->public->search($id, SearchQuery::text('leath'))));
        // In the fallback, words may be found in different fields.
        self::assertSame(['1'], self::ids($this->public->search($id, SearchQuery::text('red leather'))));
        self::assertSame([], self::ids($this->public->search($id, SearchQuery::text('red waterproof'))));
        // The fallback keeps the filters.
        self::assertSame([], self::ids($this->public->search($id, SearchQuery::text('leather')->filter('sku', ['3']))));
        // A field that is not searchable is never searched.
        self::assertSame([], self::ids($this->public->search($id, SearchQuery::text('shop.test'))));

        $all = $this->api->searchBehaviors($id)->all();
        $all['body']['fallback_only'] = false;
        $this->api->putSearchBehaviors($id, $all);
        self::assertSame(['1', '2'], self::ids($this->public->search($id, SearchQuery::text('rubber'))));
        self::assertSame(['1'], self::ids($this->public->search($id, SearchQuery::text('leath'))));
    }

    public function testAProductWithAnUndeclaredFieldIsRejectedInsideThe200(): void
    {
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema)->index()->id();

        $write = $this->api->upsertProducts($id, [['sku' => '1', 'title' => 'Shoe'], ['sku' => '2', 'colour' => 'red', 'size' => 'XL']]);

        self::assertSame(1, $write->successful());
        self::assertSame(1, $write->failed());
        self::assertSame('2', $write->errors()[0]->id());
        self::assertSame('unknown_field: colour', $write->errors()[0]->reason());
        self::assertSame(['1'], array_map('strval', array_keys($this->instafind->documents($id))));

        $single = $this->api->upsertProduct($id, '3', ['colour' => 'red']);
        self::assertSame('unknown_field: colour', $single->errors()[0]->reason());
    }

    public function testTheDevNameLimitIsThreeByDefaultAndNullTurnsItOff(): void
    {
        foreach (['a', 'b', 'c'] as $name) {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, $name, 'el', $this->schema);
        }
        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, 'd', 'el', $this->schema);
            self::fail('No exception');
        } catch (DevelopmentIndexLimitException $e) {
            self::assertSame(3, $e->limit());
        }

        $this->use(new InMemoryInstafind(devNameLimit: null));
        foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, $name, 'el', $this->schema);
        }
        self::assertCount(5, $this->api->developmentIndexes(self::WEBSITE));
    }

    public function testSearchReadsParametersAsTheApiDoes(): void
    {
        $schema = IndexSchema::fromFields(['sku' => FieldType::Identifier, 'title' => FieldType::Title, 'a-b' => FieldType::Attribute, 'name' => FieldType::Attribute]);
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $schema)->index()->id();
        $this->api->upsertProducts($id, [['sku' => '1', 'a-b' => 'x', 'name' => 'one'], ['sku' => '2', 'a-b' => 'y', 'name' => 'two']]);

        self::assertSame(['2'], self::ids($this->public->search($id, SearchQuery::text()->filter('a-b', ['y']))));

        // `name` filters like any declared field; the reserved names never do.
        $named = $this->public->search($id, SearchQuery::text()->param('name', 'one'));
        self::assertSame(['1'], self::ids($named));
        $reserved = $this->public->search($id, SearchQuery::text()->param('strict', '0')->param('category_matches', 2));
        self::assertSame(2, $reserved->total());
        self::assertSame([], $reserved->ignoredFilters());

        // As in PHP's request parsing, a dot in a top-level name becomes `_`.
        $dotted = $this->public->search($id, SearchQuery::text()->param('a.b', ['y']));
        self::assertSame(2, $dotted->total());
        self::assertSame('a_b', $dotted->ignoredFilters()[0]->param());
    }

    public function testABaseThatIsNotProductionIsAnInvalidBaseIndex(): void
    {
        $this->instafind->withProductionIndex('el', $this->schema);

        try {
            $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', null, 'not-production');
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame(422, $e->status());
            self::assertSame('invalid_base_index', $e->errorCode());
        }
    }

    public function testAProductionIndexIsNotThereForTheDevelopmentKey(): void
    {
        $this->instafind->withProductionIndex('el', $this->schema);
        $productionId = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el')->index()->development()?->baseIndexId();
        self::assertNotNull($productionId);

        foreach ([fn() => $this->api->refreshDevelopmentIndex($productionId), fn() => $this->api->deleteDevelopmentIndex($productionId), fn() => $this->api->index($productionId)] as $call) {
            try {
                $call();
                self::fail('No exception');
            } catch (IndexNotFoundException $e) {
                self::assertSame(404, $e->status());
            }
        }
    }

    public function testRefreshRefusesAnIdentifierUnderAnotherFieldId(): void
    {
        $this->instafind->withProductionIndex('el', IndexSchema::fromFields(['code' => FieldType::Identifier, 'title' => FieldType::Title]));
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el')->index()->id();
        $this->instafind->withProductionIndex('el', IndexSchema::fromFields(['sku' => FieldType::Identifier, 'title' => FieldType::Title]));

        try {
            $this->api->refreshDevelopmentIndex($id);
            self::fail('No exception');
        } catch (SchemaChangedException $e) {
            // Even without products: an index has one identifier.
            self::assertSame('sku', $e->differences()[0]->fieldId());
            self::assertSame('identifier', $e->differences()[0]->productionType());
            self::assertNull($e->differences()[0]->developmentType());
        }
        self::assertSame(['code', 'title'], array_map(static fn($f): string => $f->fieldId(), $this->api->fieldDefinitions($id)));
    }

    public function testADuplicateIdRefusesTheWholeWrite(): void
    {
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema)->index()->id();

        try {
            $this->api->upsertProducts($id, [['sku' => '1'], ['sku' => '2'], ['sku' => ' 1']]);
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame(422, $e->status());
            self::assertSame('duplicate_product_ids', $e->errorCode());
        }
        self::assertSame([], $this->instafind->documents($id));
    }

    public function testUnknownRoutesAnswer404(): void
    {
        $id = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema)->index()->id();

        try {
            $this->api->summary($id);
            self::fail('No exception');
        } catch (ApiException $e) {
            self::assertSame('route_not_supported', $e->errorCode());
            self::assertStringContainsString('/summary', $e->getMessage());
        }
    }

    public function testRequestsAreRecordedAndDatesFollowTheClock(): void
    {
        $clock = new FakeClock(1_765_443_600);
        $this->use(new InMemoryInstafind(clock: $clock));
        $index = $this->api->ensureDevelopmentIndex(self::WEBSITE, 'nikos', 'el', $this->schema)->index();

        self::assertSame('2025-12-11 09:00:00', $index->createdAt()?->format('Y-m-d H:i:s'));
        self::assertSame('2026-01-10', $index->development()?->expiresAt()?->format('Y-m-d'));
        $clock->advance(86400);
        self::assertSame('2025-12-12', $this->api->index($index->id())->development()?->lastUsedAt()?->format('Y-m-d'));
        self::assertSame(['PUT', 'GET'], array_map(static fn($r): string => $r->method(), $this->instafind->requests()));
    }

    private function use(InMemoryInstafind $instafind): void
    {
        $this->instafind = $instafind;
        $options = new ClientOptions(transport: $instafind, sleeper: new RecordingSleeper());
        $this->api = new IntegrationApi('https://instafind.test', new StaticKey('ifd_test'), $options);
        $this->public = new PublicApi('https://instafind.test', $options);
    }

    /**
     * @return list<string|null>
     */
    private static function ids(\Instafind\Sdk\Search\SearchResult $result): array
    {
        return array_map(static fn($h): ?string => $h->id(), $result->hits());
    }

    private static function searchResult(mixed $result): \Instafind\Sdk\Search\SearchResult
    {
        self::assertInstanceOf(\Instafind\Sdk\Search\SearchResult::class, $result);

        return $result;
    }
}
