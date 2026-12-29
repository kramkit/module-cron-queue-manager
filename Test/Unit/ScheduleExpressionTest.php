<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Test\Unit;

use DateTimeZone;
use KramKit\CronQueueManager\Model\Schedule\Expression;
use Magento\Cron\Model\Schedule;
use Magento\Cron\Model\ScheduleFactory;
use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ScheduleExpressionTest extends TestCase
{
    public function testPreviewSkipsNonexistentLocalMinuteDuringSpringTransition(): void
    {
        $expression = $this->expression();
        $slots = $expression->compile('30 2 * * *')['slots'];
        $times = $expression->upcoming($slots, new DateTimeZone('Europe/Amsterdam'), 1774656000);
        self::assertSame([
            '2026-03-28 01:30', '2026-03-30 00:30', '2026-03-31 00:30', '2026-04-01 00:30', '2026-04-02 00:30',
        ], array_map(static fn (int $timestamp): string => gmdate('Y-m-d H:i', $timestamp), $times));
    }

    public function testPreviewShowsBothLocalMinutesDuringAutumnTransition(): void
    {
        $expression = $this->expression();
        $slots = $expression->compile('30 2 * * *')['slots'];
        $times = $expression->upcoming($slots, new DateTimeZone('Europe/Amsterdam'), 1792886400);
        self::assertSame([
            '2026-10-25 00:30', '2026-10-25 01:30', '2026-10-26 01:30', '2026-10-27 01:30', '2026-10-28 01:30',
        ], array_map(static fn (int $timestamp): string => gmdate('Y-m-d H:i', $timestamp), $times));
    }

    public function testNativeDayFieldsAreCombinedWithAndAndSourceYearIsIgnored(): void
    {
        $expression = $this->expression();
        $schedule = $expression->compile('0 12 1 december monday 2099', true);
        self::assertSame('0 12 1 december monday', $schedule['expression']);
        $utc = new DateTimeZone('UTC');
        self::assertTrue($expression->matches($schedule['slots'], $utc, strtotime('2025-12-01 12:00 UTC')));
        self::assertFalse($expression->matches($schedule['slots'], $utc, strtotime('2025-12-08 12:00 UTC')));
        self::assertFalse($expression->matches($schedule['slots'], $utc, strtotime('2026-12-01 12:00 UTC')));
    }

    #[DataProvider('invalidExpressions')]
    public function testInvalidOverrideIsRejected(string $value): void
    {
        $this->expectException(LocalizedException::class);
        $this->expression()->compile($value);
    }

    public static function invalidExpressions(): array
    {
        return [
            ['60 * * * *'],
            ['*/0 * * * *'],
            ['30-15 * * * *'],
            ['* * * nope *'],
            ['0 12 * * * 2026'],
            ['* * * * *-1'],
        ];
    }

    private function expression(): Expression
    {
        $factory = $this->createStub(ScheduleFactory::class);
        $factory->method('create')->willReturn((new ReflectionClass(Schedule::class))->newInstanceWithoutConstructor());
        return new Expression($factory);
    }
}
