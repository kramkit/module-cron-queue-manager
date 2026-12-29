<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Incident;

use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\AdapterInterface;
use Magento\Framework\DB\Select;

class Storage
{
    private const CURSOR = 'kramkit_cron_incident_cursor';
    private const STATE = 'kramkit_cron_incident_state';
    private const INCIDENT = 'kramkit_cron_incident';
    private const OUTBOX = 'kramkit_cron_incident_outbox';
    private const PAGE_SIZE = 50;

    /**
     * @param ResourceConnection $resource
     */
    public function __construct(private readonly ResourceConnection $resource)
    {
    }

    /**
     * Serialize processing and commit the watermark with all transitions and delivery records.
     *
     * @param int $minute
     * @param callable $work
     * @return array
     */
    public function apply(int $minute, callable $work): array
    {
        $db = $this->db();
        $table = $this->table(self::CURSOR);
        $db->beginTransaction();
        try {
            $db->insertOnDuplicate($table, ['cursor_id' => 1, 'sample_minute' => 0], ['cursor_id']);
            $select = $db->select()->from($table, ['sample_minute'])->where('cursor_id = ?', 1)->forUpdate();
            $result = [];
            if ((int)$db->fetchOne($select) < $minute) {
                $result = $work();
                $db->update($table, ['sample_minute' => $minute], ['cursor_id = ?' => 1]);
            }
            $db->commit();
            return $result;
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
    }

    /**
     * Read only streaks used by this observation. Missing sources must not recover old incidents.
     *
     * @param string[]|null $keys Null retains the unfiltered read for existing callers.
     * @return array
     */
    public function states(?array $keys = null): array
    {
        if ($keys === []) {
            return [];
        }
        $db = $this->db();
        $select = $db->select()->from($this->table(self::STATE), [
            'signal_key', 'sample_minute', 'source_at', 'streak', 'incident_id',
        ]);
        if ($keys === null) {
            return $db->fetchAssoc($select);
        }
        $rows = [];
        foreach (array_chunk($keys, 500) as $chunk) {
            $rows += $db->fetchAssoc((clone $select)->where('signal_key IN (?)', $chunk));
        }
        return $rows;
    }

    /**
     * Persist the streak or clear an idle state.
     *
     * @param string $key
     * @param int $minute
     * @param int $sourceAt
     * @param int $streak
     * @param int|null $incidentId
     * @return void
     */
    public function remember(string $key, int $minute, int $sourceAt, int $streak, ?int $incidentId): void
    {
        $table = $this->table(self::STATE);
        if ($streak === 0 && $incidentId === null) {
            $this->db()->delete($table, ['signal_key = ?' => $key]);
            return;
        }
        $this->db()->insertOnDuplicate($table, [
            'signal_key' => $key,
            'sample_minute' => $minute,
            'source_at' => $sourceAt,
            'streak' => $streak,
            'incident_id' => $incidentId,
        ], ['sample_minute', 'source_at', 'streak', 'incident_id']);
    }

    /**
     * Record the newly opened incident.
     *
     * @param array $signal
     * @param string|null $owner
     * @param string $at
     * @return int
     */
    public function open(array $signal, ?string $owner, string $at): int
    {
        $table = $this->table(self::INCIDENT);
        $this->db()->insert($table, [
            'kind' => $signal['kind'],
            'subject' => $signal['subject'],
            'signal' => $signal['signal'],
            'owner' => $owner,
            'opened_at' => $at,
        ]);
        return (int)$this->db()->lastInsertId($table);
    }

    /**
     * Record recovery for an open incident.
     *
     * @param int $incidentId
     * @param string $at
     * @return void
     */
    public function recover(int $incidentId, string $at): void
    {
        $this->db()->update($this->table(self::INCIDENT), ['recovered_at' => $at], ['incident_id = ?' => $incidentId]);
    }

    /**
     * Acknowledge once, while open, even when multiple administrators submit the same screen.
     *
     * @param int $incidentId
     * @param int $adminId
     * @param string $reason
     * @param string $at
     * @return bool
     */
    public function acknowledge(int $incidentId, int $adminId, string $reason, string $at): bool
    {
        return $this->db()->update($this->table(self::INCIDENT), [
            'acknowledged_by' => $adminId,
            'acknowledged_at' => $at,
            'reason' => $reason,
        ], [
            'incident_id = ?' => $incidentId,
            'acknowledged_at IS NULL',
            'recovered_at IS NULL',
        ]) === 1;
    }

    /**
     * Capture an opted-in delivery in the same transaction as its incident transition.
     *
     * @param int $incidentId
     * @param string $event
     * @param string $channel
     * @param string $fingerprint
     * @param string $at
     * @return void
     */
    public function enqueue(int $incidentId, string $event, string $channel, string $fingerprint, string $at): void
    {
        $this->db()->insert($this->table(self::OUTBOX), [
            'incident_id' => $incidentId,
            'event' => $event,
            'channel' => $channel,
            'fingerprint' => $fingerprint,
            'event_id' => bin2hex(random_bytes(16)),
            'status' => 'pending',
            'next_attempt_at' => $at,
        ]);
    }

    /**
     * A recovery uses only destinations bound when its incident opened.
     *
     * @param int $incidentId
     * @return array
     */
    public function openingRoutes(int $incidentId): array
    {
        return $this->db()->fetchPairs(
            $this->db()->select()->from($this->table(self::OUTBOX), ['channel', 'fingerprint'])
                ->where('incident_id = ?', $incidentId)
                ->where('event = ?', 'opened')
                ->where('status IN (?)', ['pending', 'sent'])
        );
    }

    /**
     * Read due notifications in order, holding each recovery behind its opening event.
     *
     * @param string $now
     * @return array
     */
    public function due(string $now): array
    {
        $db = $this->db();
        $select = $db->select()
            ->from(['o' => $this->table(self::OUTBOX)], [
                'delivery_id', 'event', 'event_id', 'channel', 'fingerprint', 'attempts',
            ])
            ->joinInner(
                ['i' => $this->table(self::INCIDENT)],
                'i.incident_id = o.incident_id',
                ['incident_id', 'kind', 'subject', 'signal', 'opened_at', 'recovered_at']
            )
            ->joinLeft(
                ['initial' => $this->table(self::OUTBOX)],
                'o.event = ' . $db->quote('recovered')
                    . ' AND initial.incident_id = o.incident_id AND initial.channel = o.channel'
                    . ' AND initial.event = ' . $db->quote('opened'),
                ['opening_status' => 'status']
            )
            ->where('o.status = ?', 'pending')
            ->where('o.next_attempt_at <= ?', $now)
            ->where('initial.status IS NULL OR initial.status <> ?', 'pending')
            ->order(['o.next_attempt_at ASC', 'o.delivery_id ASC'])
            ->limit(4);
        return $db->fetchAll($select);
    }

    /**
     * Update delivery outcome with a bounded diagnostic category.
     *
     * @param int $id
     * @param string $status
     * @param int $attempts
     * @param string|null $next
     * @param string|null $failure
     * @return void
     */
    public function deliveryResult(int $id, string $status, int $attempts, ?string $next, ?string $failure): void
    {
        $this->db()->update($this->table(self::OUTBOX), [
            'status' => $status,
            'attempts' => $attempts,
            'next_attempt_at' => $next,
            'failure' => $failure,
        ], ['delivery_id = ?' => $id, 'status = ?' => 'pending']);
    }

    /**
     * Return recent incident evidence and compact delivery status totals for Admin.
     *
     * @return array
     */
    public function recent(): array
    {
        return $this->incidentRows(
            $this->db()->select()->from($this->table(self::INCIDENT))->limit(self::PAGE_SIZE)
        );
    }

    /**
     * Page through retained incidents matching the selected status and literal search term.
     *
     * @param string $status
     * @param string $search
     * @param int $page
     * @return array{rows: array, total: int, page: int, pages: int}
     */
    public function history(string $status, string $search, int $page): array
    {
        $db = $this->db();
        $select = $db->select()->from($this->table(self::INCIDENT));
        $condition = match ($status) {
            'open' => 'recovered_at IS NULL',
            'unacknowledged' => 'recovered_at IS NULL AND acknowledged_at IS NULL',
            'acknowledged' => 'recovered_at IS NULL AND acknowledged_at IS NOT NULL',
            'recovered' => 'recovered_at IS NOT NULL',
            default => null,
        };
        if ($condition !== null) {
            $select->where($condition);
        }
        if ($search !== '') {
            $fields = [
                "CONCAT('#', incident_id)", 'kind', 'subject', $db->quoteIdentifier('signal'), 'owner',
                'opened_at', 'recovered_at',
                'acknowledged_at', "CONCAT('#', acknowledged_by)", 'reason',
            ];
            $pattern = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $conditions = array_map(
                static fn (string $field): string => "LOWER($field) LIKE LOWER(?) ESCAPE '!'",
                $fields
            );
            $select->where(implode(' OR ', $conditions), $pattern);
        }

        $count = (clone $select)->reset(Select::COLUMNS)->columns(new \Zend_Db_Expr('COUNT(*)'));
        $total = (int)$db->fetchOne($count);
        $pages = max(1, (int)ceil($total / self::PAGE_SIZE));
        $page = min($pages, max(1, $page));

        return [
            'rows' => $total ? $this->incidentRows($select->limitPage($page, self::PAGE_SIZE)) : [],
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    /**
     * Fetch a bounded page with delivery totals for its incident IDs.
     *
     * @param Select $select
     * @return array
     */
    private function incidentRows(Select $select): array
    {
        $db = $this->db();
        $rows = $db->fetchAssoc(
            $select->order([new \Zend_Db_Expr('(recovered_at IS NOT NULL) ASC'), 'incident_id DESC'])
        );
        if (!$rows) {
            return [];
        }
        foreach ($rows as &$row) {
            $row['incident_id'] = (int)$row['incident_id'];
            $row['acknowledged_by'] = $row['acknowledged_by'] === null ? null : (int)$row['acknowledged_by'];
            $row['deliveries'] = [];
        }
        unset($row);

        $counts = $db->fetchAll(
            $db->select()->from($this->table(self::OUTBOX), [
                'incident_id', 'status', 'total' => new \Zend_Db_Expr('COUNT(*)'),
            ])->where('incident_id IN (?)', array_keys($rows))->group(['incident_id', 'status'])
        );
        foreach ($counts as $count) {
            $rows[$count['incident_id']]['deliveries'][$count['status']] = (int)$count['total'];
        }
        return array_values($rows);
    }

    /**
     * Remove bounded batches of expired closed incidents and abandoned preliminary streaks.
     *
     * @param int $minute
     * @param string $before
     * @return void
     */
    public function prune(int $minute, string $before): void
    {
        $db = $this->db();
        $state = $this->table(self::STATE);
        $keys = $db->fetchCol($db->select()->from($state, ['signal_key'])
            ->where('incident_id IS NULL')->where('sample_minute < ?', $minute - 60)->limit(100));
        if ($keys) {
            $db->delete($state, ['signal_key IN (?)' => $keys]);
        }

        $table = $this->table(self::INCIDENT);
        $select = $db->select()->from(['i' => $table], ['incident_id'])
            ->joinLeft(
                ['o' => $this->table(self::OUTBOX)],
                'o.incident_id = i.incident_id AND o.status = ' . $db->quote('pending'),
                []
            )->where('i.recovered_at < ?', $before)->where('o.delivery_id IS NULL')->limit(100);
        $ids = $db->fetchCol($select);
        if ($ids) {
            $db->delete($table, ['incident_id IN (?)' => $ids]);
        }
    }

    /**
     * Resolve physical table names with the active Magento prefix.
     *
     * @param string $name
     * @return string
     */
    private function table(string $name): string
    {
        return $this->resource->getTableName($name);
    }

    /**
     * Use the default Magento database connection.
     *
     * @return AdapterInterface
     */
    private function db(): AdapterInterface
    {
        return $this->resource->getConnection();
    }
}
