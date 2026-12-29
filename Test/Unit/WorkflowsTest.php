<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Api\CompletionEvidenceInterface;
use KramKit\CronQueueManager\Model\Incident\Policy;
use KramKit\CronQueueManager\Model\Workflows;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ResourceConnection;
use PHPUnit\Framework\TestCase;

class WorkflowsTest extends TestCase
{
    public function testCompletionRequiresIndependentEvidenceAndAnExactScope(): void
    {
        $config = $this->createStub(DeploymentConfig::class);
        $config->method('get')->willReturn([
            'exports' => [
                'owner' => 'Operations', 'scope' => 'Madrid · 東京', 'connection' => 'db', 'deadline_minutes' => 5
            ],
            'index' => ['subject' => 'custom_index']
        ]);
        $verified = $this->createMock(CompletionEvidenceInterface::class);
        $verified->expects(self::once())->method('latest')
            ->with('exports', 'queue', 'export', 'db', 'Madrid · 東京')->willReturn(1800000000);
        $future = $this->createStub(CompletionEvidenceInterface::class);
        $future->method('latest')->willReturn(1800000999);
        $unavailable = $this->createStub(CompletionEvidenceInterface::class);
        $unavailable->method('latest')->willThrowException(new \RuntimeException('Unavailable'));
        $model = new Workflows(
            $config,
            $this->createStub(ResourceConnection::class),
            $this->createStub(Policy::class),
            ['exports' => $verified, 'prices' => $future, 'bulk' => $unavailable]
        );
        $rows = array_column($model->rows([
            'observed_at' => gmdate('Y-m-d H:i:s', 1800000301),
            'cron' => ['jobs' => [[
                'code' => 'sales_send_order_emails', 'groups' => ['default'], 'last_success' => '2026-09-15 00:00:00'
            ]]],
            'queues' => ['queues' => []]
        ]), null, 'id');
        self::assertCount(6, $rows);
        self::assertSame(gmdate('Y-m-d H:i:s', 1800000000), $rows['exports']['completed_at']);
        self::assertTrue($rows['exports']['late']);
        self::assertSame('Operations', $rows['exports']['owner']);
        foreach (['email', 'prices', 'bulk', 'inventory', 'index'] as $id) {
            self::assertNull($rows[$id]['completed_at']);
            self::assertNull($rows[$id]['late']);
        }
    }
}
