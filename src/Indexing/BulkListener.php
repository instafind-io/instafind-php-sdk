<?php

declare(strict_types=1);

namespace Instafind\Sdk\Indexing;

use Instafind\Sdk\Exception\InstafindException;

/**
 * Watches a {@see BulkLoader} run or a bulk delete
 * ({@see \Instafind\Sdk\IntegrationApi::deleteProducts()}): for progress
 * output, and to decide what a refused batch means. Without one, the first
 * refusal is thrown (what an incremental write in a queue wants); a long
 * catalogue load or reconcile reports the batch and carries on. For a
 * delete, a batch is one request of up to 500 ids.
 */
interface BulkListener
{
    /**
     * @param int        $documents the batch's size (products, or ids for a delete)
     * @param BulkResult $running   the tally so far
     */
    public function batchLoaded(int $documents, BulkResult $running): void;

    /**
     * @return bool true to carry on with the next batch, false to throw `$failure`
     */
    public function batchFailed(int $documents, InstafindException $failure): bool;
}
