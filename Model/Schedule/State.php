<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Schedule;

class State
{
    /**
     * @param Repository $repository
     * @param Definitions $definitions
     */
    public function __construct(
        private readonly Repository $repository,
        private readonly Definitions $definitions
    ) {
    }

    /**
     * Determine whether a policy changes Magento's native scheduling behavior.
     *
     * @param array|null $policy
     * @return bool
     */
    public function isActive(?array $policy): bool
    {
        return (bool) ($policy['paused'] ?? false) || ($policy['expression'] ?? null) !== null;
    }

    /**
     * An active control stays on hold if its approved registration or source has changed.
     *
     * @param array|null $policy
     * @param array|null $definition
     * @return bool
     */
    public function isDrifted(?array $policy, ?array $definition): bool
    {
        return $this->isActive($policy)
            && ($definition === null || $policy['definition_hash'] !== $definition['definition_hash']);
    }

    /**
     * Check whether a job is paused or held and may neither claim nor queue a replacement.
     *
     * @param array $policy
     * @param array|null $definition
     * @return bool
     */
    public function isHeld(array $policy, ?array $definition): bool
    {
        return $this->isActive($policy) && (
            (bool) $policy['paused']
            || $this->isDrifted($policy, $definition)
            || !$definition['enabled']
            || $this->isOverrideApprovalRevoked($policy, $definition)
        );
    }

    /**
     * Identify an override whose deployment approval is no longer in effect.
     *
     * @param array|null $policy
     * @param array $definition
     * @return bool
     */
    public function isOverrideApprovalRevoked(?array $policy, array $definition): bool
    {
        return ($policy['expression'] ?? null) !== null
            && !$this->definitions->permits($definition, $policy['job_code'], 'schedule');
    }

    /**
     * Prevent a one-off recovery request from bypassing a pause or drift hold.
     *
     * @param string $jobCode
     * @return bool
     */
    public function permitsRecovery(string $jobCode): bool
    {
        return $this->recoveryHash($jobCode) !== null;
    }

    /**
     * Pin a recovery request to a currently enabled, runnable native definition.
     *
     * @param string $jobCode
     * @param bool $reloadApproval
     * @return string|null
     */
    public function recoveryHash(string $jobCode, bool $reloadApproval = false): ?string
    {
        if (!$this->definitions->permitsRecovery($jobCode, $reloadApproval)) {
            return null;
        }
        $definition = $this->definitions->forJob($jobCode);
        if ($definition === null || !$definition['enabled']) {
            return null;
        }
        $policy = $this->repository->policy($jobCode);
        return $policy === null || !$this->isHeld($policy, $definition) ? $definition['definition_hash'] : null;
    }

    /**
     * Summarize active controls in one policy query for Admin and CLI reporting.
     *
     * @return array<string, array{state: string, expression: ?string}>
     */
    public function overview(): array
    {
        $controls = [];
        foreach ($this->repository->activePolicies() as $policy) {
            $code = $policy['job_code'];
            $definition = $this->definitions->forJob($code);
            $state = match (true) {
                $this->isDrifted($policy, $definition) => 'drifted',
                (bool) $policy['paused'] => 'paused',
                $this->isHeld($policy, $definition) => 'held',
                default => 'override',
            };
            $controls[$code] = [
                'state' => $state,
                'expression' => $state === 'override' ? $policy['expression'] : null,
            ];
        }
        return $controls;
    }
}
