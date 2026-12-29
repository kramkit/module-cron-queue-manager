# Broker monitoring and message routing

The queue report combines Magento's resolved configuration with saved broker observations. Deploy a dedicated collector to refresh RabbitMQ and Artemis observations. The Magento Admin and status command read the database snapshot and local configuration.

## Configure an allowlist

Add the following structure to the installation's deployment configuration. Supply dedicated management credentials through your normal secrets deployment and keep the credentials out of source control. Use logical connection names already configured in Magento under `queue`.

```php
'kramkit_cron_queue' => [
    'brokers' => [
        'amqp' => [
            'type' => 'rabbitmq',
            'endpoint' => 'https://rabbitmq.example.net:15671',
            'username' => 'mq-observer',
            'password' => '<deployment secret>',
            'ca_file' => '/etc/ssl/company-ca.pem',
            'vhost' => '/',
            'timeout_ms' => 1200,
            'stale_after_seconds' => 180,
            'queues' => ['inventory.notification', 'catalog.export'],
        ],
        'stomp' => [
            'type' => 'artemis',
            'endpoint' => 'https://artemis.example.net:8162/console/jolokia',
            'username' => 'mq-observer',
            'password' => '<deployment secret>',
            'ca_file' => '/etc/ssl/company-ca.pem',
            'broker' => '0.0.0.0',
            'queues' => [
                ['address' => 'catalog.export', 'queue' => 'catalog.export', 'routing_type' => 'ANYCAST'],
            ],
        ],
    ],
],
```

Omit `ca_file` to use the cURL trust store. A custom CA must be accessible to the CLI user. The endpoint must use HTTPS and a certificate valid for its host. The collector connects directly and disables redirects. Use a management listener or a fixed management gateway with network access from the CLI worker. RabbitMQ's endpoint is the base URL before `/api`, optionally including the broker's configured management path prefix. Artemis's endpoint is the complete Jolokia URL. Jolokia receives that endpoint's origin and needs to permit it.

For RabbitMQ, grant management API access limited to the intended virtual host without queue configure, publish or consume privileges. Verify that this role can read metrics for an existing allowlisted queue. The configured virtual host must match an explicitly configured Magento virtual host. For Artemis, grant attribute-read access to the listed queue MBeans and restrict the Jolokia policy to the `read` operation. The broker name matches the instance's JMX name and the routing type must be `ANYCAST` or `MULTICAST`. Magento's native STOMP publishers use `ANYCAST`.

There may be up to eight profiles and 64 exact destinations in total. Use a separate named Magento connection for each RabbitMQ virtual host being monitored. The collector issues one request per allowlisted destination and avoids paginating inventories of unrelated queues. An Artemis fully qualified name `address::queue` resolves to its exact address. When a plain queue name matches multiple allowlisted Artemis identities on the same connection, the report keeps the Magento consumer's route unresolved and lists those broker destinations separately.

## Collect and interpret observations

Run the collector periodically with the standard Magento CLI user. For example, execute the command once each minute from a monitored scheduler outside Magento cron.

```sh
bin/magento kramkit:cron-queue:collect
bin/magento kramkit:cron-queue:status --json
```

Size the allowlist for the polling interval. The total configured request timeouts should fit comfortably within 25 seconds for one complete pass even during an outage. Persistent skips can prevent the consecutive observations required for an incident. Monitor the collector exit code, last attempt and sample age for each destination. Reduce the allowlist or resolve slow endpoints when polling is incomplete.

The collector processes the destinations with the oldest previous attempts first and shares a 25-second network budget. The per-request timeout defaults to 1,200 ms and can be set from 100 to 2,000 ms. A single response is capped at 256 KiB. Configure a freshness threshold from 15 to 3,600 seconds, with 180 seconds as the default. Check collector output for a skipped pass and schedule another pass if the network budget deferred destinations. A saved snapshot includes only numeric observations, timestamps, hashed destination and source identifiers, and normalized failure categories.

| Signal | RabbitMQ | Artemis |
| --- | --- | --- |
| Ready | `messages_ready` | `MessageCount` minus `DeliveringCount` and `ScheduledCount`. A negative result from an inconsistent sample leaves ready unknown. |
| In flight | `messages_unacknowledged` | `DeliveringCount` |
| Subscribers | `consumers` | `ConsumerCount` |
| Total | `messages` | `MessageCount`, which includes scheduled and delivering messages |
| Scheduled | Unavailable | `ScheduledCount` |
| Acknowledged and published | Per-queue management counters where present | `MessagesAcknowledged` and `MessagesAdded` |
| Acknowledgement and publish rates | Native management rates where present | Unavailable from the queue attributes used here |

Every broker value has a unit, an origin, a validity state, and available observation age. Fresh measurements populate the current queue counters. An expired measurement or the last successful observation after a failed attempt remains visible as stale evidence with its original age. Missing metrics are unknown. RabbitMQ may omit detailed counters until statistics are available. A measured rate of zero and a missing rate are separate cases. A missing Artemis MBean can mean an incorrect broker name, address, queue or routing type. A returned identity that disagrees with the allowlist is reported as an identity mismatch.

A subscriber is a broker subscription. Magento cron eligibility and the configured process count express launch intent. An external supervisor, service manager or orchestration platform can start workers independently of Magento cron. Verify the process at its manager, review consumer logs and check the downstream effect to confirm successful handling. For DB queues with multiple configured process slots, review handler idempotency, reservation contention and database load before increasing concurrency. Adobe recommends avoiding multiple database consumers.

The topology view shows the configured publishers, topics, exchanges, bindings, destinations, consumers and handler identifiers. RabbitMQ routes use topic words on the publisher's connection and exchange. Native DB publishers match the registered topic on database bindings. Native STOMP publishers use the configured destination, defaulting to the topic name. A missing route or consumer is a configuration finding that can help trace external routing or a mismatch. Compare it with live broker configuration when diagnosing delivery.

## Reference contracts

- [RabbitMQ Management HTTP API](https://www.rabbitmq.com/docs/http-api-reference)
- [Artemis management API and MBean names](https://artemis.apache.org/components/artemis/documentation/latest/management.html)
- [Artemis queue statistics CLI](https://artemis.apache.org/components/artemis/documentation/latest/using-cli.html)
- [Jolokia attribute reads](https://jolokia.org/reference/html/manual/protocol/read.html)
- [Adobe Commerce message queue configuration](https://developer.adobe.com/commerce/php/development/components/message-queues/configuration)
- [Adobe Commerce consumer management](https://experienceleague.adobe.com/en/docs/commerce-operations/configuration-guide/message-queues/manage-message-queues)
