<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model;

use KramKit\CronQueueManager\Model\Incident\Policy;

class Focus
{
    private const CRON_TYPES = ['history', 'long_running', 'overdue', 'schedule_hold', 'ambiguous'];

    /**
     * @param Policy $policy
     */
    public function __construct(private readonly Policy $policy)
    {
    }

    /**
     * Select one exact workload. Refuse ambiguous names across transports and never reuse stale broker counters.
     *
     * @param array $snapshot
     * @param string $selector
     * @return array|null
     */
    public function select(array $snapshot, string $selector): ?array
    {
        [$kind, $subject] = array_pad(explode(':', $selector, 2), 2, '');
        if ($selector === 'scheduler') {
            $subject = 'cron';
            $evidence = [
                'last_start' => $snapshot['last_start'],
                'quiet_seconds' => $this->policy->threshold('scheduler', 'cron', 'quiet_seconds', 901),
            ];
            $coverage = ['cron_unavailable', 'cron_limit', 'no_start'];
        } elseif ($kind === 'cron' && $subject !== '') {
            $matches = array_filter($snapshot['cron']['jobs'], static fn ($job) => $job['code'] === $subject);
            if (count($matches) !== 1) {
                return null;
            }
            $evidence = reset($matches);
            $history = array_filter($snapshot['cron']['history'], static fn ($entry) => $entry['code'] === $subject);
            $evidence['history'] = array_slice(array_values($history), 0, 3);
            $coverage = ['cron_unavailable', 'cron_limit', 'active_limit'];
        } elseif ($kind === 'queue' && $subject !== '') {
            $matches = array_filter($snapshot['queues']['queues'], static function ($queue) use ($subject) {
                $id = $queue['transport'] === 'db' ? $queue['name'] : ($queue['policy_id'] ?? null);
                return $id === $subject;
            });
            if (count($matches) !== 1) {
                return null;
            }
            $row = reset($matches);
            $evidence = $this->queue($row, $subject);
            $coverage = ['queue_unavailable'];
        } else {
            return null;
        }

        $gaps = array_intersect_key($snapshot['coverage'], array_flip($coverage));
        if (($evidence['transport'] ?? '') === 'db') {
            if (!isset($evidence['ready'], $evidence['processing'], $evidence['failed'])) {
                $gaps['queue_limit'] = $snapshot['coverage']['queue_limit']
                    ?? (string)__('Some delivery counts are unknown for this queue.');
            }
            foreach (['ready', 'processing'] as $metric) {
                if (($evidence[$metric] ?? 0) > 0 && empty($evidence['oldest_' . $metric . '_exact'])) {
                    $gaps['queue_age'] = (string)__('The oldest status age is unknown or only a lower bound.');
                }
            }
        }
        if (isset($evidence['broker_status']) && $evidence['broker_status'] !== 'fresh') {
            $gaps['observation'] = (string)__(
                'Current broker counts are unknown. Restore monitoring and get a fresh reading before intervening.'
            );
        }
        $findings = [];
        foreach ($snapshot['findings'] as $finding) {
            $type = $finding['type'];
            $scope = $type === 'quiet' ? 'scheduler' : (in_array($type, self::CRON_TYPES, true) ? 'cron' : 'queue');
            if ($scope === $kind && $finding['subject'] === $subject) {
                $findings[] = $finding;
            }
        }
        return [
            'observed_at' => $snapshot['observed_at'],
            'state' => $findings ? 'attention' : ($gaps ? 'partial' : 'clear'),
            'kind' => $kind,
            'subject' => $subject,
            'owner' => $this->policy->owner($kind, $subject),
            'coverage' => $gaps,
            'findings' => $findings,
            'evidence' => $evidence,
        ];
    }

    /**
     * Keep current readings distinct from counts saved at the last successful collection.
     *
     * @param array $row
     * @param string $subject
     * @return array
     */
    private function queue(array $row, string $subject): array
    {
        $details = [
            'transport' => $row['transport'],
            'consumers' => $row['consumers'],
            'cron_consumers' => $row['cron_consumers'],
            'ready_threshold' => $this->policy->threshold('queue', $subject, 'ready', 500),
        ];
        if ($row['transport'] === 'db') {
            return $details + array_intersect_key($row, array_flip([
                'ready', 'ready_observed', 'processing', 'failed', 'failed_observed', 'retry',
                'oldest_ready_seconds', 'oldest_processing_seconds', 'oldest_ready_exact', 'oldest_processing_exact'
            ]));
        }

        $broker = $row['broker'] ?? [];
        $fresh = ($broker['status'] ?? null) === 'fresh' && empty($broker['last_failure'])
            && isset($row['ready'], $row['processing']);
        return $details + [
            'broker_status' => $fresh ? 'fresh' : (($broker['status'] ?? '') === 'stale' ? 'stale' : 'unknown'),
            'age_seconds' => $broker['age_seconds'] ?? null,
            'last_failure' => $broker['last_failure'] ?? null,
            'ready' => $fresh ? $row['ready'] : null,
            'processing' => $fresh ? $row['processing'] : null,
            'subscribers' => $fresh ? ($broker['signals']['subscribers']['value'] ?? null) : null,
        ];
    }
}
