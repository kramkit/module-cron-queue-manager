<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Plugin;

use DateTimeImmutable;
use DateTimeZone;
use KramKit\CronQueueManager\Model\Schedule\Definitions;
use KramKit\CronQueueManager\Model\Schedule\Expression;
use KramKit\CronQueueManager\Model\Schedule\Repository;
use KramKit\CronQueueManager\Model\Schedule\State;
use Magento\Cron\Model\Schedule;

class ScheduleClaim
{
    /**
     * @param Repository $repository
     * @param Definitions $definitions
     * @param State $state
     * @param Expression $expression
     */
    public function __construct(
        private readonly Repository $repository,
        private readonly Definitions $definitions,
        private readonly State $state,
        private readonly Expression $expression
    ) {
    }

    /**
     * Recheck the policy under the native execution lock immediately before claiming the row.
     *
     * @param Schedule $subject
     * @param callable $proceed
     * @return bool
     */
    public function aroundTryLockJob(Schedule $subject, callable $proceed): bool
    {
        $code = (string) $subject->getJobCode();
        $replacement = $this->repository->replacement((int) $subject->getId());
        if ($replacement !== null) {
            $hash = $replacement['definition_hash'];
            return $replacement['job_code'] === $code && $hash !== null
                && $hash === $this->state->recoveryHash($code, reloadApproval: true) && $proceed();
        }
        $policy = $this->repository->policy($code);
        if (!$this->state->isActive($policy)) {
            return $proceed();
        }

        $definition = $this->definitions->forJob($code);
        if ($this->state->isHeld($policy, $definition)) {
            return false;
        }

        $scheduled = (string) $subject->getScheduledAt();
        // The module's one-off recoveries use an off-minute time and are reviewed separately.
        if (!str_ends_with($scheduled, ':00')) {
            return $proceed();
        }

        $timezone = new DateTimeZone($definition['timezone']);
        $slots = $this->expression->compile($policy['expression'])['slots'];
        $time = (new DateTimeImmutable($scheduled, new DateTimeZone('UTC')))->getTimestamp();
        return $this->expression->matches($slots, $timezone, $time) && $proceed();
    }
}
