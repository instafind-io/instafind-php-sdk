<?php

declare(strict_types=1);

namespace Instafind\Sdk\Exception;

use Instafind\Sdk\Integration\SchemaDifference;
use Instafind\Sdk\Support\Data;

/**
 * A refresh of a development index found fields whose type differs from
 * production's, or production's identifier or title under another field id
 * (409 `schema_changed`). Nothing was changed beyond {@see self::fieldsAdded()}:
 * delete the index and ensure it again, then write the products.
 */
class SchemaChangedException extends ApiException
{
    /**
     * @return list<SchemaDifference>
     */
    public function differences(): array
    {
        return array_map(static fn(array $d): SchemaDifference => new SchemaDifference($d), Data::maps($this->decodedBody() ?? [], 'differences'));
    }

    /**
     * Fields the refresh had added before it found the difference: the only
     * change it made.
     *
     * @return list<string>
     */
    public function fieldsAdded(): array
    {
        return Data::strings($this->decodedBody() ?? [], 'fields_added');
    }
}
