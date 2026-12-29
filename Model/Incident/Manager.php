<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Incident;

use Magento\Framework\Exception\LocalizedException;

class Manager
{
    /**
     * @param Evaluation $evaluation
     * @param Policy $policy
     * @param Storage $storage
     * @param Delivery $delivery
     */
    public function __construct(
        private readonly Evaluation $evaluation,
        private readonly Policy $policy,
        private readonly Storage $storage,
        private readonly Delivery $delivery
    ) {
    }

    /**
     * Persist one fresh observation per minute and enqueue confirmed transitions atomically.
     *
     * @param array $report
     * @param int|null $now
     * @return array
     */
    public function process(array $report, ?int $now = null): array
    {
        $now ??= time();
        $observed = $this->evaluation->timestamp($report['observed_at'] ?? null);
        $counts = ['opened' => 0, 'recovered' => 0];
        if ($observed === null || $observed > $now || $now - $observed > 120) {
            return $counts;
        }
        $minute = intdiv($observed, 60);
        $at = gmdate('Y-m-d H:i:s', $observed);
        return $this->storage->apply($minute, function () use ($report, $observed, $minute, $at, $counts): array {
            $signals = $this->evaluation->signals($report, $observed);
            $states = $this->storage->states(array_keys($signals));
            $routes = array_map(static fn (array $route): string => $route['fingerprint'], $this->policy->channels());
            foreach ($signals as $key => $signal) {
                $event = $this->observe($key, $signal, $states[$key] ?? [], $routes, $observed, $minute, $at);
                if ($event !== null) {
                    ++$counts[$event];
                }
            }
            $this->storage->prune($minute, gmdate('Y-m-d H:i:s', $observed - $this->policy->retentionDays() * 86400));
            return $counts;
        }) ?: $counts;
    }

    /**
     * Display recent incident evidence.
     *
     * @return array
     */
    public function recent(): array
    {
        return $this->storage->recent();
    }

    /**
     * Return a filtered page of retained incident evidence for Admin.
     *
     * @param string $status
     * @param string $search
     * @param int $page
     * @return array{rows: array, total: int, page: int, pages: int}
     */
    public function history(string $status, string $search, int $page): array
    {
        return $this->storage->history($status, $search, $page);
    }

    /**
     * Attempt bounded notification deliveries independently of sampling.
     *
     * @param int|null $now
     * @return array
     */
    public function deliver(?int $now = null): array
    {
        return $this->delivery->run($now ?? time());
    }

    /**
     * Write a first acknowledgement with an operator reason.
     *
     * @param int $incidentId
     * @param int $adminId
     * @param string $reason
     * @return void
     * @throws LocalizedException
     */
    public function acknowledge(int $incidentId, int $adminId, string $reason): void
    {
        $reason = preg_replace('/\A\s+|\s+\z/u', '', $reason);
        if ($incidentId < 1 || $adminId < 1 || $reason === null || $reason === ''
            || preg_match('/\p{C}/u', $reason) || mb_strlen($reason, 'UTF-8') > 500
        ) {
            throw new LocalizedException(__('Enter an acknowledgement reason of 1 to 500 characters.'));
        }
        if (!$this->storage->acknowledge($incidentId, $adminId, $reason, gmdate('Y-m-d H:i:s'))) {
            throw new LocalizedException(__('This incident is no longer open and awaiting acknowledgement.'));
        }
    }

    /**
     * Advance the relevant streak and preserve an open incident through gaps or suppressed observations.
     *
     * @param string $key
     * @param array $signal
     * @param array $previous
     * @param array $routes
     * @param int $observed
     * @param int $minute
     * @param string $at
     * @return string|null
     */
    private function observe(
        string $key,
        array $signal,
        array $previous,
        array $routes,
        int $observed,
        int $minute,
        string $at
    ): ?string {
        $incidentId = isset($previous['incident_id']) ? (int)$previous['incident_id'] : null;
        $recovering = $incidentId !== null;
        $sourceAt = $signal['source_at'];
        if (!$this->policy->eligible($signal['kind'], $signal['subject'], $observed)) {
            if ($previous) {
                $this->storage->remember($key, $minute, $sourceAt, 0, $incidentId);
            }
            return null;
        }
        if ($sourceAt <= (int)($previous['source_at'] ?? 0)) {
            return null;
        }

        $streak = 0;
        $event = null;
        if ($signal['breached'] !== $recovering) {
            $consecutive = (int)($previous['sample_minute'] ?? 0) === $minute - 1;
            $streak = 1 + ($consecutive ? (int)($previous['streak'] ?? 0) : 0);
            if ($streak >= $this->policy->samplesRequired($recovering)) {
                [$event, $incidentId] = $this->transition($incidentId, $signal, $routes, $at);
                $streak = 0;
            }
        }
        if ($previous || $incidentId !== null || $streak > 0) {
            $this->storage->remember($key, $minute, $sourceAt, $streak, $incidentId);
        }
        return $event;
    }

    /**
     * Record a transition and its destination-bound events.
     *
     * @param int|null $incidentId
     * @param array $signal
     * @param array $routes
     * @param string $at
     * @return array
     */
    private function transition(?int $incidentId, array $signal, array $routes, string $at): array
    {
        if ($incidentId === null) {
            $owner = $this->policy->owner($signal['kind'], $signal['subject']);
            $id = $this->storage->open($signal, $owner, $at);
            foreach ($routes as $channel => $fingerprint) {
                $this->storage->enqueue($id, 'opened', $channel, $fingerprint, $at);
            }
            return ['opened', $id];
        }

        $this->storage->recover($incidentId, $at);
        foreach ($this->storage->openingRoutes($incidentId) as $channel => $fingerprint) {
            if (($routes[$channel] ?? null) === $fingerprint) {
                $this->storage->enqueue($incidentId, 'recovered', $channel, $fingerprint, $at);
            }
        }
        return ['recovered', null];
    }
}
