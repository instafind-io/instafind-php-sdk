<?php

declare(strict_types=1);

namespace Instafind\Sdk\Integration;

use Instafind\Sdk\IntegrationApi;
use Instafind\Sdk\Support\Data;

/**
 * One page of the product ids an index holds, ordered by id in byte order.
 * Live products only, including ones a preprocessor filtered and ones not
 * yet searchable. Pass {@see self::nextAfter()} as `after` for the next page,
 * or walk them all with {@see IntegrationApi::eachStoredProductId()}.
 */
final class StoredProductIdsPage
{
    /**
     * @internal
     *
     * @param array<string, mixed> $raw `{data, meta}`
     */
    public function __construct(private readonly array $raw) {}

    /**
     * @return list<StoredProductId>
     */
    public function ids(): array
    {
        return array_map(static fn(array $p): StoredProductId => new StoredProductId($p), Data::maps($this->raw, 'data'));
    }

    public function limit(): int
    {
        return Data::int(Data::map($this->raw, 'meta'), 'limit');
    }

    public function hasMore(): bool
    {
        return Data::bool(Data::map($this->raw, 'meta'), 'has_more');
    }

    /** The cursor of the next page, null on the last one. */
    public function nextAfter(): ?string
    {
        return $this->hasMore() ? Data::stringOrNull(Data::map($this->raw, 'meta'), 'next_after') : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }
}
