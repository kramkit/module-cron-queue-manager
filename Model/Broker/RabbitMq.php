<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Broker;

class RabbitMq
{
    /**
     * @param HttpClient $http
     */
    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * Read only the exact queue. Per-queue requests avoid broker-wide inventories and pagination.
     *
     * @param Target $target
     * @param int $timeoutMs
     * @return array<string, int|float>
     */
    public function read(#[\SensitiveParameter] Target $target, int $timeoutMs): array
    {
        $data = $this->http->request(
            $target,
            '/api/queues/' . rawurlencode($target->namespace) . '/' . rawurlencode($target->destination),
            $timeoutMs
        );
        if (($data['name'] ?? null) !== $target->destination || ($data['vhost'] ?? null) !== $target->namespace) {
            throw new ReadFailure('identity_mismatch');
        }
        $statistics = $data['message_stats'] ?? [];
        return Signals::normalize([
            'ready' => $data['messages_ready'] ?? null,
            'processing' => $data['messages_unacknowledged'] ?? null,
            'total' => $data['messages'] ?? null,
            'subscribers' => $data['consumers'] ?? null,
            'acknowledged' => $statistics['ack'] ?? null,
            'published' => $statistics['publish'] ?? null,
            'acknowledgement_rate' => $statistics['ack_details']['rate'] ?? null,
            'publish_rate' => $statistics['publish_details']['rate'] ?? null,
        ]);
    }
}
