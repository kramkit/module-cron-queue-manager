<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model;

use KramKit\CronQueueManager\Model\Schedule\State;
use Magento\Cron\Model\Schedule;
use Magento\Cron\Observer\ProcessCronQueueObserver;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;

class Recovery
{
    private const TABLE = 'kramkit_cron_recovery';

    /**
     * @param ResourceConnection $resource
     * @param CronReader $cron
     * @param LockManagerInterface $locks
     * @param State $state
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly CronReader $cron,
        private readonly LockManagerInterface $locks,
        private readonly State $state
    ) {
    }

    /**
     * Return the native group only for a deployment-approved, uniquely registered job.
     *
     * @param string $code
     * @return string|null
     */
    public function eligibleGroup(string $code): ?string
    {
        if (!$this->state->permitsRecovery($code)) {
            return null;
        }
        return $this->cron->definition($code)['group'] ?? null;
    }

    /**
     * Bind the confirmation form to the definition shown when reviewing the run.
     *
     * @param string $code
     * @return string|null
     */
    public function fingerprint(string $code): ?string
    {
        return $this->state->recoveryHash($code);
    }

    /**
     * Return the ID of the new pending schedule.
     *
     * @param int $sourceId
     * @param string $code
     * @param int $adminId
     * @param string|null $expected
     * @return int
     * @throws LocalizedException
     */
    public function request(int $sourceId, string $code, int $adminId, ?string $expected = null): int
    {
        $group = $this->eligibleGroup($code);
        if ($adminId < 1 || $sourceId < 1 || $group === null) {
            throw new LocalizedException(__('This job is unavailable for recovery.'));
        }

        // Serialize with native schedule generation and with other requests for this group.
        $lock = ProcessCronQueueObserver::LOCK_PREFIX . $group;
        if (!$this->locks->lock($lock, 0)) {
            throw new LocalizedException(__('The cron group is busy. Refresh and try again after this cycle.'));
        }
        try {
            // This identifier must match the lock used when Magento claims the job.
            // phpcs:ignore Magento2.Security.InsecureFunction
            $claim = ProcessCronQueueObserver::LOCK_PREFIX . md5($group . '_' . $code);
            if ($claim === $lock || !$this->locks->lock($claim, 0)) {
                throw new LocalizedException(__('The job is busy. Review it after this cycle.'));
            }
            try {
                $hash = $this->fingerprint($code);
                if ($hash === null || ($expected !== null && $hash !== $expected)
                    || $this->eligibleGroup($code) !== $group
                ) {
                    throw new LocalizedException(__('The job policy changed. Refresh and review the job.'));
                }
                return $this->schedule($sourceId, $code, $adminId, $hash);
            } finally {
                $this->locks->unlock($claim);
            }
        } finally {
            $this->locks->unlock($lock);
        }
    }

    /**
     * Commit the new schedule and its audit record together after rechecking the source.
     *
     * @param int $sourceId
     * @param string $code
     * @param int $adminId
     * @param string $hash
     * @return int
     * @throws LocalizedException
     */
    private function schedule(int $sourceId, string $code, int $adminId, string $hash): int
    {
        $connection = $this->resource->getConnection();
        $schedule = $this->resource->getTableName('cron_schedule');
        $audit = $this->resource->getTableName(self::TABLE);
        $now = time();
        $connection->beginTransaction();
        try {
            $source = $connection->fetchRow(
                $connection->select()->from($schedule, ['job_code', 'scheduled_at'])
                    ->where('schedule_id = ?', $sourceId)
                    ->where('status = ?', Schedule::STATUS_MISSED)
                    ->where('executed_at IS NULL AND finished_at IS NULL')
                    ->where('scheduled_at >= ?', gmdate('Y-m-d H:i:s', $now - 86400))
                    ->where('scheduled_at < ?', gmdate('Y-m-d H:i:s', $now))
                    ->forUpdate()
            );
            if (!$source || $source['job_code'] !== $code) {
                throw new LocalizedException(__('Choose an unstarted missed run from the last 24 hours.'));
            }
            $previous = $connection->fetchOne(
                $connection->select()->from($audit, ['source_id'])
                    ->where('source_id = ?', $sourceId)->orWhere('replacement_id = ?', $sourceId)->limit(1)
            );
            if ($previous) {
                throw new LocalizedException(__('This run already belongs to a recovery request.'));
            }

            $cutoff = $connection->quote(gmdate('Y-m-d H:i:s', $now + 300));
            $original = $connection->quote($source['scheduled_at']);
            $conflict = $connection->fetchOne(
                $connection->select()->from($schedule, ['schedule_id'])
                    ->where('job_code = ?', $code)
                    ->where('schedule_id <> ?', $sourceId)
                    ->where(
                        "status = 'running'"
                        . " OR (status = 'pending' AND (scheduled_at IS NULL OR scheduled_at <= $cutoff))"
                        . " OR (status <> 'pending' AND (scheduled_at >= $original OR executed_at >= $original))"
                    )
                    ->limit(1)->forUpdate()
            );
            if ($conflict) {
                throw new LocalizedException(__('Conflicting run found. Review schedule #%1.', $conflict));
            }

            // Native generation reconciles whole-minute slots. Keep this one-off request outside those slots.
            $due = $now % 60 === 0 ? $now - 1 : $now;
            $connection->insert($schedule, [
                'job_code' => $code,
                'status' => Schedule::STATUS_PENDING,
                'scheduled_at' => gmdate('Y-m-d H:i:s', $due),
            ]);
            $replacement = (int)$connection->lastInsertId($schedule);
            $connection->insert($audit, [
                'source_id' => $sourceId,
                'replacement_id' => $replacement,
                'job_code' => $code,
                'admin_id' => $adminId,
                'definition_hash' => $hash,
            ]);
            $connection->commit();
            return $replacement;
        } catch (\Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    /**
     * Hide recovery controls for prior requests and their replacements in a single batch.
     *
     * @param array $rows
     * @return array
     */
    public function withRequestStatus(array $rows): array
    {
        $ids = array_column($rows, 'id');
        if (!$ids) {
            return [];
        }
        $connection = $this->resource->getConnection();
        $pairs = $connection->fetchPairs(
            $connection->select()->from($this->resource->getTableName(self::TABLE), ['source_id', 'replacement_id'])
                ->where('source_id IN (?)', $ids)->orWhere('replacement_id IN (?)', $ids)
        );
        $involved = $pairs + array_flip($pairs);
        foreach ($rows as $index => $row) {
            $rows[$index]['requested'] = isset($involved[$row['id']]);
        }
        return $rows;
    }

    /**
     * Retain observed outcomes even after Magento cleans up the underlying runs.
     *
     * @return void
     */
    public function reconcile(): void
    {
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $rows = $db->fetchAll(
            $db->select()->from(['r' => $table], ['source_id', 'outcome', 'started_at'])
                ->joinLeft(
                    ['s' => $this->resource->getTableName('cron_schedule')],
                    's.schedule_id = r.replacement_id AND s.job_code = r.job_code',
                    ['status', 'executed_at', 'finished_at']
                )
                ->where('r.outcome IN (?)', ['accepted', 'started'])
                ->where("s.status IS NULL OR s.status NOT IN ('pending','running')"
                    . " OR (r.outcome = 'accepted' AND s.status = 'running')")
                ->order('r.source_id')->limit(100)
        );
        foreach ($rows as $row) {
            $db->update($table, [
                'outcome' => match ($row['status']) {
                    Schedule::STATUS_RUNNING => 'started',
                    Schedule::STATUS_SUCCESS => 'completed',
                    Schedule::STATUS_ERROR => 'failed',
                    Schedule::STATUS_MISSED => 'expired',
                    default => 'unknown'
                },
                'started_at' => $row['executed_at'] ?? $row['started_at'],
                'ended_at' => $row['finished_at']
            ], ['source_id = ?' => $row['source_id'], 'outcome = ?' => $row['outcome']]);
        }
    }

    /**
     * Show the latest native status or the last retained terminal outcome.
     *
     * @return array
     */
    public function recent(): array
    {
        $connection = $this->resource->getConnection();
        $rows = $connection->fetchAll(
            $connection->select()
                ->from(['r' => $this->resource->getTableName(self::TABLE)])
                ->joinLeft(
                    ['s' => $this->resource->getTableName('cron_schedule')],
                    's.schedule_id = r.replacement_id AND s.job_code = r.job_code',
                    ['status']
                )->order(['r.requested_at DESC', 'r.replacement_id DESC'])->limit(25)
        );
        foreach ($rows as $i => $row) {
            $rows[$i]['status'] ??= in_array($row['outcome'], ['started', 'accepted'], true)
                ? 'unknown' : $row['outcome'];
        }
        return $rows;
    }
}
