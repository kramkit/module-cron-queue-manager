<?php
declare(strict_types=1);

use KramKit\CronQueueManager\Model\Incident\Storage;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\ResourceConnection;

if (PHP_SAPI !== 'cli' || $argc !== 3 || $argv[2] !== '--disposable') {
    throw new InvalidArgumentException('Supply MAGENTO_ROOT --disposable for a local test store.');
}
$root = realpath($argv[1]);
if (!$root || !is_file($root . '/app/etc/env.php')) {
    throw new InvalidArgumentException('Supply a Magento installation directory.');
}
$deployment = require $root . '/app/etc/env.php';
$connections = $deployment['db']['connection'] ?? [];
if (!$connections || ($deployment['MAGE_MODE'] ?? '') === 'production') {
    throw new RuntimeException('Use an isolated local development store.');
}
foreach ($connections as $connection) {
    $host = parse_url('tcp://' . $connection['host'], PHP_URL_HOST);
    if (!in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
        throw new RuntimeException('Use local database connections only.');
    }
}
unset($deployment, $connections, $connection);
require $root . '/app/bootstrap.php';
$objects = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$storage = $objects->get(Storage::class);
$db = $objects->get(ResourceConnection::class)->getConnection();
$tag = bin2hex(random_bytes(8));
$literal = $tag . "_%!O'Brien";
$now = gmdate('Y-m-d H:i:s');
$db->beginTransaction();
try {
    $ids = [];
    for ($i = 0; $i < 52; ++$i) {
        $ids[] = $storage->open([
            'kind' => 'cron',
            'subject' => $tag . '-' . $i,
            'signal' => $i === 0 ? $literal : $tag . "ab!O'Brien",
        ], 'Retail', $now);
    }
    $storage->recover($ids[51], $now);
    if (!$storage->acknowledge($ids[1], 1, 'Reviewed', $now)
        || $storage->acknowledge($ids[1], 2, 'Duplicate', $now)
        || $storage->acknowledge($ids[51], 2, 'Recovered', $now)
    ) {
        throw new RuntimeException('Unexpected acknowledgement state.');
    }
    $page = $storage->history('all', $tag, 2);
    $first = $storage->history('unacknowledged', $literal, 1);
    if ($page['total'] !== 52 || array_column($page['rows'], 'incident_id') !== [$ids[0], $ids[51]]
        || array_column($first['rows'], 'incident_id') !== [$ids[0]]
        || $storage->history('acknowledged', $tag, 1)['total'] !== 1
        || $storage->history('recovered', $tag, 1)['total'] !== 1
    ) {
        throw new RuntimeException('Unexpected incident order, status or literal search result.');
    }
} finally {
    $db->rollBack();
}
if ($storage->history('all', $tag, 1)['total']) {
    throw new RuntimeException('Test incidents were not rolled back.');
}
fwrite(STDOUT, "Incident history, filters, acknowledgement and rollback passed.\n");
