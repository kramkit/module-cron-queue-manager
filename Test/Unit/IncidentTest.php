<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\Incident\Delivery;
use KramKit\CronQueueManager\Model\Incident\Email;
use KramKit\CronQueueManager\Model\Incident\Evaluation;
use KramKit\CronQueueManager\Model\Incident\Manager;
use KramKit\CronQueueManager\Model\Incident\Policy;
use KramKit\CronQueueManager\Model\Incident\Storage;
use KramKit\CronQueueManager\Model\Incident\Webhook;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use PHPUnit\Framework\TestCase;

class IncidentTest extends TestCase
{
    private const NOW = 1829784000;

    /**
     * Verify fixed UTC maintenance expiry, local business hours, and both DST transitions.
     */
    public function testMaintenanceExpiryAndBusinessHoursAcrossDst(): void
    {
        $policy = $this->policy([
            'business_hours' => [
                'timezone' => 'Europe/Amsterdam',
                'periods' => [
                    ['days' => [7], 'start' => '02:15', 'end' => '03:30'],
                    ['days' => [6], 'start' => '23:00', 'end' => '00:30'],
                ],
            ],
            'maintenance' => [[
                'kind' => 'queue', 'subject' => 'catalog.sync',
                'from' => '2026-10-25T00:15:00Z', 'until' => '2026-10-25T00:20:00Z',
            ]],
        ]);

        self::assertFalse($policy->eligible('queue', 'catalog.sync', strtotime('2026-10-25T00:19:59Z')));
        self::assertTrue($policy->eligible('queue', 'catalog.sync', strtotime('2026-10-25T00:20:00Z')));
        self::assertTrue($policy->eligible('queue', 'catalog.sync', strtotime('2026-10-25T01:20:00Z')));
        self::assertFalse($policy->eligible('queue', 'catalog.sync', strtotime('2026-03-29T00:59:59Z')));
        self::assertTrue($policy->eligible('queue', 'catalog.sync', strtotime('2026-03-29T01:00:00Z')));
        self::assertFalse($policy->eligible('queue', 'catalog.sync', strtotime('2026-03-29T01:30:00Z')));
        self::assertTrue($policy->eligible('queue', 'catalog.sync', strtotime('2026-10-24T22:15:00Z')));
    }

    /**
     * Verify duplicate, absent and stale samples cannot manufacture a transition.
     */
    public function testSustainedBreachAndRecoveryRequireConsecutiveEligibleMinutes(): void
    {
        $policy = $this->policy([
            'breach_samples' => 2,
            'recovery_samples' => 2,
            'owners' => ['cron' => ['export_catalogue' => 'Équipe Europe']],
            'email' => ['enabled' => true, 'recipient' => 'operations@example.com'],
        ]);
        $storage = $this->createMock(Storage::class);
        $cursor = 0;
        $states = [];
        $storage->method('apply')->willReturnCallback(static function (int $minute, callable $work) use (&$cursor) {
            if ($minute <= $cursor) {
                return [];
            }
            $cursor = $minute;
            return $work();
        });
        $storage->method('states')->willReturnCallback(static function () use (&$states) {
            return $states;
        });
        $storage->method('remember')->willReturnCallback(
            static function (string $key, int $minute, int $sourceAt, int $streak, ?int $incident) use (&$states) {
                $states[$key] = [
                    'sample_minute' => $minute,
                    'source_at' => $sourceAt,
                    'streak' => $streak,
                    'incident_id' => $incident,
                ];
            }
        );
        $opened = gmdate('Y-m-d H:i:s', self::NOW + 180);
        $recovered = gmdate('Y-m-d H:i:s', self::NOW + 480);
        $storage->expects(self::once())->method('open')->with(
            self::callback(static fn (array $signal): bool => $signal['signal'] === 'overdue'),
            'Équipe Europe',
            $opened
        )->willReturn(42);
        $storage->expects(self::once())->method('recover')->with(42, $recovered);
        $fingerprint = $policy->channels()['email']['fingerprint'];
        $storage->method('openingRoutes')->with(42)->willReturn(['email' => $fingerprint]);
        $events = [];
        $storage->expects(self::exactly(2))->method('enqueue')->willReturnCallback(
            static function (...$event) use (&$events): void {
                $events[] = $event;
            }
        );

        $manager = new Manager(new Evaluation($policy), $policy, $storage, $this->createStub(Delivery::class));
        $samples = [
            [0, 1, true], [0, 1, true], [60, 1, false], [120, 1, true], [180, 1, true], [240, 1, true],
            [300, 0, true], [360, 0, false], [420, 0, true], [480, 0, true], [540, 0, true],
        ];
        foreach ($samples as [$offset, $overdue, $available]) {
            $time = self::NOW + $offset;
            $report = $this->report($time, $overdue, $available);
            $expected = ['opened' => (int)($offset === 180), 'recovered' => (int)($offset === 480)];
            self::assertSame($expected, $manager->process($report, $time));
        }

        self::assertSame(['opened' => 0, 'recovered' => 0], $manager->process(
            $this->report(self::NOW + 600, 1, true),
            self::NOW + 721
        ));
        self::assertSame([
            [42, 'opened', 'email', $fingerprint, $opened],
            [42, 'recovered', 'email', $fingerprint, $recovered],
        ], $events);
    }

    public function testOnlyCompleteActiveSignalsMayRecoverAndHoldsCannotClearOverdue(): void
    {
        $evaluation = new Evaluation($this->policy([]));
        $job = ['code' => 'feed', 'overdue' => 0, 'long_running' => 0, 'errors' => 0, 'missed' => 0];
        $cron = [
            'limited' => true, 'unavailable' => false, 'jobs' => [$job],
            'active_complete' => ['overdue' => true, 'long_running' => false]
        ];
        $report = ['cron' => $cron, 'last_start' => self::NOW - 3600];
        $signals = $evaluation->signals($report, self::NOW);
        self::assertSame(['overdue'], array_column($signals, 'signal'));
        self::assertFalse(reset($signals)['breached']);
        foreach (['paused', 'held', 'drifted'] as $state) {
            $report['cron']['jobs'][0]['control'] = $state;
            self::assertSame([], $evaluation->signals($report, self::NOW));
        }
    }

    public function testIncompleteAgeCannotConfirmRecoveryButCanConfirmABreach(): void
    {
        $evaluation = new Evaluation($this->policy([]));
        $queue = [
            'transport' => 'db', 'name' => 'feed', 'ready' => 1, 'oldest_ready_exact' => false,
            'oldest_ready_seconds' => 25
        ];
        $report = ['queues' => ['unavailable' => false, 'queues' => [$queue]]];
        self::assertSame(['ready'], array_column($evaluation->signals($report, self::NOW), 'signal'));
        $report['queues']['queues'][0]['oldest_ready_seconds'] = 950;
        $signals = $evaluation->signals($report, self::NOW);
        self::assertSame(['ready', 'ready_seconds'], array_column($signals, 'signal'));
        self::assertTrue(end($signals)['breached']);
    }

    /**
     * Confirm a partial queue count can prove a breach but cannot prove recovery.
     */
    public function testUnknownSamplesAreNotHealthyAndBrokerIdentityIsScoped(): void
    {
        $policy = $this->policy(['thresholds' => ['queue' => ['catalog.sync' => ['ready' => 800]]]]);
        $evaluation = new Evaluation($policy);
        $broker = [
            'transport' => 'stomp',
            'connection' => 'stomp',
            'namespace' => 'catalogue/events',
            'destination' => 'sync',
            'routing_type' => 'ANYCAST',
            'broker' => ['status' => 'fresh', 'observed_at' => self::NOW],
            'ready' => 800,
            'processing' => null,
        ];
        $db = ['transport' => 'db', 'name' => 'catalog.sync', 'ready_observed' => 799, 'failed_observed' => 0];
        $report = ['queues' => ['unavailable' => false, 'queues' => [$db, $broker]]];
        $signals = array_values($evaluation->signals($report, self::NOW));
        self::assertCount(1, $signals);
        self::assertSame('stomp:stomp/catalogue%2Fevents/sync/ANYCAST', $signals[0]['subject']);
        self::assertSame(self::NOW, $signals[0]['source_at']);

        $db['ready_observed'] = 800;
        $broker['broker']['status'] = 'stale';
        $report['queues']['queues'] = [$db, $broker];
        $signals = array_values($evaluation->signals($report, self::NOW));
        self::assertCount(1, $signals);
        self::assertSame('catalog.sync', $signals[0]['subject']);
        self::assertTrue($signals[0]['breached']);
    }

    /**
     * Leave an outage pending and reuse the original external event ID on retry.
     */
    public function testDeliveryRetriesSameEventAndCancelsChangedDestination(): void
    {
        $policy = $this->policy(['webhook' => [
            'enabled' => true,
            'url' => 'https://alerts.example.com/incidents',
            'secret' => str_repeat('s', 40),
        ]]);
        $storage = $this->createMock(Storage::class);
        $webhook = $this->createMock(Webhook::class);
        $lock = $this->createMock(LockManagerInterface::class);
        $lock->expects(self::exactly(3))->method('lock')->willReturn(true);
        $lock->expects(self::exactly(3))->method('unlock')->willReturn(true);

        $payloads = [];
        $webhook->expects(self::exactly(2))->method('send')->willReturnCallback(
            static function (array $route, array $payload) use (&$payloads): string {
                $payloads[] = $payload;
                return count($payloads) === 1 ? 'network' : 'sent';
            }
        );
        $row = [
            'delivery_id' => 11, 'incident_id' => 42, 'kind' => 'cron', 'signal' => 'overdue',
            'channel' => 'webhook', 'event' => 'opened', 'event_id' => str_repeat('a', 32),
            'opened_at' => gmdate('Y-m-d H:i:s', self::NOW), 'recovered_at' => null,
            'subject' => 'sync some private label', 'attempts' => 0,
            'fingerprint' => $policy->channels()['webhook']['fingerprint'],
            'reason' => 'Private detail', 'owner' => 'Private team',
        ];
        $storage->method('due')->willReturnOnConsecutiveCalls(
            [$row],
            [array_replace($row, ['attempts' => 1])],
            [array_replace($row, ['fingerprint' => 'different'])]
        );

        $results = [];
        $storage->expects(self::exactly(3))->method('deliveryResult')->willReturnCallback(
            static function (...$args) use (&$results): void {
                $results[] = $args;
            }
        );
        $delivery = new Delivery($lock, $storage, $policy, $webhook, $this->createStub(Email::class));
        self::assertSame(1, $delivery->run(self::NOW)['retried']);
        self::assertSame(1, $delivery->run(self::NOW + 60)['sent']);
        self::assertSame(1, $delivery->run(self::NOW + 120)['cancelled']);
        self::assertSame($payloads[0], $payloads[1]);
        self::assertNull($payloads[0]['workload']);
        self::assertArrayNotHasKey('reason', $payloads[0]);
        self::assertArrayNotHasKey('owner', $payloads[0]);
        self::assertSame([
            [11, 'pending', 1, gmdate('Y-m-d H:i:s', self::NOW + 60), 'network'],
            [11, 'sent', 2, null, null],
            [11, 'cancelled', 0, null, 'destination_changed'],
        ], $results);
    }

    /**
     * Verify signature over the exact body, and block private or unapproved routes before POST.
     */
    public function testWebhookSignsRawJsonAndRejectsPrivateResolution(): void
    {
        $webhook = $this->getMockBuilder(Webhook::class)->onlyMethods(['resolve', 'post'])->getMock();
        $webhook->expects(self::exactly(2))->method('resolve')->with('alerts.example.com')
            ->willReturnOnConsecutiveCalls(['1.1.1.1'], ['1.1.1.1', '169.254.169.254']);
        $payload = ['event_id' => str_repeat('a', 32), 'event' => 'opened'];
        $secret = str_repeat('s', 40);
        $expectedBody = json_encode($payload);
        $signature = hash_hmac('sha256', self::NOW . '.' . $expectedBody, $secret);
        $webhook->expects(self::once())->method('post')->with(
            'https://alerts.example.com/incidents',
            'alerts.example.com',
            '1.1.1.1',
            $expectedBody,
            [
                'Content-Type: application/json',
                'X-KramKit-Event-Id: ' . $payload['event_id'],
                'X-KramKit-Timestamp: ' . self::NOW,
                'X-KramKit-Signature: sha256=' . $signature,
            ]
        )->willReturn(202);
        $route = ['url' => 'https://alerts.example.com/incidents', 'secret' => $secret];
        self::assertSame('sent', $webhook->send($route, $payload, self::NOW));
        self::assertSame('invalid_endpoint', $webhook->send($route, $payload, self::NOW));
        self::assertNull($webhook->host('http://alerts.example.com'));
        self::assertNull($webhook->host('https://admin@alerts.example.com'));
        self::assertNull($webhook->host('https://alerts.example.com:8080'));
    }

    /**
     * Preserve a Unicode reason and reject empty or repeat acknowledgements.
     */
    public function testAcknowledgementRequiresOneReasonOnAnOpenIncident(): void
    {
        $policy = $this->policy([]);
        $storage = $this->createMock(Storage::class);
        $storage->expects(self::exactly(2))->method('acknowledge')
            ->with(42, 15, 'Équipe locale notified', self::callback('is_string'))
            ->willReturnOnConsecutiveCalls(true, false);
        $manager = new Manager(new Evaluation($policy), $policy, $storage, $this->createStub(Delivery::class));
        try {
            $manager->acknowledge(42, 15, '  ');
            self::fail('An empty acknowledgement was accepted.');
        } catch (LocalizedException $exception) {
            self::assertStringContainsString('reason', $exception->getMessage());
        }
        $manager->acknowledge(42, 15, ' Équipe locale notified ');
        $this->expectException(LocalizedException::class);
        $manager->acknowledge(42, 15, 'Équipe locale notified');
    }

    /**
     * Build a policy without reading actual deployment settings or contacts.
     *
     * @param array $settings
     * @return Policy
     */
    private function policy(array $settings): Policy
    {
        $deployment = $this->createStub(DeploymentConfig::class);
        $deployment->method('get')->willReturn($settings);
        return new Policy($deployment, new Webhook());
    }

    /**
     * Build a synthetic report with one workload.
     *
     * @param int $time
     * @param int $overdue
     * @param bool $available
     * @return array
     */
    private function report(int $time, int $overdue, bool $available): array
    {
        return [
            'observed_at' => gmdate('Y-m-d H:i:s', $time),
            'cron' => [
                'unavailable' => !$available, 'limited' => false,
                'jobs' => [['code' => 'export_catalogue', 'overdue' => $overdue]],
            ],
        ];
    }
}
