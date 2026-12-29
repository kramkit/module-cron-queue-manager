<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Incident;

use Magento\Framework\Lock\LockManagerInterface;

class Delivery
{
    private const LOCK = 'kramkit_cron_queue_notifications';
    private const ATTEMPT_LIMIT = 8;

    /**
     * @param LockManagerInterface $lock
     * @param Storage $storage
     * @param Policy $policy
     * @param Webhook $webhook
     * @param Email $email
     */
    public function __construct(
        private readonly LockManagerInterface $lock,
        private readonly Storage $storage,
        private readonly Policy $policy,
        private readonly Webhook $webhook,
        private readonly Email $email
    ) {
    }

    /**
     * Serialize network sends so a second worker cannot send the same pending row.
     *
     * @param int $now
     * @return array
     */
    public function run(int $now): array
    {
        $counts = ['sent' => 0, 'retried' => 0, 'failed' => 0, 'cancelled' => 0];
        if (!$this->lock->lock(self::LOCK, 0)) {
            return $counts;
        }
        try {
            $channels = $this->policy->channels();
            foreach ($this->storage->due(gmdate('Y-m-d H:i:s', $now)) as $row) {
                $outcome = $this->attempt($row, $channels[$row['channel']] ?? [], $now);
                ++$counts[$outcome];
            }
            return $counts;
        } finally {
            $this->lock->unlock(self::LOCK);
        }
    }

    /**
     * Send the next ordered event or apply a terminal outcome or retry.
     *
     * @param array $row
     * @param array $route
     * @param int $now
     * @return string
     */
    private function attempt(array $row, array $route, int $now): string
    {
        $id = (int)$row['delivery_id'];
        $attempts = (int)$row['attempts'];
        if (($route['fingerprint'] ?? null) !== $row['fingerprint']) {
            $this->storage->deliveryResult($id, 'cancelled', $attempts, null, 'destination_changed');
            return 'cancelled';
        }
        if ($row['event'] === 'recovered' && $row['opening_status'] !== 'sent') {
            $this->storage->deliveryResult($id, 'cancelled', $attempts, null, 'opening_not_sent');
            return 'cancelled';
        }

        $payload = $this->payload($row);
        ++$attempts;
        $outcome = $row['channel'] === 'email'
            ? $this->email->send($route, $payload)
            : $this->webhook->send($route, $payload, $now);
        if ($outcome === 'sent') {
            $this->storage->deliveryResult($id, 'sent', $attempts, null, null);
            return 'sent';
        }
        if (in_array($outcome, ['invalid_endpoint', 'rejected'], true) || $attempts >= self::ATTEMPT_LIMIT) {
            $this->storage->deliveryResult($id, 'failed', $attempts, null, $outcome);
            return 'failed';
        }
        $next = gmdate('Y-m-d H:i:s', $now + min(3600, 60 * (2 ** ($attempts - 1))));
        $this->storage->deliveryResult($id, 'pending', $attempts, $next, $outcome);
        return 'retried';
    }

    /**
     * Keep notification bodies restricted to incident IDs, safe workload IDs and timestamps.
     *
     * @param array $row
     * @return array
     */
    private function payload(array $row): array
    {
        $subject = $row['subject'];
        return [
            'schema' => 'kramkit.cron_queue.incident.v1',
            'event_id' => $row['event_id'],
            'event' => $row['event'],
            'incident_id' => (int)$row['incident_id'],
            'kind' => $row['kind'],
            'workload' => preg_match('~\A[A-Za-z0-9_.:/%\-]{1,255}\z~', $subject) ? $subject : null,
            'signal' => $row['signal'],
            'observed_at' => str_replace(' ', 'T', $row[$row['event'] . '_at']) . 'Z',
        ];
    }
}
