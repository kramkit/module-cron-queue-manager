# Manage an individual Magento cron job

Open **System → Tools → Cron & Queue Manager → Cron jobs**, then open the schedule for a uniquely registered job. The screen shows the Magento source expression and its configuration path when present, the override and effective expression, and the next five occurrences. Scheduler time comes from Magento's admin store. Enter an IANA operator timezone such as `Europe/Amsterdam` or `UTC` to see the same occurrences in local time. UTC offsets distinguish repeated local times when daylight saving time ends. Nonexistent local minutes are skipped.

An override uses five Magento cron fields. The preview uses the Magento matcher, including its requirement that day of month and day of week both match when both are restricted. The comparison with the longest of up to 20 retained successful durations is an overlap estimate for this job. Actual delays also depend on worker availability and other work in the group.

## Deployment approval

Grant the Admin view permission and grant each required schedule action separately. Then add the job under the relevant keys in the existing `kramkit_cron_queue` array in `app/etc/env.php`. Example values are deployment placeholders.

```php
'kramkit_cron_queue' => [
    'schedule_jobs' => [
        'vendor_synthetic_export' => 'default|Vendor\\Module\\Cron\\Export::execute',
    ],
    'pause_jobs' => [
        'vendor_synthetic_export' => 'default|Vendor\\Module\\Cron\\Export::execute',
    ],
    'resume_jobs' => [
        'vendor_synthetic_export' => 'default|Vendor\\Module\\Cron\\Export::execute',
    ],
    'restore_jobs' => [
        'vendor_synthetic_export' => 'default|Vendor\\Module\\Cron\\Export::execute',
    ],
    'schedule_disabled_groups' => ['excluded_group'],
],
```

Each approval binds the exact job code, cron group, registered handler and method. Select jobs whose owners have reviewed the business consequences of skipped or more frequent execution. Use an atomic Magento lock backend shared by the Admin and all cron workers, such as the native database lock backend. Magento's cache lock provider makes scheduling actions unavailable. A globally disabled cron configuration, an excluded group or a group with a nonpositive schedule window or lifetime also blocks actions. These checks apply to existing policies on the group.

## Review and apply

Choose an action, preview it and confirm the proposed change. The review expires after ten minutes. Reopen the preview if the native configuration, policy revision or pending entries change while reviewing. Running and undated entries always block confirmation. Due entries block ordinary changes. The review reads at most 250 pending or running entries and also blocks larger sets.

Only the reviewed future pending IDs are removed. Pending whole-minute entries with no execution, messages or recovery link are eligible for removal when they conflict with the proposed schedule. The action history retains affected IDs and timestamps. A separately accepted recovery or other off-minute entry is protected from pause. The real cron worker generates the next eligible schedules using its native generation window and lifetime.

- **Override schedule** sets an alternative to the reviewed source.
- **Pause job** holds generation and claims for the single job. Run history stays available.
- **Resume job** clears the pause and uses the saved override, if present.
- **Restore source schedule** clears the override and respects any separate pause.

Removing the deployment approval for an active override places it on hold. A change to the configured source, timezone, group timing, or handler also holds an active policy. Review the current definition and obtain deployment approval for **Restore source schedule**. When restoring an unpaused override on hold, inspect every listed due entry with the job owner. A past whole-minute native entry with no execution, finish, message or recovery link may be marked **Missed** with that explicit confirmation. The run stays in native history subject to Magento retention. The module records its ID and disposition and does not execute it. A current-minute entry requires another preview after that minute ends. Protected entries and pending recoveries block the operation. A changed set of entries requires a new review. Restoring the last approved native configuration can also clear a drift hold once it is visible to the worker again.

## Audit and verification

Scheduling history shows the latest 25 committed operations for the job. The policy, affected entries and history commit together. The history is retained independently of the native `cron_schedule` cleanup windows. A completed scheduling change records a policy commit. Use **Run history** to verify the subsequent native job result.

Schedule controls cover Magento's native `cron:run` observer and this module's recovery flow. The final claim check applies to `Schedule::tryLockJob()` in every Magento area, including calls from Admin integrations. A separate command or service that calls a handler directly must be managed through that service's own controls.
