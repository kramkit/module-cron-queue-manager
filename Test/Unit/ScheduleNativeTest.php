<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\Schedule\Definitions;
use KramKit\CronQueueManager\Model\Schedule\Expression;
use KramKit\CronQueueManager\Model\Schedule\NativeConfig;
use KramKit\CronQueueManager\Model\Schedule\Repository;
use KramKit\CronQueueManager\Model\Schedule\State;
use KramKit\CronQueueManager\Plugin\ScheduleClaim;
use Magento\Cron\Model\ConfigInterface;
use Magento\Cron\Model\Schedule;
use Magento\Cron\Model\ScheduleFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\DeploymentConfig\Reader;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;
use Magento\Framework\Stdlib\DateTime\TimezoneInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ScheduleNativeTest extends TestCase
{
    public function testEveryAreaGuardsNativeClaimsWhileGenerationIsLimitedToCron(): void
    {
        $global = new \DOMDocument();
        $cron = new \DOMDocument();
        self::assertTrue($global->load(dirname(__DIR__, 2) . '/etc/di.xml'));
        self::assertTrue($cron->load(dirname(__DIR__, 2) . '/etc/crontab/di.xml'));
        $claims = '/config/type[@name="Magento\Cron\Model\Schedule"]/plugin'
            . '[@type="KramKit\CronQueueManager\Plugin\ScheduleClaim"]';
        $generation = '/config/type[@name="Magento\Cron\Observer\ProcessCronQueueObserver"]';
        $all = new \DOMXPath($global);
        $worker = new \DOMXPath($cron);
        self::assertSame(1, $all->query($claims)->length);
        self::assertSame(0, $all->query($generation)->length);
        self::assertSame(1, $worker->query($generation)->length);
    }

    public function testOverrideAppliesOnlyToTheApprovedNativeJob(): void
    {
        $jobs = $this->jobs();
        [$config, $definitions] = $this->registration($jobs);
        $repository = $this->createStub(Repository::class);
        $repository->method('activePolicies')->willReturn([$this->policy($definitions)]);
        $effective = (new NativeConfig($config, $repository, $definitions, new State($repository, $definitions)))
            ->getJobs();
        self::assertSame('0 * * * *', $effective['default']['sync']['schedule']);
        self::assertArrayNotHasKey('config_path', $effective['default']['sync']);
        self::assertSame($jobs['independent'], $effective['independent']);
        self::assertSame($jobs, $config->getJobs());
    }

    public function testPausedSingleJobRetainsAnInertGroupWithoutExposingTheJobToNativeCleanup(): void
    {
        $jobs = $this->jobs();
        [$config, $definitions] = $this->registration($jobs);
        $repository = $this->createStub(Repository::class);
        $repository->method('activePolicies')->willReturn([['paused' => 1] + $this->policy($definitions)]);
        $effective = (new NativeConfig($config, $repository, $definitions, new State($repository, $definitions)))
            ->getJobs();
        self::assertArrayNotHasKey('sync', $effective['default']);
        self::assertSame([[]], array_values($effective['default']));
        self::assertSame($jobs['independent'], $effective['independent']);
    }

    public function testClaimRejectsDriftAndPreventsUseOfUnreviewedPendingSlots(): void
    {
        [, $definitions] = $this->registration($this->jobs());
        $repository = $this->createStub(Repository::class);
        $repository->method('policy')->willReturnOnConsecutiveCalls(
            ['definition_hash' => 'changed'] + $this->policy($definitions),
            $this->policy($definitions),
            $this->policy($definitions)
        );
        $state = new State($repository, $definitions);
        $factory = $this->createStub(ScheduleFactory::class);
        $factory->method('create')->willReturn((new ReflectionClass(Schedule::class))->newInstanceWithoutConstructor());
        $plugin = new ScheduleClaim($repository, $definitions, $state, new Expression($factory));
        $schedule = (new ReflectionClass(Schedule::class))->newInstanceWithoutConstructor();
        $schedule->setJobCode('sync');
        $proceeded = 0;
        $proceed = static function () use (&$proceeded): bool {
            $proceeded++;
            return true;
        };

        $schedule->setScheduledAt('2026-12-01 10:00:00');
        self::assertFalse($plugin->aroundTryLockJob($schedule, $proceed));
        $schedule->setScheduledAt('2026-12-01 10:15:00');
        self::assertFalse($plugin->aroundTryLockJob($schedule, $proceed));
        $schedule->setScheduledAt('2026-12-01 10:15:19');
        self::assertTrue($plugin->aroundTryLockJob($schedule, $proceed));
        self::assertSame(1, $proceeded);
    }

    public function testDefinitionUsesNativeScopeAndRejectsAmbiguousOrUnapprovedJobs(): void
    {
        $jobs = $this->jobs();
        [, $definitions] = $this->registration($jobs);
        $definition = $definitions->forJob('sync');
        self::assertSame('*/15 * * * *', $definition['source']);
        self::assertSame('example/sync/expression', $definition['source_path']);
        self::assertTrue($definitions->permits($definition, 'sync', 'schedule'));
        self::assertFalse($definitions->permits($definition, 'sync', 'pause'));
        $jobs['independent']['Sync'] = $jobs['default']['sync'];
        self::assertNull($definitions->forJob('sync', $jobs));
    }

    public function testOneOffRecoveryIsClaimedOnlyForItsReviewedDefinition(): void
    {
        [, $definitions] = $this->registration($this->jobs());
        $approved = $definitions->forJob('sync')['definition_hash'];
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::exactly(3))->method('replacement')->with(41)->willReturnOnConsecutiveCalls(
            ['job_code' => 'other', 'definition_hash' => $approved],
            ['job_code' => 'sync', 'definition_hash' => 'changed'],
            ['job_code' => 'sync', 'definition_hash' => $approved]
        );
        $factory = $this->createStub(ScheduleFactory::class);
        $plugin = new ScheduleClaim(
            $repository,
            $definitions,
            new State($repository, $definitions),
            new Expression($factory)
        );
        $schedule = (new ReflectionClass(Schedule::class))->newInstanceWithoutConstructor();
        $schedule->setId(41);
        $schedule->setJobCode('sync');
        $schedule->setScheduledAt('2026-12-01 10:00:19');

        self::assertFalse($plugin->aroundTryLockJob($schedule, static fn (): bool => true));
        self::assertFalse($plugin->aroundTryLockJob($schedule, static fn (): bool => true));
        self::assertTrue($plugin->aroundTryLockJob($schedule, static fn (): bool => true));
    }

    public function testLegacyReplacementDoesNotFallThroughToAnOrdinaryClaim(): void
    {
        [, $definitions] = $this->registration($this->jobs());
        $select = $this->createStub(Select::class);
        $select->method('from')->willReturnSelf();
        $select->method('where')->willReturnSelf();
        $select->method('forUpdate')->willReturnSelf();
        $connection = $this->createStub(AdapterInterface::class);
        $connection->method('select')->willReturn($select);
        $connection->method('fetchRow')->willReturnOnConsecutiveCalls(
            ['job_code' => 'sync', 'definition_hash' => null],
            false,
            false
        );
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($connection);
        $resource->method('getTableName')->willReturnCallback(static fn (string $name): string => $name);
        $repository = new Repository($resource);
        $plugin = new ScheduleClaim(
            $repository,
            $definitions,
            new State($repository, $definitions),
            new Expression($this->createStub(ScheduleFactory::class))
        );
        $schedule = (new ReflectionClass(Schedule::class))->newInstanceWithoutConstructor();
        $schedule->setJobCode('sync');
        $schedule->setScheduledAt('2026-12-01 10:00:19');
        $schedule->setId(41);
        self::assertFalse($plugin->aroundTryLockJob($schedule, static fn (): bool => true));
        $schedule->setId(42);
        self::assertTrue($plugin->aroundTryLockJob($schedule, static fn (): bool => true));
    }

    public function testRemovingDeploymentApprovalBlocksAnAlreadyAcceptedReplacement(): void
    {
        $deploymentFile = ['kramkit_cron_queue' => ['recoverable_jobs' => ['sync']]];
        $reader = $this->createStub(Reader::class);
        $reader->method('load')->willReturnCallback(
            static function () use (&$deploymentFile): array {
                return $deploymentFile;
            }
        );
        $deployment = new DeploymentConfig($reader);
        [, $definitions] = $this->registration($this->jobs(), $deployment);
        $repository = $this->createStub(Repository::class);
        $repository->method('replacement')->willReturn([
            'job_code' => 'sync',
            'definition_hash' => $definitions->forJob('sync')['definition_hash'],
        ]);
        $plugin = new ScheduleClaim(
            $repository,
            $definitions,
            new State($repository, $definitions),
            new Expression($this->createStub(ScheduleFactory::class))
        );
        $schedule = (new ReflectionClass(Schedule::class))->newInstanceWithoutConstructor();
        $schedule->setId(41);
        $schedule->setJobCode('sync');
        $schedule->setScheduledAt('2026-12-01 10:00:19');
        self::assertTrue($plugin->aroundTryLockJob($schedule, static fn (): bool => true));
        $deploymentFile['kramkit_cron_queue']['recoverable_jobs'] = [];
        self::assertSame(['sync'], $deployment->get('kramkit_cron_queue/recoverable_jobs'));
        self::assertFalse($plugin->aroundTryLockJob($schedule, static fn (): bool => true));
    }

    public function testDisabledGroupBlocksRecoveryWithoutAnActiveSchedulePolicy(): void
    {
        $definitions = $this->createStub(Definitions::class);
        $definitions->method('permitsRecovery')->willReturn(true);
        $definitions->method('forJob')->willReturn(['enabled' => false, 'definition_hash' => 'reviewed']);
        $repository = $this->createMock(Repository::class);
        $repository->expects(self::never())->method('policy');
        self::assertNull((new State($repository, $definitions))->recoveryHash('sync'));
    }

    private function jobs(): array
    {
        return [
            'default' => [
                'sync' => [
                    'instance' => 'Example\Sync',
                    'method' => 'execute',
                    'config_path' => 'example/sync/expression',
                ],
            ],
            'independent' => [
                'other' => ['instance' => 'Example\Other', 'method' => 'execute', 'schedule' => '0 * * * *'],
            ],
        ];
    }

    private function registration(array $jobs, ?DeploymentConfig $deployment = null): array
    {
        $config = $this->createStub(ConfigInterface::class);
        $config->method('getJobs')->willReturn($jobs);
        $scope = $this->createStub(ScopeConfigInterface::class);
        $scope->method('getValue')->willReturnMap([
            ['example/sync/expression', 'store', 'admin', '*/15 * * * *'],
            ['system/cron/default/schedule_ahead_for', 'store', 'admin', 20],
            ['system/cron/default/schedule_lifetime', 'store', 'admin', 15],
        ]);
        if ($deployment === null) {
            $deployment = $this->createStub(DeploymentConfig::class);
            $deployment->method('get')->willReturnMap([
                ['cron/enabled', true, true],
                ['kramkit_cron_queue/schedule_disabled_groups', [], []],
                ['kramkit_cron_queue/schedule_jobs', [], ['sync' => 'default|Example\Sync::execute']],
                ['kramkit_cron_queue/recoverable_jobs', [], ['sync']],
            ]);
        }
        $timezone = $this->createStub(TimezoneInterface::class);
        $timezone->method('getConfigTimezone')->willReturnMap([['store', 'admin', 'Europe/Amsterdam']]);
        return [$config, new Definitions($config, $scope, $deployment, $timezone)];
    }

    private function policy(Definitions $definitions): array
    {
        return [
            'job_code' => 'sync',
            'paused' => 0,
            'expression' => '0 * * * *',
            'definition_hash' => $definitions->forJob('sync')['definition_hash'],
        ];
    }
}
