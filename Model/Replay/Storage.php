<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Replay;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\MysqlMq\Model\QueueManagement;

class Storage
{
    private const AUDIT = 'kramkit_cron_queue_replay';

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Read only a single failed status and its immutable native identifiers.
     *
     * @param int $statusId
     * @param bool $forUpdate
     * @return Target|null
     */
    public function target(int $statusId, bool $forUpdate): ?Target
    {
        $db = $this->db();
        $status = $this->resource->getTableName('queue_message_status');
        $source = $db->select()->from(['s' => $status], ['message_id', 'updated_at'])
            ->joinInner(['q' => $this->resource->getTableName('queue')], 'q.id = s.queue_id', ['queue' => 'name'])
            ->joinInner(['m' => $this->resource->getTableName('queue_message')], 'm.id = s.message_id', ['topic_name'])
            ->where('s.id = ?', $statusId)
            ->where('s.status = ?', QueueManagement::MESSAGE_STATUS_ERROR)
            ->forUpdate($forUpdate);
        $row = $db->fetchRow($source);
        if (!$row || !$this->routePart($row['queue']) || !$this->routePart($row['topic_name'])
            || filter_var($row['message_id'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false
        ) {
            return null;
        }

        $other = $db->select()->from($status, ['id'])->where('message_id = ?', $row['message_id'])
            ->where('id <> ?', $statusId)->limit(1)->forUpdate($forUpdate);
        if ($db->fetchOne($other) !== false) {
            return null;
        }

        return new Target($statusId, (int)$row['message_id'], $row['queue'], $row['topic_name'], $row['updated_at']);
    }

    /**
     * Detect a previous attempt for the source or the handler-owned operation.
     *
     * @param Target $target
     * @param Operation $operation
     * @return bool
     */
    public function used(Target $target, Operation $operation): bool
    {
        return $this->db()->fetchOne(
            $this->db()->select()->from($this->audit(), ['request_id'])
                ->where('status_id = ?', $target->statusId)
                ->orWhere('message_id = ?', $target->messageId)
                ->orWhere('operation_key = ?', hash('sha256', $operation->id))
                ->limit(1)
        ) !== false;
    }

    /**
     * Count an administrator's requests in the bounded rate-limit window.
     *
     * @param int $adminId
     * @param string $since
     * @return int
     */
    public function recentCount(int $adminId, string $since): int
    {
        return (int)$this->db()->fetchOne(
            $this->db()->select()->from($this->audit(), ['count' => new \Zend_Db_Expr('COUNT(*)')])
                ->where('admin_id = ?', $adminId)->where('requested_at >= ?', $since)
        );
    }

    /**
     * Create the durable, unique audit reservation before invoking domain code.
     *
     * @param Target $target
     * @param Operation $operation
     * @param int $adminId
     * @param string $now
     * @return int
     */
    public function accept(Target $target, Operation $operation, int $adminId, string $now): int
    {
        $this->db()->insert($this->audit(), [
            'status_id' => $target->statusId,
            'message_id' => $target->messageId,
            'queue_name' => $target->queue,
            'topic_name' => $target->topic,
            'operation_id' => $operation->id,
            'operation_key' => hash('sha256', $operation->id),
            'admin_id' => $adminId,
            'outcome' => 'accepted',
            'requested_at' => $now,
        ]);
        return (int)$this->db()->lastInsertId($this->audit());
    }

    /**
     * Write the terminal result once.
     *
     * @param int $id
     * @param string $outcome
     * @param string|null $failure
     * @return void
     */
    public function finish(int $id, string $outcome, ?string $failure): void
    {
        $this->db()->update($this->audit(), [
            'outcome' => $outcome,
            'failure' => $failure,
            'finished_at' => gmdate('Y-m-d H:i:s'),
        ], ['request_id = ?' => $id, 'outcome = ?' => 'accepted']);
    }

    /**
     * Return the bounded audit view without payloads or exception text.
     *
     * @return array
     */
    public function recent(): array
    {
        return $this->db()->fetchAll(
            $this->db()->select()->from($this->audit(), [
                'request_id', 'status_id', 'message_id', 'queue_name', 'topic_name', 'operation_id',
                'admin_id', 'outcome', 'failure', 'requested_at', 'finished_at',
            ])->order('request_id DESC')->limit(25)
        );
    }

    /**
     * Find recent native status IDs for the configured queues without loading payloads.
     *
     * @param array $queues
     * @return array
     */
    public function candidates(array $queues): array
    {
        if (!$queues) {
            return [];
        }
        $db = $this->db();
        $window = $db->select()->from($this->resource->getTableName('queue_message_status'), [
            'id', 'queue_id', 'message_id', 'updated_at',
        ])->where('status = ?', QueueManagement::MESSAGE_STATUS_ERROR)->order('updated_at DESC')->limit(200);
        return $db->fetchAll(
            $db->select()->from(['s' => $window], ['id', 'updated_at'])
                ->joinInner(['q' => $this->resource->getTableName('queue')], 'q.id = s.queue_id', ['queue' => 'name'])
                ->where('q.name IN (?)', $queues)->order(['s.updated_at DESC', 's.id DESC'])->limit(25)
        );
    }

    /**
     * Ensure the reservation is committed separately from the handler's domain transaction.
     *
     * @return void
     */
    public function requireAutocommit(): void
    {
        if ($this->db()->getTransactionLevel() !== 0) {
            throw new \LogicException('Replay requires a clean default database connection.');
        }
    }

    /**
     * Lock source and authoritative operation while applying and verifying the requested effect.
     *
     * @param callable $work
     * @return void
     */
    public function transaction(callable $work): void
    {
        $db = $this->db();
        $db->beginTransaction();
        try {
            $work();
            if ($db->getTransactionLevel() !== 1) {
                throw new \LogicException('The handler changed replay transaction ownership.');
            }
            $db->commit();
        } catch (\Throwable $exception) {
            while ($db->getTransactionLevel() > 0) {
                $db->rollBack();
            }
            throw $exception;
        }
    }

    /**
     * Allow machine identifiers suitable for authorized audit views.
     *
     * @param mixed $value
     * @return bool
     */
    private function routePart(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_.:-]{1,255}\z/', $value) === 1;
    }

    /**
     * Resolve the physical audit table name.
     *
     * @return string
     */
    private function audit(): string
    {
        return $this->resource->getTableName(self::AUDIT);
    }

    /**
     * Use Magento's default resource for native queue, audit, and handler transactions.
     *
     * @return AdapterInterface
     */
    private function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }
}
