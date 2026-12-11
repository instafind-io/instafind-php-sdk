<?php

declare(strict_types=1);

namespace Instafind\Sdk\Integration;

use Instafind\Sdk\Support\Data;

/**
 * What makes an index a development index: whose it is, which production
 * index its setup was copied from, and when it expires
 * ({@see SearchIndex::development()}).
 */
final class DevelopmentInfo
{
    /** The setup was copied from a production index. */
    public const SETUP_PRODUCTION = 'production';

    /** No production index existed: the index was built from the fields sent. */
    public const SETUP_DEFAULTS = 'defaults';

    /**
     * @internal
     *
     * @param array<string, mixed> $raw the index's `development`
     */
    public function __construct(private readonly array $raw) {}

    /** The development name: a developer (`nikos`) or a server (`staging`). */
    public function devName(): string
    {
        return Data::string($this->raw, 'dev_name');
    }

    /** The production index the setup comes from, null when it was built from fields. */
    public function baseIndexId(): ?string
    {
        return Data::stringOrNull($this->raw, 'base_index_id');
    }

    /** {@see self::SETUP_PRODUCTION} or {@see self::SETUP_DEFAULTS}. */
    public function setup(): string
    {
        return Data::string($this->raw, 'setup');
    }

    public function settingsCopiedAt(): ?\DateTimeImmutable
    {
        return Data::date($this->raw, 'settings_copied_at');
    }

    /** When a key last used it; Instafind records this at most once an hour. */
    public function lastUsedAt(): ?\DateTimeImmutable
    {
        return Data::date($this->raw, 'last_used_at');
    }

    /** When Instafind deletes it unless it is used before then. */
    public function expiresAt(): ?\DateTimeImmutable
    {
        return Data::date($this->raw, 'expires_at');
    }

    /** The stored products, null when Instafind's product store did not answer. */
    public function productCount(): ?int
    {
        return Data::intOrNull($this->raw, 'product_count');
    }

    /** The most products it may hold, null for no limit; a write above it is refused whole. */
    public function productLimit(): ?int
    {
        return Data::intOrNull($this->raw, 'product_limit');
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }
}
