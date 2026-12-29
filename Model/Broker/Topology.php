<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Broker;

use Magento\Framework\Communication\ConfigInterface as CommunicationConfig;
use Magento\Framework\MessageQueue\ConnectionTypeResolver;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface as ConsumerConfig;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface as PublisherConfig;
use Magento\Framework\MessageQueue\Topology\ConfigInterface as TopologyConfig;

class Topology
{
    private const LIMIT = 1000;

    /**
     * @param CommunicationConfig $communication
     * @param PublisherConfig $publishers
     * @param TopologyConfig $topology
     * @param ConsumerConfig $consumers
     * @param ConnectionTypeResolver $connections
     */
    public function __construct(
        private readonly CommunicationConfig $communication,
        private readonly PublisherConfig $publishers,
        private readonly TopologyConfig $topology,
        private readonly ConsumerConfig $consumers,
        private readonly ConnectionTypeResolver $connections
    ) {
    }

    /**
     * Map the effective Magento configuration without opening a broker connection or creating handlers.
     *
     * @return array{rows: list<array>, unavailable: bool, limited: bool}
     */
    public function rows(): array
    {
        $rows = [];
        $limited = false;
        $unavailable = false;
        $topics = $this->topics($rows, $limited, $unavailable);
        $consumers = $this->consumers($rows, $limited, $unavailable);
        $bindings = $this->bindings($rows, $limited, $unavailable);

        try {
            foreach ($this->publishers->getPublishers() as $publisher) {
                if (count($rows) >= self::LIMIT) {
                    $limited = true;
                    break;
                }
                $configuration = $publisher->getConnection();
                $connection = $configuration->getName();
                $transport = $this->transport($connection);
                $topic = $publisher->getTopic();
                $exchange = $configuration->getExchange();
                $destination = $transport === 'stomp' ? ($publisher->getQueue() ?: $topic) : null;
                $status = match (true) {
                    $publisher->isDisabled() || $configuration->isDisabled() => 'disabled',
                    $transport === 'unknown' => 'unresolved_connection',
                    !isset($topics[$topic]) => 'unregistered_topic',
                    default => 'configured',
                };
                $route = [
                    'connection' => $connection,
                    'transport' => $transport,
                    'exchange' => $exchange,
                    'topic' => $topic,
                    'destination' => $destination,
                    'routing_type' => $transport === 'stomp' ? 'ANYCAST' : null,
                    'status' => $status,
                ];
                $rows[] = $this->row('publisher', $route);
                if ($status === 'configured') {
                    $this->routes($route, $topics[$topic], $consumers, $bindings, $rows, $limited);
                }
            }
        } catch (\Exception) {
            $unavailable = true;
        }

        return ['rows' => $rows, 'unavailable' => $unavailable, 'limited' => $limited];
    }

    /**
     * Index topic handler declarations, retaining orphan topic rows.
     *
     * @param array $rows
     * @param bool $limited
     * @param bool $unavailable
     * @return array
     */
    private function topics(array &$rows, bool &$limited, bool &$unavailable): array
    {
        $topics = [];
        try {
            foreach ($this->communication->getTopics() as $topic) {
                if (count($rows) >= self::LIMIT) {
                    $limited = true;
                    break;
                }
                $handlers = [];
                foreach ($topic[CommunicationConfig::TOPIC_HANDLERS] ?? [] as $handler) {
                    if (empty($handler[CommunicationConfig::HANDLER_DISABLED])) {
                        $handlers[] = $handler[CommunicationConfig::HANDLER_TYPE] . '::'
                            . $handler[CommunicationConfig::HANDLER_METHOD];
                    }
                }
                $name = $topic[CommunicationConfig::TOPIC_NAME];
                $topics[$name] = $handlers;
                $rows[] = $this->row('topic', ['topic' => $name, 'handlers' => $handlers]);
            }
        } catch (\Exception) {
            $unavailable = true;
        }
        return $topics;
    }

    /**
     * Index consumers by connection and queue, including explicit handlers.
     *
     * @param array $rows
     * @param bool $limited
     * @param bool $unavailable
     * @return array
     */
    private function consumers(array &$rows, bool &$limited, bool &$unavailable): array
    {
        $consumers = [];
        try {
            foreach ($this->consumers->getConsumers() as $consumer) {
                if (count($rows) >= self::LIMIT) {
                    $limited = true;
                    break;
                }
                $connection = $consumer->getConnection();
                $transport = $this->transport($connection);
                $destination = $consumer->getQueue();
                $handlers = [];
                foreach ($consumer->getHandlers() as $handler) {
                    $handlers[] = $handler->getType() . '::' . $handler->getMethod();
                }
                $row = $this->row('consumer', [
                    'consumer' => $consumer->getName(),
                    'connection' => $connection,
                    'transport' => $transport,
                    'destination' => $destination,
                    'handlers' => $handlers,
                    'status' => $transport === 'unknown' ? 'unresolved_connection' : 'configured',
                ]);
                $rows[] = $row;
                $consumers[$transport === 'db' ? 'db' : $connection][$destination][] = $row;
            }
        } catch (\Exception) {
            $unavailable = true;
        }
        return $consumers;
    }

    /**
     * Preserve disabled bindings and index enabled bindings for route inference.
     *
     * @param array $rows
     * @param bool $limited
     * @param bool $unavailable
     * @return array
     */
    private function bindings(array &$rows, bool &$limited, bool &$unavailable): array
    {
        $bindings = [];
        try {
            foreach ($this->topology->getExchanges() as $exchange) {
                $connection = $exchange->getConnection();
                $transport = $this->transport($connection);
                foreach ($exchange->getBindings() as $binding) {
                    if (count($rows) >= self::LIMIT) {
                        $limited = true;
                        break 2;
                    }
                    $row = $this->row('binding', [
                        'connection' => $connection,
                        'transport' => $transport,
                        'exchange' => $exchange->getName(),
                        'binding' => $binding->getId(),
                        'topic' => $binding->getTopic(),
                        'destination' => $binding->getDestination(),
                        'status' => match (true) {
                            $binding->isDisabled() => 'disabled',
                            $transport === 'unknown' => 'unresolved_connection',
                            default => 'configured',
                        },
                    ]);
                    $rows[] = $row;
                    if ($row['status'] === 'configured' && $binding->getDestinationType() === 'queue') {
                        $bindings[$transport === 'db' ? 'db' : $connection][] = $row;
                    }
                }
            }
        } catch (\Exception) {
            $unavailable = true;
        }

        return $bindings;
    }

    /**
     * Relate a publisher to its expected destinations and consumers.
     *
     * @param array $publisher
     * @param array $topicHandlers
     * @param array $consumers
     * @param array $bindings
     * @param array $rows
     * @param bool $limited
     * @return void
     */
    private function routes(
        array $publisher,
        array $topicHandlers,
        array $consumers,
        array $bindings,
        array &$rows,
        bool &$limited
    ): void {
        $destinations = $this->destinations($publisher, $bindings);
        $connection = $publisher['transport'] === 'db' ? 'db' : $publisher['connection'];
        foreach ($destinations as $destination) {
            $name = $destination['destination'];
            $queueConsumers = $name === null ? [] : ($consumers[$connection][$name] ?? []);
            foreach ($queueConsumers ?: [[]] as $consumer) {
                if (count($rows) >= self::LIMIT) {
                    $limited = true;
                    return;
                }
                $status = match (true) {
                    $name === null => 'no_matching_binding',
                    !$consumer => 'no_consumer',
                    default => 'configured',
                };
                $rows[] = $this->row('route', [
                    'status' => $status,
                    'consumer' => $consumer['consumer'] ?? null,
                    'handlers' => ($consumer['handlers'] ?? []) ?: $topicHandlers,
                ] + $destination + $publisher);
            }
        }
    }

    /**
     * Resolve the routing configuration for the selected native transport.
     *
     * @param array $publisher
     * @param array $bindings
     * @return array
     */
    private function destinations(array $publisher, array $bindings): array
    {
        if ($publisher['transport'] === 'stomp') {
            return [['destination' => $publisher['destination']]];
        }

        $database = $publisher['transport'] === 'db';
        $destinations = [];
        foreach ($bindings[$database ? 'db' : $publisher['connection']] ?? [] as $binding) {
            if ($database ? $binding['topic'] === $publisher['topic'] : (
                $binding['exchange'] === $publisher['exchange']
                && $this->matchesTopic($binding['topic'], $publisher['topic'])
            )) {
                $destinations[] = [
                    'destination' => $binding['destination'],
                    'binding' => $binding['binding'],
                    'exchange' => $binding['exchange'],
                ];
            }
        }
        return $destinations ?: [['destination' => null]];
    }

    /**
     * Match RabbitMQ topic words. A hash spans zero or more words, an asterisk spans one.
     *
     * @param string $binding
     * @param string $topic
     * @return bool
     */
    private function matchesTopic(string $binding, string $topic): bool
    {
        $words = $topic === '' ? [] : explode('.', $topic);
        $positions = [0 => true];
        foreach (explode('.', $binding) as $pattern) {
            if (!$positions) {
                return false;
            }
            if ($pattern === '#') {
                $positions = array_fill_keys(range(min(array_keys($positions)), count($words)), true);
                continue;
            }
            $next = [];
            foreach ($positions as $offset => $match) {
                if (isset($words[$offset]) && ($pattern === '*' || $pattern === $words[$offset])) {
                    $next[$offset + 1] = true;
                }
            }
            $positions = $next;
        }
        return isset($positions[count($words)]) || ($topic === '' && $binding === '');
    }

    /**
     * Resolve a connection type with Magento without creating its broker driver.
     *
     * @param string $connection
     * @return string
     */
    private function transport(string $connection): string
    {
        try {
            $type = $this->connections->getConnectionType($connection);
            return in_array($type, ['db', 'amqp', 'stomp'], true) ? $type : 'unknown';
        } catch (\Exception) {
            return 'unknown';
        }
    }

    /**
     * Give topic, binding, consumer and route rows the same export fields.
     *
     * @param string $kind
     * @param array $values
     * @return array
     */
    private function row(string $kind, array $values): array
    {
        return ['kind' => $kind] + $values + [
            'connection' => null,
            'transport' => null,
            'exchange' => null,
            'topic' => null,
            'binding' => null,
            'destination' => null,
            'consumer' => null,
            'routing_type' => null,
            'handlers' => [],
            'status' => 'configured',
        ];
    }
}
