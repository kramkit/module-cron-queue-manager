<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Replay;

/**
 * Safe metadata for one failed native DB queue delivery.
 */
class Target
{
    /**
     * @param int $statusId
     * @param int $messageId
     * @param string $queue
     * @param string $topic
     * @param string $failedAt
     */
    public function __construct(
        public readonly int $statusId,
        public readonly int $messageId,
        public readonly string $queue,
        public readonly string $topic,
        public readonly string $failedAt
    ) {
    }
}
