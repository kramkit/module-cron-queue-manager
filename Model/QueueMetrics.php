<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model;

use Magento\MysqlMq\Model\QueueManagement;

class QueueMetrics
{
    public const STATUSES = [
        QueueManagement::MESSAGE_STATUS_NEW,
        QueueManagement::MESSAGE_STATUS_RETRY_REQUIRED,
        QueueManagement::MESSAGE_STATUS_IN_PROGRESS,
        QueueManagement::MESSAGE_STATUS_ERROR,
    ];

    private const EMPTY_STATUS = ['count' => 0, 'oldest' => null, 'invalid_time' => false];

    /** @var array<int, bool> */
    private array $complete = [];

    /** @var array<array<int, array{count: int, oldest: ?int, invalid_time: bool}>> */
    private array $queues = [];

    /** @var array<array{complete: bool, statuses: array}> */
    private array $queueSamples = [];

    /**
     * Aggregate the bounded rows from the database snapshot.
     *
     * @param array $sample
     * @param int $statusLimit
     */
    public function __construct(array $sample, int $statusLimit)
    {
        $sampleCounts = [];
        foreach ($sample as $message) {
            $status = (int) $message['status'];
            $sampleCounts[$status] = ($sampleCounts[$status] ?? 0) + 1;
            $name = $message['name'];
            if ($name === null || $name === '') {
                continue;
            }
            $this->queues[$name] ??= [];
            $this->observe($this->queues[$name], $message);
        }
        foreach (self::STATUSES as $status) {
            $this->complete[$status] = ($sampleCounts[$status] ?? 0) <= $statusLimit;
        }
    }

    /**
     * Whether any status sample exceeded its budget.
     *
     * @return bool
     */
    public function isLimited(): bool
    {
        return in_array(false, $this->complete, true);
    }

    /**
     * Names with status rows in the sample.
     *
     * @return string[]
     */
    public function names(): array
    {
        return array_map('strval', array_keys($this->queues));
    }

    /**
     * Combine the two message ID ranges read together per queue.
     *
     * @param array $sample
     * @param array $queueIds
     * @param int $edgeLimit
     * @return void
     */
    public function addQueueSample(array $sample, array $queueIds, int $edgeLimit): void
    {
        $messages = [];
        foreach ($sample as $message) {
            $messages[$message['queue_id']][$message['message_id']] = $message;
        }
        foreach ($queueIds as $name => $id) {
            $unique = $messages[$id] ?? [];
            $statuses = [];
            foreach ($unique as $message) {
                if (in_array((int) $message['status'], self::STATUSES, true)) {
                    $this->observe($statuses, $message);
                }
            }
            // A short edge or overlapping message IDs means there is no gap between the edges.
            $this->queueSamples[$name] = ['complete' => count($unique) < 2 * $edgeLimit, 'statuses' => $statuses];
        }
    }

    /**
     * Combine exact counts, observed lower bounds, and available ages for a queue.
     *
     * @param string $name
     * @param int $now
     * @param bool $absent
     * @return array
     */
    public function summary(string $name, int $now, bool $absent): array
    {
        [$new, $retry, $processing, $failed] = self::STATUSES;
        $global = $this->queues[$name] ?? [];
        $sample = $this->queueSamples[$name] ?? null;
        $local = $sample['statuses'] ?? [];
        $complete = $absent || ($sample['complete'] ?? false);
        $statuses = [];
        foreach (self::STATUSES as $status) {
            $statuses[$status] = $this->statusSummary(
                $global[$status] ?? self::EMPTY_STATUS,
                $local[$status] ?? self::EMPTY_STATUS,
                $this->complete[$status],
                $complete
            );
        }

        $newCount = $statuses[$new]['count'];
        $retryCount = $statuses[$retry]['count'];
        $oldestReady = min($statuses[$new]['oldest'] ?? PHP_INT_MAX, $statuses[$retry]['oldest'] ?? PHP_INT_MAX);
        $oldestProcessing = $statuses[$processing]['oldest'];
        $localReady = ($local[$new]['count'] ?? 0) + ($local[$retry]['count'] ?? 0);
        $globalReady = ($global[$new]['count'] ?? 0) + ($global[$retry]['count'] ?? 0);

        return [
            'ready' => $newCount !== null && $retryCount !== null ? $newCount + $retryCount : null,
            'ready_observed' => $complete ? $localReady : max($globalReady, $localReady),
            'retry' => $retryCount,
            'processing' => $statuses[$processing]['count'],
            'failed' => $statuses[$failed]['count'],
            'failed_observed' => $statuses[$failed]['observed'],
            'oldest_ready_seconds' => $oldestReady !== PHP_INT_MAX ? max(0, $now - $oldestReady) : null,
            'oldest_ready_exact' => $oldestReady !== PHP_INT_MAX
                && $statuses[$new]['oldest_exact'] && $statuses[$retry]['oldest_exact'],
            'oldest_processing_seconds' => $oldestProcessing !== null ? max(0, $now - $oldestProcessing) : null,
            'oldest_processing_exact' => $oldestProcessing !== null && $statuses[$processing]['oldest_exact'],
        ];
    }

    /**
     * Preserve usable age evidence even when a status row has no valid timestamp.
     *
     * @param array $statuses
     * @param array $message
     * @return void
     */
    private function observe(array &$statuses, array $message): void
    {
        $status = (int) $message['status'];
        $summary = $statuses[$status] ?? self::EMPTY_STATUS;
        $summary['count']++;
        $updated = (int) $message['updated_epoch'];
        if ($updated > 0) {
            $summary['oldest'] = min($summary['oldest'] ?? $updated, $updated);
        } else {
            $summary['invalid_time'] = true;
        }
        $statuses[$status] = $summary;
    }

    /**
     * Prefer a complete queue sample. Otherwise use the strongest independently observed bounds.
     *
     * @param array $global
     * @param array $local
     * @param bool $globalComplete
     * @param bool $localComplete
     * @return array
     */
    private function statusSummary(array $global, array $local, bool $globalComplete, bool $localComplete): array
    {
        if ($localComplete) {
            return [
                'count' => $local['count'],
                'observed' => $local['count'],
                'oldest' => $local['oldest'],
                'oldest_exact' => !$local['invalid_time'],
            ];
        }

        $localOlder = $local['oldest'] !== null
            && ($global['oldest'] === null || $local['oldest'] < $global['oldest']);
        return [
            'count' => $globalComplete && $local['count'] <= $global['count'] ? $global['count'] : null,
            'observed' => max($global['count'], $local['count']),
            'oldest' => $localOlder ? $local['oldest'] : $global['oldest'],
            'oldest_exact' => ($globalComplete || $global['oldest'] !== null)
                && !$global['invalid_time'] && !$local['invalid_time'] && !$localOlder,
        ];
    }
}
