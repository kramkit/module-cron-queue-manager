<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\Schedule\Definitions;
use KramKit\CronQueueManager\Model\Schedule\Expression;
use KramKit\CronQueueManager\Model\Schedule\Repository;
use KramKit\CronQueueManager\Model\Schedule\ScheduleManager;
use KramKit\CronQueueManager\Model\Schedule\State;
use Magento\Cron\Model\Schedule;
use Magento\Cron\Model\ScheduleFactory;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

class ScheduleManagerTest extends TestCase
{
    private const NOW = 1796115600;

    public function testCommitRemovesOnlyReviewedIncompatibleFutureRows(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $connection->expects(self::never())->method('rollBack');
        $repository = $this->createMock(Repository::class);
        $repository->method('connection')->willReturn($connection);
        $repository->method('pending')->willReturn([
            $this->pending(1, '2026-12-01 10:00:00'),
            $this->pending(2, '2026-12-01 10:15:00'),
            ['recovery_id' => 3] + $this->pending(3, '2026-12-01 10:15:18'),
        ]);
        $repository->method('durations')->willReturn([100, 300]);
        $repository->expects(self::once())->method('remove')->with('sync', [2])->willReturn(1);
        $repository->expects(self::once())->method('save')->with([
            'job_code' => 'sync',
            'expression' => '0 * * * *',
            'paused' => 0,
            'definition_hash' => 'reviewed',
            'revision' => 1,
        ]);
        $repository->expects(self::once())->method('record')->willReturnCallback(static function (array $action): void {
            self::assertSame(15, $action['admin_id']);
            self::assertSame('schedule', $action['action']);
            self::assertSame([2], array_column(json_decode($action['affected_rows'], true), 'schedule_id'));
        });
        $cache = $this->createMock(CacheInterface::class);
        $cache->expects(self::once())->method('remove')
            ->with('cron_last_schedule_generate_atdefault')->willReturn(true);
        $service = $this->service($repository, cache: $cache);
        $review = $service->preview('sync', 'schedule', '0 * * * *', self::NOW);
        self::assertSame([2], array_column($review['affected'], 'schedule_id'));
        self::assertSame(3600, $review['shortest_gap']);
        self::assertSame(300, $review['max_duration']);
        $service->apply($review, 15, self::NOW);
    }

    public function testChangedPendingSetRejectsStaleReviewAndReleasesBothLocks(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('rollBack');
        $connection->expects(self::never())->method('commit');
        $repository = $this->createMock(Repository::class);
        $repository->method('connection')->willReturn($connection);
        $repository->method('pending')->willReturnOnConsecutiveCalls(
            [$this->pending(1, '2026-12-01 10:15:00')],
            [$this->pending(2, '2026-12-01 10:15:00')]
        );
        $repository->expects(self::never())->method('save');
        $repository->expects(self::never())->method('remove');
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::exactly(2))->method('lock')->willReturn(true);
        $locks->expects(self::exactly(2))->method('unlock')->willReturn(true);
        $service = $this->service($repository, $locks);
        $review = $service->preview('sync', 'schedule', '0 * * * *', self::NOW);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('changed');
        $service->apply($review, 15, self::NOW);
    }

    public function testPauseCannotConsumeAnAcceptedOneOffRecovery(): void
    {
        $repository = $this->createStub(Repository::class);
        $repository->method('pending')->willReturn([
            ['recovery_id' => 2] + $this->pending(2, '2026-12-01 10:15:18'),
        ]);
        $review = $this->service($repository)->preview('sync', 'pause', '', self::NOW);
        self::assertStringContainsString('protected', (string) $review['blocker']);
        self::assertSame([], $review['affected']);
        self::assertSame([], $review['times']);
    }

    public function testRestoreKeepsPauseAndCanAcknowledgeReviewedDrift(): void
    {
        $repository = $this->createStub(Repository::class);
        $repository->method('policy')->willReturn([
            'job_code' => 'sync',
            'expression' => '0 * * * *',
            'paused' => 1,
            'definition_hash' => 'previous',
            'revision' => 2,
        ]);
        $review = $this->service($repository)->preview('sync', 'restore', '', self::NOW);
        self::assertSame([
            'job_code' => 'sync',
            'expression' => null,
            'paused' => 1,
            'definition_hash' => 'reviewed',
            'revision' => 3,
        ], $review['new_policy']);
        self::assertSame([], $review['times']);
    }

    public function testRestoreKeepsAndMarksOnlyTheReviewedStrandedEntriesMissed(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::once())->method('commit');
        $connection->expects(self::never())->method('rollBack');
        $repository = $this->createMock(Repository::class);
        $repository->method('connection')->willReturn($connection);
        $repository->method('policy')->willReturn($this->override());
        $repository->method('pending')->willReturn([
            $this->pending(1, '2026-12-01 08:45:00'),
            $this->pending(2, '2026-12-01 08:55:00'),
            $this->pending(3, '2026-12-01 09:14:00'),
            $this->pending(4, '2026-12-01 09:15:00'),
        ]);
        $repository->expects(self::once())->method('remove')->with('sync', [3])->willReturn(1);
        $repository->expects(self::once())->method('markMissed')
            ->with('sync', [1, 2], '2026-12-01 09:00:00')->willReturn(2);
        $repository->expects(self::once())->method('save')->with([
            'job_code' => 'sync',
            'expression' => null,
            'paused' => 0,
            'definition_hash' => 'reviewed',
            'revision' => 3,
        ]);
        $repository->expects(self::once())->method('record')->willReturnCallback(static function (array $event): void {
            $entries = json_decode($event['affected_rows'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([3, 1, 2], array_column($entries, 'schedule_id'));
            self::assertArrayNotHasKey('effect', $entries[0]);
            self::assertSame('missed', $entries[1]['effect']);
            self::assertSame('missed', $entries[2]['effect']);
        });
        $service = $this->service($repository);
        $review = $service->preview('sync', 'restore', '', self::NOW);
        self::assertNull($review['blocker']);
        self::assertSame([1, 2], array_column($review['missed'], 'schedule_id'));
        self::assertSame([3], array_column($review['affected'], 'schedule_id'));
        $service->apply($review, 15, self::NOW);
    }

    public function testRevokedOverrideCanUseSeparatelyApprovedRestore(): void
    {
        $repository = $this->createStub(Repository::class);
        $repository->method('policy')->willReturn(['definition_hash' => 'reviewed'] + $this->override());
        $repository->method('pending')->willReturn([$this->pending(1, '2026-12-01 08:45:00')]);
        $service = $this->service($repository, approvedActions: ['restore']);
        $review = $service->preview('sync', 'restore', '', self::NOW);
        self::assertNull($review['blocker']);
        self::assertSame([1], array_column($review['missed'], 'schedule_id'));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('unavailable');
        $this->service($repository, approvedActions: [])->preview('sync', 'restore', '', self::NOW);
    }

    public function testOrdinaryRestoreCannotMarkDueEntriesMissed(): void
    {
        $repository = $this->createStub(Repository::class);
        $repository->method('policy')->willReturn(['definition_hash' => 'reviewed'] + $this->override());
        $repository->method('pending')->willReturn([$this->pending(1, '2026-12-01 08:45:00')]);
        $review = $this->service($repository)->preview('sync', 'restore', '', self::NOW);
        self::assertStringContainsString('due', (string) $review['blocker']);
        self::assertSame([], $review['missed']);
    }

    public function testFutureEntryBecomingDueRequiresFreshRestoreReview(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('rollBack');
        $connection->expects(self::never())->method('commit');
        $repository = $this->createMock(Repository::class);
        $repository->method('connection')->willReturn($connection);
        $repository->method('policy')->willReturn($this->override());
        $repository->method('pending')->willReturn([$this->pending(1, '2026-12-01 09:01:00')]);
        $repository->expects(self::never())->method('markMissed');
        $repository->expects(self::never())->method('save');
        $service = $this->service($repository);
        $review = $service->preview('sync', 'restore', '', self::NOW);
        self::assertSame([], $review['missed']);
        self::assertSame([1], array_column($review['affected'], 'schedule_id'));

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('changed');
        $service->apply($review, 15, self::NOW + 120);
    }

    #[DataProvider('protectedEntries')]
    public function testProtectedEntriesBlockRestoreFromHold(array $fields, string $reason): void
    {
        $repository = $this->createStub(Repository::class);
        $repository->method('policy')->willReturn($this->override());
        $repository->method('pending')->willReturn([$fields + $this->pending(1, '2026-12-01 08:55:00')]);
        $review = $this->service($repository)->preview('sync', 'restore', '', self::NOW);
        self::assertStringContainsString($reason, (string) $review['blocker']);
        self::assertSame([], $review['missed']);
        self::assertSame([], $review['affected']);
    }

    public static function protectedEntries(): array
    {
        return [
            'running' => [['status' => Schedule::STATUS_RUNNING], 'running'],
            'undated' => [['scheduled_at' => null], 'undated'],
            'pending recovery' => [['recovery_id' => 1, 'scheduled_at' => '2026-12-01 09:15:40'], 'recovery'],
            'off-minute pending' => [['scheduled_at' => '2026-12-01 08:55:40'], 'due'],
            'pending with history' => [['has_message' => 1], 'due'],
            'pending with execution' => [['executed_at' => '2026-12-01 08:55:01'], 'due'],
            'current minute' => [['scheduled_at' => '2026-12-01 09:00:00'], 'after this minute ends'],
        ];
    }

    public function testIncompleteMissedUpdateRollsBackTheRestore(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('rollBack');
        $connection->expects(self::never())->method('commit');
        $repository = $this->createMock(Repository::class);
        $repository->method('connection')->willReturn($connection);
        $repository->method('policy')->willReturn($this->override());
        $repository->method('pending')->willReturn([$this->pending(1, '2026-12-01 08:55:00')]);
        $repository->expects(self::once())->method('markMissed')->willReturn(0);
        $repository->expects(self::never())->method('save');
        $repository->expects(self::never())->method('record');
        $service = $this->service($repository);
        $review = $service->preview('sync', 'restore', '', self::NOW);

        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('changed');
        $service->apply($review, 15, self::NOW);
    }

    public function testBusyJobLockKeepsAnExistingOwnersLock(): void
    {
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::exactly(2))->method('lock')->willReturnOnConsecutiveCalls(true, false);
        $locks->expects(self::once())->method('unlock')->with('CRON_default');
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::never())->method('connection');
        $service = $this->service($repository, $locks);
        $review = $service->preview('sync', 'schedule', '0 * * * *', self::NOW);
        $this->expectException(LocalizedException::class);
        $this->expectExceptionMessage('job is busy');
        $service->apply($review, 15, self::NOW);
    }

    public function testAuditFailureRollsBackPolicyAndAffectedEntryChanges(): void
    {
        $connection = $this->createMock(AdapterInterface::class);
        $connection->expects(self::once())->method('rollBack');
        $connection->expects(self::never())->method('commit');
        $repository = $this->createMock(Repository::class);
        $repository->method('connection')->willReturn($connection);
        $repository->method('pending')->willReturn([$this->pending(1, '2026-12-01 10:15:00')]);
        $repository->expects(self::once())->method('remove')->with('sync', [1])->willReturn(1);
        $repository->expects(self::once())->method('save');
        $repository->expects(self::once())->method('record')->willThrowException(new RuntimeException('Audit failed'));
        $service = $this->service($repository);
        $review = $service->preview('sync', 'schedule', '0 * * * *', self::NOW);
        $this->expectExceptionMessage('Audit failed');
        $service->apply($review, 15, self::NOW);
    }

    private function pending(int $id, string $time): array
    {
        return [
            'schedule_id' => $id,
            'scheduled_at' => $time,
            'created_at' => '2026-12-01 09:00:00',
            'status' => Schedule::STATUS_PENDING,
            'recovery_id' => null,
            'executed_at' => null,
            'finished_at' => null,
            'has_message' => 0,
        ];
    }

    private function override(): array
    {
        return [
            'job_code' => 'sync',
            'expression' => '0 * * * *',
            'paused' => 0,
            'definition_hash' => 'previous',
            'revision' => 2,
        ];
    }

    private function service(
        Repository $repository,
        ?LockManagerInterface $locks = null,
        ?CacheInterface $cache = null,
        array $approvedActions = ScheduleManager::ACTIONS
    ): ScheduleManager {
        $definitions = $this->createStub(Definitions::class);
        $definitions->method('forJob')->willReturn([
            'group' => 'default',
            'source' => '*/15 * * * *',
            'timezone' => 'UTC',
            'enabled' => true,
            'definition_hash' => 'reviewed',
        ]);
        $definitions->method('permits')->willReturnCallback(
            static fn (array $definition, string $code, string $action): bool =>
                in_array($action, $approvedActions, true)
        );
        if ($locks === null) {
            $locks = $this->createStub(LockManagerInterface::class);
            $locks->method('lock')->willReturn(true);
        }
        if ($cache === null) {
            $cache = $this->createStub(CacheInterface::class);
            $cache->method('remove')->willReturn(true);
        }
        $factory = $this->createStub(ScheduleFactory::class);
        $factory->method('create')->willReturn((new ReflectionClass(Schedule::class))->newInstanceWithoutConstructor());
        return new ScheduleManager(
            $definitions,
            new Expression($factory),
            $repository,
            new State($repository, $definitions),
            $locks,
            $cache
        );
    }
}
