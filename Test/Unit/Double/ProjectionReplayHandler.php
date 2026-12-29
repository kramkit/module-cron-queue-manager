<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit\Double;

use KramKit\CronQueueManager\Api\ReplayHandlerInterface;
use KramKit\CronQueueManager\Model\Replay\Operation;
use KramKit\CronQueueManager\Model\Replay\Target;

/**
 * A local projection adapter with authoritative enqueue metadata and an idempotent effect store.
 */
class ProjectionReplayHandler implements ReplayHandlerInterface
{
    /** @var array<int, string> */
    public array $effects = [];

    /** @var int */
    public int $calls = 0;

    /** @var bool */
    public bool $conflict = false;

    /** @var bool */
    public bool $completionHidden = false;

    /** @var bool */
    private bool $locked = false;

    /**
     * @param Target $native
     */
    public function __construct(private readonly Target $native)
    {
    }

    /**
     * @inheritdoc
     */
    public function inspect(Target $target, bool $forUpdate): ?Operation
    {
        if ($target != $this->native || ($forUpdate && $this->conflict)) {
            return null;
        }
        $this->locked = $forUpdate;
        if (isset($this->effects[9]) && $this->completionHidden) {
            return null;
        }

        return new Operation(
            'catalogue.projection:9',
            'catalogue.projection',
            'catalogue.project',
            'catalogue_projection',
            isset($this->effects[9]) ? Operation::COMPLETED : Operation::READY
        );
    }

    /**
     * @inheritdoc
     */
    public function replay(Target $target, Operation $operation): void
    {
        if (!$this->locked || $this->native != $target || $operation->id !== 'catalogue.projection:9') {
            throw new \LogicException('The domain operation must be linked and locked.');
        }
        ++$this->calls;
        $this->effects[9] ??= 'SKU-9';
    }
}
