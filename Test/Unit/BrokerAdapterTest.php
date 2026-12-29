<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\Broker\Artemis;
use KramKit\CronQueueManager\Model\Broker\Configuration;
use KramKit\CronQueueManager\Model\Broker\HttpClient;
use KramKit\CronQueueManager\Model\Broker\RabbitMq;
use KramKit\CronQueueManager\Model\Broker\ReadFailure;
use KramKit\CronQueueManager\Model\Broker\Target;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\MessageQueue\ConnectionTypeResolver;
use PHPUnit\Framework\TestCase;

class BrokerAdapterTest extends TestCase
{
    public function testRabbitReadsOnlyTheEncodedAllowlistedDestination(): void
    {
        $target = new Target(
            'amqp',
            'rabbitmq',
            'https://mq.example',
            'reader',
            'private',
            null,
            '/',
            'café/queue',
            null,
            1000,
            180
        );
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('request')->with($target, '/api/queues/%2F/caf%C3%A9%2Fqueue', 1000)
            ->willReturn([
                'vhost' => '/',
                'name' => 'café/queue',
                'messages' => 13,
                'messages_ready' => 10,
                'messages_unacknowledged' => 3,
                'consumers' => 2,
                'message_stats' => ['ack' => 0, 'ack_details' => ['rate' => 0.0], 'publish_details' => ['rate' => 1.5]],
                'unused' => 'private body',
            ]);

        self::assertSame([
            'ready' => 10,
            'processing' => 3,
            'total' => 13,
            'subscribers' => 2,
            'acknowledged' => 0,
            'acknowledgement_rate' => 0.0,
            'publish_rate' => 1.5,
        ], (new RabbitMq($http))->read($target, 1000));
    }

    public function testArtemisQueriesExactAttributesAndDoesNotDoubleCountInFlightOrScheduled(): void
    {
        $target = $this->artemisTarget();
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::once())->method('request')->with(
            $target,
            '',
            1000,
            self::callback(static function (array $read): bool {
                self::assertSame(
                    'org.apache.activemq.artemis:broker="0.0.0.0",component=addresses,address="export/é",'
                    . 'subcomponent=queues,routing-type="anycast",queue="shared\\"\*"',
                    $read['mbean']
                );
                self::assertContains('MessagesAcknowledged', $read['attribute']);
                return true;
            })
        )->willReturn(['status' => 200, 'value' => $this->artemisValues()]);
        self::assertSame([
            'processing' => 3,
            'total' => 21,
            'scheduled' => 2,
            'subscribers' => 1,
            'acknowledged' => 0,
            'published' => 23,
            'ready' => 16,
        ], (new Artemis($http))->read($target, 1000));
    }

    public function testArtemisIndependentCountersRemainVisibleWhenDerivedReadyCannotBeKnown(): void
    {
        $values = $this->artemisValues();
        $values['MessageCount'] = 4;
        $http = $this->createStub(HttpClient::class);
        $http->method('request')->willReturn(['status' => 200, 'value' => $values]);

        $signals = (new Artemis($http))->read($this->artemisTarget(), 1000);
        self::assertSame(4, $signals['total']);
        self::assertSame(3, $signals['processing']);
        self::assertArrayNotHasKey('ready', $signals);
    }

    public function testArtemisRejectsWrongRoutingTypeAsASeparateFailure(): void
    {
        $values = $this->artemisValues();
        $values['RoutingType'] = 'MULTICAST';
        $http = $this->createStub(HttpClient::class);
        $http->method('request')->willReturn(['status' => 200, 'value' => $values]);

        $this->expectExceptionMessage('identity_mismatch');
        (new Artemis($http))->read($this->artemisTarget(), 1000);
    }

    public function testJolokiaPermissionFailureIsNormalizedWithoutRemoteDetails(): void
    {
        $http = $this->createStub(HttpClient::class);
        $http->method('request')->willReturn(['status' => 403, 'error' => 'private response details']);
        $this->expectException(ReadFailure::class);
        $this->expectExceptionMessage('permission_denied');
        (new Artemis($http))->read($this->artemisTarget(), 1000);
    }

    public function testDeploymentProfilesRejectUnknownConnectionsAndUnsafeOrMismatchedTargets(): void
    {
        $base = [
            'type' => 'rabbitmq',
            'endpoint' => 'https://mq.example',
            'username' => 'reader',
            'password' => 'private',
            'vhost' => '/',
            'queues' => ['shared'],
        ];
        $profiles = [
            'amqp' => $base,
            'bad-port' => ['endpoint' => 'http://mq.example'] + $base,
            'bad-userinfo' => ['endpoint' => 'https://reader:private@mq.example'] + $base,
            'bad-query' => ['endpoint' => 'https://mq.example/?target=all'] + $base,
            'bad-profile' => ['queues' => ['shared', '..']] + $base,
            'bad-namespace' => ['vhost' => 'other'] + $base,
            'stomp' => $base,
            'unknown' => $base,
        ];
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturnMap([
            ['kramkit_cron_queue/brokers', [], $profiles],
            ['queue/connections/bad-namespace/virtualhost', null, '/'],
            ['queue/amqp/virtualhost', null, '/'],
        ]);
        $resolver = $this->createStub(ConnectionTypeResolver::class);
        $resolver->method('getConnectionType')->willReturnCallback(static fn (string $name): string => match ($name) {
            'stomp' => 'stomp',
            'unknown' => throw new \LogicException('unrecognized'),
            default => 'amqp',
        });

        $configuration = (new Configuration($deployment, $resolver))->read();
        self::assertCount(1, $configuration['targets']);
        self::assertSame('amqp', reset($configuration['targets'])->connection);
        self::assertSame([
            'bad-port' => 'invalid_configuration',
            'bad-userinfo' => 'invalid_configuration',
            'bad-query' => 'invalid_configuration',
            'bad-profile' => 'invalid_configuration',
            'bad-namespace' => 'namespace_mismatch',
            'stomp' => 'connection_mismatch',
            'unknown' => 'unresolved_connection',
        ], $configuration['errors']);
    }

    private function artemisTarget(): Target
    {
        return new Target(
            'stomp',
            'artemis',
            'https://stomp.example/console/jolokia',
            'reader',
            'private',
            null,
            'export/é',
            'shared"*',
            'ANYCAST',
            1000,
            180,
            '0.0.0.0'
        );
    }

    private function artemisValues(): array
    {
        return [
            'Address' => 'export/é',
            'Name' => 'shared"*',
            'RoutingType' => 'ANYCAST',
            'MessageCount' => 21,
            'DeliveringCount' => 3,
            'ScheduledCount' => 2,
            'ConsumerCount' => 1,
            'MessagesAcknowledged' => 0,
            'MessagesAdded' => 23,
        ];
    }
}
