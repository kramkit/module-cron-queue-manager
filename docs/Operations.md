# Operating the collector

## Independent supervision

Run the command as the Magento filesystem owner from a scheduler independent of Magento cron. Use the PHP runtime and absolute application path from the deployment. Keep the installation's regular Magento cron entry. A minimal OS crontab entry follows.

```cron
* * * * * cd /srv/store/current && /usr/bin/php bin/magento kramkit:cron-queue:collect
```

Capture stdout and exit status in the process supervisor. A successful run prints a JSON summary of broker attempts, incident openings and recoveries and notification decisions. A lock conflict skips the run. Never clear the other process's lock. Investigate repeated skips or a heartbeat older than two minutes. The first observation for a UTC minute owns that sample. Repeating a poll within the same minute cannot create another trend bucket or advance the incident streak.

Monitor exit codes alongside the sample timestamp. A failed phase returns exit 1 and an `errors` list. Unavailable results are null. The codes `cron_unavailable` and `queue_unavailable` indicate incomplete native reads. The codes `recovery_reconciliation_failed`, `broker_collection_failed`, `snapshot_failed`, `incident_processing_failed`, `trend_recording_failed`, `notification_delivery_failed` and `lock_release_failed` identify the affected phase. The worker still attempts independent phases. A missing snapshot skips incident evaluation and trend recording. Due notifications are attempted last. A current heartbeat confirms that a sample was stored even when alert processing failed. Exit 2 covers contention, partial broker polling and unsuccessful delivery attempts.

The interactive dashboard and status command remain usable without collection. Only the collector polls configured broker management endpoints. A gap in history means missing observations. The latest sample does not prove that the native Magento scheduler ran. Track scheduler start, consumer launch intent, broker activity and business completion separately.

## Metrics and trends

```sh
bin/magento kramkit:cron-queue:status --prometheus
bin/magento kramkit:cron-queue:status --export-hours=4
```

The first command prints text exposition with the fixed prefix `kramkit_cron_queue_`. It does not bind a public HTTP port. Use a supervised exporter or a monitored textfile handoff. Treat an invalid or absent scrape as an error. Alert on `partial`, `unobserved_brokers` and a missing or delayed `last_collection_timestamp_seconds` alongside observed pressure. Missing measurements render as `NaN`.

| Gauges | Interpretation |
|---|---|
| `findings`, `partial` | Immediate finding count and a coverage flag. A partial sum is an observed minimum. |
| `running`, `overdue` | Concurrent native runs and pending runs past policy thresholds. |
| `max_start_delay_seconds`, `max_duration_seconds` | Largest known nonnegative intervals in the same recent history sample displayed by Admin, up to 100 runs. |
| `ready`, `processing`, `failed` | Sum of observed deliveries by state. DB retry is included once in ready. Only fresh external counts contribute. External failed totals are unavailable. |
| `max_ready_age_seconds` | Maximum observed age of a ready DB status, measured since the status changed. |
| `subscriptions`, `unobserved_brokers` | Sum of observed broker subscriptions and number of external destinations without a fresh observation. A subscription alone cannot confirm successful consumption. |

**Trends** shows up to 120 minute buckets or 168 hourly buckets. Meter scales apply per metric to the visible page. Hourly peaks are independent maxima, so they can come from different minutes. The sample count indicates coverage. No gap is filled with invented values. **Run history** uses one UTC time axis per page, draws only known intervals and shows duration and delay separately. The axis uses a minimum visible mark for subpixel runs.

Set `'retention' => ['minute_days' => 7, 'hour_days' => 90]` inside `kramkit_cron_queue` in `app/etc/env.php`. Minute retention accepts 1–31 days and hourly retention accepts 1–365 days. Each run removes up to 240 expired buckets per resolution. Incident cleanup has a [separate policy](Incidents.md). Review schedule, replay and recovery audits under the merchant's retention policy. Their unique keys protect against duplicate actions. The module does not automatically delete these audit records.

## Evidence export

Choose one whole-hour window from 1 to 24 hours. The export includes current coverage keys, aggregate gauges, current workload inventory with temporary pseudonyms, counts of configured groups or consumers, minute samples and at most 500 rows per activity family opened or requested in the window. Check `limited` for truncated families. A fresh random key binds workload names only within one export. Native row IDs and timestamps remain available for correlation. The export excludes payloads, job messages, operator names, acknowledgement text, operation keys, owners, endpoints and credentials. Review the remaining identifiers before sharing. The normal status JSON includes internal workload names and should stay within the authorized team.

## Workflow mapping

Merge this example into the existing deployment configuration. Scope is a label. It never partitions installation-wide job or queue counts.

```php
'workflows' => [
    'exports' => [
        'kind' => 'cron',
        'subject' => 'vendor_daily_export',
        'scope' => 'Wholesale EU',
        'owner' => 'Merchandising',
        'deadline_minutes' => 1500,
    ],
    'inventory' => [
        'kind' => 'queue',
        'subject' => 'inventory.reservations.updateSalabilityStatus',
        'connection' => 'db',
        'owner' => 'Fulfilment',
    ],
],
```

Available workflow keys are `prices`, `inventory`, `bulk`, `exports`, `email` and `index`. The default export mapping observes the Magento export queue. Map any custom scheduler explicitly. Index registry validity is evidence about the registry only. A successful cron callback, an empty queue or an acknowledgment never proves a business outcome.

To show the last verified completion, the integration owning the business ledger can implement [CompletionEvidenceInterface](../Api/CompletionEvidenceInterface.php) and register it for a named workflow. Example registration inside the integration's `etc/di.xml` configuration follows.

```xml
<type name="KramKit\CronQueueManager\Model\Workflows">
    <arguments>
        <argument name="providers" xsi:type="array">
            <item name="exports" xsi:type="object">Vendor\Export\Model\VerifiedFileReceipt</item>
        </argument>
    </arguments>
</type>
```

Read only an indexed, local confirmation of the exact workload, connection and scope. Return a UTC Unix timestamp or null. Never fetch a remote file or call a carrier on a dashboard request. The view leaves the result unverified if the provider is missing, throws or returns an invalid or future time. An optional deadline between 1 and 525600 minutes compares the age of the last verified result with the target. It is a workflow display check. Use incident policy to alert on the underlying job and queue conditions.

When KramKit Store Health is enabled and the operator has its view permission, the dashboard links to its report and shows the latest critical and warning counts with the scan time. This view does not start a new scan.
