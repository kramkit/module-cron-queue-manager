<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Broker;

use Magento\Framework\Lock\LockManagerInterface;

class Monitor
{
    private const LOCK = 'kramkit_cron_broker_collect';
    private const DEADLINE_MS = 25000;

    /**
     * @param Configuration $configuration
     * @param SnapshotStore $store
     * @param RabbitMq $rabbit
     * @param Artemis $artemis
     * @param LockManagerInterface $locks
     */
    public function __construct(
        private readonly Configuration $configuration,
        private readonly SnapshotStore $store,
        private readonly RabbitMq $rabbit,
        private readonly Artemis $artemis,
        private readonly LockManagerInterface $locks
    ) {
    }

    /**
     * Refresh allowlisted destinations from a dedicated CLI or scheduled worker.
     *
     * @return array{collected: int, failed: int, skipped: bool, results: list<array>}
     */
    public function collect(): array
    {
        $configuration = $this->configuration->read();
        $results = [];
        foreach ($configuration['errors'] as $connection => $failure) {
            $results[] = ['connection' => $connection, 'status' => 'unknown', 'last_failure' => $failure];
        }
        $summary = ['collected' => 0, 'failed' => count($results), 'skipped' => false, 'results' => $results];
        $targets = $configuration['targets'];
        if (!$targets) {
            return $summary;
        }

        try {
            $acquired = $this->locks->lock(self::LOCK, 0);
        } catch (\Exception) {
            return $this->collectionFailure($summary, 'lock_unavailable');
        }
        if (!$acquired) {
            $summary['skipped'] = true;
            return $summary;
        }

        try {
            $previous = $this->store->load(array_keys($targets));
            uasort($targets, static fn (Target $a, Target $b): int =>
                (int) ($previous[$a->id]['attempted_at'] ?? 0) <=> (int) ($previous[$b->id]['attempted_at'] ?? 0));
            $started = hrtime(true);
            foreach ($targets as $target) {
                $remaining = self::DEADLINE_MS - (int) ((hrtime(true) - $started) / 1000000);
                if ($remaining < 100) {
                    $summary['skipped'] = true;
                    break;
                }
                $row = $this->attempt($target, $previous[$target->id] ?? [], min($target->timeoutMs, $remaining));
                $summary['results'][] = $target->identity() + $this->metadata($target, $row, time());
                $counter = $row['last_failure'] === null ? 'collected' : 'failed';
                ++$summary[$counter];
            }
        } catch (\Exception) {
            $summary = $this->collectionFailure($summary, 'snapshot_unavailable');
        } finally {
            try {
                if (!$this->locks->unlock(self::LOCK)) {
                    $summary = $this->collectionFailure($summary, 'lock_release_failed');
                }
            } catch (\Exception) {
                $summary = $this->collectionFailure($summary, 'lock_release_failed');
            }
        }

        return $summary;
    }

    /**
     * Annotate the existing queue report from saved observations and local configuration.
     *
     * @param array $queueSnapshot
     * @param int|null $now
     * @return array
     */
    public function enrich(array $queueSnapshot, ?int $now = null): array
    {
        $now ??= time();
        $configuration = $this->configuration->read();
        $targets = $configuration['targets'];
        $byConnection = [];
        foreach ($targets as $target) {
            $byConnection[$target->connection][] = $target;
        }

        $failure = null;
        try {
            $observations = $this->store->load(array_keys($targets));
        } catch (\Exception) {
            $observations = [];
            $failure = 'snapshot_unavailable';
        }

        $rows = [];
        $resolved = [];
        foreach ($queueSnapshot['queues'] as $row) {
            if ($row['transport'] === 'db') {
                $rows[] = $row;
                continue;
            }

            $connection = $row['connection'] ?? $row['transport'];
            $matching = [];
            foreach ($byConnection[$connection] ?? [] as $target) {
                if ($target->matches($row['name']) && $target->transport === $row['transport']) {
                    $matching[] = $target;
                }
            }

            if (count($matching) === 1) {
                $target = $matching[0];
                if (isset($resolved[$target->id])) {
                    $this->mergeConsumers($rows[$resolved[$target->id]], $row);
                } else {
                    $resolved[$target->id] = count($rows);
                    $rows[] = $this->attach($row, $target, $observations[$target->id] ?? [], $now, $failure);
                }
                continue;
            }

            $reason = $configuration['errors'][$connection] ?? $configuration['errors']['*'] ?? match (true) {
                count($matching) > 1 => 'ambiguous_destination',
                isset($byConnection[$connection]) => 'not_allowlisted',
                $row['transport'] === 'unknown' => 'unresolved_connection',
                default => 'not_configured',
            };
            $row += [
                'connection' => $connection,
                'namespace' => null,
                'destination' => $row['name'],
                'routing_type' => null,
            ];
            $row['broker'] = $this->metadata(null, [], $now, $reason);
            $rows[] = $row;
        }

        foreach (array_diff_key($targets, $resolved) as $target) {
            $row = [
                'name' => $target->destination,
                'consumers' => [],
                'cron_consumers' => [],
                'cron_processes' => [],
                'db_multiple_processes' => [],
                'ready' => null,
                'ready_observed' => 0,
                'retry' => null,
                'processing' => null,
                'failed' => null,
                'failed_observed' => 0,
                'oldest_ready_seconds' => null,
                'oldest_processing_seconds' => null,
            ];
            $rows[] = $this->attach($row, $target, $observations[$target->id] ?? [], $now, $failure);
        }

        usort($rows, static fn (array $a, array $b): int => strcmp($a['name'], $b['name'])
            ?: strcmp($a['transport'], $b['transport'])
            ?: strcmp($a['connection'] ?? '', $b['connection'] ?? '')
            ?: strcmp($a['namespace'] ?? '', $b['namespace'] ?? '')
            ?: strcmp($a['routing_type'] ?? '', $b['routing_type'] ?? ''));
        if ($configuration['errors']) {
            $queueSnapshot['broker_errors'] = array_count_values($configuration['errors']);
        }
        $queueSnapshot['queues'] = $rows;
        return $queueSnapshot;
    }

    /**
     * Combine plain and fully qualified consumer names only after the target is uniquely identified.
     *
     * @param array $existing
     * @param array $alias
     * @return void
     */
    private function mergeConsumers(array &$existing, array $alias): void
    {
        foreach (['consumers', 'cron_consumers'] as $field) {
            array_push($existing[$field], ...$alias[$field]);
            $existing[$field] = array_values(array_unique($existing[$field]));
            sort($existing[$field], SORT_STRING);
        }
        $existing['cron_processes'] += $alias['cron_processes'];
        ksort($existing['cron_processes'], SORT_STRING);
    }

    /**
     * Merge stored evidence into one queue and expose current values only when fresh.
     *
     * @param array $row
     * @param Target $target
     * @param array $observation
     * @param int $now
     * @param string|null $failure
     * @return array
     */
    private function attach(
        array $row,
        #[\SensitiveParameter] Target $target,
        array $observation,
        int $now,
        ?string $failure
    ): array {
        $row = $target->identity() + $row;
        $row['broker'] = $this->metadata($target, $observation, $now, $failure);
        if ($row['broker']['status'] === 'fresh') {
            $row['ready'] = $row['broker']['signals']['ready']['value'];
            $row['processing'] = $row['broker']['signals']['processing']['value'];
        }

        return $row;
    }

    /**
     * Read one destination and persist sanitized numeric evidence or a failure category.
     *
     * @param Target $target
     * @param array $previous
     * @param int $timeout
     * @return array
     */
    private function attempt(#[\SensitiveParameter] Target $target, array $previous, int $timeout): array
    {
        try {
            $signals = $target->type === 'rabbitmq' ? $this->rabbit->read($target, $timeout)
                : $this->artemis->read($target, $timeout);
            $failure = $signals ? null : 'unsupported_metrics';
            $signals = $signals ?: null;
        } catch (ReadFailure $error) {
            $signals = null;
            $failure = $error->category;
        }
        return $this->store->save($target, time(), $signals, $failure, $previous);
    }

    /**
     * Present observation age, source, validity and capabilities alongside every value.
     *
     * @param Target|null $target
     * @param array $row
     * @param int $now
     * @param string|null $failure
     * @return array
     */
    private function metadata(
        #[\SensitiveParameter] ?Target $target,
        array $row,
        int $now,
        ?string $failure = null
    ): array {
        if ($target === null || ($row['source_id'] ?? null) !== $target->source) {
            $row = [];
        }
        $observed = isset($row['observed_at']) ? (int) $row['observed_at'] : null;
        $attempted = isset($row['attempted_at']) ? (int) $row['attempted_at'] : null;
        $age = $observed === null ? null : max(0, $now - $observed);
        $failure ??= $row['last_failure'] ?? null;

        $status = match (true) {
            $observed === null => 'unknown',
            $failure !== null, $age >= $target->staleAfter, $observed > $now => 'stale',
            default => 'fresh',
        };
        $stored = json_decode($row['signals'] ?? 'null', true);
        $values = is_array($stored) ? Signals::normalize($stored) : [];
        $supported = array_fill_keys(Signals::supported($target?->origin), true);
        $capabilities = [];
        $signals = [];
        foreach (Signals::UNITS as $name => $unit) {
            $capabilities[$name] = isset($supported[$name]);
            $value = $capabilities[$name] ? ($values[$name] ?? null) : null;

            $signals[$name] = [
                'value' => $value,
                'unit' => $unit,
                'origin' => $target?->origin,
                'validity' => $value !== null ? $status : 'unknown',
                'observed_at' => $value !== null ? $observed : null,
                'age_seconds' => $value !== null ? $age : null,
                'last_failure' => $failure,
            ];
        }

        return [
            'status' => $status,
            'origin' => $target?->origin,
            'observed_at' => $observed,
            'age_seconds' => $age,
            'last_attempt_at' => $attempted,
            'last_failure' => $failure,
            'capabilities' => $capabilities,
            'signals' => $signals,
        ];
    }

    /**
     * Record a failure spanning the whole collection.
     *
     * @param array $summary
     * @param string $failure
     * @return array
     */
    private function collectionFailure(array $summary, string $failure): array
    {
        ++$summary['failed'];
        $summary['results'][] = ['connection' => '*', 'status' => 'unknown', 'last_failure' => $failure];
        return $summary;
    }
}
