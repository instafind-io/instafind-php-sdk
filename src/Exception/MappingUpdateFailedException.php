<?php

declare(strict_types=1);

namespace Instafind\Sdk\Exception;

use Instafind\Sdk\Support\Data;

/**
 * The search backend refused a field (503 `mapping_update_failed`). The SDK
 * repeats it like any 503 and throws it once its retries are spent.
 *
 * On a field edit nothing was saved. On a refresh of a development index the
 * fields in {@see self::fieldsAdded()} were added and production's rules and
 * settings were not copied: run the refresh again (it adds only what is
 * missing), then write the products again.
 */
class MappingUpdateFailedException extends ApiException
{
    /** The field the search backend refused, null when the API did not say. */
    public function fieldId(): ?string
    {
        return Data::stringOrNull($this->decodedBody() ?? [], 'field_id');
    }

    /**
     * Fields this answer's refresh added before the failure. An earlier
     * attempt the SDK repeated may have added others.
     *
     * @return list<string>
     */
    public function fieldsAdded(): array
    {
        return Data::strings($this->decodedBody() ?? [], 'fields_added');
    }
}
