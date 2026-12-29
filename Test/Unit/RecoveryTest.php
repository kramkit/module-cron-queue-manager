<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\CronReader;
use KramKit\CronQueueManager\Model\Recovery;
use KramKit\CronQueueManager\Model\Schedule\State;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

class RecoveryTest extends TestCase
{
    public function testOnlyEnabledAndExplicitlyApprovedJobsAreEligible(): void
    {
        $cron = $this->createMock(CronReader::class);
        $cron->expects(self::once())->method('definition')->with('sync')->willReturn(null);
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::never())->method('lock');
        $recovery = new Recovery($this->createStub(ResourceConnection::class), $cron, $locks, $this->state());
        self::assertNull($recovery->eligibleGroup('sync_all'));
        self::assertNull($recovery->eligibleGroup('sync'));
        $this->expectException(LocalizedException::class);
        $recovery->request(9, 'synchronize', 2);
    }

    public function testBusyNativeGroupPreservesTheOtherOperatorsLock(): void
    {
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::once())->method('lock')->with('CRON_index', 0)->willReturn(false);
        $locks->expects(self::never())->method('unlock');
        $connection = $this->createMock(Mysql::class);
        $connection->expects(self::never())->method('beginTransaction');
        $this->expectException(LocalizedException::class);
        $this->service($connection, $locks)->request(9, 'sync', 2);
    }

    public function testAuditFailureRollsBackPendingScheduleAndReleasesLock(): void
    {
        $locks = $this->createMock(LockManagerInterface::class);
        $locks->expects(self::exactly(2))->method('lock')->willReturn(true);
        $locks->expects(self::exactly(2))->method('unlock')->willReturn(true);
        $connection = $this->createMock(Mysql::class);
        $select = $this->createStub(Select::class);
        foreach (['from', 'where', 'orWhere', 'limit', 'forUpdate'] as $method) {
            $select->method($method)->willReturnSelf();
        }
        $connection->method('select')->willReturn($select);
        $connection->method('fetchRow')->willReturn(['job_code' => 'sync', 'scheduled_at' => '2026-12-01 11:30:00']);
        $connection->method('fetchOne')->willReturn(false);
        $connection->method('lastInsertId')->willReturn('42');
        $connection->expects(self::once())->method('beginTransaction');
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())->method('rollBack');
        $connection->expects(self::exactly(2))->method('insert')->willReturnCallback(
            static function (string $table, array $row): int {
                if ($table === 'test_cron_schedule') {
                    self::assertSame('pending', $row['status']);
                    self::assertSame('sync', $row['job_code']);
                    return 1;
                }
                self::assertSame('test_kramkit_cron_recovery', $table);
                self::assertSame(9, $row['source_id']);
                self::assertSame(42, $row['replacement_id']);
                self::assertSame(2, $row['admin_id']);
                throw new RuntimeException('Audit unavailable');
            }
        );
        $this->expectExceptionMessage('Audit unavailable');
        $this->service($connection, $locks)->request(9, 'sync', 2);
    }

    private function service(Mysql $connection, LockManagerInterface $locks): Recovery
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => 'test_' . $name);
        $jobs = $this->createStub(CronReader::class);
        $jobs->method('definition')->willReturn(['group' => 'index', 'schedule' => '0 6 * * *']);
        return new Recovery($resource, $jobs, $locks, $this->state());
    }

    private function state(): State
    {
        $state = $this->createStub(State::class);
        $state->method('permitsRecovery')->willReturnCallback(static fn (string $job): bool => $job === 'sync');
        $state->method('recoveryHash')->willReturn(str_repeat('a', 64));
        return $state;
    }
}
