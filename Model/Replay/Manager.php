<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Replay;

use KramKit\CronQueueManager\Api\ReplayHandlerInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;

class Manager
{
    private const LOCK = 'kramkit_cron_queue_replay';

    /**
     * @param Storage $storage
     * @param Registry $registry
     * @param LockManagerInterface $lock
     */
    public function __construct(
        private readonly Storage $storage,
        private readonly Registry $registry,
        private readonly LockManagerInterface $lock
    ) {
    }

    /**
     * Check deployment approval without reading any queue rows.
     *
     * @return bool
     */
    public function enabled(): bool
    {
        return $this->registry->enabled();
    }

    /**
     * Review one confirmed, previously unused operation without performing an effect.
     *
     * @param int $statusId
     * @return array
     * @throws LocalizedException
     */
    public function preview(int $statusId): array
    {
        [$target, $operation] = $this->eligible($statusId);
        if ($this->storage->used($target, $operation)) {
            throw new LocalizedException(__('A replay request already exists for this delivery or operation.'));
        }
        return [
            'status_id' => $target->statusId,
            'message_id' => $target->messageId,
            'queue' => $target->queue,
            'topic' => $target->topic,
            'consumer' => $operation->consumer,
            'failed_at' => $target->failedAt,
            'operation_id' => $operation->id,
            'review_token' => $this->reviewToken($target, $operation),
        ];
    }

    /**
     * Reserve and execute one reviewed target, returning its durable audit ID.
     *
     * @param int $statusId
     * @param string $operationId
     * @param int $adminId
     * @param string|null $reviewToken
     * @return int
     * @throws LocalizedException
     */
    public function request(int $statusId, string $operationId, int $adminId, ?string $reviewToken = null): int
    {
        if ($adminId < 1 || !$this->validOperationId($operationId) || !$this->enabled()) {
            throw new LocalizedException(__('Targeted replay is unavailable for this operation.'));
        }
        if (!$this->lock->lock(self::LOCK, 0)) {
            throw new LocalizedException(__('Another replay request is active. Review the delivery again later.'));
        }

        try {
            $this->storage->requireAutocommit();
            $now = time();
            if ($this->storage->recentCount($adminId, gmdate('Y-m-d H:i:s', $now - 600)) >= 3) {
                throw new LocalizedException(
                    __('The replay limit is three requests per administrator in ten minutes.')
                );
            }
            [$target, $operation] = $this->eligible($statusId);
            if (!hash_equals($operation->id, $operationId)
                || ($reviewToken !== null && !hash_equals($this->reviewToken($target, $operation), $reviewToken))
            ) {
                throw new LocalizedException(__('The delivery changed. Review its current evidence before replaying.'));
            }
            if ($this->storage->used($target, $operation)) {
                throw new LocalizedException(__('A replay request already exists for this delivery or operation.'));
            }

            $id = $this->storage->accept($target, $operation, $adminId, gmdate('Y-m-d H:i:s', $now));
            $this->execute($id, $target, $operation);
            return $id;
        } finally {
            $this->lock->unlock(self::LOCK);
        }
    }

    /**
     * Return the operator's audit view.
     *
     * @return array
     */
    public function recent(): array
    {
        return $this->storage->recent();
    }

    /**
     * Return recent failed status IDs for review before any domain inspection.
     *
     * @return array
     */
    public function candidates(): array
    {
        return $this->storage->candidates($this->registry->queues());
    }

    /**
     * Verify the unchanged source, locked absence of prior effects, and completion in one transaction.
     *
     * @param int $id
     * @param Target $reviewed
     * @param Operation $approved
     * @return void
     */
    private function execute(int $id, Target $reviewed, Operation $approved): void
    {
        $failure = 'source_changed';
        try {
            $this->storage->transaction(function () use ($id, $reviewed, $approved, &$failure): void {
                $target = $this->storage->target($reviewed->statusId, true);
                if ($target != $reviewed) {
                    throw new \RuntimeException('Replay source changed.');
                }
                $failure = 'domain_not_ready';
                [$operation, $handler] = $this->prepare($target, true);
                if ($operation != $approved) {
                    throw new \RuntimeException('Replay operation changed.');
                }

                $failure = 'handler_error';
                $handler->replay($target, $operation);
                $failure = 'completion_unverified';
                $completed = $handler->inspect($target, true);
                if ($completed === null || $completed->id !== $operation->id
                    || $completed->state !== Operation::COMPLETED
                    || $completed->queue !== $target->queue || $completed->topic !== $target->topic
                    || $completed->consumer !== $operation->consumer
                ) {
                    throw new \RuntimeException('Replay completion is unverified.');
                }
                $this->storage->finish($id, 'completed', null);
            });
        } catch (\Throwable) {
            $this->storage->requireAutocommit();
            $this->storage->finish($id, 'failed', $failure);
        }
    }

    /**
     * Confirm the target status and operation evidence before offering a review or reserving an attempt.
     *
     * @param int $statusId
     * @return array{Target, Operation}
     * @throws LocalizedException
     */
    private function eligible(int $statusId): array
    {
        $target = $statusId > 0 && $this->enabled() ? $this->storage->target($statusId, false) : null;
        if ($target === null) {
            throw new LocalizedException(__('Choose one retained failed database queue delivery.'));
        }
        [$operation] = $this->prepare($target, false);
        return [$target, $operation];
    }

    /**
     * Require a route-consistent handler proof without relying on the queue body.
     *
     * @param Target $target
     * @param bool $forUpdate
     * @return array{Operation, ReplayHandlerInterface}
     * @throws LocalizedException
     */
    private function prepare(Target $target, bool $forUpdate): array
    {
        try {
            $assignment = $this->registry->approved($target);
        } catch (\Throwable) {
            $assignment = null;
        }
        if ($assignment === null) {
            throw new LocalizedException(__('This delivery has no approved, unambiguous database replay route.'));
        }
        $handler = $assignment['handler'];
        try {
            $operation = $handler->inspect($target, $forUpdate);
        } catch (\Throwable) {
            $operation = null;
        }
        if ($operation === null || $operation->state !== Operation::READY || !$this->validOperationId($operation->id)
            || $operation->queue !== $target->queue || $operation->topic !== $target->topic
            || $operation->consumer !== $assignment['consumer']
        ) {
            throw new LocalizedException(__('The handler could not confirm that this operation is safe to replay.'));
        }

        return [$operation, $handler];
    }

    /**
     * Bind the confirmation to the displayed native status, route, and original operation.
     *
     * @param Target $target
     * @param Operation $operation
     * @return string
     */
    private function reviewToken(Target $target, Operation $operation): string
    {
        return hash('sha256', json_encode([$target, $operation], JSON_THROW_ON_ERROR));
    }

    /**
     * Require a bounded, namespaced opaque domain operation identifier.
     *
     * @param string $id
     * @return bool
     */
    private function validOperationId(string $id): bool
    {
        return preg_match('/\A[A-Za-z0-9_.-]+:[A-Za-z0-9_.:-]+\z/', $id) === 1 && strlen($id) <= 128;
    }
}
