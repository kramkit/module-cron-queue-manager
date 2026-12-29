<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Broker;

/**
 * A public failure category without remote response data or configuration values.
 */
class ReadFailure extends \RuntimeException
{
    /**
     * @param string $category
     */
    // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found -- Store the category as a property.
    public function __construct(public readonly string $category)
    {
        parent::__construct($category);
    }

    /**
     * Normalize management and HTTP response statuses.
     *
     * @param int $status
     * @return self
     */
    // phpcs:ignore Magento2.Functions.StaticFunction.StaticFunction -- Maps values without service dependencies.
    public static function fromStatus(int $status): self
    {
        return new self(match ($status) {
            401, 403 => 'permission_denied',
            404 => 'destination_not_found',
            408, 504 => 'timeout',
            429 => 'rate_limited',
            default => 'unexpected_response',
        });
    }
}
