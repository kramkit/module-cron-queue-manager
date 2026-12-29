<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Broker;

class Artemis
{
    private const ATTRIBUTES = [
        'Address', 'Name', 'RoutingType', 'MessageCount', 'DeliveringCount', 'ScheduledCount', 'ConsumerCount',
        'MessagesAcknowledged', 'MessagesAdded',
    ];

    /**
     * @param HttpClient $http
     */
    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * Query scalar attributes of one exact MBean using Jolokia's read operation.
     *
     * @param Target $target
     * @param int $timeoutMs
     * @return array<string, int|float>
     */
    public function read(#[\SensitiveParameter] Target $target, int $timeoutMs): array
    {
        $response = $this->http->request(
            $target,
            '',
            $timeoutMs,
            [
                'mbean' => 'org.apache.activemq.artemis:broker=' . $this->quote($target->brokerName)
                    . ',component=addresses,address=' . $this->quote($target->namespace)
                    . ',subcomponent=queues,routing-type=' . $this->quote(strtolower($target->routingType))
                    . ',queue=' . $this->quote($target->destination),
                'attribute' => self::ATTRIBUTES,
            ]
        );
        $status = $response['status'] ?? null;
        if (!is_int($status)) {
            throw new ReadFailure('invalid_response');
        }
        if ($status !== 200) {
            throw ReadFailure::fromStatus($status);
        }

        $data = $response['value'] ?? null;
        if (!is_array($data) || ($data['Address'] ?? null) !== $target->namespace
            || ($data['Name'] ?? null) !== $target->destination
            || ($data['RoutingType'] ?? null) !== $target->routingType
        ) {
            throw new ReadFailure('identity_mismatch');
        }

        $counts = Signals::normalize([
            'processing' => $data['DeliveringCount'] ?? null,
            'total' => $data['MessageCount'] ?? null,
            'scheduled' => $data['ScheduledCount'] ?? null,
            'subscribers' => $data['ConsumerCount'] ?? null,
            'acknowledged' => $data['MessagesAcknowledged'] ?? null,
            'published' => $data['MessagesAdded'] ?? null,
        ]);
        // Artemis includes in-flight and scheduled deliveries in MessageCount. Concurrent reads can disagree.
        if (isset($counts['total'], $counts['processing'], $counts['scheduled'])) {
            $ready = $counts['total'] - $counts['processing'] - $counts['scheduled'];
            if ($ready >= 0) {
                $counts['ready'] = $ready;
            }
        }
        return $counts;
    }

    /**
     * Quote a literal JMX object-name property, including JMX pattern characters.
     *
     * @param string $value
     * @return string
     */
    private function quote(string $value): string
    {
        return '"' . strtr($value, ['\\' => '\\\\', '"' => '\\"', '*' => '\\*', '?' => '\\?']) . '"';
    }
}
