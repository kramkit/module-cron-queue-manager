<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model;

use KramKit\CronQueueManager\Api\CompletionEvidenceInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;

class Workflows
{
    /**
     * @param DeploymentConfig $config
     * @param ResourceConnection $resource
     * @param Incident\Policy $policy
     * @param CompletionEvidenceInterface[] $providers
     */
    public function __construct(
        private readonly DeploymentConfig $config,
        private readonly ResourceConnection $resource,
        private readonly Incident\Policy $policy,
        private readonly array $providers = []
    ) {
    }

    /**
     * Map explicitly named workloads to business questions without inferring delivery from a successful job.
     *
     * @param array $report
     * @return array
     */
    public function rows(array $report): array
    {
        $jobs = array_column($report['cron']['jobs'], null, 'code');
        $queues = [];
        foreach ($report['queues']['queues'] as $queue) {
            $queues[$queue['name']][] = $queue;
        }
        $mapping = $this->config->get('kramkit_cron_queue/workflows', []);
        $rows = [];
        foreach ($this->definitions() as $id => [$name, $kind, $subject, $check]) {
            $entry = $mapping[$id] ?? [];
            $kind = in_array($entry['kind'] ?? null, ['cron', 'queue'], true) ? $entry['kind'] : $kind;
            $subject = $this->label($entry['subject'] ?? null) ?? $subject;
            $connection = $this->label($entry['connection'] ?? null);
            $matches = array_filter($queues[$subject] ?? [], static fn ($row) =>
                !$connection || ($row['connection'] ?? $row['transport']) === $connection);
            $queue = count($matches) === 1 ? reset($matches) : null;
            $job = $jobs[$subject] ?? null;
            $evidence = __('Unknown');
            $registryChecked = false;
            if ($kind === 'cron' && $job && count($job['groups']) === 1) {
                $evidence = $job['last_success'] ? __('Job succeeded at %1', $job['last_success'])
                    : __('No observed success');
            } elseif ($kind === 'queue' && $queue !== null) {
                $evidence = __('Ready %1 · processing %2', $queue['ready'] ?? '—', $queue['processing'] ?? '—');
            } elseif ($kind === 'queue' && count($matches) > 1) {
                $evidence = __('Multiple routes. Specify a connection.');
            }
            if ($id === 'index' && $kind === 'cron' && $subject === 'indexer_update_all_views') {
                [$evidence, $registryChecked] = $this->indexes($evidence);
            }
            $policyId = $kind === 'queue' && $queue ? $this->policy->externalSubject($queue) : null;
            $scope = $this->label($entry['scope'] ?? null);
            $observed = strtotime($report['observed_at'] . ' UTC');
            $completion = $this->completion($id, $kind, $subject, $connection, $scope);
            $verified = $completion !== null && $completion > 0 && $completion <= $observed;
            $deadline = $entry['deadline_minutes'] ?? null;
            $hasDeadline = is_int($deadline) && $deadline >= 1 && $deadline <= 525600;
            $rows[] = [
                'id' => $id,
                'name' => (string)$name,
                'kind' => $kind,
                'subject' => $subject,
                'connection' => $connection,
                'scope' => $scope ?? (string)__('All stores'),
                'owner' => $this->label($entry['owner'] ?? null) ?? $this->policy->owner($kind, $policyId ?? $subject),
                'evidence' => (string)$evidence,
                'registry_checked' => $registryChecked,
                'completed_at' => $verified ? gmdate('Y-m-d H:i:s', $completion) : null,
                'deadline_minutes' => $hasDeadline ? $deadline : null,
                'late' => $verified && $hasDeadline ? $observed - $completion > 60 * $deadline : null,
                'check' => (string)$check
            ];
        }
        return $rows;
    }

    /**
     * Accept completion only from the adapter explicitly associated with the workflow.
     *
     * @param string $id
     * @param string $kind
     * @param string $subject
     * @param string|null $connection
     * @param string|null $scope
     * @return int|null
     */
    private function completion(
        string $id,
        string $kind,
        string $subject,
        ?string $connection,
        ?string $scope
    ): ?int {
        $provider = $this->providers[$id] ?? null;
        if (!$provider instanceof CompletionEvidenceInterface) {
            return null;
        }
        try {
            return $provider->latest($id, $kind, $subject, $connection, $scope);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Read the native index registry without any customer, order or message content.
     *
     * @param mixed $fallback
     * @return array
     */
    private function indexes(mixed $fallback): array
    {
        try {
            $db = $this->resource->getConnection();
            $states = $db->fetchCol($db->select()->from($this->resource->getTableName('indexer_state'), ['status']));
            if ($states) {
                $valid = count(array_filter($states, static fn ($status) => $status === 'valid'));
                return [__('%1 of %2 index states valid', $valid, count($states)), true];
            }
        } catch (\Exception) {
            return [__('Index state unavailable'), false];
        }
        return [$fallback, false];
    }

    /**
     * Return the built-in workflow map.
     *
     * @return array
     */
    private function definitions(): array
    {
        return [
            'prices' => [__('Catalog prices'), 'cron', 'catalogrule_apply_all',
                __('Check an affected SKU, website, customer group and rule date.')],
            'inventory' => [__('Inventory reservations'), 'queue', 'inventory.reservations.updateSalabilityStatus',
                __('Compare reservations and salable quantity for the intended stock.')],
            'bulk' => [__('Bulk API'), 'queue', 'async.operations.all',
                __('Check operation results under the original bulk UUID.')],
            'exports' => [__('Scheduled exports'), 'queue', 'export',
                __('Verify the target file timestamp and row count. Map a custom export scheduler if needed.')],
            'email' => [__('Order email'), 'cron', 'sales_send_order_emails',
                __('Check asynchronous sending settings and provider delivery events.')],
            'index' => [__('Index freshness'), 'cron', 'indexer_update_all_views',
                __('Registry state only. Compare changelog versions and the storefront result.')]
        ];
    }

    /**
     * Normalize deployment labels.
     *
     * @param mixed $value
     * @return string|null
     */
    private function label(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, 255) : null;
    }
}
