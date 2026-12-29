<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\QueueReader;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\MessageQueue\ConnectionTypeResolver;
use Magento\Framework\MessageQueue\Consumer\Config\ConsumerConfigItemInterface;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface;
use Magento\Framework\Module\Manager as ModuleManager;
use Magento\MysqlMq\Model\QueueManagement;
use PHPUnit\Framework\TestCase;

class QueueReaderTest extends TestCase
{
    public function testCombinesNativeConsumersAndOrphanBacklogOnSeparateTransports(): void
    {
        $db = $this->database([
            QueueManagement::MESSAGE_STATUS_NEW => [
                ['name' => 'shared', 'updated_epoch' => '890'],
                ['name' => 'orphan', 'updated_epoch' => '840'],
            ],
            QueueManagement::MESSAGE_STATUS_RETRY_REQUIRED => [['name' => 'shared', 'updated_epoch' => '910']],
            QueueManagement::MESSAGE_STATUS_IN_PROGRESS => [
                ['name' => 'shared', 'updated_epoch' => '1005'],
                ['name' => 'orphan', 'updated_epoch' => null],
            ],
            QueueManagement::MESSAGE_STATUS_ERROR => [['name' => 'orphan', 'updated_epoch' => '800']],
        ], names: [
            ['requested_name' => 'Shared', 'name' => 'shared', 'id' => '1'],
            ['requested_name' => 'unregistered', 'name' => null, 'id' => null],
        ]);
        $db->expects(self::once())->method('fetchPairs')
            ->with('SELECT id, name FROM `prefix_queue` ORDER BY id LIMIT 501')
            ->willReturn([1 => 'shared', 2 => 'idle']);
        $result = $this->reader([
            $this->consumer('orders', 'Shared', 'db'),
            $this->consumer('audit', 'shared', 'db'),
            $this->consumer('broker', 'shared', 'broker-main'),
            $this->consumer('stomp', 'stomp-queue', 'stomp'),
            $this->consumer('unknown', 'unknown-queue', 'unconfigured'),
            $this->consumer('no-queue-yet', 'unregistered', 'db'),
        ], $db, [
            'cron_consumers_runner/consumers' => ['orders', 'broker', 'stomp', 'unknown'],
            'cron_consumers_runner/multiple_processes' => ['stomp' => 0, 'orders' => 3],
        ])->read(1000);

        self::assertFalse($result['limited']);
        self::assertFalse($result['unavailable']);
        $queues = $this->keyRows($result['queues']);
        self::assertCount(7, $queues);
        self::assertArrayNotHasKey('db:Shared', $queues);
        self::assertSame([
            'name' => 'shared',
            'transport' => 'db',
            'connection' => 'db',
            'consumers' => ['audit', 'orders'],
            'cron_consumers' => ['orders'],
            'cron_processes' => ['orders' => 3],
            'db_multiple_processes' => ['orders'],
            'ready' => 2,
            'ready_observed' => 2,
            'retry' => 1,
            'processing' => 1,
            'failed' => 0,
            'failed_observed' => 0,
            'oldest_ready_seconds' => 110,
            'oldest_ready_exact' => true,
            'oldest_processing_seconds' => 0,
            'oldest_processing_exact' => true,
        ], $queues['db:shared']);
        self::assertSame([], $queues['db:orphan']['consumers']);
        self::assertSame(1, $queues['db:orphan']['failed']);
        self::assertSame(1, $queues['db:orphan']['processing']);
        self::assertSame(160, $queues['db:orphan']['oldest_ready_seconds']);
        self::assertNull($queues['db:orphan']['oldest_processing_seconds']);
        self::assertSame(0, $queues['db:idle']['ready']);
        self::assertSame(0, $queues['db:unregistered']['ready']);
        self::assertNull($queues['amqp:shared']['ready']);
        self::assertSame(0, $queues['amqp:shared']['ready_observed']);
        self::assertSame(['broker'], $queues['amqp:shared']['cron_consumers']);
        self::assertSame([], $queues['stomp:stomp-queue']['cron_consumers']);
        self::assertSame([], $queues['unknown:unknown-queue']['cron_consumers']);
    }

    public function testLimitedSamplesKeepExactIndependentMetricsAndObservedCounts(): void
    {
        $sample = array_fill(0, 2001, ['name' => 'busy', 'updated_epoch' => '900']);
        $db = $this->database([
            QueueManagement::MESSAGE_STATUS_NEW => $sample,
            QueueManagement::MESSAGE_STATUS_IN_PROGRESS => $sample,
            QueueManagement::MESSAGE_STATUS_ERROR => $sample,
        ], array_merge($this->terminalRows(1), $this->terminalRows(2)));
        $db->method('fetchPairs')->willReturn([1 => 'busy', 2 => 'possibly-hidden', 3 => 'idle']);
        $result = $this->reader([], $db)->read(1000);
        $queues = $this->keyRows($result['queues']);

        self::assertTrue($result['limited']);
        self::assertFalse($result['unavailable']);
        self::assertNull($queues['db:busy']['ready']);
        self::assertSame(2001, $queues['db:busy']['ready_observed']);
        self::assertSame(0, $queues['db:busy']['retry']);
        self::assertNull($queues['db:busy']['processing']);
        self::assertNull($queues['db:busy']['failed']);
        self::assertSame(2001, $queues['db:busy']['failed_observed']);
        self::assertSame(100, $queues['db:busy']['oldest_ready_seconds']);
        self::assertTrue($queues['db:busy']['oldest_ready_exact']);
        self::assertSame(100, $queues['db:busy']['oldest_processing_seconds']);
        self::assertTrue($queues['db:busy']['oldest_processing_exact']);
        self::assertNull($queues['db:possibly-hidden']['ready']);
        self::assertNull($queues['db:possibly-hidden']['oldest_ready_seconds']);
        self::assertNull($queues['db:possibly-hidden']['failed']);
        self::assertSame(0, $queues['db:idle']['ready']);
        self::assertSame(0, $queues['db:idle']['failed']);
    }

    public function testSaturatedStatusesStillShowOtherQueuesAndAgeBounds(): void
    {
        $sample = array_fill(0, 2001, ['name' => 'busy', 'updated_epoch' => '100']);
        $firstNew = $sample;
        $firstNew[0] = ['name' => 'one-sided', 'updated_epoch' => '50'];
        $allOther = array_slice($this->terminalRows(2), 0, 65);
        $allOther[0] = $this->message(2, 1, QueueManagement::MESSAGE_STATUS_NEW, 600);
        $allOther[32] = $this->message(2, 33, QueueManagement::MESSAGE_STATUS_RETRY_REQUIRED, 500);
        $partial = $this->terminalRows(3);
        $partial[65] = $this->message(3, 66, QueueManagement::MESSAGE_STATUS_NEW, 600);
        $ranges = array_merge(
            $this->terminalRows(1),
            array_slice($allOther, 0, 33),
            array_slice($allOther, -33),
            $partial,
            $this->terminalRows(4)
        );
        $db = $this->database([
            QueueManagement::MESSAGE_STATUS_NEW => $firstNew,
            QueueManagement::MESSAGE_STATUS_RETRY_REQUIRED => $sample,
        ], $ranges, [
            ['requested_name' => 'OTHER', 'name' => 'other', 'id' => '2'],
        ]);
        $db->method('fetchPairs')->willReturn([1 => 'busy', 3 => 'partial', 4 => 'one-sided']);
        $result = $this->reader([$this->consumer('small-worker', 'OTHER', 'db')], $db)->read(1000);
        $queues = $this->keyRows($result['queues']);

        self::assertTrue($result['limited']);
        self::assertFalse($result['unavailable']);
        self::assertSame(['small-worker'], $queues['db:other']['consumers']);
        self::assertSame(2, $queues['db:other']['ready']);
        self::assertSame(2, $queues['db:other']['ready_observed']);
        self::assertSame(1, $queues['db:other']['retry']);
        self::assertSame(500, $queues['db:other']['oldest_ready_seconds']);
        self::assertTrue($queues['db:other']['oldest_ready_exact']);
        self::assertNull($queues['db:partial']['ready']);
        self::assertSame(1, $queues['db:partial']['ready_observed']);
        self::assertSame(400, $queues['db:partial']['oldest_ready_seconds']);
        self::assertFalse($queues['db:partial']['oldest_ready_exact']);
        self::assertNull($queues['db:one-sided']['ready']);
        self::assertSame(1, $queues['db:one-sided']['ready_observed']);
        self::assertSame(950, $queues['db:one-sided']['oldest_ready_seconds']);
        self::assertFalse($queues['db:one-sided']['oldest_ready_exact']);
    }

    public function testKeepsObservedAgesWhenOtherStatusRowsLackValidTimestamps(): void
    {
        $messages = [
            ['name' => 'jobs', 'updated_epoch' => null],
            ['name' => 'jobs', 'updated_epoch' => '420'],
        ];
        $db = $this->database([
            QueueManagement::MESSAGE_STATUS_NEW => $messages,
            QueueManagement::MESSAGE_STATUS_IN_PROGRESS => $messages,
        ]);
        $db->method('fetchPairs')->willReturn([1 => 'jobs']);
        $row = $this->reader([], $db)->read(1000)['queues'][0];

        self::assertSame(2, $row['ready']);
        self::assertSame(580, $row['oldest_ready_seconds']);
        self::assertFalse($row['oldest_ready_exact']);
        self::assertSame(2, $row['processing']);
        self::assertSame(580, $row['oldest_processing_seconds']);
        self::assertFalse($row['oldest_processing_exact']);
    }

    public function testFailedStatusSnapshotRetainsQueueConfiguration(): void
    {
        $db = $this->database(new \RuntimeException('Read failed'));
        $db->method('fetchPairs')->willReturn([1 => 'jobs']);
        $result = $this->reader([$this->consumer('cron-jobs', 'jobs', 'db')], $db)->read(1000);
        $row = $result['queues'][0];

        self::assertFalse($result['limited']);
        self::assertTrue($result['unavailable']);
        self::assertSame(['cron-jobs'], $row['cron_consumers']);
        self::assertNull($row['ready']);
        self::assertSame(0, $row['ready_observed']);
        self::assertNull($row['oldest_ready_seconds']);
        self::assertNull($row['retry']);
        self::assertNull($row['processing']);
        self::assertNull($row['failed']);
    }

    public function testRetainsActiveOrphanQueuesBeyondTheRegistryLimit(): void
    {
        $db = $this->database([
            QueueManagement::MESSAGE_STATUS_ERROR => [['name' => 'after-registry-cap', 'updated_epoch' => '920']],
        ]);
        $ids = range(1, 501);
        $db->method('fetchPairs')->willReturn(
            array_combine($ids, array_map(static fn (int $id): string => 'queue-' . $id, $ids))
        );
        $result = $this->reader([], $db)->read(1000);
        $queues = $this->keyRows($result['queues']);

        self::assertTrue($result['limited']);
        self::assertFalse($result['unavailable']);
        self::assertSame(1, $queues['db:after-registry-cap']['failed']);
        self::assertArrayNotHasKey('db:queue-501', $queues);
    }

    public function testMissingIndexNeverFallsBackToUnboundedStatusQuery(): void
    {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('quoteIdentifier')->willReturnArgument(0);
        $db->method('fetchPairs')->willReturn([1 => 'jobs']);
        $db->method('getIndexList')->willReturn([]);
        $db->expects(self::never())->method('fetchAll');
        $result = $this->reader([], $db)->read(1000);

        self::assertFalse($result['limited']);
        self::assertTrue($result['unavailable']);
        self::assertSame('jobs', $result['queues'][0]['name']);
        self::assertNull($result['queues'][0]['ready']);
    }

    public function testBrokerAndDisabledCronRemainReadOnlyWithoutDatabaseTransport(): void
    {
        $snapshot = $this->reader([
            $this->consumer('broker', 'broker-queue', 'broker-main'),
            $this->consumer('unknown', 'missing-queue', 'unconfigured'),
        ], null, ['cron_consumers_runner/cron_run' => false])->read(1000);

        self::assertFalse($snapshot['limited']);
        self::assertFalse($snapshot['unavailable']);
        self::assertCount(2, $snapshot['queues']);
        self::assertSame(['broker'], $snapshot['queues'][0]['consumers']);
        self::assertSame([], $snapshot['queues'][0]['cron_consumers']);
        self::assertNull($snapshot['queues'][0]['ready']);
        self::assertSame('unknown', $snapshot['queues'][1]['transport']);
    }

    public function testDisabledNativeCronExcludesConsumersEvenWhenTheRunnerIsEnabled(): void
    {
        $snapshot = $this->reader([
            $this->consumer('broker', 'broker-queue', 'broker-main'),
        ], null, [
            'cron/enabled' => false,
            'cron_consumers_runner/cron_run' => true,
        ])->read(1000);

        self::assertFalse($snapshot['unavailable']);
        self::assertSame(['broker'], $snapshot['queues'][0]['consumers']);
        self::assertSame([], $snapshot['queues'][0]['cron_consumers']);
    }

    public function testSameNamedExternalQueuesRemainSeparateAcrossConnections(): void
    {
        $snapshot = $this->reader([
            $this->consumer('primary-worker', 'shared', 'broker-main'),
            $this->consumer('secondary-worker', 'shared', 'broker-secondary'),
        ], null, ['cron_consumers_runner/multiple_processes' => ['secondary-worker' => 2]])->read(1000);

        self::assertSame(['broker-main', 'broker-secondary'], array_column($snapshot['queues'], 'connection'));
        self::assertSame(['primary-worker' => 1], $snapshot['queues'][0]['cron_processes']);
        self::assertSame(['secondary-worker' => 2], $snapshot['queues'][1]['cron_processes']);
    }

    public function testConfiguredDatabaseConsumerWithDisabledTransportIsIncomplete(): void
    {
        $snapshot = $this->reader([$this->consumer('cron-jobs', 'jobs', 'db')], null)->read(1000);

        self::assertFalse($snapshot['limited']);
        self::assertTrue($snapshot['unavailable']);
        self::assertSame(['cron-jobs'], $snapshot['queues'][0]['consumers']);
        self::assertNull($snapshot['queues'][0]['ready']);
        self::assertSame(0, $snapshot['queues'][0]['ready_observed']);
    }

    private function database(
        array|\Exception $samples,
        ?array $queueSamples = null,
        array $names = []
    ): AdapterInterface {
        $db = $this->createMock(AdapterInterface::class);
        $db->method('quoteIdentifier')->willReturnCallback(static fn (string $name): string => '`' . $name . '`');
        $db->expects(self::once())->method('getIndexList')->with('prefix_queue_message_status')->willReturn([
            'NORMALIZED_NAME' => [
                'KEY_NAME' => 'actualIndexName',
                'INDEX_METHOD' => 'BTREE',
                'COLUMNS_LIST' => ['status', 'updated_at'],
            ],
            'QUEUE_MESSAGE' => [
                'KEY_NAME' => 'actualQueueIndex',
                'INDEX_METHOD' => 'BTREE',
                'COLUMNS_LIST' => ['queue_id', 'message_id'],
            ],
        ]);
        $reads = 1 + (int) ($queueSamples !== null) + (int) ($names !== []);
        $db->expects(self::exactly($reads))->method('fetchAll')->willReturnCallback(
            static function (string $sql, array $bind) use ($samples, $queueSamples, $names): array {
                if (str_starts_with($sql, 'SELECT requested.name')) {
                    self::assertStringContainsString(
                        'LEFT JOIN `prefix_queue` AS queue ON queue.name = requested.name',
                        $sql
                    );
                    self::assertSame(array_column($names, 'requested_name'), array_values($bind));
                    return $names;
                }
                if (str_starts_with($sql, 'SELECT queue_id,')) {
                    self::assertNotNull($queueSamples);
                    self::assertLessThanOrEqual(64, count($bind));
                    self::assertSame([], array_diff(array_column($queueSamples, 'queue_id'), $bind));
                    foreach (array_keys($bind) as $offset => $parameter) {
                        $direction = $offset % 2 === 0 ? 'ASC' : 'DESC';
                        self::assertStringContainsString(
                            'FROM `prefix_queue_message_status` FORCE INDEX (`actualQueueIndex`) WHERE queue_id = :'
                            . $parameter . ' ORDER BY message_id ' . $direction . ' LIMIT 33',
                            $sql
                        );
                    }
                    self::assertStringNotContainsString('topic_name', $sql);
                    self::assertStringNotContainsString('body', $sql);
                    return $queueSamples;
                }
                self::assertSame(['status_2' => 2, 'status_5' => 5, 'status_3' => 3, 'status_6' => 6], $bind);
                foreach (array_keys($bind) as $parameter) {
                    self::assertStringContainsString(
                        'FROM `prefix_queue_message_status` FORCE INDEX (`actualIndexName`) WHERE status = :'
                        . $parameter . ' ORDER BY updated_at ASC LIMIT 2001) AS ' . $parameter,
                        $sql
                    );
                }
                self::assertSame(3, substr_count($sql, ' UNION ALL '));
                self::assertStringContainsString('SELECT sample.status, sample.updated_epoch, queue.name', $sql);
                self::assertStringNotContainsString('topic_name', $sql);
                self::assertStringNotContainsString('body', $sql);
                if ($samples instanceof \Exception) {
                    throw $samples;
                }
                $rows = [];
                foreach ($samples as $status => $sample) {
                    foreach ($sample as $row) {
                        $rows[] = ['status' => (string) $status] + $row;
                    }
                }
                return $rows;
            }
        );
        return $db;
    }

    private function terminalRows(int $queueId): array
    {
        return array_map(
            fn (int $messageId): array => $this->message(
                $queueId,
                $messageId,
                QueueManagement::MESSAGE_STATUS_COMPLETE,
                970
            ),
            range(1, 66)
        );
    }

    private function message(int $queueId, int $messageId, int $status, int $updated): array
    {
        return [
            'queue_id' => $queueId,
            'message_id' => $messageId,
            'status' => $status,
            'updated_epoch' => $updated,
        ];
    }

    private function reader(array $consumers, ?AdapterInterface $db, array $configuration = []): QueueReader
    {
        $consumerConfig = $this->createStub(ConfigInterface::class);
        $consumerConfig->method('getConsumers')->willReturn($consumers);
        $deploymentConfig = $this->createStub(DeploymentConfig::class);
        $deploymentConfig->method('get')->willReturnCallback(
            static fn (string $key, mixed $default): mixed => $configuration[$key] ?? $default
        );
        $connections = $this->createStub(ConnectionTypeResolver::class);
        $connections->method('getConnectionType')->willReturnCallback(
            static fn (string $connection): string => match ($connection) {
                'db', 'stomp' => $connection,
                'broker-main', 'broker-secondary' => 'amqp',
                default => throw new \LogicException('The connection is unconfigured.'),
            }
        );
        if ($db === null) {
            $resource = $this->createMock(ResourceConnection::class);
            $resource->expects(self::never())->method('getConnection');
        } else {
            $resource = $this->createStub(ResourceConnection::class);
            $resource->method('getConnection')->willReturn($db);
            $resource->method('getTableName')->willReturnCallback(
                static fn (string $table): string => 'prefix_' . $table
            );
        }
        $modules = $this->createStub(ModuleManager::class);
        $modules->method('isEnabled')->willReturn($db !== null);

        return new QueueReader($consumerConfig, $deploymentConfig, $connections, $resource, $modules);
    }

    private function consumer(string $name, string $queue, string $connection): ConsumerConfigItemInterface
    {
        $consumer = $this->createStub(ConsumerConfigItemInterface::class);
        $consumer->method('getName')->willReturn($name);
        $consumer->method('getQueue')->willReturn($queue);
        $consumer->method('getConnection')->willReturn($connection);
        return $consumer;
    }

    private function keyRows(array $rows): array
    {
        $queues = [];
        foreach ($rows as $row) {
            $queues[$row['transport'] . ':' . $row['name']] = $row;
        }
        return $queues;
    }
}
