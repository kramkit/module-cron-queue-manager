# KramKit Cron & Queue Manager

> [Guided demo](https://kramkit.com/extensions/cron-queue-manager/#demo) · [Screenshots](https://kramkit.com/extensions/cron-queue-manager/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/cron-queue-manager/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=cron-queue-manager)

Version 1.1.0 for Magento Open Source. Trace a stalled job or delivery from its schedule through the queue to a verified business result. Collect independently of Magento cron, review incidents and authorize narrowly scoped recovery actions.

## Operator guide

| Question | Where to start |
|---|---|
| Which operation needs attention? | **Needs attention** shows evidence and the next check. **Workflows** connects it to scope, ownership and downstream evidence. |
| Is the broker making progress? | [Broker setup and routing](docs/Brokers.md) covers RabbitMQ and ActiveMQ Artemis. |
| Has the problem persisted? | **Trends** shows minute observations and hourly peaks. [Incident policy](docs/Incidents.md) covers thresholds, acknowledgement, maintenance windows and notifications. |
| Can I change this schedule? | [Scheduling controls](docs/Scheduling.md) explains the five-run preview and separate approvals for overrides, pausing, resuming and restoring. |
| Can I retry safely? | [Missed run recovery](#recover-a-missed-run) and [targeted DB replay](docs/Queue-Replay.md) have independent permissions and prerequisites. |
| How do I share evidence? | [Operations and privacy](docs/Operations.md) explains the bounded export, Prometheus gauges, completion providers and retention. |

## Install or upgrade

The Composer acceptance profile used Magento Open Source 2.4.8-p5, PHP 8.4.29, and `magento/magento-jwt-framework:2.0.3`. The fixture included the Adobe Community Edition July, August, September and revised October 2026 security patches and the separate Adobe VULN-39341 hotfix. Follow Adobe's [patch verification guidance](https://experienceleague.adobe.com/en/docs/experience-cloud-kcs/kbarticles/ka-50927) and [hotfix instructions](https://experienceleague.adobe.com/en/docs/commerce-knowledge-base/kb/announcements/commerce-apsb26-146). Keep Composer security checks enabled.

The isolated fixture verified native database queue observation, incident history, and guarded recovery request, claim and collector reconciliation. Recovery checks used an approved synthetic Admin and an allowlisted replacement. They denied stale and duplicate requests. No callback or external broker was exercised. Validate RabbitMQ, Artemis, callbacks and external delivery separately before enabling them.

On the configured profile run `composer require kramkit/module-cron-queue-manager:1.1.0` from the Magento root. PHP cURL is required. Check [composer.json](composer.json) for package dependencies. For an archive installation, extract to `app/code/KramKit/CronQueueManager` so `registration.php` is directly in that directory. Use one copy of the module. Run the standard Magento deployment steps from the Magento root.

```sh
bin/magento module:enable KramKit_CronQueueManager
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f en_US
bin/magento cache:clean
bin/magento setup:db:status
```

When upgrading from 1.0.0, rebuild generated code and clear caches. The incident history update uses existing tables and grants. When upgrading from a pre-1.0.0 version, replace the module files and run the deployment steps above. New tables hold broker samples, trends, incidents, policy changes and replay decisions. Existing recovery records remain available. Record a database backup before rollout. Do not disable this module while it enforces a pause or override. Restore or safely migrate active policies first. Disabling the module restores Magento's native scheduling behavior.

Before resuming workers after an upgrade, verify that the deployed interception configuration includes `KramKit\CronQueueManager\Plugin\ScheduleClaim` for `Magento\Cron\Model\Schedule`. Rebuild generated code and refresh the installation's configuration caches through the deployment workflow. A stale interception cache can keep the old claim behavior. Do not flush cache storage shared with another application.

Grant **View background activity for all stores** to authorized operators. The dashboard uses installation-wide history and consumer configuration. Open **System → Tools → Cron & Queue Manager**. Recovery requires separate authorization and deployment configuration.

## Investigate delayed work

1. Start with **Needs attention**. A finding links to the job history or queue. The timestamp shows when the report was collected. Use **Refresh** to repeat the checks.
2. In **Cron jobs**, select the job to see its latest retained runs. Compare scheduled, started and finished times in UTC. The expression uses Magento's scheduler timezone. **Next pending** reflects existing schedule rows. Duplicate job codes across groups share history because native schedule rows carry no group ID.
3. In **Queues & consumers**, inspect the transport, consumer names and inclusion in the cron runner. An external supervisor can own the worker. A launcher's recent success still requires verification of consumer progress.
4. Check worker logs, routing and downstream services. Recheck the age and count after the next expected cycle. For a permitted missed job, open **Run history → Review** and follow the recovery procedure.

Select **Incidents** to search retained incidents across pages. Use the status filter to separate recovered incidents from open ones needing acknowledgement. See [Incidents and alerts](docs/Incidents.md) for permission and retention details.

### What the counts mean

The thresholds below are defaults. Deployment policy can override them. A paused or held job retains its history. The dashboard suppresses its next-run and overdue indicators until scheduling resumes.

| Signal | Interpretation |
|---|---|
| Errors and missed | Scheduled within the last 24 hours, subject to native retention and the sample cap. |
| Overdue and long running | Pending for over five minutes, or running for over an hour or without a known start. |
| Scheduler silence | A start older than 15 minutes triggers a finding only with complete retained history. Empty or truncated history leaves silence unconfirmed. |
| Ready | DB new plus retry-required. Retry is a subset. Processing and failed are separate. Completed and deletion-pending rows are excluded. |
| Age | Elapsed seconds since the oldest visible status update. A retry can reset this clock. |
| Queue findings | At least 500 ready deliveries, ready status older than 15 minutes, processing status older than one hour, observed failures or ready work without a known consumer. |
| Missing information | A dash or JSON null indicates an unavailable or inapplicable value. External broker depth and live worker state require independent observation. |

Cron inspection reads the most recent 10,000 schedule IDs with a truncation check. When truncated, two additional indexed reads check up to 2,000 older running and 2,000 older due rows for registered or recently observed codes. The `active_complete` fields describe the two checks independently. Earlier completed runs can still be missing. History shows up to 100 events, prioritizing activity over future slots. Selecting a job applies the job filter before the event cap. The text filter searches the current dataset. Admin shows 50 rows per page.

Database inspection starts with 500 registry entries and up to 500 additional name lookups for configured queues. It reads the oldest 2,000 rows plus a truncation check per active status using the native status/time index. If any status reaches its limit, the reader also inspects the first and last 33 relations of each known queue by message ID. Small queues can remain exact during a surge elsewhere. For larger queues, sampling can miss work between those edges. Check `oldest_ready_exact` and `oldest_processing_exact` before treating numeric ages as exact. When a count cannot be established, the corresponding observed count is a lower bound and includes the extra row. An observed value of zero with an unknown total cannot establish emptiness. The reader excludes message bodies and cron log text. External queue counts use the latest fresh, allowlisted management observations. All ordinary dashboard and status requests read stored observations without polling management endpoints. Keep operational identifiers within the authorized team.

## External status checks

```sh
bin/magento kramkit:cron-queue:status
bin/magento kramkit:cron-queue:status --json
bin/magento kramkit:cron-queue:status --focus=scheduler
bin/magento kramkit:cron-queue:status --focus=cron:indexer_update_all_views
bin/magento kramkit:cron-queue:status --focus=queue:export
bin/magento kramkit:cron-queue:status --focus='queue:amqp:amqp/%2F/export'
bin/magento kramkit:cron-queue:status --prometheus
bin/magento kramkit:cron-queue:status --export-hours=4
```

Use `--focus` alone to get JSON for one exact scope. Use the DB queue name or the external `policy_id` from the full JSON report. The result includes the configured owner, findings, coverage and evidence. Unknown or ambiguous selectors exit with 2. A focused clear result covers only the selected scope. When another queue fills the global sample, an exactly measured DB queue can still be clear. An incomplete count or age on the selected queue remains visible. Missing or stale broker readings never appear as current counts.

Run `bin/magento kramkit:cron-queue:collect` every minute from a separate OS scheduler or supervised worker. It polls allowed targets, reconciles recovery outcomes, evaluates incidents, records aggregate samples and attempts queued notifications. Run one collector per Magento installation. Monitor the collector process and alarm if `last_collection` in the JSON status stays null or is more than two polling intervals old.

Collection exits with 0 for completed work, 1 for a failed phase or unavailable cron or DB queue data and 2 for contention, incomplete broker polling or unsuccessful delivery attempts. Read the JSON counters and `errors` list to distinguish causes. A current sample alone cannot confirm successful alert delivery. The following table applies to plain, JSON and focused status. The metrics and evidence modes exit with 0 after successful rendering. An invalid format combination or export period exits with 2.

Run the command from a separate monitoring process to detect a stopped Magento scheduler. The JSON result includes `observed_at`, `state`, `coverage`, `findings`, `cron` and `queues`. Route alerts by finding type and subject. Check for a valid JSON report as well as the exit code.

| Exit | State | Meaning |
|---|---|---|
| 0 | clear | No findings within the available checks and no reported coverage gaps. |
| 1 | attention | At least one finding. Check coverage for additional gaps. |
| 2 | partial | Coverage is incomplete and there are no detected findings. |

## Recover a missed run

Recovery is off by default. Only approve jobs that can safely run once at the current time. The new run uses current configuration. Evaluate downstream effects and avoid approving non-repeatable tasks. Add this top-level setting to the deployment configuration in `app/etc/env.php`, replacing the example with the reviewed job code.

```php
'kramkit_cron_queue' => [
    'recoverable_jobs' => ['example_refresh_daily_summary'],
],
```

Grant **Schedule a replacement for a missed job** in addition to the viewing permission. Apply the site's configuration deployment procedure. Review the exact missed row, confirm the duplicate-effect check and select **Schedule replacement**. Refresh **Recovery requests** after the next cron cycle.

The action requires enabled Magento cron, an exact allowlisted code, one registered group with callback metadata and a recognized schedule, and an unstarted missed row from the last 24 hours. A paused, disabled or changed definition, a busy job or group, existing request, newer activity, running job or pending run within five minutes blocks recovery. The server checks the current state during the request. A replacement is a new pending native row. Its status follows the normal scheduler and its group lifetime. A replacement can itself be missed. Check the system scheduler before repeating any operational intervention.

The request and pending row commit together. The audit table `kramkit_cron_recovery` keeps the job code, source and replacement IDs, administrator ID and request time. The view shows the latest 25 requests. The collector stores observed starts and terminal outcomes and retains them after native history cleanup. A run that disappears before observation has an unknown outcome. A newly accepted replacement is bound to its reviewed job definition. A change detected before native execution prevents the claim. Audit records persist until managed under the site's retention policy. Removing recovery approval also prevents a pending replacement from being claimed. A legacy replacement lacking a verified definition cannot run through the claim guard. Reconcile unresolved entries and any earlier side effects before changing permissions or disabling the module.

## Qualification

On a disposable local installation with the module enabled, run the following from the Magento root to test search, ordering and acknowledgement against the database. The test rolls back its incident rows. The auto-increment counter can advance.

```sh
php app/code/KramKit/CronQueueManager/Test/Integration/IncidentHistory.php . --disposable
```

The [automated triage protocol](docs/Triage.md) describes repeatable synthetic checks. Local compatibility and recovery checks do not establish merchant outcomes, human response times, production readiness or Adobe Commerce support. The module has no bundled merchant replay handler. Keep write permissions restricted and notification channels disabled until the intended deployment is reviewed. See the [change log](CHANGELOG.md) and [license](LICENSE).
