<?php
declare(strict_types=1);

namespace KramKit\CronQueueManager\Model\Schedule;

use DateTimeImmutable;
use DateTimeZone;
use Magento\Cron\Model\ScheduleFactory;
use Magento\Framework\Exception\LocalizedException;

class Expression
{
    private const LIMITS = [
        [0, 59, ''],
        [0, 23, ''],
        [1, 31, ''],
        [1, 12, 'jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|jun(?:e)?|jul(?:y)?|aug(?:ust)?'
            . '|sep(?:tember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?'],
        [0, 6, 'sun(?:day)?|mon(?:day)?|tue(?:sday)?|wed(?:nesday)?|thu(?:rsday)?|fri(?:day)?|sat(?:urday)?'],
    ];
    private const HORIZON_YEARS = 200;

    /**
     * @param ScheduleFactory $factory
     */
    public function __construct(private readonly ScheduleFactory $factory)
    {
    }

    /**
     * Compile every field using Magento's matcher so previews preserve its AND and step semantics.
     *
     * @param string $expression
     * @param bool $nativeSource Allow Magento's optional unused sixth field.
     * @return array{expression: string, slots: array}
     * @throws LocalizedException
     */
    public function compile(string $expression, bool $nativeSource = false): array
    {
        $fields = preg_split('/\s+/', trim($expression), -1, PREG_SPLIT_NO_EMPTY);
        if (strlen($expression) > 255 || !$fields
            || (count($fields) !== 5 && !($nativeSource && count($fields) === 6))
        ) {
            throw new LocalizedException(__('Enter a cron expression with five fields.'));
        }

        $fields = array_slice($fields, 0, 5);
        $matcher = $this->factory->create();
        $slots = [];
        foreach (self::LIMITS as $index => [$min, $max, $names]) {
            $field = strtolower($fields[$index]);
            $token = $names === '' ? '[0-9]{1,2}' : '[0-9]{1,2}|' . $names;
            $this->validateField($field, $token, $min, $max, $matcher);
            $slots[$index] = [];
            for ($number = $min; $number <= $max; $number++) {
                if ($matcher->matchCronExpression($field, $number)) {
                    $slots[$index][$number] = true;
                }
            }
            $fields[$index] = $field;
        }
        return ['expression' => implode(' ', $fields), 'slots' => $slots];
    }

    /**
     * Validate the supported field grammar before calling the native matcher.
     *
     * @param string $field
     * @param string $token
     * @param int $min
     * @param int $max
     * @param \Magento\Cron\Model\Schedule $matcher
     * @return void
     * @throws LocalizedException
     */
    private function validateField(
        string $field,
        string $token,
        int $min,
        int $max,
        \Magento\Cron\Model\Schedule $matcher
    ): void {
        foreach (explode(',', $field) as $term) {
            if (preg_match('~\A(\*|' . $token . ')(?:-(' . $token . '))?(?:/([0-9]{1,2}))?\z~', $term, $parts)
                !== 1 || (isset($parts[3]) && (int) $parts[3] === 0)
            ) {
                throw new LocalizedException(__('A cron field contains an unsupported value.'));
            }
            $start = $parts[1] === '*' ? $min : (int) $matcher->getNumeric($parts[1]);
            $end = ($parts[2] ?? '') === '' ? $start : (int) $matcher->getNumeric($parts[2]);
            if ($start < $min || $end > $max || $start > $end) {
                throw new LocalizedException(__('A cron field contains an out-of-range value or reversed range.'));
            }
            if ($parts[1] === '*' && ($parts[2] ?? '') !== '') {
                throw new LocalizedException(__('Use a range with an explicit start and end.'));
            }
        }
    }

    /**
     * Test a UTC timestamp against a compiled expression in the scheduler timezone.
     *
     * @param array $slots
     * @param DateTimeZone $timezone
     * @param int $time
     * @return bool
     */
    public function matches(array $slots, DateTimeZone $timezone, int $time): bool
    {
        $local = (new DateTimeImmutable('@' . $time))->setTimezone($timezone);
        return isset(
            $slots[0][(int) $local->format('i')],
            $slots[1][(int) $local->format('G')],
            $slots[2][(int) $local->format('j')],
            $slots[3][(int) $local->format('n')],
            $slots[4][(int) $local->format('w')]
        );
    }

    /**
     * Return the next five UTC times, including both instances of a repeated local minute.
     *
     * @param array $slots
     * @param DateTimeZone $timezone
     * @param int $now
     * @return list<int>
     */
    public function upcoming(array $slots, DateTimeZone $timezone, int $now): array
    {
        $localDay = (new DateTimeImmutable('@' . $now))->setTimezone($timezone)->format('Y-m-d');
        $day = new DateTimeImmutable($localDay, new DateTimeZone('UTC'));
        $end = $day->modify('+' . self::HORIZON_YEARS . ' years');
        $result = [];
        for (; $day < $end; $day = $day->modify('+1 day')) {
            if (!isset(
                $slots[2][(int) $day->format('j')],
                $slots[3][(int) $day->format('n')],
                $slots[4][(int) $day->format('w')]
            )) {
                continue;
            }

            foreach ($this->timesOnDay($day->getTimestamp(), $slots, $timezone, $now) as $time) {
                $result[] = $time;
                if (count($result) === 5) {
                    return $result;
                }
            }
        }
        return $result;
    }

    /**
     * Interpret a wall-clock day under each applicable offset and discard DST gaps.
     *
     * @param int $day
     * @param array $slots
     * @param DateTimeZone $timezone
     * @param int $now
     * @return list<int>
     */
    private function timesOnDay(int $day, array $slots, DateTimeZone $timezone, int $now): array
    {
        $transitions = $timezone->getTransitions($day - 86400, $day + 172800);
        $offsets = $transitions === false
            ? [$timezone->getOffset(new DateTimeImmutable('@' . $day))]
            : array_unique(array_column($transitions, 'offset'));
        $times = [];
        foreach ($offsets as $offset) {
            foreach (array_keys($slots[1]) as $hour) {
                foreach (array_keys($slots[0]) as $minute) {
                    $wall = $day + $hour * 3600 + $minute * 60;
                    $utc = $wall - $offset;
                    if ($utc > $now && $timezone->getOffset(new DateTimeImmutable('@' . $utc)) === $offset) {
                        $times[$utc] = $utc;
                    }
                }
            }
        }
        sort($times, SORT_NUMERIC);
        return $times;
    }
}
