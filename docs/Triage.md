# Automated triage protocol

Run the module's PHPUnit suite with the Magento Composer autoloader. To run just the triage matrix, add `--filter TriageTest` to the command. The same tests run against the report used by Admin and the status command.

1. The test runner passes an opaque case ID. The case supplies synthetic observations from cron history, DB delivery statuses and broker snapshots. Timestamps are relative to the test run.
2. The report evaluates the evidence using the production report, incident policy and broker snapshot monitor. Reader doubles return the supplied evidence.
3. After the report returns, the test compares the exact status, coverage keys and ordered finding types and workload identities with a separate expectation table. Selected cases also check the suggested investigation and the interpretation of broker signals.
4. The test fails if the report writes observations, polls either broker, acquires or releases the collector lock or sends a notification.

| Case | Evidence |
| --- | --- |
| A | A recent scheduler run and recently queued order email |
| B | A registered shipment broker queue with no monitoring profile |
| C | A shipment poll timed out after a recent successful observation |
| D | Two connections expose the same catalog queue name and only the returns queue is backed up |
| E | The database queue adapter is unavailable |
| F | The collector is running and the last ordinary cron job started over 15 minutes ago |
| G | A database inventory consumer has multiple worker processes configured |
| H | Old catalog updates await a consumer managed outside Magento cron |
| I | Shipment deliveries failed and an in-flight delivery stalled |
| J | Catalog feed jobs are overdue even though the scheduler ran recently |
| K | Artemis shows a subscriber and zero acknowledgements |
| L | An Artemis observation exceeded its freshness threshold |
| M | A broker result has a future observation timestamp due to clock skew |

The matrix measures deterministic report behavior on controlled observations.
