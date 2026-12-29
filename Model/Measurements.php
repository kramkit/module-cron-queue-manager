<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model;

class Measurements
{
    /**
     * Compute installation-wide gauges. Partial counts represent observed minima.
     *
     * @param array $report
     * @return array
     */
    public function gauges(array $report): array
    {
        $jobs = $report['cron']['jobs'];
        $queues = $report['queues']['queues'];
        $values = [
            'findings' => count($report['findings']),
            'partial' => (int)(bool)$report['coverage'],
            'running' => array_sum(array_column($jobs, 'running')),
            'overdue' => array_sum(array_column($jobs, 'overdue')),
            'max_start_delay_seconds' => null,
            'max_duration_seconds' => null,
            'ready' => null,
            'processing' => null,
            'failed' => null,
            'max_ready_age_seconds' => null,
            'subscriptions' => null,
            'unobserved_brokers' => 0,
        ];
        foreach ($report['cron']['history'] as $event) {
            $wait = $this->elapsed($event['scheduled'], $event['started']);
            $duration = $this->elapsed($event['started'], $event['finished']);
            if ($wait !== null) {
                $values['max_start_delay_seconds'] = max($values['max_start_delay_seconds'] ?? 0, $wait);
            }
            if ($duration !== null) {
                $values['max_duration_seconds'] = max($values['max_duration_seconds'] ?? 0, $duration);
            }
        }
        foreach ($queues as $row) {
            if ($row['transport'] !== 'db') {
                if (($row['broker']['status'] ?? '') !== 'fresh') {
                    ++$values['unobserved_brokers'];
                    continue;
                }
                $count = $row['broker']['signals']['subscribers']['value'] ?? null;
                if ($count !== null) {
                    $values['subscriptions'] = ($values['subscriptions'] ?? 0) + $count;
                }
            }
            foreach (['ready', 'processing', 'failed'] as $key) {
                $reading = $row[$key] ?? null;
                $minimum = $row[$key . '_observed'] ?? 0;
                if ($reading !== null || $minimum > 0) {
                    $values[$key] = ($values[$key] ?? 0) + ($reading ?? $minimum);
                }
            }
            if (isset($row['oldest_ready_seconds'])) {
                $age = $row['oldest_ready_seconds'];
                $values['max_ready_age_seconds'] = max($values['max_ready_age_seconds'] ?? 0, $age);
            }
        }
        if ($report['cron']['unavailable']) {
            $values['running'] = $values['overdue'] = null;
        }
        return $values;
    }

    /**
     * Measure a real timestamp pair without guessing missing boundaries.
     *
     * @param string|null $from
     * @param string|null $until
     * @return int|null
     */
    public function elapsed(?string $from, ?string $until): ?int
    {
        if (!$from || !$until || $until < $from) {
            return null;
        }
        $end = strtotime($until . ' UTC');
        $start = strtotime($from . ' UTC');
        return $end === false || $start === false ? null : $end - $start;
    }

    /**
     * Place execution intervals on a common UTC axis for the visible history page.
     *
     * @param array $rows
     * @param int $now
     * @return array
     */
    public function timeline(array $rows, int $now): array
    {
        $intervals = [];
        foreach ($rows as $index => $row) {
            $start = $row['started'] ? strtotime($row['started'] . ' UTC') : false;
            $end = $row['finished'] ? strtotime($row['finished'] . ' UTC') : null;
            if ($end === null && $row['status'] === 'running') {
                $end = $now;
            }
            if ($start !== false && is_int($end) && $end >= $start && $end <= $now) {
                $intervals[$index] = [$start, $end];
            }
        }
        if (!$intervals) {
            return [];
        }
        $first = min(array_column($intervals, 0));
        $last = max(array_column($intervals, 1));
        $span = max(1, $last - $first);
        $bars = [];
        foreach ($intervals as $index => [$start, $end]) {
            $offset = min(998, (int)floor(1000 * ($start - $first) / $span));
            $bars[$index] = [
                'offset' => $offset,
                'width' => min(1000 - $offset, max(2, (int)ceil(1000 * ($end - $start) / $span)))
            ];
        }
        return ['bars' => $bars, 'from' => gmdate('Y-m-d H:i:s', $first), 'to' => gmdate('Y-m-d H:i:s', $last)];
    }

    /**
     * Render fixed-name gauges with no workload identifiers or free text.
     *
     * @param array $report
     * @param int|null $heartbeat
     * @return string
     */
    public function prometheus(array $report, ?int $heartbeat): string
    {
        $lines = [];
        $gauges = $this->gauges($report) + ['last_collection_timestamp_seconds' => $heartbeat];
        foreach ($gauges as $name => $value) {
            $metric = 'kramkit_cron_queue_' . $name;
            $lines[] = '# TYPE ' . $metric . ' gauge';
            $lines[] = $metric . ' ' . ($value ?? 'NaN');
        }
        return implode("\n", $lines);
    }
}
