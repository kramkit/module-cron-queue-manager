<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Replay;

/**
 * Durable evidence supplied by an allowlisted handler.
 */
class Operation
{
    public const READY = 'ready';
    public const COMPLETED = 'completed';

    /**
     * @param string $id Stable, installation-wide, namespaced domain idempotency key
     * @param string $queue Original destination attested by the owning handler
     * @param string $topic Original topic attested by the owning handler
     * @param string $consumer Original consumer attested by the owning handler
     * @param string $state Confirmed domain state
     */
    public function __construct(
        public readonly string $id,
        public readonly string $queue,
        public readonly string $topic,
        public readonly string $consumer,
        public readonly string $state
    ) {
    }
}
