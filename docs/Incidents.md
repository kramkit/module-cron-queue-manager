# Cron and queue incidents

Immediate findings reflect the current report. The incident worker opens an incident after consecutive eligible observations of the same condition. It records one recovery after a separate streak of confirmed healthy observations. A missing, partial or stale measurement can interrupt a streak. Existing incidents stay open until the worker can confirm recovery. Multiple observations of the same minute or the same cached broker measurement cannot advance a streak. When Magento cron stops, supervise it from a separate monitor using the [external status checks](../README.md#external-status-checks).

In **System → Tools → Cron & Queue Manager → Incidents**, review open and recovered incidents, the responsible team label and delivery totals. An administrator with the viewing and **Acknowledge incidents** permissions can acknowledge an open incident once by entering a reason of 1 to 500 characters. Acknowledgement records the administrator ID and UTC time. Use a short operational reason without customer information, credentials or raw payloads.

Readers with Dashboard access who cannot see the System or Tools menu can open **Cron & Queue Incidents** from the Admin Dashboard. The shortcut follows the same installation-wide viewing permission. Granting acknowledgement alone does not expose incident history.

Search applies before pagination, including older recovered incidents still within retention. Search by workload, signal, owner, incident or administrator ID, UTC timestamp or reason. Use literal text, including percent signs and underscores. Choose **Open** for all active incidents or narrow it to those with or without acknowledgement. Open incidents sort first, newest ID first within each group. Each page contains up to 50 incidents. After acknowledging, an incident leaves the unacknowledged list. Clear the filter to see it again.

## Configure policy

Place the settings below inside the existing top-level `kramkit_cron_queue` entry in `app/etc/env.php`. Merge them with the deployment's existing settings.

```php
'incidents' => [
    'breach_samples' => 3,
    'recovery_samples' => 3,
    'retention_days' => 30,
    'thresholds' => [
        'scheduler' => ['quiet_seconds' => 901],
        'cron' => [
            'example_catalogue_export' => [
                'overdue_seconds' => 600,
                'long_running_seconds' => 2400,
                'errors' => 2,
                'missed' => 1,
            ],
        ],
        'queue' => [
            'example.catalogue.sync' => [
                'ready' => 500,
                'ready_seconds' => 901,
                'processing_seconds' => 3601,
                'failed' => 2,
            ],
            'amqp:amqp/%2F/example.catalogue.sync' => [
                'ready' => 800,
                'processing' => 200,
            ],
        ],
    ],
    'owners' => [
        'scheduler' => ['cron' => 'Platform Operations'],
        'cron' => ['example_catalogue_export' => 'Catalogue Operations'],
        'queue' => ['example.catalogue.sync' => 'Catalogue Operations'],
    ],
    'maintenance' => [
        [
            'kind' => 'queue',
            'subject' => 'example.catalogue.sync',
            'from' => '2027-02-06T22:00:00Z',
            'until' => '2027-02-06T23:30:00Z',
        ],
    ],
    'business_hours' => [
        'timezone' => 'Europe/Amsterdam',
        'periods' => [
            ['days' => [1, 2, 3, 4, 5], 'start' => '08:30', 'end' => '18:00'],
        ],
    ],
    'email' => [
        'enabled' => false,
        'recipient' => 'operations@example.com',
        'sender' => 'general',
    ],
    'webhook' => [
        'enabled' => false,
        'url' => 'https://alerts.example.com/kramkit/incident',
        'secret' => '',
    ],
],
```

Defaults are three consecutive samples each for opening and recovery, with a range of 1–60. Retention defaults to 30 days and accepts 1–365. Threshold values are positive integers. Defaults match the immediate report for scheduler quiet time, job timing, error and miss counts, DB queue depth, age and failures. The broker processing-count threshold is opt-in. Native cron error and miss counts refer to the retained 24-hour schedule sample, so an incident can stay open after a subsequent successful run while enough historical failures remain. A zero lower bound for a partial sample cannot confirm recovery. If a monitored workload is removed from collection, its prior incident stays open pending confirmed recovery.

An external queue key has the form `transport:connection/namespace/destination`, with `/routing_type` appended where reported. Each component is encoded separately with PHP's `rawurlencode()`. Identifiers exceeding 255 bytes use `transport:sha256.<hex digest>` over the unshortened key, including its transport prefix. Use the exact case and values shown in the queue report. External counts require a fresh broker measurement.

Maintenance uses UTC timestamps and includes the start up to the expiry instant. Omit both `kind` and `subject` to schedule installation-wide maintenance. Business hours are optional and apply to all incident transitions. Periods use an IANA timezone, ISO weekdays from 1 (Monday) to 7 (Sunday), inclusive start and exclusive end. A period that starts later than it ends continues overnight. Openings and recoveries require new consecutive eligible observations after a suppression window. Daylight-saving changes follow the configured local clock, with repeated local times eligible on both occurrences. The original incident stays visible during suppression. Previously queued notifications remain eligible for delivery.

## Enable delivery

Set `enabled` to the boolean `true` on each intended channel. Magento email uses the default Magento sender scope and one recipient address. The webhook requires PHP cURL, HTTPS on port 443 and a DNS name resolving to public IPv4 addresses. Its TLS certificate must match the configured name. The sender pins a resolved public address, verifies TLS, and follows no redirects. Store a randomly generated signing secret of at least 32 bytes only in deployment configuration and the receiver's secret store.

Pending deliveries retry with delays beginning at one minute, doubling up to one hour, with at most eight attempts. HTTP 2xx is successful. DNS and transport errors, HTTP 408, 425, 429 and server failures retry. Other HTTP 3xx and 4xx responses are terminal. Recovery waits for its opening to be sent to that channel. An existing pending event is cancelled if its destination is disabled or changed. Webhook signing keys can rotate independently of the URL. The receiver may receive the same event again if a worker stops after the remote service accepted it and before Magento recorded the result.

Webhook requests contain the following headers and a UTF-8 JSON body.

| Header | Value |
|---|---|
| `Content-Type` | `application/json` |
| `X-KramKit-Event-Id` | Stable 32-character hexadecimal delivery identifier |
| `X-KramKit-Timestamp` | Unix seconds at the attempt |
| `X-KramKit-Signature` | `sha256=` followed by the lowercase hexadecimal HMAC-SHA256 of `timestamp + "." + raw request body` |

Compare signatures in constant time using the configured secret and the exact unmodified request body. Allow clock skew of up to five minutes, require the event ID in the body to match the header and deduplicate by event ID across retries. Return a successful status once an event is durably recorded. The notification contains an incident identifier, event identifier, workload kind and safe operational ID, signal, and UTC observation time. Workload IDs outside a restricted identifier alphabet are omitted from notifications and remain visible in the authorized Admin view.

```json
{
  "schema": "kramkit.cron_queue.incident.v1",
  "event_id": "99286f39826947eda103c16ba113c478",
  "event": "opened",
  "incident_id": 42,
  "kind": "queue",
  "workload": "example.catalogue.sync",
  "signal": "ready",
  "observed_at": "2027-02-05T09:18:00Z"
}
```

The outbox retains event type, destination fingerprint, attempt status and a fixed failure category. Operator names, acknowledgement reasons, queue message bodies, cron logs and receiver responses are excluded from notification bodies. Magento retains recovered incidents and their outbox rows for the configured period after recovery, subject to pending delivery. Each collection prunes a bounded batch of expired records. Active incidents remain available.
