<?php

declare(strict_types=1);

namespace Instafind\Sdk\Integration;

use Instafind\Sdk\Support\Data;

/**
 * The answer of {@see \Instafind\Sdk\IntegrationApi::refreshDevelopmentIndex()}:
 * the index with production's setup copied again.
 */
final class SettingsRefreshResult
{
    /**
     * @internal
     *
     * @param array<string, mixed> $raw the whole answer
     */
    public function __construct(private readonly array $raw) {}

    public function index(): SearchIndex
    {
        return new SearchIndex(Data::map($this->raw, 'data'));
    }

    /**
     * What was copied, per part: `merchandising_rules` => 12, `campaigns` => 1 …
     *
     * @return array<string, int>
     */
    public function copied(): array
    {
        $out = [];
        foreach (Data::map($this->raw, 'copied') as $part => $count) {
            if (is_int($count) || is_float($count) || (is_string($count) && is_numeric($count))) {
                $out[$part] = (int) $count;
            }
        }

        return $out;
    }

    /**
     * Fields production has that the index lacked, now added, including those
     * an attempt the SDK repeated after `mapping_update_failed` added.
     *
     * @return list<string>
     */
    public function fieldsAdded(): array
    {
        return Data::strings($this->raw, 'fields_added');
    }

    /**
     * Whether the products should be written again: preprocessors, the price
     * format or the fields changed, and stored products were shaped with the
     * old ones.
     */
    public function reindexRecommended(): bool
    {
        return Data::bool($this->raw, 'reindex_recommended');
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }
}
