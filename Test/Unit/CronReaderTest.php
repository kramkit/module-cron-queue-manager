<?php

declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\CronReader;
use Magento\Cron\Model\ConfigInterface;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class CronReaderTest extends TestCase
{
    private const NOW = '2026-12-28 12:00:00';

    public function testSummarizesUtcScheduleRowsByJobCodeIncludingOldActiveRows(): void
    {
        $older = '2026-12-25 12:00:00';
        $rows = [
            $this->row(16, 'error', '2026-12-28 12:00:01'),
            $this->row(15, 'pending', '2026-12-28 12:08:00'),
            $this->row(14, 'pending', '2026-12-28 12:02:00'),
            $this->row(13, 'pending', '2026-12-28 11:55:00'),
            $this->row(12, 'pending', '2026-12-28 11:54:59'),
            $this->row(11, 'pending', $older),
            $this->row(10, 'running', $older, '2026-12-28 10:59:59'),
            $this->row(9, 'running', $older, '2026-12-28 11:00:00'),
            $this->row(8, 'running', $older),
            $this->row(7, 'running', $older, '0000-00-00 00:00:00'),
            $this->row(6, 'error', '2026-12-27 12:00:00'),
            $this->row(5, 'error', '2026-12-27 11:59:59'),
            $this->row(4, 'missed', self::NOW),
            $this->row(3, 'success', $older, '2026-12-28 11:50:00', '2026-12-28 11:56:00'),
            $this->row(2, 'success', '2026-12-28 11:40:00', '2026-12-28 11:42:00', '2026-12-28 11:44:00'),
            $this->row(1, 'pending', self::NOW, code: 'orphan'),
        ];
        $reader = $this->reader($rows, ['default' => ['report' => ['schedule' => '* * * * *']]]);

        $report = $reader->read($this->now());

        self::assertFalse($report['limited']);
        self::assertFalse($report['unavailable']);
        self::assertSame(['orphan', 'report'], array_column($report['jobs'], 'code'));
        self::assertSame([], $report['jobs'][0]['groups']);
        self::assertSame(self::NOW, $report['jobs'][0]['next_run']);
        self::assertSame([
            'code' => 'report',
            'groups' => ['default'],
            'schedule' => '* * * * *',
            'last_start' => '2026-12-28 11:50:00',
            'last_success' => '2026-12-28 11:56:00',
            'next_run' => '2026-12-28 12:02:00',
            'errors' => 1,
            'missed' => 1,
            'overdue' => 2,
            'running' => 4,
            'long_running' => 3,
        ], $report['jobs'][1]);
        self::assertSame(
            [16, 4, 1, 3, 13, 12, 2, 9, 10, 6, 5, 11, 8, 7, 14, 15],
            array_column($report['history'], 'id')
        );
        self::assertSame([
            'id' => 3,
            'code' => 'report',
            'status' => 'success',
            'scheduled' => $older,
            'started' => '2026-12-28 11:50:00',
            'finished' => '2026-12-28 11:56:00',
        ], $report['history'][3]);
    }

    public function testResolvesOnlyPlausibleExpressionsAndUniqueRunnableDefinitions(): void
    {
        $registered = ['instance' => 'Module\\Cron\\Report', 'method' => 'execute'];
        $reader = $this->reader([], [
            'index' => ['duplicate' => $registered + ['schedule' => '* * * * *']],
            'default' => [
                'duplicate' => $registered + ['schedule' => '* * * * *'],
                'effective' => $registered + ['config_path' => 'cron/effective', 'schedule' => '* * * * *'],
                'fallback' => $registered + ['config_path' => 'cron/empty', 'schedule' => '0 1 * * *'],
                'invalid' => $registered + ['schedule' => '*/0 * * * *'],
                'private' => $registered + ['config_path' => 'integration/credential', 'schedule' => '* * * * *'],
                'unrunnable' => ['schedule' => '* * * * *', 'instance' => 'Module\\Cron\\Report'],
            ],
        ], [
            'cron/effective' => " 0\t3 * january-june MON-Fri private-value",
            'cron/empty' => '',
            'integration/credential' => 'sensitive configuration containing five tokens',
        ]);

        $report = $reader->read($this->now());
        $jobs = array_column($report['jobs'], null, 'code');

        self::assertSame([], $report['history']);
        self::assertFalse($report['unavailable']);
        self::assertSame(['default', 'index'], $jobs['duplicate']['groups']);
        self::assertNull($jobs['duplicate']['schedule']);
        self::assertNull($jobs['duplicate']['last_start']);
        self::assertSame('0 3 * january-june MON-Fri', $jobs['effective']['schedule']);
        self::assertSame('0 1 * * *', $jobs['fallback']['schedule']);
        self::assertNull($jobs['invalid']['schedule']);
        self::assertNull($jobs['private']['schedule']);

        self::assertSame(
            ['group' => 'default', 'schedule' => '0 3 * january-june MON-Fri'],
            $reader->definition('effective')
        );
        self::assertSame(['group' => 'default', 'schedule' => '0 1 * * *'], $reader->definition('fallback'));
        self::assertNull($reader->definition('absent'));
        self::assertNull($reader->definition('duplicate'));
        self::assertNull($reader->definition('invalid'));
        self::assertNull($reader->definition('private'));
        self::assertNull($reader->definition('unrunnable'));
    }

    public function testDisclosesTheSampleLimitAndKeepsFutureRowsFromDisplacingErrors(): void
    {
        $rows = [$this->row(10001, 'error', '2026-12-28 11:50:00')];
        for ($id = 10000; $id > 1; --$id) {
            $rows[] = $this->row($id, 'pending', '2026-12-28 12:30:00');
        }
        $rows[] = $this->row(1, 'missed', '2026-12-28 11:50:00', code: 'outside_sample');

        $report = $this->reader($rows)->read($this->now());

        self::assertTrue($report['limited']);
        self::assertFalse($report['unavailable']);
        self::assertSame(['report'], array_column($report['jobs'], 'code'));
        self::assertSame(1, $report['jobs'][0]['errors']);
        self::assertCount(100, $report['history']);
        self::assertSame(10001, $report['history'][0]['id']);
        self::assertSame(10000, $report['history'][1]['id']);
    }

    public function testOlderActiveRowsHaveIndependentBudgetsAndStayVisible(): void
    {
        $rows = [];
        for ($id = 10005; $id > 4; --$id) {
            $rows[] = $this->row($id, 'pending', '2026-12-28 12:30:00');
        }
        $active = [
            [$this->row(1, 'running', '2026-12-28 10:20:00', '2026-12-28 10:30:00', code: 'slow')],
            [$this->row(2, 'pending', '2026-12-28 11:30:00')],
        ];
        $reader = $this->reader($rows, ['index' => ['slow' => []]], active: $active);
        $report = $reader->read($this->now());
        self::assertTrue($report['limited']);
        self::assertFalse($report['unavailable']);
        self::assertSame(['overdue' => true, 'long_running' => true], $report['active_complete']);
        self::assertSame([1, 0], array_column($report['jobs'], 'overdue'));
        self::assertSame([0, 1], array_column($report['jobs'], 'long_running'));
        self::assertSame([2, 1], array_slice(array_column($report['history'], 'id'), 0, 2));
    }

    public function testReportsAnUnavailableSourceAndKeepsTheRegisteredJobs(): void
    {
        $reader = $this->reader(new RuntimeException('Private connection detail'), [
            'default' => ['report' => ['schedule' => '* * * * *']],
        ]);

        $report = $reader->read($this->now());

        self::assertTrue($report['unavailable']);
        self::assertFalse($report['limited']);
        self::assertSame([], $report['history']);
        self::assertSame(['report'], array_column($report['jobs'], 'code'));
        self::assertStringNotContainsString('Private connection detail', json_encode($report, JSON_THROW_ON_ERROR));
    }

    public function testHistoryFilterAppliesBeforeTheEventLimitAndLeavesJobSummariesGlobal(): void
    {
        $rows = [];
        for ($id = 103; $id > 3; --$id) {
            $rows[] = $this->row($id, 'error', '2026-12-28 11:50:00');
        }
        $rows[] = $this->row(3, 'pending', '2026-12-28 12:30:00', code: 'report_weekly');
        $rows[] = $this->row(2, 'error', '2026-12-28 11:10:00', code: 'report_weekly_old');
        $rows[] = $this->row(1, 'missed', '2026-12-28 11:00:00', code: 'report_weekly');

        $report = $this->reader($rows)->read($this->now(), 'report_weekly');

        self::assertSame([1, 3], array_column($report['history'], 'id'));
        self::assertSame(['report', 'report_weekly', 'report_weekly_old'], array_column($report['jobs'], 'code'));
        self::assertSame([100, 0, 1], array_column($report['jobs'], 'errors'));
        self::assertSame([0, 1, 0], array_column($report['jobs'], 'missed'));
    }

    private function reader(
        array|RuntimeException $rows,
        array $jobs = [],
        array $settings = [],
        array $active = [[], []]
    ): CronReader {
        $queries = is_array($rows) && count($rows) > 10000 ? 3 : 1;
        $select = $this->createMock(Select::class);
        $select->expects(self::exactly($queries))->method('from')->with('test_cron_schedule', [
            'schedule_id', 'job_code', 'status', 'scheduled_at', 'executed_at', 'finished_at',
        ])->willReturnSelf();
        $select->expects(self::once())->method('order')->with('schedule_id DESC')->willReturnSelf();
        $select->expects(self::exactly($queries))->method('limit')->willReturnSelf();
        $select->expects(self::exactly($queries === 3 ? 7 : 0))->method('where')->willReturnSelf();

        $connection = $this->createMock(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $fetch = $connection->expects(self::exactly($queries))->method('fetchAll')->with($select);
        if ($rows instanceof RuntimeException) {
            $fetch->willThrowException($rows);
        } else {
            $fetch->willReturn($rows, ...$active);
        }

        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnMap([['cron_schedule', 'default', 'test_cron_schedule']]);
        $config = $this->createStub(ConfigInterface::class);
        $config->method('getJobs')->willReturn($jobs);
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnCallback(static function ($path, $type, $code) use ($settings) {
            self::assertSame(ScopeInterface::SCOPE_STORE, $type);
            self::assertSame(Store::ADMIN_CODE, $code);
            return $settings[$path];
        });

        return new CronReader($resource, $config, $scope, new \KramKit\CronQueueManager\Model\Incident\Policy(
            $this->createStub(\Magento\Framework\App\DeploymentConfig::class),
            $this->createStub(\KramKit\CronQueueManager\Model\Incident\Webhook::class)
        ), $this->createStub(\KramKit\CronQueueManager\Model\Schedule\State::class));
    }

    private function row(
        int $id,
        string $status,
        ?string $scheduled,
        ?string $started = null,
        ?string $finished = null,
        string $code = 'report'
    ): array {
        return [
            'schedule_id' => (string) $id,
            'job_code' => $code,
            'status' => $status,
            'scheduled_at' => $scheduled,
            'executed_at' => $started,
            'finished_at' => $finished,
            'messages' => 'Private execution details',
        ];
    }

    private function now(): int
    {
        return strtotime(self::NOW . ' UTC');
    }
}
