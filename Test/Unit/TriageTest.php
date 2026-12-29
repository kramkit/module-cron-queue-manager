<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\Broker\Artemis;
use KramKit\CronQueueManager\Model\Broker\Configuration;
use KramKit\CronQueueManager\Model\Broker\Monitor;
use KramKit\CronQueueManager\Model\Broker\RabbitMq;
use KramKit\CronQueueManager\Model\Broker\SnapshotStore;
use KramKit\CronQueueManager\Model\Broker\Target;
use KramKit\CronQueueManager\Model\CronReader;
use KramKit\CronQueueManager\Model\Incident\Policy;
use KramKit\CronQueueManager\Model\Incident\Webhook;
use KramKit\CronQueueManager\Model\QueueReader;
use KramKit\CronQueueManager\Model\Report;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TriageTest extends TestCase
{
    public static function cases(): iterable
    {
        foreach (range('A', 'M') as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('cases')]
    public function testReadOnlyReportIdentifiesTheExactClassificationAndWorkload(string $case): void
    {
        $evidence = $this->evidence($case, time());
        $report = $this->report($evidence)->snapshot();

        // Assign expected labels only after the report has classified the supplied evidence.
        $expected = $this->expected($case);
        self::assertSame($expected['state'], $report['state']);
        self::assertSame($expected['coverage'] ?? [], array_keys($report['coverage']));
        self::assertSame(
            $expected['findings'] ?? [],
            array_map(static fn (array $row): array => [$row['type'], $row['subject']], $report['findings'])
        );
        if (isset($expected['check'])) {
            self::assertStringContainsString($expected['check'], $report['findings'][0]['check']);
        }

        $queues = array_column($report['queues']['queues'], null, 'connection');
        foreach ($expected['brokers'] ?? [] as $connection => [$status, $ready, $observedReady, $failure]) {
            self::assertArrayHasKey($connection, $queues);
            $queue = $queues[$connection];
            self::assertSame($status, $queue['broker']['status']);
            self::assertSame($ready, $queue['ready']);
            self::assertSame($observedReady, $queue['broker']['signals']['ready']['value']);
            self::assertSame($failure, $queue['broker']['last_failure']);
            if ($observedReady !== null) {
                self::assertSame($status, $queue['broker']['signals']['ready']['validity']);
                self::assertIsInt($queue['broker']['signals']['ready']['age_seconds']);
            }
        }

        if ($case === 'K') {
            $signals = $queues['stomp']['broker']['signals'];
            self::assertSame(1, $signals['subscribers']['value']);
            self::assertSame(0, $signals['acknowledged']['value']);
        }
    }

    private function evidence(string $case, int $now): array
    {
        $recent = gmdate('Y-m-d H:i:s', $now - 120);
        $job = [
            'code' => 'catalogrule_apply_all',
            'groups' => ['default'],
            'last_start' => $recent,
            'last_success' => $recent,
            'errors' => 0,
            'missed' => 0,
            'overdue' => 0,
            'long_running' => 0,
        ];
        $orders = $this->queue('sales.order.email', [
            'ready' => 2,
            'ready_observed' => 2,
            'oldest_ready_seconds' => 65,
        ]);
        $jobs = [$job];
        $queues = [$orders];
        $broker = [];
        $dbUnavailable = false;

        switch ($case) {
            case 'B':
                $queues = [$this->queue('shipment.send', [
                    'connection' => 'amqp',
                    'transport' => 'amqp',
                    'ready' => null,
                    'processing' => null,
                ])];
                break;
            case 'C':
                $broker = [$this->broker('amqp', 'orders', 'shipment.send', $now - 20, 721, 'timeout')];
                break;
            case 'D':
                $broker = [
                    $this->broker('amqp', 'orders', 'catalog.bulk.update', $now - 30, 18),
                    $this->broker('amqp-returns', 'returns', 'catalog.bulk.update', $now - 30, 650),
                ];
                break;
            case 'E':
                $queues = [$this->queue('inventory.reindex', ['ready' => null])];
                $dbUnavailable = true;
                break;
            case 'F':
                $jobs = [
                    ['last_start' => gmdate('Y-m-d H:i:s', $now - 1200)] + $job,
                    ['code' => 'kramkit_cron_queue_collect'] + $job,
                ];
                break;
            case 'G':
                $queues = [$this->queue('inventory.reindex', [
                    'cron_processes' => ['inventory.reindex' => 3],
                    'db_multiple_processes' => ['inventory.reindex'],
                ])];
                break;
            case 'H':
                $queues = [$this->queue('catalog.bulk.update', [
                    'ready' => 7,
                    'ready_observed' => 7,
                    'oldest_ready_seconds' => 1250,
                    'cron_consumers' => [],
                    'cron_processes' => [],
                ])];
                break;
            case 'I':
                $queues = [$this->queue('shipment.send', [
                    'failed' => 3,
                    'failed_observed' => 3,
                    'processing' => 1,
                    'oldest_processing_seconds' => 4800,
                ])];
                break;
            case 'J':
                $jobs = [['code' => 'catalog_feed_export', 'overdue' => 2] + $job];
                break;
            case 'K':
                $broker = [$this->broker('stomp', 'warehouse.reserve', 'warehouse.reserve', $now - 30, 3)];
                break;
            case 'L':
                $broker = [$this->broker('stomp', 'warehouse.reserve', 'warehouse.reserve', $now - 240, 601)];
                break;
            case 'M':
                $broker = [$this->broker('amqp', 'orders', 'shipment.send', $now + 600, 740)];
                break;
        }
        return ['jobs' => $jobs, 'queues' => $queues, 'brokers' => $broker, 'db_unavailable' => $dbUnavailable];
    }

    private function expected(string $case): array
    {
        return match ($case) {
            'A' => ['state' => 'clear'],
            'B' => [
                'state' => 'partial',
                'coverage' => ['external'],
                'brokers' => ['amqp' => ['unknown', null, null, 'not_configured']],
            ],
            'C' => [
                'state' => 'partial',
                'coverage' => ['external'],
                'brokers' => ['amqp' => ['stale', null, 721, 'timeout']],
            ],
            'D' => [
                'state' => 'attention',
                'findings' => [['broker_ready', 'amqp:amqp-returns/returns/catalog.bulk.update']],
                'brokers' => [
                    'amqp' => ['fresh', 18, 18, null],
                    'amqp-returns' => ['fresh', 650, 650, null],
                ],
            ],
            'E' => ['state' => 'partial', 'coverage' => ['queue_unavailable']],
            'F' => ['state' => 'attention', 'findings' => [['quiet', 'cron']]],
            'G' => [
                'state' => 'attention',
                'findings' => [['db_parallelism', 'inventory.reindex']],
                'check' => 'run a single consumer process',
            ],
            'H' => [
                'state' => 'attention',
                'findings' => [['backlog', 'catalog.bulk.update']],
                'check' => 'external process manager',
            ],
            'I' => [
                'state' => 'attention',
                'findings' => [['failed', 'shipment.send'], ['processing', 'shipment.send']],
            ],
            'J' => ['state' => 'attention', 'findings' => [['overdue', 'catalog_feed_export']]],
            'K' => ['state' => 'clear', 'brokers' => ['stomp' => ['fresh', 3, 3, null]]],
            'L' => [
                'state' => 'partial',
                'coverage' => ['external'],
                'brokers' => ['stomp' => ['stale', null, 601, null]],
            ],
            'M' => [
                'state' => 'partial',
                'coverage' => ['external'],
                'brokers' => ['amqp' => ['stale', null, 740, null]],
            ],
        };
    }

    private function report(array $evidence): Report
    {
        $cron = $this->createMock(CronReader::class);
        $cron->expects(self::once())->method('read')->willReturn([
            'jobs' => $evidence['jobs'],
            'limited' => false,
            'unavailable' => false,
        ]);
        $queues = $this->createMock(QueueReader::class);
        $queues->expects(self::once())->method('read')->willReturn([
            'queues' => $evidence['queues'],
            'limited' => false,
            'unavailable' => $evidence['db_unavailable'],
        ]);

        $targets = [];
        $observations = [];
        foreach ($evidence['brokers'] as [$target, $observation]) {
            $targets[$target->id] = $target;
            $observations[$target->id] = $observation;
        }
        $configuration = $this->createStub(Configuration::class);
        $configuration->method('read')->willReturn(['targets' => $targets, 'errors' => []]);
        $storage = $this->createMock(SnapshotStore::class);
        $storage->expects(self::once())->method('load')->with(array_keys($targets))->willReturn($observations);
        $storage->expects(self::never())->method('save');
        $rabbit = $this->createMock(RabbitMq::class);
        $rabbit->expects(self::never())->method('read');
        $artemis = $this->createMock(Artemis::class);
        $artemis->expects(self::never())->method('read');
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::never())->method('lock');
        $locks->expects(self::never())->method('unlock');
        $monitor = new Monitor($configuration, $storage, $rabbit, $artemis, $locks);

        $webhook = $this->createMock(Webhook::class);
        $webhook->expects(self::never())->method('send');
        return new Report($cron, $queues, $monitor, new Policy($this->createStub(DeploymentConfig::class), $webhook));
    }

    private function queue(string $name, array $values): array
    {
        return $values + [
            'name' => $name,
            'connection' => 'db',
            'transport' => 'db',
            'consumers' => [$name],
            'cron_consumers' => [$name],
            'cron_processes' => [$name => 1],
            'ready' => 0,
            'ready_observed' => 0,
            'processing' => 0,
            'failed_observed' => 0,
            'oldest_ready_seconds' => null,
            'oldest_processing_seconds' => null,
        ];
    }

    private function broker(
        string $connection,
        string $namespace,
        string $queue,
        int $observedAt,
        int $ready,
        ?string $failure = null
    ): array {
        $artemis = $connection === 'stomp';
        $target = new Target(
            $connection,
            $artemis ? 'artemis' : 'rabbitmq',
            'https://management.example.test',
            'snapshot-reader',
            'fixture-value',
            null,
            $namespace,
            $queue,
            $artemis ? 'ANYCAST' : null,
            1200,
            180
        );
        $signals = ['ready' => $ready, 'processing' => 2, 'subscribers' => 1, 'acknowledged' => 0];
        return [$target, [
            'source_id' => $target->source,
            'attempted_at' => $failure ? $observedAt + 10 : $observedAt,
            'observed_at' => $observedAt,
            'signals' => json_encode($signals, JSON_THROW_ON_ERROR),
            'last_failure' => $failure,
        ]];
    }
}
