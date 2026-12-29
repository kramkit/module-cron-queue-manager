<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Broker;

use Magento\Framework\App\ResourceConnection;

class SnapshotStore
{
    private const TABLE = 'kramkit_cron_broker_snapshot';

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Fetch latest observations for the allowlisted identities using one indexed query.
     *
     * @param list<string> $ids
     * @return array
     */
    public function load(array $ids): array
    {
        if (!$ids) {
            return [];
        }
        $connection = $this->resource->getConnection();
        return $connection->fetchAssoc(
            $connection->select()->from($this->resource->getTableName(self::TABLE))->where('target_id IN (?)', $ids)
        );
    }

    /**
     * Record an attempt, preserving the last observation on failure against the same management source.
     *
     * @param Target $target
     * @param int $now
     * @param array|null $signals
     * @param string|null $failure
     * @param array $previous
     * @return array
     */
    public function save(
        #[\SensitiveParameter] Target $target,
        int $now,
        ?array $signals,
        ?string $failure,
        array $previous
    ): array {
        if (($previous['source_id'] ?? null) !== $target->source) {
            $previous = [];
        }
        $row = [
            'target_id' => $target->id,
            'source_id' => $target->source,
            'attempted_at' => $now,
            'observed_at' => $signals !== null ? $now : ($previous['observed_at'] ?? null),
            'last_failure' => $failure,
            'signals' => $signals !== null ? json_encode($signals, JSON_THROW_ON_ERROR) :
                ($previous['signals'] ?? null),
        ];
        $this->resource->getConnection()->insertOnDuplicate(
            $this->resource->getTableName(self::TABLE),
            $row,
            ['source_id', 'attempted_at', 'observed_at', 'last_failure', 'signals']
        );
        return $row;
    }
}
