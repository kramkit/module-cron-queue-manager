<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\Replay\Manager;
use KramKit\CronQueueManager\Model\Replay\Operation;
use KramKit\CronQueueManager\Model\Replay\Registry;
use KramKit\CronQueueManager\Model\Replay\Storage;
use KramKit\CronQueueManager\Model\Replay\Target;
use KramKit\CronQueueManager\Test\Unit\Double\ProjectionReplayHandler;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\MessageQueue\ConnectionTypeResolver;
use Magento\Framework\MessageQueue\Consumer\Config\ConsumerConfigItemInterface;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface as ConsumerConfig;
use Magento\Framework\MessageQueue\Publisher\Config\PublisherConfigItemInterface;
use Magento\Framework\MessageQueue\Publisher\Config\PublisherConnectionInterface;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface as PublisherConfig;
use Magento\Framework\MessageQueue\Topology\Config\ExchangeConfigItem\BindingInterface;
use Magento\Framework\MessageQueue\Topology\Config\ExchangeConfigItemInterface;
use Magento\Framework\MessageQueue\Topology\ConfigInterface as TopologyConfig;
use Magento\Framework\Module\Manager as ModuleManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ReplayTest extends TestCase
{
    /**
     * Verify reserve, locked reconciliation, and durable effect happen once.
     */
    public function testApprovedReplayUsesOriginalOperationAndPersistsVerifiedCompletion(): void
    {
        $target = $this->target();
        $handler = new ProjectionReplayHandler($target);
        $storage = $this->createMock(Storage::class);
        $storage->method('target')->with($target->statusId, self::callback('is_bool'))->willReturn($target);
        $accepted = false;
        $storage->method('used')->willReturnCallback(static function () use (&$accepted): bool {
            return $accepted;
        });
        $storage->expects(self::once())->method('accept')->with($target, self::callback(
            static fn (Operation $operation): bool => $operation->id === 'catalogue.projection:9'
        ), 57, self::callback('is_string'))->willReturnCallback(static function () use (&$accepted, $handler): int {
            self::assertSame([], $handler->effects);
            $accepted = true;
            return 12;
        });
        $storage->method('transaction')->willReturnCallback(static function (callable $work) use (&$accepted): void {
            self::assertTrue($accepted);
            $work();
        });
        $storage->expects(self::once())->method('finish')->with(12, 'completed', null);
        $manager = $this->manager($storage, $handler);

        $preview = $manager->preview($target->statusId);
        self::assertSame('catalogue.projection:9', $preview['operation_id']);
        self::assertSame(12, $manager->request(
            $target->statusId,
            $preview['operation_id'],
            57,
            $preview['review_token']
        ));
        self::assertSame([9 => 'SKU-9'], $handler->effects);
        self::assertSame(1, $handler->calls);

        $this->expectException(LocalizedException::class);
        $manager->request($target->statusId, $preview['operation_id'], 57, $preview['review_token']);
    }

    /**
     * Reject changed source, domain conflicts and missing completion proof.
     *
     * @param bool $sourceChanged
     * @param bool $domainConflict
     * @param bool $completionHidden
     * @param string $failure
     */
    #[DataProvider('failureScenarios')]
    public function testAcceptedRequestsFailClosedAndKeepAnAudit(
        bool $sourceChanged,
        bool $domainConflict,
        bool $completionHidden,
        string $failure
    ): void {
        $target = $this->target();
        $handler = new ProjectionReplayHandler($target);
        $handler->conflict = $domainConflict;
        $handler->completionHidden = $completionHidden;
        $storage = $this->createMock(Storage::class);
        $storage->method('target')->willReturnCallback(
            static fn (int $id, bool $locked): ?Target => $locked && $sourceChanged ? null : $target
        );
        $storage->expects(self::once())->method('accept')->willReturn(13);
        $storage->method('transaction')->willReturnCallback(static function (callable $work) use ($handler): void {
            $before = $handler->effects;
            try {
                $work();
            } catch (\Throwable $exception) {
                $handler->effects = $before;
                throw $exception;
            }
        });
        $storage->expects(self::once())->method('finish')->with(13, 'failed', $failure);
        $manager = $this->manager($storage, $handler);
        self::assertSame(13, $manager->request($target->statusId, 'catalogue.projection:9', 57));
        self::assertSame([], $handler->effects);
        self::assertSame($completionHidden ? 1 : 0, $handler->calls);
    }

    /**
     * Provide fail-closed outcomes after the audit reservation.
     *
     * @return array
     */
    public static function failureScenarios(): array
    {
        return [
            'source changed' => [true, false, false, 'source_changed'],
            'concurrent domain work' => [false, true, false, 'domain_not_ready'],
            'missing completion proof' => [false, false, true, 'completion_unverified'],
        ];
    }

    /**
     * Block stale forms, consumed IDs and administrative rate-limit violations before applying work.
     *
     * @param string $mode
     */
    #[DataProvider('blockedRequests')]
    public function testBlockedRequestsNeverReserveOrExecute(string $mode): void
    {
        $target = $this->target();
        $handler = new ProjectionReplayHandler($target);
        $storage = $this->createMock(Storage::class);
        $storage->method('target')->willReturn($target);
        $storage->method('used')->willReturn($mode === 'consumed');
        $storage->method('recentCount')->willReturn($mode === 'limit' ? 3 : 0);
        $storage->expects(self::never())->method('accept');
        $storage->expects(self::never())->method('transaction');
        $this->expectException(LocalizedException::class);
        $this->manager($storage, $handler)->request(
            $target->statusId,
            'catalogue.projection:9',
            57,
            $mode === 'stale' ? str_repeat('a', 64) : null
        );
    }

    /**
     * Provide preflight rejection conditions.
     *
     * @return array
     */
    public static function blockedRequests(): array
    {
        return [['stale'], ['consumed'], ['limit']];
    }

    /**
     * Verify the DI adapter is accepted for one database consumer and direct binding.
     */
    public function testRegistryRejectsMatchingWildcardAndAmbiguousDatabaseConsumer(): void
    {
        $target = $this->target();
        $handler = new ProjectionReplayHandler($target);
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturn(true);
        $modules = $this->createStub(ModuleManager::class);
        $modules->method('isEnabled')->willReturn(true);
        $consumer = $this->createStub(ConsumerConfigItemInterface::class);
        $consumer->method('getConnection')->willReturn('db');
        $consumer->method('getQueue')->willReturn($target->queue);
        $consumer->method('getName')->willReturn('catalogue_projection');
        $consumers = $this->createStub(ConsumerConfig::class);
        $consumers->method('getConsumers')->willReturnOnConsecutiveCalls([$consumer], [$consumer, $consumer]);
        $connection = $this->createStub(PublisherConnectionInterface::class);
        $connection->method('getName')->willReturn('db');
        $connection->method('getExchange')->willReturn('example');
        $publisher = $this->createStub(PublisherConfigItemInterface::class);
        $publisher->method('getConnection')->willReturn($connection);
        $publishers = $this->createStub(PublisherConfig::class);
        $publishers->method('getPublisher')->willReturn($publisher);
        $exchange = $this->createStub(ExchangeConfigItemInterface::class);
        $exchange->method('getName')->willReturn('example');
        $exchange->method('getConnection')->willReturn('db');
        $direct = $this->binding($target->topic, $target->queue);
        $unrelated = $this->binding('inventory.#', 'inventory.sync');
        $matching = $this->binding('catalogue.#', 'another.queue');
        $exchange->method('getBindings')->willReturnOnConsecutiveCalls(
            [$direct, $unrelated],
            [$direct],
            [$direct, $matching]
        );
        $topology = $this->createStub(TopologyConfig::class);
        $topology->method('getExchange')->willReturn($exchange);
        $topology->method('getExchanges')->willReturn([$exchange]);
        $connections = $this->createStub(ConnectionTypeResolver::class);
        $connections->method('getConnectionType')->willReturn('db');
        $registry = new Registry(
            $deployment,
            $modules,
            $consumers,
            $publishers,
            $topology,
            $connections,
            [$target->queue => $handler]
        );

        self::assertSame(['handler' => $handler, 'consumer' => 'catalogue_projection'], $registry->approved($target));
        self::assertNull($registry->approved($target));
        self::assertNull($registry->approved($target));
    }

    /**
     * Model one effective topology binding.
     *
     * @param string $topic
     * @param string $queue
     * @return BindingInterface
     */
    private function binding(string $topic, string $queue): BindingInterface
    {
        $binding = $this->createStub(BindingInterface::class);
        $binding->method('getTopic')->willReturn($topic);
        $binding->method('getDestinationType')->willReturn('queue');
        $binding->method('getDestination')->willReturn($queue);
        return $binding;
    }

    /**
     * Construct the manager around a handler double and isolated resource.
     *
     * @param Storage $storage
     * @param ProjectionReplayHandler $handler
     * @return Manager
     */
    private function manager(Storage $storage, ProjectionReplayHandler $handler): Manager
    {
        $registry = $this->createStub(Registry::class);
        $registry->method('enabled')->willReturn(true);
        $registry->method('approved')->willReturn(['handler' => $handler, 'consumer' => 'catalogue_projection']);
        $lock = $this->createStub(LockManagerInterface::class);
        $lock->method('lock')->willReturn(true);
        return new Manager($storage, $registry, $lock);
    }

    /**
     * Provide a retained native failure linked to one domain operation.
     *
     * @return Target
     */
    private function target(): Target
    {
        return new Target(5, 31, 'catalogue.projection', 'catalogue.project', '2027-02-05 12:01:00');
    }
}
