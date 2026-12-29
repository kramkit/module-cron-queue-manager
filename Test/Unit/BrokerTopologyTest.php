<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\Broker\Topology;
use Magento\Framework\Communication\ConfigInterface as CommunicationConfig;
use Magento\Framework\MessageQueue\ConnectionTypeResolver;
use Magento\Framework\MessageQueue\Consumer\Config\ConsumerConfigItemInterface;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface as ConsumerConfig;
use Magento\Framework\MessageQueue\Publisher\Config\PublisherConfigItemInterface;
use Magento\Framework\MessageQueue\Publisher\Config\PublisherConnectionInterface;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface as PublisherConfig;
use Magento\Framework\MessageQueue\Topology\Config\ExchangeConfigItem\BindingInterface;
use Magento\Framework\MessageQueue\Topology\Config\ExchangeConfigItemInterface;
use Magento\Framework\MessageQueue\Topology\ConfigInterface as TopologyConfig;
use PHPUnit\Framework\TestCase;

class BrokerTopologyTest extends TestCase
{
    public function testMapsRabbitWildcardAndNativeStompDestinationOnTheirOwnConnections(): void
    {
        $communication = $this->createStub(CommunicationConfig::class);
        $topics = [];
        foreach (['catalog.export', 'mobile.sync', 'missing.route'] as $topic) {
            $topics[] = ['name' => $topic, 'handlers' => [['type' => 'Fixture\Handler', 'method' => 'execute']]];
        }
        $communication->method('getTopics')->willReturn($topics);
        $publishers = $this->createStub(PublisherConfig::class);
        $publishers->method('getPublishers')->willReturn([
            $this->publisher('catalog.export', 'amqp'),
            $this->publisher('mobile.sync', 'stomp', 'shared'),
            $this->publisher('missing.route', 'amqp'),
        ]);
        $exchanges = $this->createStub(TopologyConfig::class);
        $exchanges->method('getExchanges')->willReturn([
            $this->exchange('amqp', [
                $this->binding('route-rabbit', 'catalog.export.#', 'shared', false),
                $this->binding('disabled', 'missing.route', 'missed', true),
            ]),
            $this->exchange('amqp-other', [$this->binding('other', '#', 'other', false)]),
        ]);
        $consumers = $this->createStub(ConsumerConfig::class);
        $consumers->method('getConsumers')->willReturn([
            $this->consumer('amqp', 'worker-amqp'),
            $this->consumer('stomp', 'worker-stomp'),
        ]);
        $connections = $this->createStub(ConnectionTypeResolver::class);
        $connections->method('getConnectionType')->willReturnCallback(
            static fn (string $connection): string => $connection === 'stomp' ? 'stomp' : 'amqp'
        );

        $snapshot = (new Topology($communication, $publishers, $exchanges, $consumers, $connections))->rows();
        self::assertFalse($snapshot['unavailable']);
        self::assertFalse($snapshot['limited']);
        $routes = array_column(
            array_filter($snapshot['rows'], static fn (array $row): bool => $row['kind'] === 'route'),
            null,
            'topic'
        );
        self::assertCount(3, $routes);
        self::assertSame('route-rabbit', $routes['catalog.export']['binding']);
        self::assertSame('worker-amqp', $routes['catalog.export']['consumer']);
        self::assertSame(['Fixture\Handler::execute'], $routes['catalog.export']['handlers']);
        self::assertSame('worker-stomp', $routes['mobile.sync']['consumer']);
        self::assertSame('shared', $routes['mobile.sync']['destination']);
        self::assertSame('ANYCAST', $routes['mobile.sync']['routing_type']);
        self::assertNull($routes['mobile.sync']['binding']);
        self::assertSame('no_matching_binding', $routes['missing.route']['status']);
    }

    private function publisher(string $topic, string $connectionName, string $queue = ''): PublisherConfigItemInterface
    {
        $connection = $this->createStub(PublisherConnectionInterface::class);
        $connection->method('getName')->willReturn($connectionName);
        $connection->method('getExchange')->willReturn('core');
        $connection->method('isDisabled')->willReturn(false);
        $publisher = $this->createStub(PublisherConfigItemInterface::class);
        $publisher->method('getConnection')->willReturn($connection);
        $publisher->method('getQueue')->willReturn($queue);
        $publisher->method('getTopic')->willReturn($topic);
        $publisher->method('isDisabled')->willReturn(false);
        return $publisher;
    }

    private function consumer(string $connection, string $name): ConsumerConfigItemInterface
    {
        $consumer = $this->createStub(ConsumerConfigItemInterface::class);
        $consumer->method('getConnection')->willReturn($connection);
        $consumer->method('getQueue')->willReturn('shared');
        $consumer->method('getName')->willReturn($name);
        $consumer->method('getHandlers')->willReturn([]);
        return $consumer;
    }

    private function exchange(string $connection, array $bindings): ExchangeConfigItemInterface
    {
        $exchange = $this->createStub(ExchangeConfigItemInterface::class);
        $exchange->method('getConnection')->willReturn($connection);
        $exchange->method('getName')->willReturn('core');
        $exchange->method('getBindings')->willReturn($bindings);
        return $exchange;
    }

    private function binding(string $id, string $topic, string $destination, bool $disabled): BindingInterface
    {
        $binding = $this->createStub(BindingInterface::class);
        $binding->method('getId')->willReturn($id);
        $binding->method('isDisabled')->willReturn($disabled);
        $binding->method('getTopic')->willReturn($topic);
        $binding->method('getDestinationType')->willReturn('queue');
        $binding->method('getDestination')->willReturn($destination);
        return $binding;
    }
}
