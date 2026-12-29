<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model;

use Magento\Framework\Lock\LockManagerInterface;

class Collector
{
    private const LOCK = 'kramkit_cron_queue_collector';

    /**
     * @param LockManagerInterface $locks
     * @param Broker\Monitor $monitor
     * @param Report $report
     * @param Recovery $recovery
     * @param Incident\Manager $incidents
     * @param Trends $trends
     */
    public function __construct(
        private readonly LockManagerInterface $locks,
        private readonly Broker\Monitor $monitor,
        private readonly Report $report,
        private readonly Recovery $recovery,
        private readonly Incident\Manager $incidents,
        private readonly Trends $trends
    ) {
    }

    /**
     * Run outside Magento cron so alerts remain possible while its scheduler is down.
     *
     * @return array
     */
    public function run(): array
    {
        if (!$this->locks->lock(self::LOCK, 0)) {
            return ['skipped' => true];
        }
        $errors = [];
        $changes = null;
        try {
            $this->runPhase($this->recovery->reconcile(...), 'recovery_reconciliation_failed', $errors);
            $poll = $this->runPhase($this->monitor->collect(...), 'broker_collection_failed', $errors);
            $snapshot = $this->runPhase($this->report->snapshot(...), 'snapshot_failed', $errors);
            if ($snapshot !== null) {
                if ($snapshot['cron']['unavailable']) {
                    $errors[] = 'cron_unavailable';
                }
                if ($snapshot['queues']['unavailable']) {
                    $errors[] = 'queue_unavailable';
                }
                $changes = $this->runPhase(
                    fn () => $this->incidents->process($snapshot),
                    'incident_processing_failed',
                    $errors
                );
                $this->runPhase(fn () => $this->trends->record($snapshot), 'trend_recording_failed', $errors);
            }
            $delivered = $this->runPhase($this->incidents->deliver(...), 'notification_delivery_failed', $errors);
        } finally {
            try {
                $released = $this->locks->unlock(self::LOCK);
            } catch (\Throwable) {
                $released = false;
            }
            if (!$released) {
                $errors[] = 'lock_release_failed';
            }
        }

        return [
            'skipped' => false,
            'observed_at' => $snapshot['observed_at'] ?? null,
            'state' => $snapshot['state'] ?? null,
            'broker' => $poll === null
                ? null
                : array_intersect_key($poll, array_flip(['collected', 'failed', 'skipped'])),
            'incidents' => $changes,
            'notifications' => $delivered,
            'errors' => $errors,
        ];
    }

    /**
     * Record only the phase code so the summary never exposes exception details.
     *
     * @param callable $phase
     * @param string $failure
     * @param list<string> $errors
     * @return mixed
     */
    private function runPhase(callable $phase, string $failure, array &$errors): mixed
    {
        try {
            return $phase();
        } catch (\Throwable) {
            $errors[] = $failure;
            return null;
        }
    }
}
