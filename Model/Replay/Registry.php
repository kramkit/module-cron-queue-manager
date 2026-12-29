<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Replay;

use KramKit\CronQueueManager\Api\ReplayHandlerInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\MessageQueue\ConnectionTypeResolver;
use Magento\Framework\MessageQueue\Consumer\ConfigInterface as ConsumerConfig;
use Magento\Framework\MessageQueue\Publisher\ConfigInterface as PublisherConfig;
use Magento\Framework\MessageQueue\Topology\ConfigInterface as TopologyConfig;
use Magento\Framework\Module\Manager as ModuleManager;

class Registry
{
    /**
     * @param DeploymentConfig $deployment
     * @param ModuleManager $modules
     * @param ConsumerConfig $consumers
     * @param PublisherConfig $publishers
     * @param TopologyConfig $topology
     * @param ConnectionTypeResolver $connectionTypes
     * @param array $handlers
     */
    public function __construct(
        private readonly DeploymentConfig $deployment,
        private readonly ModuleManager $modules,
        private readonly ConsumerConfig $consumers,
        private readonly PublisherConfig $publishers,
        private readonly TopologyConfig $topology,
        private readonly ConnectionTypeResolver $connectionTypes,
        private readonly array $handlers = []
    ) {
    }

    /**
     * Require explicit deployment approval and a registered adapter for this route.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return $this->deployment->get('kramkit_cron_queue/replay_enabled', false) === true
            && $this->modules->isEnabled('Magento_MysqlMq') && $this->handlers !== [];
    }

    /**
     * Return explicitly approved queue names for the bounded display of failed delivery IDs.
     *
     * @return array
     */
    public function queues(): array
    {
        if (!$this->enabled()) {
            return [];
        }
        $names = [];
        foreach ($this->handlers as $queue => $handler) {
            if (is_string($queue) && $handler instanceof ReplayHandlerInterface) {
                $names[] = $queue;
            }
        }
        return $names;
    }

    /**
     * Require one current database consumer and one exact, direct queue binding.
     *
     * @param Target $target
     * @return array{handler: ReplayHandlerInterface, consumer: string}|null
     */
    public function approved(Target $target): ?array
    {
        $handler = $this->handlers[$target->queue] ?? null;
        if (!$this->enabled() || !$handler instanceof ReplayHandlerInterface || !$this->hasExactBinding($target)) {
            return null;
        }

        $consumerNames = [];
        foreach ($this->consumers->getConsumers() as $consumer) {
            if ($consumer->getQueue() === $target->queue
                && $this->connectionTypes->getConnectionType($consumer->getConnection()) === 'db'
            ) {
                $consumerNames[] = $consumer->getName();
            }
        }
        return count($consumerNames) === 1 ? ['handler' => $handler, 'consumer' => $consumerNames[0]] : null;
    }

    /**
     * Exclude alternate destinations, wildcard bindings and nested exchanges from replay scope.
     *
     * @param Target $target
     * @return bool
     */
    private function hasExactBinding(Target $target): bool
    {
        $publisher = $this->publishers->getPublisher($target->topic);
        $connection = $publisher->getConnection();
        if ($publisher->isDisabled() || $connection->isDisabled()
            || $this->connectionTypes->getConnectionType($connection->getName()) !== 'db'
        ) {
            return false;
        }
        $exchange = $this->topology->getExchange($connection->getExchange(), $connection->getName());
        $destinations = [];
        foreach ($this->topology->getExchanges() as $candidate) {
            foreach ($candidate->getBindings() as $binding) {
                if ($binding->isDisabled() || !$this->matchesTopic($binding->getTopic(), $target->topic)) {
                    continue;
                }
                if ($binding->getTopic() !== $target->topic || $binding->getDestinationType() !== 'queue'
                    || $candidate->getName() !== $exchange->getName()
                    || $candidate->getConnection() !== $exchange->getConnection()
                ) {
                    return false;
                }
                $destinations[] = $binding->getDestination();
            }
        }
        return $destinations === [$target->queue];
    }

    /**
     * Recognize competing wildcard routes under the native DB bulk exchange's matching rules.
     *
     * @param string $pattern
     * @param string $topic
     * @return bool
     */
    private function matchesTopic(string $pattern, string $topic): bool
    {
        $pattern = str_replace(['\\*', '\\#'], ['[^.]+?', '.*?'], preg_quote($pattern, '~'));
        return preg_match('~\A' . $pattern . '\z~', $topic) === 1;
    }
}
