<?php

declare(strict_types=1);

namespace Instafind\Sdk\Integration;

use Instafind\Sdk\Support\Data;

/**
 * The answer of {@see \Instafind\Sdk\IntegrationApi::ensureDevelopmentIndex()}:
 * the index, and whether this call created it.
 */
final class DevelopmentIndexResult
{
    /**
     * @internal
     *
     * @param array<string, mixed> $raw the whole answer: `data` and `created`
     */
    public function __construct(private readonly array $raw) {}

    public function index(): SearchIndex
    {
        return new SearchIndex(Data::map($this->raw, 'data'));
    }

    /**
     * True when this call created the index, false when it existed. False can
     * also follow a repeated request whose first answer was lost: that first
     * request created it. To decide whether to load products, check
     * `index()->development()?->productCount() === 0` instead.
     */
    public function wasCreated(): bool
    {
        return Data::bool($this->raw, 'created');
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }
}
