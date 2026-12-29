<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Broker;

class Signals
{
    public const UNITS = [
        'ready' => 'messages',
        'processing' => 'messages',
        'total' => 'messages',
        'scheduled' => 'messages',
        'subscribers' => 'subscriptions',
        'acknowledged' => 'messages',
        'published' => 'messages',
        'acknowledgement_rate' => 'messages_per_second',
        'publish_rate' => 'messages_per_second',
    ];

    /**
     * Keep only finite, non-negative values whose type agrees with the signal's units.
     *
     * @param array $values
     * @return array<string, int|float>
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- Normalizes values without service dependencies.
    public static function normalize(array $values): array
    {
        $signals = [];
        foreach (self::UNITS as $name => $unit) {
            $value = $values[$name] ?? null;
            $validType = is_int($value) || ($unit === 'messages_per_second' && is_float($value));
            if (!$validType || !is_finite((float) $value) || $value < 0) {
                continue;
            }
            $signals[$name] = $value;
        }
        return $signals;
    }

    /**
     * Return only the signals supported by an adapter.
     *
     * @param string|null $origin
     * @return list<string>
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- Fixed adapter capabilities.
    public static function supported(?string $origin): array
    {
        return match ($origin) {
            'rabbitmq_management' => [
                'ready', 'processing', 'total', 'subscribers', 'acknowledged', 'published',
                'acknowledgement_rate', 'publish_rate',
            ],
            'artemis_jolokia' => [
                'ready', 'processing', 'total', 'scheduled', 'subscribers', 'acknowledged', 'published',
            ],
            default => [],
        };
    }
}
