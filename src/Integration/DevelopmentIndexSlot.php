<?php

declare(strict_types=1);

namespace Instafind\Sdk\Integration;

use Instafind\Sdk\Support\Data;

/**
 * One development index that already takes a place, as a refusal at the
 * limit lists them ({@see \Instafind\Sdk\Exception\DevelopmentIndexLimitException::existing()}).
 */
final class DevelopmentIndexSlot
{
    /**
     * @internal
     *
     * @param array<string, mixed> $raw
     */
    public function __construct(private readonly array $raw) {}

    public function id(): string
    {
        return Data::string($this->raw, 'id');
    }

    public function devName(): string
    {
        return Data::string($this->raw, 'dev_name');
    }

    public function langcode(): ?string
    {
        return Data::stringOrNull($this->raw, 'langcode');
    }

    public function expiresAt(): ?\DateTimeImmutable
    {
        return Data::date($this->raw, 'expires_at');
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }
}
