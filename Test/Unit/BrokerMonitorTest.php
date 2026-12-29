<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\Broker\Artemis;
use KramKit\CronQueueManager\Model\Broker\Configuration;
use KramKit\CronQueueManager\Model\Broker\Monitor;
use KramKit\CronQueueManager\Model\Broker\RabbitMq;
use KramKit\CronQueueManager\Model\Broker\ReadFailure;
use KramKit\CronQueueManager\Model\Broker\SnapshotStore;
use KramKit\CronQueueManager\Model\Broker\Target;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;

class BrokerMonitorTest extends TestCase
{
    public function testReportUsesSnapshotOnlyAndDistinguishesFreshStaleAndUnresolvedEvidence(): void
    {
        $rabbit = $this->target('amqp', '/', 'rabbitmq');
        $artemis = $this->target('stomp', 'billing', 'artemis');
        $other = $this->target('amqp-secondary', 'archive', 'rabbitmq');
        $targets = [$rabbit->id => $rabbit, $artemis->id => $artemis, $other->id => $other];
        $config = $this->createStub(Configuration::class);
        $config->method('read')->willReturn(['targets' => $targets, 'errors' => ['broken' => 'permission_denied']]);

        $store = $this->createMock(SnapshotStore::class);
        $store->expects(self::once())->method('load')->with(array_keys($targets))->willReturn([
            $rabbit->id => $this->observation(
                $rabbit,
                990,
                '{"ready":3,"processing":4,"subscribers":1,"acknowledged":0}'
            ),
            $artemis->id => $this->observation($artemis, 990, '{"ready":7}', 'timeout'),
            $other->id => $this->observation($other, 820, '{"ready":6}'),
        ]);
        $rabbitReader = $this->createMock(RabbitMq::class);
        $rabbitReader->expects(self::never())->method('read');
        $artemisReader = $this->createMock(Artemis::class);
        $artemisReader->expects(self::never())->method('read');
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::never())->method('lock');

        $report = (new Monitor($config, $store, $rabbitReader, $artemisReader, $lock))->enrich([
            'queues' => [
                $this->row('db', 'db'),
                $this->row('amqp', 'amqp'),
                $this->row('stomp', 'stomp'),
                $this->row('broken', 'amqp'),
            ],
            'limited' => false,
            'unavailable' => false,
        ], 1000);
        $rows = array_column($report['queues'], null, 'connection');

        self::assertFalse($report['limited']);
        self::assertArrayNotHasKey('broker', $rows['db']);
        self::assertSame('/', $rows['amqp']['namespace']);
        self::assertSame(3, $rows['amqp']['ready']);
        self::assertSame('fresh', $rows['amqp']['broker']['status']);
        self::assertSame(0, $rows['amqp']['broker']['signals']['acknowledged']['value']);
        self::assertSame(10, $rows['amqp']['broker']['signals']['acknowledged']['age_seconds']);
        self::assertSame('subscriptions', $rows['amqp']['broker']['signals']['subscribers']['unit']);

        self::assertSame('stale', $rows['stomp']['broker']['status']);
        self::assertSame('timeout', $rows['stomp']['broker']['last_failure']);
        self::assertSame('billing', $rows['stomp']['namespace']);
        self::assertSame('ANYCAST', $rows['stomp']['routing_type']);
        self::assertNull($rows['stomp']['ready']);
        self::assertSame(7, $rows['stomp']['broker']['signals']['ready']['value']);

        self::assertSame([], $rows['amqp-secondary']['consumers']);
        self::assertSame('stale', $rows['amqp-secondary']['broker']['status']);
        self::assertSame(180, $rows['amqp-secondary']['broker']['age_seconds']);
        self::assertSame('unknown', $rows['broken']['broker']['status']);
        self::assertSame('permission_denied', $rows['broken']['broker']['last_failure']);
    }

    public function testCollectorKeepsFailuresIndependentAndAlwaysReleasesOwnedLock(): void
    {
        $rabbit = $this->target('amqp', '/', 'rabbitmq');
        $artemis = $this->target('stomp', 'billing', 'artemis');
        $config = $this->createStub(Configuration::class);
        $config->method('read')->willReturn([
            'targets' => [$rabbit->id => $rabbit, $artemis->id => $artemis],
            'errors' => [],
        ]);
        $store = $this->createMock(SnapshotStore::class);
        $store->method('load')->willReturn([$rabbit->id => $this->observation($rabbit, time() - 10, '{"ready":3}')]);
        $store->expects(self::exactly(2))->method('save')->willReturnCallback(
            function (Target $target, int $now, ?array $signals, ?string $failure, array $previous): array {
                if ($target->type === 'rabbitmq') {
                    self::assertNull($signals);
                    self::assertSame('permission_denied', $failure);
                    return array_replace($previous, ['attempted_at' => $now, 'last_failure' => $failure]);
                }
                self::assertNull($failure);
                return $this->observation($target, $now, json_encode($signals, JSON_THROW_ON_ERROR));
            }
        );
        $rabbitReader = $this->createStub(RabbitMq::class);
        $rabbitReader->method('read')->willThrowException(new ReadFailure('permission_denied'));
        $artemisReader = $this->createStub(Artemis::class);
        $artemisReader->method('read')->willReturn(['ready' => 9]);

        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with('kramkit_cron_broker_collect', 0)->willReturn(true);
        $lock->expects(self::once())->method('unlock')->with('kramkit_cron_broker_collect')->willReturn(true);

        $result = (new Monitor($config, $store, $rabbitReader, $artemisReader, $lock))->collect();
        self::assertSame(1, $result['collected']);
        self::assertSame(1, $result['failed']);
        self::assertFalse($result['skipped']);
        self::assertSame(['fresh', 'stale'], array_column($result['results'], 'status'));
        self::assertStringNotContainsString('private', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testArtemisDistinguishesQualifiedQueuesAndIgnoresOldSourceEvidence(): void
    {
        $artemis = $this->target('stomp', 'billing', 'artemis');
        $target = $this->target('stomp', 'export', 'artemis');
        $config = $this->createStub(Configuration::class);
        $config->method('read')->willReturn([
            'targets' => [$artemis->id => $artemis, $target->id => $target],
            'errors' => [],
        ]);
        $store = $this->createStub(SnapshotStore::class);
        $store->method('load')->willReturn([
            $artemis->id => ['source_id' => 'old'] + $this->observation($artemis, 999, '{"ready":9}'),
            $target->id => $this->observation($target, 999, '{"ready":4}'),
        ]);
        $monitor = new Monitor(
            $config,
            $store,
            $this->createStub(RabbitMq::class),
            $this->createStub(Artemis::class),
            $this->createStub(LockManagerInterface::class)
        );
        $report = $monitor->enrich(['queues' => [
            $this->row('stomp', 'stomp'),
            $this->row('stomp', 'stomp', 'billing::shared'),
            $this->row('stomp', 'stomp', 'export::shared'),
        ]], 1000);
        $rows = array_column($report['queues'], null, 'name');
        self::assertSame('ambiguous_destination', $rows['shared']['broker']['last_failure']);
        self::assertNull($rows['billing::shared']['broker']['observed_at']);
        self::assertSame('unknown', $rows['billing::shared']['broker']['status']);
        self::assertSame(4, $rows['export::shared']['ready']);
    }

    private function target(string $connection, string $namespace, string $type): Target
    {
        return new Target(
            $connection,
            $type,
            'https://example.test',
            'reader',
            'private',
            null,
            $namespace,
            'shared',
            $type === 'artemis' ? 'ANYCAST' : null,
            1000,
            180
        );
    }

    private function row(string $connection, string $transport, string $name = 'shared'): array
    {
        return [
            'name' => $name,
            'transport' => $transport,
            'connection' => $connection,
            'ready' => null,
            'processing' => null,
            'consumers' => [],
            'cron_consumers' => [],
            'cron_processes' => [],
        ];
    }

    private function observation(Target $target, int $at, string $signals, ?string $failure = null): array
    {
        return [
            'source_id' => $target->source,
            'observed_at' => $at,
            'attempted_at' => $at,
            'last_failure' => $failure,
            'signals' => $signals,
        ];
    }
}
