<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\Measurements;
use PHPUnit\Framework\TestCase;

class MeasurementsTest extends TestCase
{
    public function testOverlappingJobsShareAnAxisAndIncompleteIntervalsAreExcluded(): void
    {
        $origin = '2026-08-06 10:00:00';
        $rows = [
            ['started' => $origin, 'finished' => '2026-08-06 10:01:00', 'status' => 'success'],
            ['started' => '2026-08-06 10:00:45', 'finished' => null, 'status' => 'running'],
            ['started' => $origin, 'finished' => null, 'status' => 'error'],
            ['started' => null, 'finished' => null, 'status' => 'missed']
        ];
        $axis = (new Measurements())->timeline($rows, strtotime('2026-08-06 10:01:30 UTC'));
        self::assertSame($origin, $axis['from']);
        self::assertSame('2026-08-06 10:01:30', $axis['to']);
        self::assertSame([['offset' => 0, 'width' => 667], ['offset' => 500, 'width' => 500]], $axis['bars']);
    }

    public function testUnknownCountersDoNotTurnIntoHealthyZeroes(): void
    {
        $measurements = new Measurements();
        $report = [
            'findings' => [],
            'coverage' => ['partial' => 'Internal-only detail'],
            'cron' => ['unavailable' => true, 'jobs' => [], 'history' => []],
            'queues' => ['queues' => [[
                'name' => 'internal.job', 'transport' => 'amqp', 'broker' => ['status' => 'stale'], 'ready' => 200
            ]]]
        ];
        $text = $measurements->prometheus($report, null);
        self::assertStringContainsString('kramkit_cron_queue_ready NaN', $text);
        self::assertStringContainsString('kramkit_cron_queue_running NaN', $text);
        self::assertStringContainsString('kramkit_cron_queue_unobserved_brokers 1', $text);
        self::assertStringContainsString('kramkit_cron_queue_partial 1', $text);
        self::assertStringNotContainsStringIgnoringCase('internal', $text);
    }

    public function testTimingAndCountsKeepDifferentUnitsAndTreatRetryAsReady(): void
    {
        $report = [
            'coverage' => [], 'findings' => [],
            'cron' => ['unavailable' => false, 'jobs' => [], 'history' => [[
                'scheduled' => '2026-12-01 12:00:00', 'started' => '2026-12-01 12:01:20',
                'finished' => '2026-12-01 12:01:22'
            ]]],
            'queues' => ['queues' => [
                ['transport' => 'db', 'ready' => 10, 'retry' => 7, 'failed' => 0, 'oldest_ready_seconds' => 32],
                ['transport' => 'db', 'ready' => null, 'ready_observed' => 5, 'oldest_ready_seconds' => 38],
                ['transport' => 'amqp', 'ready' => 3, 'broker' => ['status' => 'fresh']]
            ]]
        ];
        $values = (new Measurements())->gauges($report);
        self::assertSame(18, $values['ready']);
        self::assertSame(0, $values['failed']);
        self::assertSame(80, $values['max_start_delay_seconds']);
        self::assertSame(2, $values['max_duration_seconds']);
        self::assertSame(38, $values['max_ready_age_seconds']);
    }
}
