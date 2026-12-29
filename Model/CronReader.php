<?php

declare(strict_types=1);

namespace KramKit\CronQueueManager\Model;

use Magento\Cron\Model\ConfigInterface;
use KramKit\CronQueueManager\Model\Schedule\State as ScheduleState;
use Magento\Cron\Model\Schedule;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Framework\App\ResourceConnection;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\Store;
use Throwable;

class CronReader
{
    private const ROW_LIMIT = 10000;
    private const HISTORY_LIMIT = 100;
    private const ACTIVE_LIMIT = 2000;
    private const DATETIME = 'Y-m-d H:i:s';
    private const CRON_FIELDS = [
        '[0-5]?[0-9]',
        '[01]?[0-9]|2[0-3]',
        '0?[1-9]|[12][0-9]|3[01]',
        '0?[1-9]|1[0-2]|jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?'
            . '|aug(?:ust)?|sep(?:tember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?',
        '0?[0-6]|sun(?:day)?|mon(?:day)?|tue(?:sday)?|wed(?:nesday)?|thu(?:rsday)?|fri(?:day)?|sat(?:urday)?',
    ];

    /**
     * @param ResourceConnection $resource
     * @param ConfigInterface $cronConfig
     * @param ScopeConfigInterface $scopeConfig
     * @param Incident\Policy $policy
     * @param ScheduleState $controls
     */
    public function __construct(
        private readonly ResourceConnection $resource,
        private readonly ConfigInterface $cronConfig,
        private readonly ScopeConfigInterface $scopeConfig,
        private readonly Incident\Policy $policy,
        private readonly ScheduleState $controls
    ) {
    }

    /**
     * Read the registered jobs and the retained schedule sample. All timestamps are in UTC.
     *
     * @param int $now
     * @param string|null $historyCode Exact code to display in the history section.
     * @return array{jobs: list<array{code: string, groups: list<string>, schedule: ?string, last_start: ?string,
     *     last_success: ?string, next_run: ?string, errors: int, missed: int, overdue: int, running: int,
     *     long_running: int}>, history: list<array{id: int, code: string, status: string, scheduled: ?string,
     *     started: ?string, finished: ?string}>, limited: bool, active_complete: array, unavailable: bool}
     */
    public function read(int $now, ?string $historyCode = null): array
    {
        $jobs = [];
        $unavailable = false;
        try {
            $registrations = $this->registrations();
            foreach ($registrations as $code => $groups) {
                $names = array_map('strval', array_keys($groups));
                sort($names, SORT_STRING);
                $jobs[$code] = $this->emptyJob((string) $code, $names);
                if (count($groups) === 1) {
                    try {
                        $jobs[$code]['schedule'] = $this->effectiveSchedule(reset($groups));
                    } catch (Throwable) {
                        $unavailable = true;
                    }
                }
            }
        } catch (Throwable) {
            $unavailable = true;
        }

        try {
            $rows = $this->scheduleRows();
        } catch (Throwable) {
            $rows = [];
            $unavailable = true;
        }

        $current = gmdate(self::DATETIME, $now);
        $limited = count($rows) > self::ROW_LIMIT;
        $complete = ['overdue' => !$limited, 'long_running' => !$limited];
        if ($limited) {
            array_pop($rows);
            $before = (int)end($rows)['schedule_id'];
            $codes = array_unique(array_merge(array_keys($jobs), array_column($rows, 'job_code')));
            $states = ['long_running' => Schedule::STATUS_RUNNING, 'overdue' => Schedule::STATUS_PENDING];
            foreach ($states as $key => $status) {
                try {
                    $older = $this->olderActive($codes, $before, $status, $current);
                    $complete[$key] = count($older) <= self::ACTIVE_LIMIT;
                    if (!$complete[$key]) {
                        array_pop($older);
                    }
                    array_push($rows, ...$older);
                } catch (Throwable) {
                    $unavailable = true;
                }
            }
        }
        $windowStart = gmdate(self::DATETIME, $now - 86400);
        $limits = [];
        $recent = [];
        $future = [];

        foreach ($rows as $row) {
            $code = (string) $row['job_code'];
            $status = (string) $row['status'];
            $limits[$code] ??= [
                gmdate(self::DATETIME, $now - $this->policy->threshold('cron', $code, 'overdue_seconds', 301)),
                gmdate(self::DATETIME, $now - $this->policy->threshold('cron', $code, 'long_running_seconds', 3601))
            ];
            $scheduled = $this->knownTime($row['scheduled_at']);
            $started = $this->knownTime($row['executed_at']);
            $finished = $this->knownTime($row['finished_at']);
            $event = [
                'id' => (int) $row['schedule_id'],
                'code' => $code,
                'status' => $status,
                'scheduled' => $scheduled,
                'started' => $started,
                'finished' => $finished,
            ];
            $job = $jobs[$code] ?? $this->emptyJob($code, []);
            if ($started !== null && $started <= $current) {
                $job['last_start'] = max($job['last_start'], $started);
            }

            switch ($status) {
                case Schedule::STATUS_ERROR:
                case Schedule::STATUS_MISSED:
                    if ($scheduled !== null && $scheduled >= $windowStart && $scheduled <= $current) {
                        ++$job[$status === Schedule::STATUS_ERROR ? 'errors' : 'missed'];
                    }
                    break;
                case Schedule::STATUS_PENDING:
                    if ($scheduled !== null && $scheduled <= $limits[$code][0]) {
                        ++$job['overdue'];
                    }
                    if ($scheduled !== null && $scheduled >= $current
                        && ($job['next_run'] === null || $scheduled < $job['next_run'])
                    ) {
                        $job['next_run'] = $scheduled;
                    }
                    break;
                case Schedule::STATUS_RUNNING:
                    ++$job['running'];
                    if ($started === null || $started <= $limits[$code][1]) {
                        ++$job['long_running'];
                    }
                    break;
                case Schedule::STATUS_SUCCESS:
                    if ($finished !== null && $finished <= $current) {
                        $job['last_success'] = max($job['last_success'], $finished);
                    }
                    break;
            }
            $jobs[$code] = $job;

            if ($historyCode !== null && $historyCode !== $code) {
                continue;
            }
            if ($status === Schedule::STATUS_PENDING && $scheduled !== null && $scheduled > $current) {
                $future[] = $event;
            } else {
                $recent[] = $event;
            }
        }

        try {
            foreach ($this->controls->overview() as $code => $control) {
                $jobs[$code] ??= $this->emptyJob((string)$code, []);
                $jobs[$code]['control'] = $control['state'];
                $jobs[$code]['schedule'] = $control['expression'];
                if ($control['state'] !== 'override') {
                    $jobs[$code]['next_run'] = null;
                    $jobs[$code]['overdue'] = 0;
                }
            }
        } catch (Throwable) {
            $unavailable = true;
        }
        ksort($jobs, SORT_STRING);
        return [
            'jobs' => array_values($jobs),
            'history' => $this->recentHistory($recent, $future),
            'limited' => $limited,
            'active_complete' => $complete,
            'unavailable' => $unavailable,
        ];
    }

    /**
     * Resolve a single registered runnable job in the native cron scope.
     *
     * @param string $code
     * @return array{group: string, schedule: string}|null
     */
    public function definition(string $code): ?array
    {
        try {
            $groups = $this->registrations()[$code] ?? [];
            if (count($groups) !== 1) {
                return null;
            }

            $config = reset($groups);
            $instance = $config['instance'] ?? null;
            $method = $config['method'] ?? null;
            if (!is_string($instance) || trim($instance) === '' || !is_string($method) || trim($method) === '') {
                return null;
            }

            $schedule = $this->effectiveSchedule($config);
            return $schedule === null ? null : ['group' => (string) key($groups), 'schedule' => $schedule];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Index group definitions by job code so duplicates remain distinguishable.
     *
     * @return array
     */
    private function registrations(): array
    {
        $registrations = [];
        foreach ($this->cronConfig->getJobs() as $group => $jobs) {
            foreach ($jobs as $code => $config) {
                $registrations[$code][$group] = $config;
            }
        }
        return $registrations;
    }

    /**
     * Return only the effective cron fields from a registered definition.
     *
     * @param array $config
     * @return string|null
     */
    private function effectiveSchedule(array $config): ?string
    {
        $configured = null;
        if (isset($config['config_path'])) {
            // Magento's cron:run uses the admin store when reading a schedule from configuration.
            $configured = $this->scopeConfig->getValue(
                $config['config_path'],
                ScopeInterface::SCOPE_STORE,
                Store::ADMIN_CODE
            );
        }
        $value = $configured ?: ($config['schedule'] ?? null);
        if (!is_string($value) || strlen($value) > 255) {
            return null;
        }

        $fields = preg_split('/\s+/', $value, -1, PREG_SPLIT_NO_EMPTY);
        if (count($fields) < 5 || count($fields) > 6) {
            return null;
        }

        foreach (self::CRON_FIELDS as $index => $syntax) {
            $token = '(?:' . $syntax . ')';
            $term = '(?:\*|' . $token . '(?:-' . $token . ')?)(?:/(?:0?[1-9]|[1-9][0-9]))?';
            if (preg_match('~\A' . $term . '(?:,' . $term . ')*\z~i', $fields[$index]) !== 1) {
                return null;
            }
        }

        // Magento accepts a sixth token but matches only the first five cron fields.
        return implode(' ', array_slice($fields, 0, 5));
    }

    /**
     * Look beyond the display window using Magento's job, status and scheduled time index.
     *
     * Only registered or recently observed codes can be checked. Separate budgets protect running jobs.
     *
     * @param array $codes
     * @param int $before
     * @param string $status
     * @param string $current
     * @return array
     */
    private function olderActive(array $codes, int $before, string $status, string $current): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('cron_schedule'), [
                'schedule_id', 'job_code', 'status', 'scheduled_at', 'executed_at', 'finished_at',
            ])
            ->where('job_code IN (?)', $codes)
            ->where('status = ?', $status)
            ->where('schedule_id < ?', $before)
            ->limit(self::ACTIVE_LIMIT + 1);
        if ($status === Schedule::STATUS_PENDING) {
            $select->where('scheduled_at <= ?', $current);
        }
        return $connection->fetchAll($select);
    }

    /**
     * Read the newest schedule IDs plus one row to detect truncation.
     *
     * @return array
     */
    private function scheduleRows(): array
    {
        $connection = $this->resource->getConnection();
        $select = $connection->select()
            ->from($this->resource->getTableName('cron_schedule'), [
                'schedule_id', 'job_code', 'status', 'scheduled_at', 'executed_at', 'finished_at',
            ])
            ->order('schedule_id DESC')
            ->limit(self::ROW_LIMIT + 1);

        return $connection->fetchAll($select);
    }

    /**
     * Initialize counters and timestamps for a job code.
     *
     * @param string $code
     * @param list<string> $groups
     * @return array
     */
    private function emptyJob(string $code, array $groups): array
    {
        return [
            'code' => $code,
            'groups' => $groups,
            'schedule' => null,
            'last_start' => null,
            'last_success' => null,
            'next_run' => null,
            'errors' => 0,
            'missed' => 0,
            'overdue' => 0,
            'running' => 0,
            'long_running' => 0,
        ];
    }

    /**
     * Convert legacy empty timestamp values to null.
     *
     * @param string|null $value
     * @return string|null
     */
    private function knownTime(?string $value): ?string
    {
        return $value === '' || $value === '0000-00-00 00:00:00' ? null : $value;
    }

    /**
     * Show observed events first and fill any open slots with the nearest future runs.
     *
     * @param array $recent
     * @param array $future
     * @return array
     */
    private function recentHistory(array $recent, array $future): array
    {
        $times = array_map(static fn (array $run) => $run['finished'] ?? $run['started'] ?? $run['scheduled'], $recent);
        $ids = array_column($recent, 'id');
        array_multisort($times, SORT_DESC, SORT_STRING, $ids, SORT_DESC, SORT_NUMERIC, $recent);
        $history = array_slice($recent, 0, self::HISTORY_LIMIT);
        $remaining = self::HISTORY_LIMIT - count($history);
        if ($remaining > 0) {
            $times = array_column($future, 'scheduled');
            $ids = array_column($future, 'id');
            array_multisort($times, SORT_ASC, SORT_STRING, $ids, SORT_DESC, SORT_NUMERIC, $future);
            $history = array_merge($history, array_slice($future, 0, $remaining));
        }
        return $history;
    }
}
