<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Console\Command\Collect;
use KramKit\CronQueueManager\Model\Broker\Monitor;
use KramKit\CronQueueManager\Model\Collector;
use KramKit\CronQueueManager\Model\Incident\Manager;
use KramKit\CronQueueManager\Model\Recovery;
use KramKit\CronQueueManager\Model\Report;
use KramKit\CronQueueManager\Model\Trends;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class CollectorTest extends TestCase
{
    public function testSecondWorkerDoesNotPollDeliverOrUnlock(): void
    {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with('kramkit_cron_queue_collector', 0)->willReturn(false);
        $lock->expects(self::never())->method('unlock');
        $monitor = $this->createMock(Monitor::class);
        $monitor->expects(self::never())->method('collect');
        $incidents = $this->createMock(Manager::class);
        $incidents->expects(self::never())->method('deliver');
        $collector = new Collector(
            $lock,
            $monitor,
            $this->createStub(Report::class),
            $this->createStub(Recovery::class),
            $incidents,
            $this->createStub(Trends::class)
        );
        $command = new CommandTester(new Collect($collector));
        self::assertSame(2, $command->execute([]));
        self::assertSame(['skipped' => true], json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR));
    }

    public static function collectionOutcomes(): iterable
    {
        yield 'normal broker and sampling gaps' => [null, 0, []];
        yield 'cron data unavailable' => [null, 1, ['cron_unavailable']];
        yield 'DB queue data unavailable' => [null, 1, ['queue_unavailable']];
        yield 'both databases unavailable' => [null, 1, ['cron_unavailable', 'queue_unavailable']];
        yield 'recovery storage failed' => ['reconcile', 1, ['recovery_reconciliation_failed']];
        yield 'broker collection failed' => ['collect', 1, ['broker_collection_failed']];
        yield 'snapshot failed' => ['snapshot', 1, ['snapshot_failed']];
        yield 'incident processing failed' => ['process', 1, ['incident_processing_failed']];
        yield 'trend storage failed' => ['record', 1, ['trend_recording_failed']];
        yield 'delivery failed' => ['deliver', 1, ['notification_delivery_failed']];
        yield 'owned lock release failed' => ['unlock', 1, ['lock_release_failed']];
    }

    #[DataProvider('collectionOutcomes')]
    public function testCollectCommandFinishesIndependentPhasesAndReportsFailures(
        ?string $failure,
        int $exitCode,
        array $errors
    ): void {
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::once())->method('lock')->with('kramkit_cron_queue_collector', 0)->willReturn(true);
        $monitor = $this->createMock(Monitor::class);
        $report = $this->createMock(Report::class);
        $recovery = $this->createMock(Recovery::class);
        $incidents = $this->createMock(Manager::class);
        $trends = $this->createMock(Trends::class);

        $snapshot = [
            'observed_at' => '2026-12-29 12:00:00',
            'state' => 'partial',
            'coverage' => ['cron_limit' => 'Sample limit reached.', 'external' => 'Broker is not allowlisted.'],
            'cron' => ['unavailable' => in_array('cron_unavailable', $errors, true), 'limited' => true],
            'queues' => ['unavailable' => in_array('queue_unavailable', $errors, true)],
        ];
        $broker = ['collected' => 1, 'failed' => 0, 'skipped' => false];
        $changes = ['opened' => 0, 'recovered' => 0];
        $notifications = ['sent' => 1, 'retried' => 0, 'failed' => 0, 'cancelled' => 0];
        $phases = [
            'reconcile' => [$recovery, null],
            'collect' => [$monitor, $broker + ['results' => [['destination' => 'private-queue']]]],
            'snapshot' => [$report, $snapshot],
            'process' => [$incidents, $changes],
            'record' => [$trends, null],
            'deliver' => [$incidents, $notifications],
            'unlock' => [$lock, $failure !== 'unlock'],
        ];
        $attempts = [];
        foreach ($phases as $method => [$service, $value]) {
            if ($failure === 'snapshot' && in_array($method, ['process', 'record'], true)) {
                $service->expects(self::never())->method($method);
                continue;
            }
            $invocation = $service->expects(self::once())->method($method);
            if ($method === 'unlock') {
                $invocation->with('kramkit_cron_queue_collector');
            } elseif (in_array($method, ['process', 'record'], true)) {
                $invocation->with($snapshot);
            }
            $invocation->willReturnCallback(function () use (&$attempts, $method, $value, $failure) {
                $attempts[] = $method;
                if ($method === $failure && $method !== 'unlock') {
                    throw new \RuntimeException('private connection settings');
                }
                return $value;
            });
        }
        $collector = new Collector($lock, $monitor, $report, $recovery, $incidents, $trends);
        $command = new CommandTester(new Collect($collector));
        self::assertSame($exitCode, $command->execute([]));
        $output = $command->getDisplay();
        self::assertStringNotContainsString('private connection settings', $output);
        self::assertStringNotContainsString('private-queue', $output);
        self::assertSame([
            'skipped' => false,
            'observed_at' => $failure === 'snapshot' ? null : $snapshot['observed_at'],
            'state' => $failure === 'snapshot' ? null : $snapshot['state'],
            'broker' => $failure === 'collect' ? null : $broker,
            'incidents' => in_array($failure, ['snapshot', 'process'], true) ? null : $changes,
            'notifications' => $failure === 'deliver' ? null : $notifications,
            'errors' => $errors,
        ], json_decode($output, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame($failure === 'snapshot'
            ? ['reconcile', 'collect', 'snapshot', 'deliver', 'unlock']
            : array_keys($phases), $attempts);
    }
}
