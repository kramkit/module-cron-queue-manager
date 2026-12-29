<?php

declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Console\Command\Status;
use KramKit\CronQueueManager\Model\CronReader;
use KramKit\CronQueueManager\Model\QueueReader;
use KramKit\CronQueueManager\Model\Report;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class ReportTest extends TestCase
{
    public function testRecentCronAndAnEmptyDatabaseQueueAreClear(): void
    {
        $job = $this->job();
        $report = $this->report([$job], [$this->queue()], historyCode: $job['code']);

        $snapshot = $report->snapshot($job['code']);

        self::assertSame('clear', $snapshot['state']);
        self::assertSame($job['last_start'], $snapshot['last_start']);
        self::assertSame([], $snapshot['coverage']);
        self::assertSame([], $snapshot['findings']);
    }

    public function testMissingCronStartIsPartial(): void
    {
        $job = $this->job(overrides: ['last_start' => null, 'last_success' => null]);

        $snapshot = $this->report([$job])->snapshot();

        self::assertSame('partial', $snapshot['state']);
        self::assertNull($snapshot['last_start']);
        self::assertArrayHasKey('no_start', $snapshot['coverage']);
        self::assertSame([], $snapshot['findings']);
    }

    public function testExternalBrokerWithoutRuntimeMetricsIsPartial(): void
    {
        $queue = $this->queue([
            'transport' => 'amqp',
            'ready' => null,
            'retry' => null,
            'processing' => null,
            'failed' => null,
        ]);

        $snapshot = $this->report([$this->job()], [$queue])->snapshot();

        self::assertSame('partial', $snapshot['state']);
        self::assertArrayHasKey('external', $snapshot['coverage']);
        self::assertStringContainsString('broker', $snapshot['coverage']['external']);
        self::assertNull($snapshot['queues']['queues'][0]['ready']);
        self::assertSame([], $snapshot['findings']);
    }

    public function testFreshSubscriptionsWithoutDepthDoNotProveFullCoverage(): void
    {
        $queue = $this->queue([
            'transport' => 'amqp',
            'connection' => 'amqp',
            'namespace' => '/',
            'destination' => 'product.export',
            'ready' => null,
            'processing' => 0,
            'broker' => ['status' => 'fresh', 'signals' => ['subscribers' => ['value' => 1]]]
        ]);
        $snapshot = $this->report([$this->job()], [$queue])->snapshot();
        self::assertSame('partial', $snapshot['state']);
        self::assertArrayHasKey('external', $snapshot['coverage']);
        self::assertSame([], $snapshot['findings']);
    }

    public function testMissedCronRowsRequireAttention(): void
    {
        $job = $this->job(overrides: ['missed' => 3]);

        $snapshot = $this->report([$job])->snapshot();

        self::assertSame('attention', $snapshot['state']);
        self::assertSame([], $snapshot['coverage']);
        self::assertSame(['history'], array_column($snapshot['findings'], 'type'));
        self::assertSame($job['code'], $snapshot['findings'][0]['subject']);
        self::assertStringContainsString('3 missed', $snapshot['findings'][0]['evidence']);
    }

    public function testTruncatedDatabaseCountsStillReportObservedFailuresAndReadyWork(): void
    {
        $queue = $this->queue([
            'ready' => null,
            'ready_observed' => 500,
            'oldest_ready_seconds' => 60,
            'failed' => null,
            'failed_observed' => 11,
        ]);

        $snapshot = $this->report([$this->job()], [$queue], queueLimited: true)->snapshot();
        $findings = array_column($snapshot['findings'], null, 'type');

        self::assertSame('attention', $snapshot['state']);
        self::assertArrayHasKey('queue_limit', $snapshot['coverage']);
        self::assertSame($queue, $snapshot['queues']['queues'][0]);
        self::assertSame($queue['name'], $findings['backlog']['subject']);
        self::assertSame($queue['name'], $findings['failed']['subject']);
        self::assertStringContainsString('11 failed', $findings['failed']['evidence']);
        self::assertStringContainsString('observed', $findings['failed']['evidence']);
    }

    public static function runnerStates(): iterable
    {
        yield 'consumer excluded from cron' => ['excluded', 'external process manager'];
        yield 'recent and unambiguous success' => ['recent', 'succeeded recently'];
        yield 'no runner observed' => ['missing', 'consumers cron group'];
        yield 'runner registered in multiple groups' => ['ambiguous', 'consumers cron group'];
    }

    #[DataProvider('runnerStates')]
    public function testOldReadyWorkPointsToTheRelevantWorkerCheck(string $runner, string $check): void
    {
        $jobs = [$this->job()];
        if ($runner !== 'missing') {
            $groups = $runner === 'ambiguous' ? ['consumers', 'default'] : ['consumers'];
            $jobs[] = $this->job('consumers_runner', ['groups' => $groups]);
        }
        $queue = $this->queue([
            'cron_consumers' => $runner === 'excluded' ? [] : ['product.export'],
            'ready' => 1,
            'ready_observed' => 1,
            'oldest_ready_seconds' => 901,
        ]);

        $snapshot = $this->report($jobs, [$queue])->snapshot();
        $findings = array_column($snapshot['findings'], null, 'type');

        self::assertSame('attention', $snapshot['state']);
        self::assertSame($queue['name'], $findings['backlog']['subject']);
        self::assertStringContainsString($check, $findings['backlog']['check']);
        self::assertSame($runner === 'ambiguous', isset($findings['ambiguous']));
    }

    public static function exitCodes(): iterable
    {
        yield 'clear' => ['clear', 0, true, 0, [], []];
        yield 'attention' => ['attention', 1, true, 1, ['history'], []];
        yield 'partial' => ['partial', 2, false, 0, [], ['no_start']];
    }

    #[DataProvider('exitCodes')]
    public function testStatusJsonMatchesTheReportAndUsesStableExitCodes(
        string $state,
        int $exitCode,
        bool $hasStart,
        int $missed,
        array $findings,
        array $coverage
    ): void {
        $job = $this->job(overrides: ['missed' => $missed]);
        if (!$hasStart) {
            $job['last_start'] = null;
            $job['last_success'] = null;
        }
        $queue = $this->queue();
        $command = new CommandTester(new Status(
            $this->report([$job], [$queue]),
            $this->createStub(\KramKit\CronQueueManager\Model\Trends::class),
            $this->createStub(\KramKit\CronQueueManager\Model\IncidentBundle::class),
            new \KramKit\CronQueueManager\Model\Measurements(),
            $this->createStub(\KramKit\CronQueueManager\Model\Focus::class)
        ));

        self::assertSame($exitCode, $command->execute(['--json' => true]));

        $snapshot = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($state, $snapshot['state']);
        self::assertSame($findings, array_column($snapshot['findings'], 'type'));
        self::assertSame($coverage, array_keys($snapshot['coverage']));
        self::assertSame([$job], $snapshot['cron']['jobs']);
        self::assertSame([$queue], $snapshot['queues']['queues']);
    }

    public function testOldStartWithinTruncatedHistoryDoesNotProveSilence(): void
    {
        $job = $this->job(overrides: ['last_start' => gmdate('Y-m-d H:i:s', time() - 3600)]);
        $snapshot = $this->report([$job], cronLimited: true)->snapshot();
        self::assertSame('partial', $snapshot['state']);
        self::assertSame([], $snapshot['findings']);
        self::assertArrayHasKey('cron_limit', $snapshot['coverage']);
    }

    private function report(
        array $jobs,
        array $queues = [],
        bool $queueLimited = false,
        ?string $historyCode = null,
        bool $cronLimited = false
    ): Report {
        $cron = $this->createMock(CronReader::class);
        $cron->expects(self::once())->method('read')->with(self::isInt(), $historyCode)->willReturn([
            'jobs' => $jobs,
            'history' => [],
            'limited' => $cronLimited,
            'unavailable' => false,
        ]);
        $queueReader = $this->createMock(QueueReader::class);
        $queueReader->expects(self::once())->method('read')->with(self::isInt())->willReturn([
            'queues' => $queues,
            'limited' => $queueLimited,
            'unavailable' => false,
        ]);

        $monitor = $this->createStub(\KramKit\CronQueueManager\Model\Broker\Monitor::class);
        $monitor->method('enrich')->willReturnArgument(0);
        return new Report($cron, $queueReader, $monitor, new \KramKit\CronQueueManager\Model\Incident\Policy(
            $this->createStub(\Magento\Framework\App\DeploymentConfig::class),
            $this->createStub(\KramKit\CronQueueManager\Model\Incident\Webhook::class)
        ));
    }

    private function job(string $code = 'catalogrule_apply_all', array $overrides = []): array
    {
        $now = time();
        return array_replace([
            'code' => $code,
            'groups' => ['default'],
            'schedule' => '0 1 * * *',
            'last_start' => gmdate('Y-m-d H:i:s', $now - 120),
            'last_success' => gmdate('Y-m-d H:i:s', $now - 60),
            'next_run' => null,
            'errors' => 0,
            'missed' => 0,
            'overdue' => 0,
            'running' => 0,
            'long_running' => 0,
        ], $overrides);
    }

    private function queue(array $overrides = []): array
    {
        return array_replace([
            'name' => 'product.export',
            'transport' => 'db',
            'consumers' => ['product.export'],
            'cron_consumers' => ['product.export'],
            'ready' => 0,
            'ready_observed' => 0,
            'retry' => 0,
            'processing' => 0,
            'failed' => 0,
            'failed_observed' => 0,
            'oldest_ready_seconds' => null,
            'oldest_processing_seconds' => null,
        ], $overrides);
    }
}
