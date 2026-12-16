<?php

declare(strict_types=1);

namespace Instafind\Sdk\Integration;

use Instafind\Sdk\Support\Data;

/**
 * How each field of an index takes part in search: searchable, searched only
 * as a fallback, a filter, a range, returned in the hits, its boosts.
 *
 * `searchable` switches a field's text search on or off. `fallback_only`
 * applies only to a searchable field: when true, the field is searched only
 * when the other searchable fields find nothing, and then on whole words
 * without typos. A description field has it by default, every other type not.
 */
final class SearchBehaviors
{
    /**
     * @internal
     *
     * @param array<string, mixed> $raw `{data, meta}`
     */
    public function __construct(private readonly array $raw) {}

    /**
     * Per field id, its behaviour as the API names it (`searchable`,
     * `fallback_only`, `fuzzy`, `facet`, `range`, `include_in_results`,
     * `exact_match_boost`, `partial_match_boost`, `sort_label`,
     * `value_detection`, `sortable`, `latin_spelling`). The shape
     * {@see \Instafind\Sdk\IntegrationApi::putSearchBehaviors()} takes.
     *
     * @return array<string, array<string, mixed>>
     */
    public function all(): array
    {
        $out = [];
        // Not Data::map(): an index without fields answers `{}` or `[]`, and
        // field ids "0", "1", ... decode to a list.
        $data = $this->raw['data'] ?? null;
        foreach (is_array($data) ? $data : [] as $field => $behavior) {
            if (is_array($behavior)) {
                /** @var array<string, mixed> $behavior */
                $out[(string) $field] = $behavior;
            }
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function forField(string $fieldId): ?array
    {
        return $this->all()[$fieldId] ?? null;
    }

    /**
     * Fields whose type allows `searchable` (all but numbers, booleans, URLs
     * and images, and not waiting for a rebuild), whether it is on or not.
     * Which fields are searched is in {@see self::all()}.
     *
     * @return list<string>
     */
    public function searchableFields(): array
    {
        return Data::strings($this->meta(), 'searchable_fields');
    }

    /**
     * Long text fields (the description type): matched on whole words without
     * typos whether or not they are fallback-only, and fallback-only by
     * default.
     *
     * @return list<string>
     */
    public function longTextFields(): array
    {
        return Data::strings($this->meta(), 'long_text_fields');
    }

    /**
     * Fields that are searched only when the other searchable fields find
     * nothing: `searchable` and `fallback_only` both true.
     *
     * @return list<string>
     */
    public function fallbackOnlyFields(): array
    {
        $out = [];
        foreach ($this->all() as $field => $behavior) {
            if (self::fallbackOnly($behavior)) {
                // A field id "1" is an int key again here.
                $out[] = (string) $field;
            }
        }

        return $out;
    }

    /**
     * Whether a field is searched only as a fallback; false for a field that
     * is not searchable or that the index does not have.
     */
    public function isFallbackOnly(string $fieldId): bool
    {
        $behavior = $this->forField($fieldId);

        return $behavior !== null && self::fallbackOnly($behavior);
    }

    /**
     * @return list<string>
     */
    public function facetableFields(): array
    {
        return Data::strings($this->meta(), 'facetable_fields');
    }

    /**
     * @return list<string>
     */
    public function rangeableFields(): array
    {
        return Data::strings($this->meta(), 'rangeable_fields');
    }

    /**
     * @return list<string>
     */
    public function sortableFields(): array
    {
        return Data::strings($this->meta(), 'sortable_fields');
    }

    /**
     * Fields whose change waits for a rebuild of the index.
     *
     * @return list<string>
     */
    public function rebuildPendingFields(): array
    {
        return Data::strings($this->meta(), 'rebuild_pending_fields');
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }

    /**
     * @param array<string, mixed> $behavior
     */
    private static function fallbackOnly(array $behavior): bool
    {
        return ($behavior['searchable'] ?? false) === true && ($behavior['fallback_only'] ?? false) === true;
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(): array
    {
        return Data::map($this->raw, 'meta');
    }
}
