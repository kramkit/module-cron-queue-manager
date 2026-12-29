<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Schedule;

use Magento\Cron\Model\ConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;

class Definitions
{
    /**
     * @param ConfigInterface $cronConfig
     * @param ScopeConfigInterface $scopeConfig
     * @param DeploymentConfig $deployment
     * @param TimezoneInterface $timezone
     */
    public function __construct(
        private readonly ConfigInterface $cronConfig,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly DeploymentConfig $deployment,
        private readonly TimezoneInterface $timezone
    ) {
    }

    /**
     * Resolve the job from the same scope that cron:run uses.
     *
     * @param string $code
     * @param array|null $jobs
     * @return array|null
     */
    public function forJob(string $code, ?array $jobs = null): ?array
    {
        if (!$this->validCode($code)) {
            return null;
        }

        $groups = [];
        $lookup = strtolower($code);
        foreach ($jobs ?? $this->cronConfig->getJobs() as $group => $entries) {
            foreach ($entries as $name => $entry) {
                if (strtolower((string) $name) === $lookup) {
                    $groups[] = [(string) $group, (string) $name, $entry];
                }
            }
        }
        if (count($groups) !== 1 || $groups[0][1] !== $code) {
            return null;
        }

        [$group, , $job] = $groups[0];
        $instance = $job['instance'] ?? null;
        $method = $job['method'] ?? null;
        if (!is_string($instance) || trim($instance) === '' || !is_string($method) || trim($method) === '') {
            return null;
        }

        $path = $job['config_path'] ?? null;
        $configured = is_string($path) ? $this->adminValue($path) : null;
        $source = $configured ?: ($job['schedule'] ?? null);
        $source = is_string($source) && strlen($source) <= 255 ? trim($source) : null;
        $timezone = (string) $this->timezone->getConfigTimezone(ScopeInterface::SCOPE_STORE, Store::ADMIN_CODE);
        $ahead = (int) $this->adminValue('system/cron/' . $group . '/schedule_ahead_for');
        $lifetime = (int) $this->adminValue('system/cron/' . $group . '/schedule_lifetime');
        $frequency = (int) $this->adminValue('system/cron/' . $group . '/schedule_generate_every');
        $separate = (bool) $this->adminValue('system/cron/' . $group . '/use_separate_process');
        $enabled = $this->enabled($group) && $ahead > 0 && $lifetime > 0;
        $handler = ltrim($instance, '\\') . '::' . $method;

        return [
            'group' => $group,
            'handler' => $handler,
            'source' => $source,
            'source_path' => $configured ? $path : null,
            'timezone' => $timezone ?: 'UTC',
            'enabled' => $enabled,
            'ahead' => $ahead,
            'definition_hash' => hash('sha256', json_encode([
                $code, $group, $handler, $path, $source, $timezone, $ahead, $lifetime, $frequency, $separate,
            ], JSON_THROW_ON_ERROR)),
        ];
    }

    /**
     * Validate a native job identifier before doing a database lookup.
     *
     * @param string $code
     * @return bool
     */
    public function validCode(string $code): bool
    {
        return $code !== '' && strlen($code) <= 255 && preg_match('/\A[a-zA-Z0-9_.-]+\z/', $code) === 1;
    }

    /**
     * Verify deployment approval against the exact registration and action.
     *
     * @param array $definition
     * @param string $code
     * @param string $action
     * @return bool
     */
    public function permits(array $definition, string $code, string $action): bool
    {
        $list = $this->deployment->get('kramkit_cron_queue/' . $action . '_jobs', []);
        return $definition['enabled'] && is_array($list)
            && ($list[$code] ?? null) === $definition['group'] . '|' . $definition['handler'];
    }

    /**
     * Check the deployment allowlist for one-off recovery requests and claims.
     *
     * @param string $code
     * @param bool $reload
     * @return bool
     */
    public function permitsRecovery(string $code, bool $reload = false): bool
    {
        if ($reload) {
            // A worker may have read deployment configuration well before it reaches this claim.
            $this->deployment->resetData();
        }
        $list = $this->deployment->get('kramkit_cron_queue/recoverable_jobs', []);
        return is_array($list) && in_array($code, $list, true);
    }

    /**
     * Check the global cron switch and optional deployment block for this group.
     *
     * @param string $group
     * @return bool
     */
    private function enabled(string $group): bool
    {
        $disabled = $this->deployment->get('kramkit_cron_queue/schedule_disabled_groups', []);
        // The cache lock backend does a load/save sequence without an atomic acquire.
        $provider = $this->deployment->get('lock/provider', 'db');
        return (bool) $this->deployment->get('cron/enabled', true)
            && $provider !== 'cache' && is_array($disabled) && !in_array($group, $disabled, true);
    }

    /**
     * Read a value in the native worker's store scope.
     *
     * @param string $path
     * @return mixed
     */
    private function adminValue(string $path): mixed
    {
        return $this->scopeConfig->getValue($path, ScopeInterface::SCOPE_STORE, Store::ADMIN_CODE);
    }
}
