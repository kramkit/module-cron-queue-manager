<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model;

use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;

class Trends
{
    private const TABLE = 'kramkit_cron_sample';

    /**
     * @param ResourceConnection $resource
     * @param DeploymentConfig $config
     * @param Measurements $measurements
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly DeploymentConfig $config,
        private readonly Measurements $measurements
    ) {
    }

    /**
     * Keep the first sample of each minute. Build hourly maxima from those persisted samples.
     *
     * @param array $report
     * @return void
     */
    public function record(array $report): void
    {
        $time = strtotime($report['observed_at'] . ' UTC');
        $hour = $time - $time % 3600;
        $db = $this->resource->getConnection();
        $table = $this->resource->getTableName(self::TABLE);
        $db->beginTransaction();
        try {
            $db->insertOnDuplicate($table, [
                'period' => 1,
                'bucket' => $time - $time % 60,
                'observed_at' => $time,
                'measurements' => json_encode($this->measurements->gauges($report), JSON_THROW_ON_ERROR)
            ], ['period']);
            $rows = $this->recent(1, 60, $hour, $time);
            if (!$rows) {
                $db->commit();
                return;
            }
            $peaks = [];
            foreach ($rows as $row) {
                foreach ($row['gauges'] as $name => $value) {
                    $peaks[$name] = $value === null ? ($peaks[$name] ?? null) : max($peaks[$name] ?? 0, $value);
                }
            }
            $peaks['samples'] = count($rows);
            $db->insertOnDuplicate($table, [
                'period' => 60,
                'bucket' => $hour,
                'observed_at' => $rows[0]['observed_at'],
                'measurements' => json_encode($peaks, JSON_THROW_ON_ERROR)
            ], ['observed_at', 'measurements']);
            foreach ([1 => 7, 60 => 90] as $period => $default) {
                $key = $period === 1 ? 'minute_days' : 'hour_days';
                $days = $this->config->get('kramkit_cron_queue/retention/' . $key, $default);
                $days = is_int($days) ? max(1, min($period === 1 ? 31 : 365, $days)) : $default;
                $old = $db->fetchCol(
                    $db->select()->from($table, ['bucket'])->where('period = ?', $period)
                        ->where('bucket < ?', $time - $days * 86400)->limit(240)
                );
                if ($old) {
                    $db->delete($table, ['period = ?' => $period, 'bucket IN (?)' => $old]);
                }
            }
            $db->commit();
        } catch (\Throwable $exception) {
            $db->rollBack();
            throw $exception;
        }
    }

    /**
     * Retrieve bounded UTC buckets in reverse time order.
     *
     * @param int $period
     * @param int $limit
     * @param int $since
     * @param int|null $through
     * @return array
     */
    public function recent(int $period = 1, int $limit = 60, int $since = 0, ?int $through = null): array
    {
        $through ??= time();
        $db = $this->resource->getConnection();
        $rows = $db->fetchAll(
            $db->select()->from($this->resource->getTableName(self::TABLE))->where('period = ?', $period)
                ->where('bucket >= ?', $since)->where('bucket <= ?', $through)
                ->where('observed_at <= ?', $through)->order('bucket DESC')->limit(max(1, min($limit, 1440)))
        );
        foreach ($rows as &$row) {
            $row['gauges'] = json_decode($row['measurements'], true, flags: JSON_THROW_ON_ERROR);
            $row['time'] = gmdate('Y-m-d H:i:s', (int)$row['bucket']);
            unset($row['measurements']);
        }
        return $rows;
    }

    /**
     * Permit read-only diagnostics even while installing or upgrading history.
     *
     * @return int|null
     */
    public function heartbeat(): ?int
    {
        try {
            $latest = $this->recent(1, 1);
            return $latest ? (int)$latest[0]['observed_at'] : null;
        } catch (\Exception) {
            return null;
        }
    }
}
