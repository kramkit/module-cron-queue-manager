<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Api;

/**
 * Read a merchant-owned completion ledger. Implementations must be local, bounded and read-only.
 */
interface CompletionEvidenceInterface
{
    /**
     * Return the UTC Unix time of the most recent verified downstream completion, or null if unknown.
     *
     * @param string $workflow
     * @param string $kind
     * @param string $subject
     * @param string|null $connection
     * @param string|null $scope
     * @return int|null
     */
    public function latest(
        string $workflow,
        string $kind,
        string $subject,
        ?string $connection,
        ?string $scope
    ): ?int;
}
