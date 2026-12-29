<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Schedule;

use Magento\Cron\Model\Schedule;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Sql\Expression as SqlExpression;

class Repository
{
    public const PENDING_LIMIT = 250;
    private const POLICY = 'kramkit_cron_schedule_policy';
    private const ACTION = 'kramkit_cron_schedule_action';

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Get the connection shared by the schedule and audit writes.
     *
     * @return AdapterInterface
     */
    public function connection(): AdapterInterface
    {
        return $this->resource->getConnection();
    }

    /**
     * Read a policy each time so independently running workers observe committed changes.
     *
     * @param string $code
     * @param bool $lock
     * @return array|null
     */
    public function policy(string $code, bool $lock = false): ?array
    {
        $connection = $this->connection();
        $select = $connection->select()->from($this->resource->getTableName(self::POLICY))
            ->where('job_code = ?', $code)->forUpdate($lock);
        return $connection->fetchRow($select) ?: null;
    }

    /**
     * Distinguish an audited replacement, including legacy rows, from an ordinary schedule.
     *
     * @param int $id
     * @return array{job_code: string, definition_hash: ?string}|null
     */
    public function replacement(int $id): ?array
    {
        if ($id < 1) {
            return null;
        }

        $connection = $this->connection();
        return $connection->fetchRow(
            $connection->select()
                ->from($this->resource->getTableName('kramkit_cron_recovery'), ['job_code', 'definition_hash'])
                ->where('replacement_id = ?', $id)
        ) ?: null;
    }

    /**
     * Read active policies for applying them to the native observer only.
     *
     * @return array
     */
    public function activePolicies(): array
    {
        $connection = $this->connection();
        return $connection->fetchAll(
            $connection->select()->from($this->resource->getTableName(self::POLICY))
                ->where('paused = 1 OR expression IS NOT NULL')
        );
    }

    /**
     * Take a bounded snapshot of pending/running records, including one-off recovery IDs.
     *
     * @param string $code
     * @param bool $lock
     * @return array
     */
    public function pending(string $code, bool $lock = false): array
    {
        $connection = $this->connection();
        $select = $connection->select()
            ->from(
                ['s' => $this->resource->getTableName('cron_schedule')],
                [
                    'schedule_id', 'status', 'scheduled_at', 'created_at', 'executed_at', 'finished_at',
                    'has_message' => new SqlExpression(
                        "CASE WHEN s.messages IS NULL OR s.messages = '' THEN 0 ELSE 1 END"
                    ),
                ]
            )
            ->joinLeft(
                ['r' => $this->resource->getTableName('kramkit_cron_recovery')],
                's.schedule_id = r.replacement_id',
                ['recovery_id' => 'replacement_id']
            )
            ->where('s.job_code = ?', $code)
            ->where('s.status IN (?)', [Schedule::STATUS_PENDING, Schedule::STATUS_RUNNING])
            ->order('s.schedule_id')
            ->limit(self::PENDING_LIMIT + 1)
            ->forUpdate($lock);
        return $connection->fetchAll($select);
    }

    /**
     * Estimate duration from at most the last 20 retained successful runs.
     *
     * @param string $code
     * @return list<int>
     */
    public function durations(string $code): array
    {
        $connection = $this->connection();
        $values = $connection->fetchCol(
            $connection->select()->from(
                $this->resource->getTableName('cron_schedule'),
                ['duration' => new SqlExpression('TIMESTAMPDIFF(SECOND, executed_at, finished_at)')]
            )->where('job_code = ?', $code)
                ->where('status = ?', Schedule::STATUS_SUCCESS)
                ->where('executed_at IS NOT NULL AND finished_at >= executed_at')
                ->order('schedule_id DESC')
                ->limit(20)
        );
        return array_map('intval', $values);
    }

    /**
     * Remove exactly the reviewed pending IDs.
     *
     * @param string $code
     * @param array $ids
     * @return int
     */
    public function remove(string $code, array $ids): int
    {
        if (!$ids) {
            return 0;
        }
        return (int) $this->connection()->delete($this->resource->getTableName('cron_schedule'), [
            'job_code = ?' => $code,
            'schedule_id IN (?)' => $ids,
            'status = ?' => Schedule::STATUS_PENDING,
            'scheduled_at > UTC_TIMESTAMP()',
            'executed_at IS NULL',
            'finished_at IS NULL',
        ]);
    }

    /**
     * Close reviewed unstarted occurrences while retaining the records for native history.
     *
     * @param string $code
     * @param array $ids
     * @param string $currentMinute
     * @return int
     */
    public function markMissed(string $code, array $ids, string $currentMinute): int
    {
        return (int) $this->connection()->update(
            $this->resource->getTableName('cron_schedule'),
            [
                'status' => Schedule::STATUS_MISSED,
                'messages' => 'Schedule marked missed after a reviewed restore of the source schedule.',
            ],
            [
                'job_code = ?' => $code,
                'schedule_id IN (?)' => $ids,
                'status = ?' => Schedule::STATUS_PENDING,
                'scheduled_at < ?' => $currentMinute,
                'scheduled_at < UTC_TIMESTAMP()',
                'executed_at IS NULL',
                'finished_at IS NULL',
                "(messages IS NULL OR messages = '')",
            ]
        );
    }

    /**
     * Write the new policy within the caller's transaction.
     *
     * @param array $policy
     * @return void
     */
    public function save(array $policy): void
    {
        $this->connection()->insertOnDuplicate(
            $this->resource->getTableName(self::POLICY),
            $policy,
            ['definition_hash', 'expression', 'paused', 'revision']
        );
    }

    /**
     * Write the action history within the same transaction as its effect.
     *
     * @param array $action
     * @return void
     */
    public function record(array $action): void
    {
        $this->connection()->insert($this->resource->getTableName(self::ACTION), $action);
    }

    /**
     * Read the latest committed policy operations without native logs or payloads.
     *
     * @param string $code
     * @return array
     */
    public function recent(string $code): array
    {
        $connection = $this->connection();
        return $connection->fetchAll(
            $connection->select()->from($this->resource->getTableName(self::ACTION))
                ->where('job_code = ?', $code)
                ->order('action_id DESC')
                ->limit(25)
        );
    }
}
