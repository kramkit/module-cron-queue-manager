<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model;

use Magento\Framework\App\ResourceConnection;

class IncidentBundle
{
    private const SOURCES = [
        'incidents' => ['kramkit_cron_incident', 'opened_at', [
            'incident_id', 'kind', 'subject', 'signal', 'opened_at', 'recovered_at', 'acknowledged_at'
        ]],
        'recoveries' => ['kramkit_cron_recovery', 'requested_at', [
            'source_id', 'replacement_id', 'job_code', 'requested_at', 'started_at', 'ended_at', 'outcome'
        ]],
        'schedules' => ['kramkit_cron_schedule_action', 'requested_at', [
            'action_id', 'job_code', 'group_code', 'action', 'requested_at', 'completed_at'
        ]],
        'replays' => ['kramkit_cron_queue_replay', 'requested_at', [
            'request_id', 'status_id', 'queue_name', 'outcome', 'requested_at', 'finished_at'
        ]]
    ];

    /**
     * @param ResourceConnection $resource
     * @param Trends $trends
     * @param Measurements $measurements
     * @param Incident\Policy $policy
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly Trends $trends,
        private readonly Measurements $measurements,
        private readonly Incident\Policy $policy
    ) {
    }

    /**
     * Export fixed fields only. Hash merchant workload names consistently inside the export.
     *
     * @param array $report
     * @param int $hours
     * @return array
     */
    public function export(array $report, int $hours): array
    {
        $until = $report['observed_at'];
        $start = strtotime($until . ' UTC') - min(24, max(1, $hours)) * 3600;
        $salt = random_bytes(32);
        $id = static fn (string $code) => substr(hash_hmac('sha256', $code, $salt), 0, 16);
        $result = [
            'from_utc' => gmdate('Y-m-d H:i:s', $start),
            'through_utc' => $until,
            'coverage' => array_keys($report['coverage']),
            'gauges' => $this->measurements->gauges($report),
            'workloads' => [],
            'limited' => [],
            'samples' => $this->trends->recent(1, 1440, $start, strtotime($until . ' UTC'))
        ];
        foreach ($report['cron']['jobs'] as $job) {
            $result['workloads'][] = [
                'id' => $id($job['code']),
                'kind' => 'cron',
                'groups' => count($job['groups']),
                'schedule_configured' => $job['schedule'] !== null
            ];
        }
        foreach ($report['queues']['queues'] as $queue) {
            $result['workloads'][] = [
                'id' => $id($this->policy->externalSubject($queue) ?? $queue['name']),
                'kind' => 'queue',
                'transport' => $queue['transport'],
                'consumers' => count($queue['consumers']),
                'broker' => $queue['broker']['status'] ?? null
            ];
        }
        $db = $this->resource->getConnection();
        foreach (self::SOURCES as $key => [$table, $time, $fields]) {
            $rows = $db->fetchAll(
                $db->select()->from($this->resource->getTableName($table), $fields)
                    ->where($time . ' >= ?', $result['from_utc'])->where($time . ' <= ?', $until)
                    ->order($time . ' DESC')->limit(501)
            );
            if (count($rows) > 500) {
                $result['limited'][] = $key;
                array_pop($rows);
            }
            foreach ($rows as $index => $row) {
                foreach (['subject', 'job_code', 'queue_name', 'group_code'] as $field) {
                    if (isset($row[$field])) {
                        $rows[$index][$field] = $id($row[$field]);
                    }
                }
            }
            $result[$key] = $rows;
        }
        return $result;
    }
}
