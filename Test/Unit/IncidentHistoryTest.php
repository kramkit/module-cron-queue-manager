<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use KramKit\CronQueueManager\Model\Incident\Storage;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\DB\Adapter\Pdo\Mysql;
use Magento\Framework\DB\Select;
use Magento\Framework\DB\Select\SelectRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class IncidentHistoryTest extends TestCase
{
    public function testFiltersBeforePagingAndAggregatesOnlyDeliveriesForTheSelectedIncidents(): void
    {
        $db = $this->connection();
        $where = [];
        $readCount = static function (Select $select) use (&$where) {
            self::assertSame(['fixture_kramkit_cron_incident'], array_keys($select->getPart(Select::FROM)));
            self::assertSame('COUNT(*)', (string)$select->getPart(Select::COLUMNS)[0][1]);
            self::assertNull($select->getPart(Select::LIMIT_COUNT));
            self::assertSame([], $select->getPart(Select::ORDER));
            $where = $select->getPart(Select::WHERE);
            self::assertSame('(recovered_at IS NOT NULL)', $where[0]);
            self::assertStringStartsWith('AND (', $where[1]);
            self::assertStringContainsString("LOWER(subject) LIKE LOWER('%Équipe!_!%!!''s%') ESCAPE '!'", $where[1]);
            self::assertStringContainsString("LOWER(`signal`) LIKE LOWER('%Équipe!_!%!!''s%') ESCAPE '!'", $where[1]);
            self::assertStringContainsString("LOWER(reason) LIKE LOWER('%Équipe!_!%!!''s%') ESCAPE '!'", $where[1]);
            return '102';
        };
        $db->expects(self::once())->method('fetchOne')->willReturnCallback($readCount);
        $readPage = static function (Select $select) use (&$where) {
            self::assertSame($where, $select->getPart(Select::WHERE));
            self::assertSame(50, $select->getPart(Select::LIMIT_COUNT));
            self::assertSame(100, $select->getPart(Select::LIMIT_OFFSET));
            self::assertSame('(recovered_at IS NOT NULL) ASC', (string)$select->getPart(Select::ORDER)[0]);
            self::assertSame(['incident_id', 'DESC'], $select->getPart(Select::ORDER)[1]);
            return [
                4 => ['incident_id' => '4', 'acknowledged_by' => '11'],
                2 => ['incident_id' => '2', 'acknowledged_by' => null],
            ];
        };
        $db->expects(self::once())->method('fetchAssoc')->willReturnCallback($readPage);
        $db->expects(self::once())->method('fetchAll')->willReturnCallback(static function (Select $select) {
            self::assertSame(['fixture_kramkit_cron_incident_outbox'], array_keys($select->getPart(Select::FROM)));
            self::assertSame(['(incident_id IN (4, 2))'], $select->getPart(Select::WHERE));
            self::assertSame(['incident_id', 'status'], $select->getPart(Select::GROUP));
            return [
                ['incident_id' => '4', 'status' => 'sent', 'total' => '2'],
                ['incident_id' => '4', 'status' => 'pending', 'total' => '1'],
            ];
        });

        self::assertSame([
            'rows' => [
                ['incident_id' => 4, 'acknowledged_by' => 11, 'deliveries' => ['sent' => 2, 'pending' => 1]],
                ['incident_id' => 2, 'acknowledged_by' => null, 'deliveries' => []],
            ],
            'total' => 102,
            'page' => 3,
            'pages' => 3,
        ], $this->storage($db)->history('recovered', "Équipe_%!'s", PHP_INT_MAX));
    }

    #[DataProvider('statuses')]
    public function testAppliesStatusCriteriaAndSkipsRowReadsWhenNoIncidentsMatch(string $status, array $where): void
    {
        $db = $this->connection();
        $db->expects(self::once())->method('fetchOne')->with(self::callback(
            static fn (Select $select): bool => $select->getPart(Select::WHERE) === $where
        ))->willReturn('0');
        $db->expects(self::never())->method('fetchAssoc');
        $db->expects(self::never())->method('fetchAll');

        self::assertSame(
            ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1],
            $this->storage($db)->history($status, '', 2)
        );
    }

    public static function statuses(): array
    {
        return [
            'all' => ['all', []],
            'open' => ['open', ['(recovered_at IS NULL)']],
            'open and awaiting acknowledgement' => [
                'unacknowledged', ['(recovered_at IS NULL AND acknowledged_at IS NULL)'],
            ],
            'open and acknowledged' => [
                'acknowledged', ['(recovered_at IS NULL AND acknowledged_at IS NOT NULL)'],
            ],
            'recovered' => ['recovered', ['(recovered_at IS NOT NULL)']],
            'unknown' => ['invalid', []],
        ];
    }

    public function testRecentKeepsTheFirstPageAndSkipsTheCountQuery(): void
    {
        $db = $this->connection();
        $db->expects(self::never())->method('fetchOne');
        $db->expects(self::once())->method('fetchAssoc')->willReturnCallback(static function (Select $select) {
            self::assertSame(50, $select->getPart(Select::LIMIT_COUNT));
            self::assertNull($select->getPart(Select::LIMIT_OFFSET));
            self::assertSame('(recovered_at IS NOT NULL) ASC', (string)$select->getPart(Select::ORDER)[0]);
            self::assertSame(['incident_id', 'DESC'], $select->getPart(Select::ORDER)[1]);
            return [];
        });
        $db->expects(self::never())->method('fetchAll');

        self::assertSame([], $this->storage($db)->recent());
    }

    public function testReadsOnlySignalKeysInBoundedQueries(): void
    {
        $db = $this->connection();
        $storage = $this->storage($db);
        $calls = [];
        $db->expects(self::exactly(2))->method('fetchAssoc')->willReturnCallback(
            static function (Select $select) use (&$calls) {
                $calls[] = $select->getPart(Select::WHERE);
                return ['state-' . count($calls) => ['streak' => count($calls)]];
            }
        );
        self::assertSame([], $storage->states([]));
        self::assertSame(
            ['state-1' => ['streak' => 1], 'state-2' => ['streak' => 2]],
            $storage->states(array_map('strval', range(1, 501)))
        );
        self::assertSame([
            ['(signal_key IN (' . implode(', ', range(1, 500)) . '))'],
            ['(signal_key IN (501))'],
        ], $calls);
    }

    private function connection(): Mysql&MockObject
    {
        $db = $this->getMockBuilder(Mysql::class)->disableOriginalConstructor()
            ->onlyMethods(['select', 'quote', 'fetchOne', 'fetchAssoc', 'fetchAll'])->getMock();
        $db->method('select')->willReturnCallback(static fn (): Select => new Select($db, new SelectRenderer([])));
        $db->method('quote')->willReturnCallback(static function (array|int|string $value): string {
            if (is_array($value)) {
                return implode(', ', $value);
            }
            return "'" . str_replace("'", "''", (string)$value) . "'";
        });
        return $db;
    }

    private function storage(Mysql $db): Storage
    {
        $resource = $this->createStub(ResourceConnection::class);
        $resource->method('getConnection')->willReturn($db);
        $resource->method('getTableName')->willReturnCallback(static fn (string $table): string => 'fixture_' . $table);
        return new Storage($resource);
    }
}
