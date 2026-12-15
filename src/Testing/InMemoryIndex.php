<?php

declare(strict_types=1);

namespace Instafind\Sdk\Testing;

/**
 * One development index of {@see InMemoryInstafind}.
 *
 * @internal
 */
final class InMemoryIndex
{
    /** @var array<string, array{field_id: string, type: string, token: ?string, split_delimiter: ?string}> */
    public array $fields = [];

    /** @var array<string, array<string, mixed>> field id => its behaviour as last written; type defaults otherwise */
    public array $behaviors = [];

    /** @var array<array-key, array<string, mixed>> product id => document */
    public array $products = [];

    /** @var array<array-key, int> product id => revision */
    public array $revisions = [];

    public function __construct(
        public readonly string $id,
        public readonly string $devName,
        public readonly string $langcode,
        public ?string $baseIndexId,
        public readonly int $createdAt,
        public ?int $settingsCopiedAt,
        public int $lastUsedAt,
    ) {}
}
