<?php

declare(strict_types=1);

namespace Instafind\Sdk\Integration;

use Instafind\Sdk\Support\Data;

/**
 * A field whose type differs between production and a development index that
 * holds products ({@see \Instafind\Sdk\Exception\SchemaChangedException::differences()}).
 */
final class SchemaDifference
{
    /**
     * @internal
     *
     * @param array<string, mixed> $raw
     */
    public function __construct(private readonly array $raw) {}

    public function fieldId(): string
    {
        return Data::string($this->raw, 'field_id');
    }

    /** The field's type on production. */
    public function productionType(): ?string
    {
        return Data::stringOrNull($this->raw, 'production_type');
    }

    /**
     * The field's type on the development index, null when the index lacks
     * the field: production has its identifier or title under this field id,
     * the index under another one.
     */
    public function developmentType(): ?string
    {
        return Data::stringOrNull($this->raw, 'development_type');
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }
}
