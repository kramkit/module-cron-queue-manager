<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Broker;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\MessageQueue\ConnectionTypeResolver;

class Configuration
{
    private const MAX_PROFILES = 8;
    private const MAX_TARGETS = 64;

    /**
     * @param DeploymentConfig $deploymentConfig
     * @param ConnectionTypeResolver $connections
     */
    public function __construct(
        private readonly DeploymentConfig $deploymentConfig,
        private readonly ConnectionTypeResolver $connections
    ) {
    }

    /**
     * Load and validate deployment-owned allowlists without contacting the brokers.
     *
     * @return array{targets: array<string, Target>, errors: array<string, string>}
     */
    public function read(): array
    {
        try {
            $profiles = $this->deploymentConfig->get('kramkit_cron_queue/brokers', []);
        } catch (\Exception) {
            return ['targets' => [], 'errors' => ['*' => 'invalid_configuration']];
        }
        if (!is_array($profiles) || count($profiles) > self::MAX_PROFILES) {
            return ['targets' => [], 'errors' => ['*' => 'invalid_configuration']];
        }

        $targets = [];
        $errors = [];
        foreach ($profiles as $connection => $profile) {
            if (!is_string($connection) || !preg_match('/^[a-zA-Z0-9_.-]{1,128}$/D', $connection)) {
                $errors['*'] = 'invalid_configuration';
                continue;
            }
            if (!is_array($profile)) {
                $errors[$connection] = 'invalid_configuration';
                continue;
            }
            try {
                $targets += $this->profile($connection, $profile);
            } catch (ReadFailure $failure) {
                $errors[$connection] = $failure->category;
            }
        }
        if (count($targets) > self::MAX_TARGETS) {
            return ['targets' => [], 'errors' => ['*' => 'invalid_configuration']];
        }

        return ['targets' => $targets, 'errors' => $errors];
    }

    /**
     * Validate an entire profile before allowing any requests against it.
     *
     * @param string $connection
     * @param array $profile
     * @return array<string, Target>
     */
    private function profile(string $connection, #[\SensitiveParameter] array $profile): array
    {
        $type = $profile['type'] ?? null;
        $expected = match ($type) {
            'rabbitmq' => 'amqp',
            'artemis' => 'stomp',
            default => throw new ReadFailure('invalid_configuration'),
        };
        try {
            $transport = $this->connections->getConnectionType($connection);
        } catch (\Exception) {
            throw new ReadFailure('unresolved_connection');
        }
        if ($transport !== $expected) {
            throw new ReadFailure('connection_mismatch');
        }

        $endpoint = $this->label($profile['endpoint'] ?? null, 1024);
        // phpcs:ignore Magento2.Functions.DiscouragedFunction.Discouraged -- Inspect the validated URL components.
        $portions = parse_url($endpoint);
        if (filter_var($endpoint, FILTER_VALIDATE_URL) === false || ($portions['scheme'] ?? '') !== 'https'
            || !isset($portions['host'])
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($portions))
            || str_contains($endpoint, '\\')
        ) {
            throw new ReadFailure('invalid_configuration');
        }

        $username = $this->label($profile['username'] ?? null, 255);
        $password = $this->label($profile['password'] ?? null, 1024);
        $caFile = isset($profile['ca_file']) ? $this->label($profile['ca_file'], 1024) : null;
        if (str_contains($username, ':') || ($caFile !== null && !str_starts_with($caFile, '/'))) {
            throw new ReadFailure('invalid_configuration');
        }

        $timeout = $this->integer($profile['timeout_ms'] ?? 1200, 100, 2000);
        $staleAfter = $this->integer($profile['stale_after_seconds'] ?? 180, 15, 3600);
        $queues = $profile['queues'] ?? null;
        if (!is_array($queues) || !array_is_list($queues) || !$queues || count($queues) > self::MAX_TARGETS) {
            throw new ReadFailure('invalid_configuration');
        }

        $namespace = null;
        if ($type === 'rabbitmq') {
            $namespace = $this->label($profile['vhost'] ?? null, 255);
            $configPath = $connection === 'amqp' ? 'queue/amqp' : 'queue/connections/' . $connection;
            try {
                $nativeVhost = $this->deploymentConfig->get($configPath . '/virtualhost');
            } catch (\Exception) {
                throw new ReadFailure('unresolved_connection');
            }
            if (is_string($nativeVhost) && $nativeVhost !== '' && $nativeVhost !== $namespace) {
                throw new ReadFailure('namespace_mismatch');
            }
        }
        $broker = $type === 'artemis' ? $this->label($profile['broker'] ?? null, 255) : null;
        $targets = [];
        foreach ($queues as $queue) {
            $routingType = null;
            if ($type === 'artemis') {
                if (!is_array($queue)) {
                    throw new ReadFailure('invalid_configuration');
                }
                $namespace = $this->label($queue['address'] ?? null, 255);
                $routingType = $queue['routing_type'] ?? null;
                if (!in_array($routingType, ['ANYCAST', 'MULTICAST'], true)) {
                    throw new ReadFailure('invalid_configuration');
                }
                $queue = $queue['queue'] ?? null;
            }
            $destination = $this->label($queue, 255);
            if (in_array($destination, ['.', '..'], true) || in_array($namespace, ['.', '..'], true)) {
                throw new ReadFailure('invalid_configuration');
            }
            $target = new Target(
                $connection,
                $type,
                rtrim($endpoint, '/'),
                $username,
                $password,
                $caFile,
                $namespace,
                $destination,
                $routingType,
                $timeout,
                $staleAfter,
                $broker
            );
            $targets[$target->id] = $target;
        }

        return $targets;
    }

    /**
     * Validate a bounded UTF-8 setting used in a scoped request.
     *
     * @param mixed $value
     * @param int $maxBytes
     * @return string
     */
    private function label(#[\SensitiveParameter] mixed $value, int $maxBytes): string
    {
        if (!is_string($value) || $value === '' || strlen($value) > $maxBytes
            || preg_match('/[\x00-\x1f\x7f]/', $value) || !mb_check_encoding($value, 'UTF-8')
        ) {
            throw new ReadFailure('invalid_configuration');
        }
        return $value;
    }

    /**
     * Parse a setting with fixed minimum and maximum.
     *
     * @param mixed $value
     * @param int $min
     * @param int $max
     * @return int
     */
    private function integer(mixed $value, int $min, int $max): int
    {
        if ((!is_int($value) && !(is_string($value) && ctype_digit($value))) || $value < $min || $value > $max) {
            throw new ReadFailure('invalid_configuration');
        }
        return (int) $value;
    }
}
