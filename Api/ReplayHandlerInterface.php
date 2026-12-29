<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Api;

use KramKit\CronQueueManager\Model\Replay\Operation;
use KramKit\CronQueueManager\Model\Replay\Target;

/**
 * A reviewed adapter for a single handler-owned database queue workflow.
 *
 * @api
 */
interface ReplayHandlerInterface
{
    /**
     * Resolve authoritative operation evidence from the native message ID and current domain state.
     *
     * Return ready only when the original route and identity match, the domain can prove that no effect occurred
     * and the operation is eligible to run. Return completed only when durable evidence proves the exact effect
     * for this operation. Unknown, partial, or conflicting evidence makes the operation ineligible.
     * A locked inspection must acquire the same domain lock used by the normal consumer.
     *
     * @param Target $target
     * @param bool $forUpdate
     * @return Operation|null
     */
    public function inspect(Target $target, bool $forUpdate): ?Operation;

    /**
     * Complete the original operation once using its permanent domain idempotency key.
     *
     * Use only transactional writes on Magento's default database connection inside the caller's transaction.
     * This entry point must be guarded by the same domain lock and idempotency controls as the native consumer.
     * It must not publish a message, mutate queue status, manage the transaction, or perform external effects.
     *
     * @param Target $target
     * @param Operation $operation
     * @return void
     */
    public function replay(Target $target, Operation $operation): void;
}
