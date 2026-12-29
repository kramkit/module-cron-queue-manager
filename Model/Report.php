<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model;

use Magento\Framework\Phrase;

class Report
{
    /**
     * @param CronReader $cron
     * @param QueueReader $queues
     * @param Broker\Monitor $monitor
     * @param Incident\Policy $policy
     */
    public function __construct(
        private readonly CronReader $cron,
        private readonly QueueReader $queues,
        private readonly Broker\Monitor $monitor,
        private readonly Incident\Policy $policy
    ) {
    }

    /**
     * Restrict the history drill-down without changing global diagnostics.
     *
     * @param string|null $historyCode
     * @return array
     */
    public function snapshot(?string $historyCode = null): array
    {
        $now = time();
        $cron = $this->cron->read($now, $historyCode);
        $queues = $this->monitor->enrich($this->queues->read($now), $now);
        foreach ($queues['queues'] as $i => $row) {
            if ($row['transport'] !== 'db') {
                $queues['queues'][$i]['policy_id'] = $this->policy->externalSubject($row);
            }
        }
        $findings = [];
        $coverage = $this->coverage($cron, $queues);
        $lastStart = null;
        $runner = null;
        foreach ($cron['jobs'] as $job) {
            if ($job['code'] !== 'kramkit_cron_queue_collect') {
                $lastStart = max($lastStart, $job['last_start']);
            }
            if ($job['code'] === 'consumers_runner' && count($job['groups']) === 1) {
                $runner = in_array($job['control'] ?? '', ['paused', 'held', 'drifted'], true) ? null : $job;
            }
        }

        $recent = gmdate('Y-m-d H:i:s', $now - 900);
        $quiet = $this->policy->threshold('scheduler', 'cron', 'quiet_seconds', 901);
        if (!$cron['unavailable'] && !$lastStart) {
            $coverage['no_start'] = (string)__('No cron start is visible. Check crontab and retention.');
        } elseif ($lastStart && !$cron['unavailable'] && !$cron['limited']
            && $lastStart <= gmdate('Y-m-d H:i:s', $now - $quiet)
        ) {
            $findings[] = $this->finding(
                'quiet',
                'cron',
                __('Latest observed start at %1 UTC', $lastStart),
                __('Check the system scheduler. No sampled job started in the last %1 seconds.', $quiet)
            );
        }
        $runnerSuccess = $runner['last_success'] ?? null;
        $findings = array_merge(
            $findings,
            $this->cronFindings($cron['jobs']),
            $this->queueFindings($queues, $runnerSuccess >= $recent)
        );
        return [
            'observed_at' => gmdate('Y-m-d H:i:s', $now),
            'last_start' => $lastStart,
            'runner_success' => $runnerSuccess,
            'state' => $findings ? 'attention' : ($coverage ? 'partial' : 'clear'),
            'coverage' => $coverage,
            'findings' => $findings,
            'cron' => $cron,
            'queues' => $queues
        ];
    }

    /**
     * Explain which parts of the installation the snapshot can observe.
     *
     * @param array $cron
     * @param array $queues
     * @return array
     */
    private function coverage(array $cron, array $queues): array
    {
        $coverage = [];
        if ($cron['limited']) {
            $coverage['cron_limit'] = (string)__(
                'History covers 10,000 IDs. Older active jobs are sampled separately. Cron silence is unconfirmed.'
            );
            if (in_array(false, $cron['active_complete'] ?? [], true)) {
                $coverage['active_limit'] = (string)__('Older active jobs reached a limit. Counts are minimums.');
            }
        }
        if ($cron['unavailable']) {
            $coverage['cron_unavailable'] = (string)__('Cron data incomplete. Check database access.');
        }
        if ($queues['limited']) {
            $coverage['queue_limit'] = (string)__('Queue sample limit reached. Counts may be incomplete.');
        }
        if ($queues['unavailable']) {
            $coverage['queue_unavailable'] = (string)__('Queue data incomplete. Check consumers and DB access.');
        }

        if (!empty($queues['broker_errors'])) {
            $coverage['external'] = (string)__('Check broker profiles and their Magento connections.');
        }
        foreach ($queues['queues'] as $queue) {
            if ($queue['transport'] !== 'db' && (($queue['broker']['status'] ?? null) !== 'fresh'
                || !isset($queue['ready'], $queue['processing']) || !empty($queue['broker']['last_failure']))
            ) {
                $coverage['external'] = (string)__(
                    'Some broker readings are missing, stale or affected by a failed poll. Check observation times.'
                );
                break;
            }
        }
        return $coverage;
    }

    /**
     * Inspect job timings and registrations in the retained sample.
     *
     * @param array $jobs
     * @return array
     */
    private function cronFindings(array $jobs): array
    {
        $findings = [];
        foreach ($jobs as $job) {
            if (in_array($job['control'] ?? '', ['held', 'drifted'], true)) {
                $findings[] = $this->finding(
                    'schedule_hold',
                    $job['code'],
                    __('The reviewed schedule is on hold.'),
                    __('Check the registered handler, group settings and deployment approval.')
                );
            }
            if ($job['long_running']) {
                $findings[] = $this->finding(
                    'long_running',
                    $job['code'],
                    __('%1 running beyond the time limit or missing a start time', $job['long_running']),
                    __('Verify the process and its lock before investigating a restart.')
                );
            }
            if ($job['overdue']) {
                $findings[] = $this->finding(
                    'overdue',
                    $job['code'],
                    __('%1 pending beyond the time limit', $job['overdue']),
                    __('Check the cron group, its schedule lifetime and the last successful start.')
                );
            }
            if ($job['errors'] >= $this->policy->threshold('cron', $job['code'], 'errors', 1)
                || $job['missed'] >= $this->policy->threshold('cron', $job['code'], 'missed', 1)
            ) {
                $findings[] = $this->finding(
                    'history',
                    $job['code'],
                    __('%1 errors and %2 missed in 24 hours', $job['errors'], $job['missed']),
                    __('Compare the last success with this run. Look up the schedule ID in the logs.')
                );
            }
            if (count($job['groups']) > 1) {
                $findings[] = $this->finding(
                    'ambiguous',
                    $job['code'],
                    __('Registered in multiple groups'),
                    __('Resolve the duplicate job code. Schedule history has no group identifier.')
                );
            }
        }
        return $findings;
    }

    /**
     * Relate database queue pressure to the native launcher.
     *
     * @param array $queues
     * @param bool $runnerRecent
     * @return array
     */
    private function queueFindings(array $queues, bool $runnerRecent): array
    {
        $findings = [];
        foreach ($queues['queues'] as $queue) {
            $name = $queue['name'];
            if ($queue['transport'] !== 'db') {
                $subject = $this->policy->externalSubject($queue);
                if ($subject && ($queue['broker']['status'] ?? null) === 'fresh') {
                    foreach (['ready' => 500, 'processing' => PHP_INT_MAX] as $signal => $default) {
                        if ($queue[$signal] >= $this->policy->threshold('queue', $subject, $signal, $default)) {
                            $findings[] = $this->finding(
                                'broker_' . $signal,
                                $subject,
                                __('%1 deliveries in state %2', $queue[$signal], $signal),
                                __('Check subscribers, acknowledgements and downstream capacity.')
                            );
                        }
                    }
                }
                continue;
            }
            if (!empty($queue['db_multiple_processes'])) {
                $findings[] = $this->finding(
                    'db_parallelism',
                    $name,
                    __('Multiple worker processes configured for a database queue'),
                    __('Review worker concurrency and run a single consumer process for this DB queue.')
                );
            }
            $age = $this->policy->threshold('queue', $name, 'ready_seconds', 901);
            $processing = $this->policy->threshold('queue', $name, 'processing_seconds', 3601);
            if ($queue['failed_observed'] >= $this->policy->threshold('queue', $name, 'failed', 1)) {
                $findings[] = $this->finding(
                    'failed',
                    $name,
                    __('%1 failed deliveries observed', $queue['failed_observed']),
                    __('Inspect the consumer logs and check for partial side effects before retrying.')
                );
            }
            if ($queue['oldest_processing_seconds'] >= $processing) {
                $findings[] = $this->finding(
                    'processing',
                    $name,
                    __('Processing time limit exceeded'),
                    __('Check the worker and its downstream services before intervening.')
                );
            }
            if ($queue['ready_observed'] > 0 && !$queue['consumers'] && !$queues['unavailable']) {
                $findings[] = $this->finding(
                    'unmapped',
                    $name,
                    __('Ready work without a registered consumer'),
                    __('Check active modules, queue routing and the intended external consumer.')
                );
            } elseif ($queue['oldest_ready_seconds'] >= $age
                || $queue['ready_observed'] >= $this->policy->threshold('queue', $name, 'ready', 500)
            ) {
                $findings[] = $this->finding(
                    'backlog',
                    $name,
                    $queue['oldest_ready_seconds'] >= $age
                        ? __('Oldest ready status unchanged for %1 min', intdiv($queue['oldest_ready_seconds'], 60))
                        : __('%1 ready deliveries observed', $queue['ready_observed']),
                    $this->nextCheck($queue, $runnerRecent)
                );
            }
        }
        return $findings;
    }

    /**
     * Select the next investigation using the expected launch path.
     *
     * @param array $queue
     * @param bool $runnerRecent
     * @return Phrase
     */
    private function nextCheck(array $queue, bool $runnerRecent): Phrase
    {
        if (!$queue['cron_consumers']) {
            return __('Check the external process manager or cron runner exclusions for this queue.');
        }
        if (!$runnerRecent) {
            return __('Check the consumers cron group. No confirmed consumers_runner success in 15 minutes.');
        }
        return __('consumers_runner succeeded recently. Check worker logs, processing rates and downstream capacity.');
    }

    /**
     * Keep machine-readable types independent of the translated guidance.
     *
     * @param string $type
     * @param string $subject
     * @param Phrase $evidence
     * @param Phrase $check
     * @return array
     */
    private function finding(string $type, string $subject, Phrase $evidence, Phrase $check): array
    {
        return ['type' => $type, 'subject' => $subject, 'evidence' => (string)$evidence, 'check' => (string)$check];
    }
}
