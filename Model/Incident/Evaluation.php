<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Incident;

use DateTimeImmutable;
use DateTimeZone;

class Evaluation
{
    /**
     * @param Policy $policy
     */
    public function __construct(private readonly Policy $policy)
    {
    }

    /**
     * Evaluate only measurements whose sources can confirm the condition.
     *
     * @param array $report
     * @param int $observed
     * @return array
     */
    public function signals(array $report, int $observed): array
    {
        $signals = [];
        $cron = $report['cron'] ?? [];
        if (($cron['unavailable'] ?? true) === false) {
            $this->cronSignals($signals, $cron, $report['last_start'] ?? null, $observed);
        }

        $queues = $report['queues'] ?? [];
        foreach ($queues['queues'] ?? [] as $queue) {
            if (($queue['transport'] ?? null) === 'db') {
                if (($queues['unavailable'] ?? true) === false) {
                    $this->databaseSignals($signals, $queue, $observed);
                }
            } else {
                $this->brokerSignals($signals, $queue, $observed);
            }
        }

        return $signals;
    }

    /**
     * Look at cron history and the latest start without treating an empty sample as healthy.
     *
     * @param array $signals
     * @param array $cron
     * @param mixed $lastStart
     * @param int $observed
     * @return void
     */
    private function cronSignals(array &$signals, array $cron, mixed $lastStart, int $observed): void
    {
        $complete = ($cron['limited'] ?? true) === false;
        $start = $this->timestamp($lastStart);
        if ($start !== null && $start <= $observed) {
            $quiet = $observed - $start >= $this->policy->threshold('scheduler', 'cron', 'quiet_seconds', 901);
            $this->add($signals, 'scheduler', 'cron', 'quiet', $complete || !$quiet ? $quiet : null, $observed);
        }

        foreach ($cron['jobs'] ?? [] as $job) {
            $subject = $job['code'] ?? null;
            if (!$this->identifier($subject)) {
                continue;
            }
            foreach (['overdue', 'long_running', 'errors', 'missed'] as $signal) {
                if ($signal === 'overdue' && in_array($job['control'] ?? '', ['paused', 'held', 'drifted'], true)) {
                    continue;
                }
                $threshold = in_array($signal, ['errors', 'missed'], true)
                    ? $this->policy->threshold('cron', $subject, $signal, 1)
                    : 1;
                $exact = $cron['active_complete'][$signal] ?? $complete;
                $breach = $this->thresholdMet($job[$signal] ?? null, $exact, $threshold);
                $this->add($signals, 'cron', $subject, $signal, $breach, $observed);
            }
        }
    }

    /**
     * A sampled queue can confirm breaches from lower bounds and recovery from exact counts.
     *
     * @param array $signals
     * @param array $queue
     * @param int $observed
     * @return void
     */
    private function databaseSignals(array &$signals, array $queue, int $observed): void
    {
        $subject = $queue['name'] ?? null;
        if (!$this->identifier($subject)) {
            return;
        }
        foreach (['ready' => 500, 'failed' => 1] as $signal => $default) {
            $exact = $queue[$signal] ?? null;
            $count = $exact ?? $queue[$signal . '_observed'] ?? null;
            $threshold = $this->policy->threshold('queue', $subject, $signal, $default);
            $breach = $this->thresholdMet($count, $exact !== null, $threshold);
            $this->add($signals, 'queue', $subject, $signal, $breach, $observed);
        }
        foreach (['ready' => 901, 'processing' => 3601] as $metric => $default) {
            $signal = $metric . '_seconds';
            $age = $queue['oldest_' . $signal] ?? null;
            $threshold = $this->policy->threshold('queue', $subject, $signal, $default);
            $exact = ($queue[$metric] ?? null) !== null && ($queue['oldest_' . $metric . '_exact'] ?? true);
            $breach = $age === null && ($queue[$metric] ?? null) === 0
                ? false
                : $this->thresholdMet($age, $exact, $threshold);
            $this->add($signals, 'queue', $subject, $signal, $breach, $observed);
        }
    }

    /**
     * Fresh adapter reads provide point-in-time counts for a single broker destination.
     *
     * @param array $signals
     * @param array $queue
     * @param int $observed
     * @return void
     */
    private function brokerSignals(array &$signals, array $queue, int $observed): void
    {
        $broker = $queue['broker'] ?? [];
        $timestamp = $this->timestamp($broker['observed_at'] ?? null);
        $subject = $this->policy->externalSubject($queue);
        if ($subject === null || ($broker['status'] ?? null) !== 'fresh'
            || $timestamp === null || $timestamp > $observed
        ) {
            return;
        }

        foreach (['ready' => 500, 'processing' => PHP_INT_MAX] as $signal => $default) {
            $threshold = $this->policy->threshold('queue', $subject, $signal, $default);
            $breach = $this->thresholdMet($queue[$signal] ?? null, true, $threshold);
            $this->add($signals, 'queue', $subject, $signal, $breach, $timestamp);
        }
    }

    /**
     * Omit unknown signals so a gap breaks their observation streak.
     *
     * @param array $signals
     * @param string $kind
     * @param string $subject
     * @param string $signal
     * @param bool|null $breached
     * @param int $sourceAt
     * @return void
     */
    private function add(
        array &$signals,
        string $kind,
        string $subject,
        string $signal,
        ?bool $breached,
        int $sourceAt
    ): void {
        if ($breached !== null) {
            $key = hash('sha256', $kind . "\0" . $subject . "\0" . $signal);
            $signals[$key] = [
                'kind' => $kind,
                'subject' => $subject,
                'signal' => $signal,
                'breached' => $breached,
                'source_at' => $sourceAt,
            ];
        }
    }

    /**
     * Distinguish confirmed good values from lower bounds and missing counters.
     *
     * @param mixed $value
     * @param bool $complete
     * @param int $threshold
     * @return bool|null
     */
    private function thresholdMet(mixed $value, bool $complete, int $threshold): ?bool
    {
        if (!is_int($value) || $value < 0) {
            return null;
        }
        return $value >= $threshold ? true : ($complete ? false : null);
    }

    /**
     * Keep legitimate Unicode IDs while excluding controls and overly long labels.
     *
     * @param mixed $value
     * @return bool
     */
    private function identifier(mixed $value): bool
    {
        return is_string($value) && $value !== '' && mb_check_encoding($value, 'UTF-8')
            && mb_strlen($value, 'UTF-8') <= 255 && !preg_match('/\p{C}/u', $value);
    }

    /**
     * Accept a UTC native report timestamp or a broker UTC epoch.
     *
     * @param mixed $value
     * @return int|null
     */
    public function timestamp(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }
        if (!is_string($value) || str_contains($value, "\0")) {
            return null;
        }
        $format = strlen($value) === 20 ? 'Y-m-d\TH:i:s\Z' : 'Y-m-d H:i:s';
        $utc = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
        return $utc !== false && $utc->format($format) === $value ? $utc->getTimestamp() : null;
    }
}
