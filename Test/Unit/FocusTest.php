<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Console\Command\Status;
use KramKit\CronQueueManager\Model\Focus;
use KramKit\CronQueueManager\Model\Incident\Policy;
use KramKit\CronQueueManager\Model\IncidentBundle;
use KramKit\CronQueueManager\Model\Measurements;
use KramKit\CronQueueManager\Model\Report;
use KramKit\CronQueueManager\Model\Trends;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class FocusTest extends TestCase
{
    private const SUBJECT = 'amqp:amqp/%2F/export';

    public function testExactJobSelectionKeepsOnlyRelevantEvidenceAndLastThreeRuns(): void
    {
        $source = $this->snapshot();
        $source['cron']['history'] = [
            ['code' => 'billing', 'id' => 5],
            ['code' => 'export', 'id' => 4],
            ['code' => 'export', 'id' => 3],
            ['code' => 'export', 'id' => 2],
            ['code' => 'export', 'id' => 1],
        ];
        $command = $this->command($source, 'export');
        self::assertSame(1, $command->execute(['--focus' => 'cron:export']));
        $result = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([4, 3, 2], array_column($result['evidence']['history'], 'id'));
        self::assertSame(['overdue'], array_column($result['findings'], 'type'));
        self::assertSame('Catalog', $result['owner']);
    }

    public function testDbQueueAndSchedulerHaveSeparateScopeAndExitStatus(): void
    {
        $source = $this->snapshot();
        $source['queues']['queues'][] = [
            'name' => 'export', 'transport' => 'db', 'consumers' => [], 'cron_consumers' => [],
            'ready' => 0, 'failed' => 1
        ];
        $focus = $this->focus();
        $queue = $focus->select($source, 'queue:export');
        self::assertSame(['failed'], array_column($queue['findings'], 'type'));
        self::assertSame('attention', $queue['state']);
        self::assertSame('clear', $focus->select($source, 'scheduler')['state']);
        $command = $this->command($source);
        self::assertSame(0, $command->execute(['--focus' => 'scheduler']));
        $source['coverage']['cron_limit'] = 'Partial';
        self::assertSame('partial', $focus->select($source, 'scheduler')['state']);
    }

    public function testAnotherQueueReachingTheLimitCannotMakeAnExactQueuePartial(): void
    {
        $source = $this->snapshot();
        $source['coverage']['queue_limit'] = 'Limited sample';
        $source['queues']['queues'][] = [
            'name' => 'small', 'transport' => 'db', 'consumers' => [], 'cron_consumers' => [],
            'ready' => 0, 'processing' => 0, 'failed' => 0, 'oldest_ready_exact' => false
        ];
        $focus = $this->focus();
        self::assertSame('clear', $focus->select($source, 'queue:small')['state']);
        $source['queues']['queues'][1]['ready'] = 1;
        self::assertArrayHasKey('queue_age', $focus->select($source, 'queue:small')['coverage']);
        $source['queues']['queues'][1]['oldest_ready_exact'] = true;
        self::assertSame('clear', $focus->select($source, 'queue:small')['state']);
        $source['queues']['queues'][1]['failed'] = null;
        self::assertSame('partial', $focus->select($source, 'queue:small')['state']);
        $source['queues']['queues'][1]['failed'] = 0;
        $source['coverage']['queue_unavailable'] = 'Read failed';
        self::assertSame('partial', $focus->select($source, 'queue:small')['state']);
    }

    public function testStaleOrIncompleteBrokerDataNeverLooksCurrent(): void
    {
        $source = $this->snapshot();
        $focus = $this->focus();
        $selector = 'queue:' . self::SUBJECT;
        $result = $focus->select($source, $selector);
        self::assertSame('clear', $result['state']);
        self::assertSame(3, $result['evidence']['ready']);
        self::assertSame(0, $result['evidence']['subscribers']);
        $source['queues']['queues'][0]['broker']['status'] = 'stale';
        $command = $this->command($source);
        self::assertSame(2, $command->execute(['--focus' => $selector]));
        $result = json_decode($command->getDisplay(), true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('observation', $result['coverage']);
        foreach (['ready', 'processing', 'subscribers'] as $field) {
            self::assertNull($result['evidence'][$field]);
        }
        $source['queues']['queues'][0]['broker']['status'] = 'fresh';
        $source['queues']['queues'][0]['processing'] = null;
        self::assertSame('partial', $focus->select($source, $selector)['state']);
    }

    public function testSelectorsRequireExactlyOneMatchAndOneFormat(): void
    {
        $source = $this->snapshot();
        $source['queues']['queues'][] = $source['queues']['queues'][0];
        foreach (['', 'queue:export', 'queue:' . self::SUBJECT, 'cron:Export', 'scheduler:cron'] as $selector) {
            self::assertNull($this->focus()->select($source, $selector));
        }
        $command = $this->command($source);
        self::assertSame(2, $command->execute(['--focus' => 'queue:export']));
        self::assertStringNotContainsString(self::SUBJECT, $command->getDisplay());
        self::assertSame(2, $command->execute(['--focus' => 'scheduler', '--json' => true]));
    }

    private function command(array $source, ?string $code = null): CommandTester
    {
        $report = $this->createMock(Report::class);
        $report->expects(self::once())->method('snapshot')->with($code)->willReturn($source);
        return new CommandTester(new Status(
            $report,
            $this->createStub(Trends::class),
            $this->createStub(IncidentBundle::class),
            new Measurements(),
            $this->focus()
        ));
    }

    private function focus(): Focus
    {
        $policy = $this->createStub(Policy::class);
        $policy->method('owner')->willReturn('Catalog');
        $policy->method('threshold')->willReturnArgument(3);
        return new Focus($policy);
    }

    private function snapshot(): array
    {
        return [
            'observed_at' => '2026-12-29 13:00:00',
            'last_start' => '2026-12-29 12:59:56',
            'coverage' => ['external' => 'Different unobserved destination'],
            'cron' => ['jobs' => [['code' => 'export']], 'history' => []],
            'queues' => ['queues' => [[
                'transport' => 'amqp', 'policy_id' => self::SUBJECT,
                'consumers' => ['exportProcessor'], 'cron_consumers' => [],
                'broker' => ['status' => 'fresh', 'signals' => ['subscribers' => ['value' => 0]]],
                'ready' => 3, 'processing' => 2
            ]]],
            'findings' => [
                ['subject' => 'export', 'type' => 'overdue'],
                ['subject' => 'export', 'type' => 'failed']
            ]
        ];
    }
}
