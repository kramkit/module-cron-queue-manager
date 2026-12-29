<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Broker;

/**
 * An explicitly allowlisted destination on one Magento connection.
 */
class Target
{
    /**
     * @var string
     */
    public readonly string $id;

    /**
     * @var string
     */
    public readonly string $source;

    /**
     * @var string
     */
    public readonly string $origin;

    /**
     * @var string
     */
    public readonly string $transport;

    /**
     * @param string $connection
     * @param string $type
     * @param string $endpoint
     * @param string $username
     * @param string $password
     * @param string|null $caFile
     * @param string $namespace
     * @param string $destination
     * @param string|null $routingType
     * @param int $timeoutMs
     * @param int $staleAfter
     * @param string|null $brokerName
     */
    public function __construct(
        public readonly string $connection,
        public readonly string $type,
        public readonly string $endpoint,
        public readonly string $username,
        #[\SensitiveParameter] public readonly string $password,
        public readonly ?string $caFile,
        public readonly string $namespace,
        public readonly string $destination,
        public readonly ?string $routingType,
        public readonly int $timeoutMs,
        public readonly int $staleAfter,
        public readonly ?string $brokerName = null
    ) {
        $this->id = hash('sha256', implode("\0", [$connection, $type, $namespace, $destination, $routingType]));
        $this->source = hash('sha256', implode("\0", [$endpoint, $username, $caFile, $brokerName]));
        $this->origin = $type === 'rabbitmq' ? 'rabbitmq_management' : 'artemis_jolokia';
        $this->transport = $type === 'rabbitmq' ? 'amqp' : 'stomp';
    }

    /**
     * Return the same public identity in the report and collector output.
     *
     * @return array
     */
    public function identity(): array
    {
        return [
            'connection' => $this->connection,
            'namespace' => $this->namespace,
            'destination' => $this->destination,
            'routing_type' => $this->routingType,
            'transport' => $this->transport,
        ];
    }

    /**
     * Match a plain queue or an Artemis fully qualified queue name.
     *
     * @param string $name
     * @return bool
     */
    public function matches(string $name): bool
    {
        if ($this->type === 'artemis' && str_contains($name, '::')) {
            return $name === $this->namespace . '::' . $this->destination;
        }
        return $name === $this->destination;
    }
}
