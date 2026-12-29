<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Schedule;

use Magento\Cron\Model\ConfigInterface;

class NativeConfig implements ConfigInterface
{
    // Keep native group filters nonempty when all jobs in a group are held.
    // A NUL cannot appear in crontab XML, and this inert entry has no schedule or callback.
    private const EMPTY_GROUP_CODE = "\0kramkit_cron_hold";

    /**
     * @param ConfigInterface $source
     * @param Repository $repository
     * @param Definitions $definitions
     * @param State $state
     */
    public function __construct(
        private readonly ConfigInterface $source,
        private readonly Repository $repository,
        private readonly Definitions $definitions,
        private readonly State $state
    ) {
    }

    /**
     * Apply overrides and keep held jobs out of native generation, cleanup and selection.
     *
     * @return array
     */
    public function getJobs(): array
    {
        $source = $this->source->getJobs();
        $jobs = $source;
        foreach ($this->repository->activePolicies() as $policy) {
            $code = $policy['job_code'];
            $definition = $this->definitions->forJob($code, $source);
            $held = $this->state->isHeld($policy, $definition);
            foreach ($source as $group => $entries) {
                foreach (array_keys($entries) as $entry) {
                    if (strcasecmp((string) $entry, $code) !== 0) {
                        continue;
                    }
                    if ($held) {
                        unset($jobs[$group][$entry]);
                        continue;
                    }
                    unset($jobs[$group][$entry]['config_path']);
                    $jobs[$group][$entry]['schedule'] = $policy['expression'];
                }
            }
        }
        foreach ($source as $group => $entries) {
            if ($entries && !$jobs[$group]) {
                $jobs[$group][self::EMPTY_GROUP_CODE] = [];
            }
        }
        return $jobs;
    }
}
