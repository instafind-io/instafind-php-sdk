<?php

declare(strict_types=1);

namespace Instafind\Sdk\Exception;

use Instafind\Sdk\Support\Data;

/**
 * A write would take a development index above its product limit (422
 * `product_limit_reached`). The whole request was refused: nothing of it was
 * stored. Updates of products the index holds and deletes always pass.
 */
class ProductLimitReachedException extends ApiException
{
    /** The most products the index may hold. */
    public function limit(): int
    {
        return Data::int($this->decodedBody() ?? [], 'limit');
    }

    /** How many products it holds. */
    public function stored(): int
    {
        return Data::int($this->decodedBody() ?? [], 'stored');
    }
}
