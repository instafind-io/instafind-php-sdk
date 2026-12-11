<?php

declare(strict_types=1);

namespace Instafind\Sdk\Exception;

use Instafind\Sdk\Integration\DevelopmentIndexSlot;
use Instafind\Sdk\Support\Data;

/**
 * The website already has as many development names as it may (409
 * `development_index_limit_reached`). The limit counts names, not indexes: a
 * name that has an index in one language may always add another language.
 * Delete the indexes of a name in {@see self::existing()} to free its place.
 */
class DevelopmentIndexLimitException extends ApiException
{
    /** How many development names the website may have. */
    public function limit(): int
    {
        return Data::int($this->decodedBody() ?? [], 'limit');
    }

    /**
     * The development indexes that take the places.
     *
     * @return list<DevelopmentIndexSlot>
     */
    public function existing(): array
    {
        return array_map(static fn(array $slot): DevelopmentIndexSlot => new DevelopmentIndexSlot($slot), Data::maps($this->decodedBody() ?? [], 'existing'));
    }

    /**
     * The development names that take the places, in the order Instafind
     * listed them.
     *
     * @return list<string>
     */
    public function devNames(): array
    {
        $names = Data::strings($this->decodedBody() ?? [], 'dev_names');
        if ($names === []) {
            $names = array_map(static fn(DevelopmentIndexSlot $slot): string => $slot->devName(), $this->existing());
        }

        return array_values(array_unique(array_filter($names, static fn(string $name): bool => $name !== '')));
    }
}
