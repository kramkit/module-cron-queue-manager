# Change log

## 1.1.0 · 2026-12-30

- Publish the runtime from `v1.1.0-rc.1`. The candidate entry below lists its incident views and upgrade notes.
- Verified Composer installation and guarded database queue recovery in the isolated Magento profile documented in the [installation guide](README.md). The recovery exercise includes request, claim and collector reconciliation. Callback execution and external brokers require separate validation.

## 1.1.0-rc.1 · 2026-12-29

- Search all retained incidents and filter by recovery or acknowledgement status. Each page shows up to 50 incidents with delivery totals.
- Add a Dashboard shortcut for readers who cannot open the System or Tools menu. Acknowledgement still requires both grants, a valid form key and a reason. Return to the filtered list after submitting.
- Limit incident state reads to the signals present in the observation. Keep the same sample, freshness and recovery rules.
- No schema or role changes since 1.0.0. Replace the files, rebuild generated classes, clear layout and block caches and restart long-running workers. Validate on a test installation before deployment.

## 1.0.0 · 2026-12-29

- Added focused, read-only CLI reports for an exact cron job, scheduler or queue, including ownership and broker freshness.
- Added independent checks for older active runs and per-queue samples under pressure. Incomplete history cannot confirm scheduler silence. Suppressed overdue indicators cannot close incidents.
- Added a reviewed way to resolve stranded due entries during a schedule restore. Pending recovery claims require a verified definition and current permission in every Magento area.
- Isolated collector failures, preserved independent notification work and added stable error codes for supervisors.
- Upgrade using the normal Magento deployment steps. Review pending recoveries before switching versions. The new checks can prevent a previously requested replacement from running.

## 1.0.0-rc.1 · 2026-12-29

- Added bounded RabbitMQ and Artemis management reads, stored freshness, consumer process intent and resolved routing.
- Added a standalone collector, aggregate trends, a shared execution timeline, incident thresholds, ownership, business hours, maintenance, acknowledgement, retryable email and signed webhook notifications.
- Added schedule previews, separate action permissions, registration drift checks and durable recovery outcomes.
- Added opt-in replay for verified database operations, with route and completion checks, request limits and an audit trail.
- Added six workflow views, an optional completion evidence interface, Store Health summaries, Prometheus gauges and scrubbed incident exports.
- Upgrades are additive. Configure the external collector separately. This candidate has no public distribution or production acceptance.

## 0.1.0-alpha.1 · 2026-12-29

- Added global Admin diagnostics, job history, per-queue consumer configuration and a CLI with JSON and exit codes.
- Added bounded database samples with coverage notices, retry accounting and worker investigation guidance.
- Added opt-in recovery for missed cron runs with separate ACLs, native scheduling, concurrent request protection and an audit trail.
- Verified an isolated Magento Open Source 2.4.9 setup. External broker runtime qualification and merchant pilots remain pending.
