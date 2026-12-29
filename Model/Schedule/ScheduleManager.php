<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Cron\Model\Schedule;
use Magento\Cron\Observer\ProcessCronQueueObserver;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Throwable;

class ScheduleManager
{
    public const ACTIONS = ['schedule', 'pause', 'resume', 'restore'];
    private const DATETIME = 'Y-m-d H:i:s';
    private const MINUTE = 'Y-m-d H:i:00';
    private const LIFETIME = 600;

    /**
     * @param Definitions $definitions
     * @param Expression $expression
     * @param Repository $repository
     * @param State $state
     * @param LockManagerInterface $locks
     * @param CacheInterface $cache
     */
    public function __construct(
        private readonly Definitions $definitions,
        private readonly Expression $expression,
        private readonly Repository $repository,
        private readonly State $state,
        private readonly LockManagerInterface $locks,
        private readonly CacheInterface $cache
    ) {
    }

    /**
     * Show the source schedule, current policy, operation eligibility and recent changes.
     *
     * @param string $code
     * @param int $now
     * @return array
     */
    public function inspect(string $code, int $now): array
    {
        $definition = $this->definition($code);
        $policy = $this->repository->policy($code);
        $held = $policy !== null && $this->state->isHeld($policy, $definition);
        $source = $this->source($definition);
        $effective = $held || !$definition['enabled'] ? null : ($policy['expression'] ?? $source['expression'] ?? null);
        $timezone = new DateTimeZone($definition['timezone']);

        return [
            'definition' => $definition,
            'policy' => $policy,
            'held' => $held,
            'drifted' => $this->state->isDrifted($policy, $definition),
            'effective' => $effective,
            'source_occurrences' => $source ? $this->expression->upcoming($source['slots'], $timezone, $now) : [],
            'effective_occurrences' => $effective === null ? [] : $this->expression->upcoming(
                $this->expression->compile($effective)['slots'],
                $timezone,
                $now
            ),
            'actions' => array_values(array_filter(self::ACTIONS, fn (string $action): bool =>
                $source !== null && $this->allowed($definition, $policy, $code, $action))),
            'history' => $this->repository->recent($code),
        ];
    }

    /**
     * Simulate the new policy and identify each pending row the change would remove or mark missed.
     *
     * @param string $code
     * @param string $action
     * @param string $input
     * @param int $now
     * @return array
     */
    public function preview(string $code, string $action, string $input, int $now): array
    {
        $definition = $this->definition($code);
        $policy = $this->repository->policy($code);
        $proposal = $this->proposal($definition, $policy, $code, $action, $input, $now);
        $durations = $this->repository->durations($code);
        $times = $proposal['times'];
        return $proposal + [
            'code' => $code,
            'action' => $action,
            'group' => $definition['group'],
            'requested_at' => $now,
            'sample' => count($durations),
            'max_duration' => $durations ? max($durations) : null,
            'shortest_gap' => count($times) === 5 ? min(array_map(
                static fn (int $left, int $right): int => $right - $left,
                array_slice($times, 0, 4),
                array_slice($times, 1)
            )) : null,
        ];
    }

    /**
     * Recheck approval, definition, pending rows and policy while holding both native locks.
     *
     * @param array $review
     * @param int $adminId
     * @param int $now
     * @return void
     * @throws LocalizedException
     */
    public function apply(array $review, int $adminId, int $now): void
    {
        if ($adminId < 1 || $review['requested_at'] > $now || $review['requested_at'] + self::LIFETIME < $now) {
            throw new LocalizedException(__('This review expired. Preview the change again.'));
        }

        $definition = $this->definition($review['code']);
        $group = $definition['group'];
        if ($group !== $review['group']) {
            throw new LocalizedException(__('The cron registration changed. Preview the change again.'));
        }

        $groupLock = ProcessCronQueueObserver::LOCK_PREFIX . $group;
        // Match Magento's existing execution lock name.
        // phpcs:ignore Magento2.Security.InsecureFunction
        $jobLock = ProcessCronQueueObserver::LOCK_PREFIX . md5($group . '_' . $review['code']);
        if (!$this->locks->lock($groupLock, 0)) {
            throw new LocalizedException(__('The cron group is busy. Preview the change after this cycle.'));
        }
        try {
            if ($jobLock === $groupLock || !$this->locks->lock($jobLock, 0)) {
                throw new LocalizedException(__('This cron job is busy. Preview the change after it finishes.'));
            }
            try {
                $this->commit($review, $adminId, $now);
            } finally {
                $this->locks->unlock($jobLock);
            }
        } finally {
            $this->locks->unlock($groupLock);
        }
    }

    /**
     * Commit the new policy, reviewed row changes and audit together.
     *
     * @param array $review
     * @param int $adminId
     * @param int $now
     * @return void
     * @throws LocalizedException
     */
    private function commit(array $review, int $adminId, int $now): void
    {
        $code = $review['code'];
        $connection = $this->repository->connection();
        $connection->beginTransaction();
        try {
            $definition = $this->definition($code);
            $policy = $this->repository->policy($code, true);
            $current = $this->proposal(
                $definition,
                $policy,
                $code,
                $review['action'],
                $review['new_policy']['expression'] ?? '',
                $now,
                true
            );
            if ($definition['group'] !== $review['group'] || $current['signature'] !== $review['signature']) {
                throw new LocalizedException(__('The job configuration or pending schedules changed. Preview again.'));
            }
            if ($current['blocker'] !== null) {
                throw new LocalizedException($current['blocker']);
            }

            $affected = $current['affected'];
            if ($this->repository->remove($code, array_column($affected, 'schedule_id')) !== count($affected)) {
                throw new LocalizedException(__('The pending schedules changed. Preview the change again.'));
            }
            $missed = $current['missed'];
            if ($missed && $this->repository->markMissed(
                $code,
                array_column($missed, 'schedule_id'),
                gmdate(self::MINUTE, $now)
            ) !== count($missed)) {
                throw new LocalizedException(__('The pending schedules changed. Preview the change again.'));
            }
            $next = $current['new_policy'];
            $this->repository->save($next);
            $this->repository->record([
                'job_code' => $code,
                'group_code' => $definition['group'],
                'admin_id' => $adminId,
                'action' => $review['action'],
                'definition_hash' => $next['definition_hash'],
                'before_expression' => $policy['expression'] ?? null,
                'after_expression' => $next['expression'],
                'before_paused' => (int) ($policy['paused'] ?? 0),
                'after_paused' => (int) $next['paused'],
                'affected_rows' => json_encode([
                    ...$affected,
                    ...array_map(static fn (array $row): array => $row + ['effect' => 'missed'], $missed),
                ], JSON_THROW_ON_ERROR),
                'requested_at' => gmdate(self::DATETIME, $review['requested_at']),
                'completed_at' => gmdate(self::DATETIME, $now),
            ]);

            // Clear only this group's generation marker while the worker still cannot generate.
            $key = ProcessCronQueueObserver::CACHE_KEY_LAST_SCHEDULE_GENERATE_AT . $definition['group'];
            if (!$this->cache->remove($key) && (int) $this->cache->load($key) > 0) {
                throw new LocalizedException(__('Could not refresh the native cron generation marker.'));
            }
            $connection->commit();
        } catch (Throwable $exception) {
            $connection->rollBack();
            throw $exception;
        }
    }

    /**
     * Calculate a review fingerprint independent of the moving occurrence preview.
     *
     * @param array $definition
     * @param array|null $policy
     * @param string $code
     * @param string $action
     * @param string $input
     * @param int $now
     * @param bool $lock
     * @return array
     * @throws LocalizedException
     */
    private function proposal(
        array $definition,
        ?array $policy,
        string $code,
        string $action,
        string $input,
        int $now,
        bool $lock = false
    ): array {
        $source = $this->source($definition);
        if ($source === null || !$this->allowed($definition, $policy, $code, $action)) {
            throw new LocalizedException(__('This scheduling action is unavailable. Review the current job settings.'));
        }

        $override = $policy['expression'] ?? null;
        $paused = (bool) ($policy['paused'] ?? false);
        if ($action === 'schedule') {
            $override = $this->expression->compile($input)['expression'];
            if ($override === ($policy['expression'] ?? null)) {
                throw new LocalizedException(__('The proposed override matches the current override.'));
            }
        } elseif ($action === 'pause') {
            $paused = true;
        } elseif ($action === 'resume') {
            $paused = false;
        } elseif ($action === 'restore') {
            $override = null;
        }

        $effective = $override ?? $source['expression'];
        $slots = $this->expression->compile($effective)['slots'];
        $timezone = new DateTimeZone($definition['timezone']);
        $times = $paused ? [] : $this->expression->upcoming($slots, $timezone, $now);
        if (!$paused && count($times) !== 5) {
            throw new LocalizedException(
                __('The proposed expression does not have five occurrences in the preview range.')
            );
        }
        $rows = $this->repository->pending($code, $lock);
        $restoringHold = $action === 'restore' && (
            $this->state->isDrifted($policy, $definition)
            || $this->state->isOverrideApprovalRevoked($policy, $definition)
        );
        $effects = $this->affected($rows, $slots, $timezone, $paused, $now, $restoringHold);
        $next = [
            'job_code' => $code,
            'expression' => $override,
            'paused' => (int) $paused,
            'definition_hash' => $definition['definition_hash'],
            'revision' => 1 + (int) ($policy['revision'] ?? 0),
        ];

        return $effects + [
            'times' => $times,
            'expression' => $paused ? null : $effective,
            'new_policy' => $next,
            'signature' => hash('sha256', json_encode([
                $action,
                $next,
                $rows,
                $restoringHold,
                $effects['affected'],
                $effects['missed'],
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Identify removable future rows and past-minute rows eligible for a reviewed restore from a hold.
     *
     * @param array $rows
     * @param array $slots
     * @param DateTimeZone $timezone
     * @param bool $paused
     * @param int $now
     * @param bool $restoringHold
     * @return array
     */
    private function affected(
        array $rows,
        array $slots,
        DateTimeZone $timezone,
        bool $paused,
        int $now,
        bool $restoringHold
    ): array {
        if (count($rows) > Repository::PENDING_LIMIT) {
            return [
                'affected' => [],
                'missed' => [],
                'blocker' => __('Too many pending or running rows to review safely.'),
            ];
        }

        $affected = [];
        $missed = [];
        $blocker = null;
        $cutoff = gmdate(self::DATETIME, $now);
        $currentMinute = gmdate(self::MINUTE, $now);
        $utc = new DateTimeZone('UTC');
        foreach ($rows as $row) {
            $scheduled = $row['scheduled_at'];
            if ($row['status'] !== Schedule::STATUS_PENDING || $scheduled === null || $scheduled < '1970-01-01') {
                $blocker = __('This job has running, due, or undated entries. Review its native history first.');
                continue;
            }

            $native = str_ends_with($scheduled, ':00') && $row['recovery_id'] === null
                && $row['executed_at'] === null && $row['finished_at'] === null && !(bool) $row['has_message'];
            if ($restoringHold && $row['recovery_id'] !== null) {
                $blocker = __('A pending recovery conflicts with this restore. Review the recovery first.');
                continue;
            }
            $entry = [
                'schedule_id' => (int) $row['schedule_id'],
                'scheduled_at' => $scheduled,
                'created_at' => $row['created_at'],
            ];
            if ($scheduled <= $cutoff) {
                if ($restoringHold && $native && $scheduled < $currentMinute) {
                    $missed[] = $entry;
                    continue;
                }
                if ($restoringHold && $native) {
                    // Magento can generate the current minute again as soon as the job is visible.
                    $blocker = __('A pending entry is due this minute. Preview the restore after this minute ends.');
                } else {
                    $blocker = __('This job has running, due, or undated entries. Review its native history first.');
                }
                continue;
            }

            if (!$native) {
                if ($paused || str_ends_with($scheduled, ':00')) {
                    $blocker = __('A protected pending entry conflicts with this change. Let it complete first.');
                }
                continue;
            }

            $time = (new DateTimeImmutable($scheduled, $utc))->getTimestamp();
            if ($paused || !$this->expression->matches($slots, $timezone, $time)) {
                $affected[] = $entry;
            }
        }
        return ['affected' => $affected, 'missed' => $missed, 'blocker' => $blocker];
    }

    /**
     * Resolve a uniquely registered job or present an actionable error.
     *
     * @param string $code
     * @return array
     * @throws LocalizedException
     */
    private function definition(string $code): array
    {
        $definition = $this->definitions->forJob($code);
        if ($definition === null) {
            throw new LocalizedException(__('Choose a job that is registered in exactly one Magento cron group.'));
        }
        return $definition;
    }

    /**
     * Accept a job's source only if it is usable as a revert path.
     *
     * @param array $definition
     * @return array|null
     */
    private function source(array $definition): ?array
    {
        try {
            return $definition['source'] === null ? null : $this->expression->compile($definition['source'], true);
        } catch (LocalizedException) {
            return null;
        }
    }

    /**
     * Restrict transitions by native registration, deployment approval and current policy.
     *
     * @param array $definition
     * @param array|null $policy
     * @param string $code
     * @param string $action
     * @return bool
     */
    private function allowed(array $definition, ?array $policy, string $code, string $action): bool
    {
        if (!in_array($action, self::ACTIONS, true) || !$this->definitions->permits($definition, $code, $action)) {
            return false;
        }
        $drifted = $this->state->isDrifted($policy, $definition);
        $paused = (bool) ($policy['paused'] ?? false);
        $override = $policy['expression'] ?? null;
        return match ($action) {
            'schedule' => !$paused && !$drifted,
            'pause' => !$paused && !$drifted,
            'resume' => $paused && !$drifted && ($override === null || $this->definitions->permits(
                $definition,
                $code,
                'schedule'
            )),
            'restore' => $override !== null || $drifted,
        };
    }
}
