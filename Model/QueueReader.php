<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\MessageQueue\ConnectionTypeResolver;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface;
use Magento\Framework\Module\Manager as ModuleManager;

class QueueReader
{
    private const QUEUE_LIMIT = 500;
    private const STATUS_LIMIT = 2000;
    private const QUEUE_EDGE_LIMIT = 33;
    private const QUEUE_BATCH_SIZE = 32;

    /**
     * @param ConfigInterface $consumerConfig
     * @param DeploymentConfig $deploymentConfig
     * @param ConnectionTypeResolver $connectionTypeResolver
     * @param ResourceConnection $resource
     * @param ModuleManager $moduleManager
     */
    public function __construct(
        private readonly ConfigInterface $consumerConfig,
        private readonly DeploymentConfig $deploymentConfig,
        private readonly ConnectionTypeResolver $connectionTypeResolver,
        private readonly ResourceConnection $resource,
        private readonly ModuleManager $moduleManager
    ) {
    }

    /**
     * Read a diagnostic snapshot using native consumer settings and database status rows.
     *
     * @param int $now
     * @return array{queues: list<array{
     *     name: string, transport: string, connection: string, consumers: list<string>, cron_consumers: list<string>,
     *     cron_processes: array<string, int>, db_multiple_processes: list<string>,
     *     ready: ?int, ready_observed: int, retry: ?int, processing: ?int, failed: ?int, failed_observed: int,
     *     oldest_ready_seconds: ?int, oldest_ready_exact: bool,
     *     oldest_processing_seconds: ?int, oldest_processing_exact: bool
     * }>, limited: bool, unavailable: bool}
     */
    public function read(int $now): array
    {
        $unavailable = false;
        $limited = false;
        $queues = $this->configuredQueues($unavailable);
        try {
            if ($this->moduleManager->isEnabled('Magento_MysqlMq')) {
                $queues['db'] ??= [];
                $this->readDatabase($queues['db'], $now, $limited, $unavailable);
            } elseif (!empty($queues['db'])) {
                $unavailable = true;
            }
        } catch (\Exception) {
            $unavailable = true;
        }

        $rows = array_merge(...array_map('array_values', array_values($queues)));
        foreach ($rows as &$row) {
            $row['consumers'] = array_values(array_unique($row['consumers']));
            $row['cron_consumers'] = array_values(array_unique($row['cron_consumers']));
            sort($row['consumers'], SORT_STRING);
            sort($row['cron_consumers'], SORT_STRING);
            ksort($row['cron_processes'], SORT_STRING);
            $row['db_multiple_processes'] = array_keys($row['db_multiple_processes']);
            sort($row['db_multiple_processes'], SORT_STRING);
        }
        unset($row);
        usort($rows, static fn (array $a, array $b): int => strcmp($a['name'], $b['name'])
            ?: strcmp($a['transport'], $b['transport'])
            ?: strcmp($a['connection'], $b['connection']));

        return ['queues' => $rows, 'limited' => $limited, 'unavailable' => $unavailable];
    }

    /**
     * Keep external queues separate by connection and merge consumers of the native database tables.
     *
     * @param bool $unavailable
     * @return array
     */
    private function configuredQueues(bool &$unavailable): array
    {
        try {
            $runByCron = $this->deploymentConfig->get('cron/enabled', 1)
                && $this->deploymentConfig->get('cron_consumers_runner/cron_run', true);
            $allowlist = $this->deploymentConfig->get('cron_consumers_runner/consumers', []);
            $processes = $this->deploymentConfig->get('cron_consumers_runner/multiple_processes', []);
            if (!is_array($allowlist) || !is_array($processes)) {
                throw new \UnexpectedValueException('Invalid cron consumer runner configuration.');
            }
        } catch (\Exception) {
            $unavailable = true;
            $runByCron = false;
            $allowlist = [];
            $processes = [];
        }

        $queues = [];
        try {
            foreach ($this->consumerConfig->getConsumers() as $consumer) {
                $connection = $consumer->getConnection();
                try {
                    $type = $this->connectionTypeResolver->getConnectionType($connection);
                } catch (\LogicException) {
                    $type = null;
                } catch (\Exception) {
                    $type = null;
                    $unavailable = true;
                }
                $transport = in_array($type, ['db', 'amqp', 'stomp'], true) ? $type : 'unknown';

                $name = $consumer->getQueue();
                $consumerName = $consumer->getName();
                $key = $transport === 'db' ? $name : $connection . "\0" . $name;
                $queues[$transport][$key] ??= $this->newRow($name, $transport, $connection);
                $row = &$queues[$transport][$key];
                $row['consumers'][] = $consumerName;
                $slots = array_key_exists($consumerName, $processes) ? (int) $processes[$consumerName] : 1;
                if ($transport === 'db' && $slots > 1) {
                    $row['db_multiple_processes'][$consumerName] = true;
                }
                if ($runByCron && $type !== null
                    && (!$allowlist || in_array($consumerName, $allowlist, true)) && $slots > 0
                ) {
                    $row['cron_consumers'][] = $consumerName;
                    $row['cron_processes'][$consumerName] = $slots;
                }
                unset($row);
            }
        } catch (\Exception) {
            $unavailable = true;
        }

        return $queues;
    }

    /**
     * Add the bounded registry and status observations to the configured database queues.
     *
     * @param array $queues
     * @param int $now
     * @param bool $limited
     * @param bool $unavailable
     * @return void
     */
    private function readDatabase(array &$queues, int $now, bool &$limited, bool &$unavailable): void
    {
        $connection = $this->resource->getConnection();
        $queueTable = $connection->quoteIdentifier($this->resource->getTableName('queue'));
        $statusTable = $this->resource->getTableName('queue_message_status');
        $queueIds = [];
        $absentNames = [];

        try {
            $registered = $connection->fetchPairs('SELECT id, name FROM ' . $queueTable . ' ORDER BY id LIMIT '
                . (self::QUEUE_LIMIT + 1));
            $limited = count($registered) > self::QUEUE_LIMIT;
            $configured = $queues;
            foreach (array_slice($registered, 0, self::QUEUE_LIMIT, true) as $id => $name) {
                if ($name !== null && $name !== '') {
                    $queueIds[$name] = (int) $id;
                    $queues[$name] ??= $this->newRow($name, 'db');
                }
            }
            $unmatched = array_diff_key($configured, $queueIds);
            $limited = $limited || count($unmatched) > self::QUEUE_LIMIT;
            $names = array_slice(array_column($unmatched, 'name'), 0, self::QUEUE_LIMIT);
            $absentNames = $this->resolveDatabaseNames($connection, $queueTable, $queues, $names, $queueIds);
        } catch (\Exception) {
            $unavailable = true;
        }

        $indexes = $connection->getIndexList($statusTable);
        $statusTable = $connection->quoteIdentifier($statusTable);
        $index = $this->samplingIndex($connection, $indexes, ['status', 'updated_at']);
        $metrics = new QueueMetrics(
            $this->statusSample($connection, $queueTable, $statusTable, $index),
            self::STATUS_LIMIT
        );
        $limited = $limited || $metrics->isLimited();

        if ($metrics->isLimited() && $queueIds) {
            try {
                $index = $this->samplingIndex($connection, $indexes, ['queue_id', 'message_id']);
                foreach (array_chunk($queueIds, self::QUEUE_BATCH_SIZE, true) as $batch) {
                    $metrics->addQueueSample(
                        $this->queueSample($connection, $statusTable, $index, $batch),
                        $batch,
                        self::QUEUE_EDGE_LIMIT
                    );
                }
            } catch (\Exception) {
                $unavailable = true;
            }
        }

        $knownNames = $queueIds;
        foreach ($metrics->names() as $name) {
            $queues[$name] ??= $this->newRow($name, 'db');
            $knownNames[$name] = true;
            unset($absentNames[$name]);
        }
        foreach ($queues as $name => &$row) {
            if (isset($knownNames[$name]) || isset($absentNames[$name])) {
                $row = array_replace($row, $metrics->summary($row['name'], $now, isset($absentNames[$name])));
            }
        }
        unset($row);
    }

    /**
     * Read every status from one database snapshot, limiting each indexed range before the queue join.
     *
     * @param AdapterInterface $connection
     * @param string $queueTable
     * @param string $statusTable
     * @param string $index
     * @return array
     */
    private function statusSample(
        AdapterInterface $connection,
        string $queueTable,
        string $statusTable,
        string $index
    ): array {
        $ranges = [];
        $bind = [];
        foreach (QueueMetrics::STATUSES as $status) {
            $parameter = 'status_' . $status;
            // phpcs:ignore Magento2.SQL.RawQuery.FoundRawSql -- The adapter's select builder has no FORCE INDEX clause.
            $ranges[] = 'SELECT status, queue_id, updated_epoch FROM ('
                . 'SELECT status, queue_id, UNIX_TIMESTAMP(updated_at) AS updated_epoch FROM ' . $statusTable
                . ' FORCE INDEX (' . $index . ') WHERE status = :' . $parameter . ' ORDER BY updated_at ASC LIMIT '
                . (self::STATUS_LIMIT + 1) . ') AS ' . $parameter;
            $bind[$parameter] = $status;
        }
        return $connection->fetchAll(
            'SELECT sample.status, sample.updated_epoch, queue.name FROM (' . implode(' UNION ALL ', $ranges)
            . ') AS sample LEFT JOIN ' . $queueTable . ' AS queue ON queue.id = sample.queue_id',
            $bind
        );
    }

    /**
     * Read both ends of each queue's indexed message range after global status sampling is truncated.
     *
     * @param AdapterInterface $connection
     * @param string $statusTable
     * @param string $index
     * @param array $queueIds
     * @return array
     */
    private function queueSample(
        AdapterInterface $connection,
        string $statusTable,
        string $index,
        array $queueIds
    ): array {
        $ranges = [];
        $bind = [];
        foreach ($queueIds as $id) {
            foreach (['ASC', 'DESC'] as $direction) {
                $parameter = 'range_' . count($ranges);
                // phpcs:ignore Magento2.SQL.RawQuery.FoundRawSql -- The adapter has no FORCE INDEX clause.
                $ranges[] = 'SELECT queue_id, message_id, status, updated_epoch FROM ('
                    . 'SELECT queue_id, message_id, status, UNIX_TIMESTAMP(updated_at) AS updated_epoch FROM '
                    . $statusTable . ' FORCE INDEX (' . $index . ') WHERE queue_id = :' . $parameter
                    . ' ORDER BY message_id ' . $direction . ' LIMIT ' . self::QUEUE_EDGE_LIMIT . ') AS ' . $parameter;
                $bind[$parameter] = $id;
            }
        }
        return $connection->fetchAll(implode(' UNION ALL ', $ranges), $bind);
    }

    /**
     * Match configured consumer aliases according to the queue registry collation.
     *
     * @param AdapterInterface $connection
     * @param string $queueTable
     * @param array $queues
     * @param array $names
     * @param array $queueIds
     * @return array
     */
    private function resolveDatabaseNames(
        AdapterInterface $connection,
        string $queueTable,
        array &$queues,
        array $names,
        array &$queueIds
    ): array {
        if (!$names) {
            return [];
        }

        // Use the database's equality rules to map consumer names to the stored queue names.
        $requested = [];
        $bind = [];
        foreach ($names as $offset => $name) {
            $parameter = 'queue_' . $offset;
            // phpcs:ignore Magento2.SQL.RawQuery.FoundRawSql -- The query binds each queue name as a value.
            $requested[] = 'SELECT :' . $parameter . ' AS name';
            $bind[$parameter] = $name;
        }
        $matches = $connection->fetchAll(
            'SELECT requested.name AS requested_name, queue.name, queue.id FROM (' . implode(' UNION ALL ', $requested)
            . ') AS requested LEFT JOIN ' . $queueTable . ' AS queue ON queue.name = requested.name',
            $bind
        );
        $absent = [];
        foreach ($matches as $match) {
            $name = $match['requested_name'];
            $storedName = $match['name'];
            if ($storedName === null) {
                $absent[$name] = true;
                continue;
            }
            if ($storedName === '') {
                continue;
            }

            $queueIds[$storedName] = (int) $match['id'];
            if ($queues[$name]['name'] !== $storedName) {
                $queues[$storedName] ??= $this->newRow($storedName, 'db');
                foreach (['consumers', 'cron_consumers'] as $field) {
                    array_push($queues[$storedName][$field], ...$queues[$name][$field]);
                }
                $queues[$storedName]['cron_processes'] += $queues[$name]['cron_processes'];
                $queues[$storedName]['db_multiple_processes'] += $queues[$name]['db_multiple_processes'];
                unset($queues[$name]);
            }
        }
        return $absent;
    }

    /**
     * Find a native B-tree index that supports the bounded range.
     *
     * @param AdapterInterface $connection
     * @param array $indexes
     * @param array $columns
     * @return string
     */
    private function samplingIndex(AdapterInterface $connection, array $indexes, array $columns): string
    {
        foreach ($indexes as $index) {
            if (strtoupper($index['INDEX_METHOD']) === 'BTREE'
                && array_slice($index['COLUMNS_LIST'], 0, 2) === $columns
            ) {
                return $connection->quoteIdentifier($index['KEY_NAME']);
            }
        }
        throw new \UnexpectedValueException('The required queue sampling index is unavailable.');
    }

    /**
     * Build a queue row with metrics unavailable until observed.
     *
     * @param string $name
     * @param string $transport
     * @param string $connection
     * @return array
     */
    private function newRow(string $name, string $transport, string $connection = 'db'): array
    {
        return [
            'name' => $name,
            'transport' => $transport,
            'connection' => $transport === 'db' ? 'db' : $connection,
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
            'oldest_ready_exact' => false,
            'oldest_processing_seconds' => null,
            'oldest_processing_exact' => false,
        ];
    }
}
