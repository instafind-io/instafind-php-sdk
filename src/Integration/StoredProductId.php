<?php

declare(strict_types=1);

namespace Instafind\Sdk\Integration;

use Instafind\Sdk\Support\Data;

/**
 * One product id an index holds, with the revision of its last write.
 */
final class StoredProductId
{
    /**
     * @internal
     *
     * @param array<string, mixed> $raw
     */
    public function __construct(private readonly array $raw) {}

    public function productId(): string
    {
        return Data::string($this->raw, 'product_uid');
    }

    /** Grows with every write of the product. */
    public function revision(): int
    {
        return Data::int($this->raw, 'revision');
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }
}
