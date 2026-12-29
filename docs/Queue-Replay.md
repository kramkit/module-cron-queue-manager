# Targeted database queue replay

Targeted replay runs one reviewed domain operation from a failed database queue delivery. It is initially disabled and ships without replay adapters. An integration developer must supply and review an adapter for a specific handler-owned workflow before enabling replay. Use an isolated copy of the deployment to check permissions, transactional behavior and side-effect deduplication before operator use.

## Deploy an approved route

Set `'replay_enabled' => true` inside the existing top-level `kramkit_cron_queue` entry in `app/etc/env.php`. Register an adapter implementing `KramKit\CronQueueManager\Api\ReplayHandlerInterface` in the owning integration module's `etc/di.xml`. Match the argument key to the exact native database queue name.

```xml
<type name="KramKit\CronQueueManager\Model\Replay\Registry">
    <arguments>
        <argument name="handlers" xsi:type="array">
            <item name="example.catalogue.projection" xsi:type="object">Vendor\Catalogue\Model\ProjectionReplay</item>
        </argument>
    </arguments>
</type>
```

Installation-wide approval and an exact DI adapter are both required. The native issuer must still use Magento's database transport and one unambiguous queue binding and consumer. Replay eligibility excludes matching wildcard routes, exchange routing and native messages with multiple destination statuses. The failed native database status must remain available and unchanged throughout confirmation. Replay targets Magento's database transport. Broker recovery uses the broker's approved tooling.

## Implement the handler contract

Use authoritative metadata saved by the domain at original enqueue time to map the native message ID to the original operation and route. Set `Operation::READY` only when the domain can establish that the entire effect is absent and eligible to run. Return `null` for uncertain ownership, unknown route, active or conflicting work, partial effects or missing metadata. The operation ID is a stable, case-sensitive, namespaced identifier, such as `catalogue.projection:9`. Avoid customer information and secrets in identifiers.

When inspection requests locking, acquire the same operation lock as the normal consumer using the caller's default Magento database transaction. Before applying the operation, recheck the evidence under this lock. The adapter's replay implementation must use the normal domain idempotency key and transactional database writes. Use the adapter only for operations whose intended effects and completion proof can commit together. Communicate eligibility, durable application and completion through the same domain records the normal consumer uses. Return `Operation::COMPLETED` only when the exact original effect is verified. Reconciliation must identify the original route and idempotency key again. External side effects and nested transaction ownership fall outside this contract.

Validate duplicate requests, a second native delivery for the same operation, alternate bindings, native work in progress, existing or partial side effects, payload independence, DB rollback, and an interruption between the audit reservation and application. Verify the native queue status and its message stay intact and independently subject to normal Magento queue retention.

## Review and run a replay

Grant both **View background activity for all stores** and **Replay a verified failed delivery**. Open **Cron & Queue Manager → Queues & consumers → Targeted queue replay**. The page lists up to 25 candidate deliveries from the 200 latest failed DB statuses. Select a delivery ID from the list or enter an observed ID, then review the source queue, topic, consumer, native message and original operation. Confirm that exact operation and submit. Direct service callers can supply the review token to bind the request to that previously displayed evidence.

Requests use a native shared lock. The administrator can submit up to three accepted requests in ten minutes. The failed status ID, original native message ID and original operation ID can each appear in only one accepted request. The audit reservation is durable before effects are attempted. The replay path rechecks the native failed row under lock, verifies the original route and checks for conflicts in the domain before invoking the adapter. Verified domain writes and successful audit completion commit together.

| Audit outcome | Meaning |
|---|---|
| Accepted · verify outcome | A reservation exists. The worker may still be active or may have stopped before recording a final result. Inspect the owning domain before taking action. |
| Completed | The adapter's durable evidence confirms the complete effect for the original operation, committed with its audit result. |
| Failed | Eligibility changed, an approved handler failed, or complete evidence could not be confirmed. The handler's default-connection transaction was rolled back. |

The audit keeps request, delivery, message and operation IDs, route, administrator ID and UTC timestamps. Failure details are fixed categories. Preserve the audit when applying retention controls because its identifiers prevent reuse. A failed delivery remains in Magento's existing queue state after the operation completes.
