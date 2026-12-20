<?php

namespace Legaci\Schedule;

use DateTimeImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * A five-field cron expression: minute, hour, day of month, month, and day
 * of week (0 or 7 is Sunday). Each field takes *, a number, a range such
 * as 1-5, a step such as *\/15 or 8-18/2, or a list of those, as in "0,30".
 * As in cron, when both days are restricted, a time matches either one.
 */
final class Cron
{
    private const FIELDS = [['minute', 0, 59], ['hour', 0, 23], ['day of month', 1, 31], ['month', 1, 12], ['day of week', 0, 7]];

    /** @var array<int, array<int, true>> The values each field allows, by field */
    private array $allowed = [];

    /** @var array<int, bool> Whether each field is restricted, rather than *, by field */
    private array $restricted = [];

    public function __construct(public readonly string $expression)
    {
        $fields = preg_split('/\s+/', trim($expression)) ?: [];

        if (count($fields) !== 5) {
            throw new InvalidArgumentException("Cron expression [$expression] needs 5 fields: minute, hour, day of month, month, and day of week.");
        }

        foreach ($fields as $i => $field) {
            [$name, $min, $max] = self::FIELDS[$i];
            $this->allowed[$i] = $this->parse($field, $name, $min, $max);
            $this->restricted[$i] = ! str_starts_with($field, '*');
        }

        // Sunday is 0 or 7.
        if (isset($this->allowed[4][7])) {
            $this->allowed[4][0] = true;
        }
    }

    public function isDue(DateTimeInterface $time): bool
    {
        [$minute, $hour, $day, $month, $weekday] = array_map('intval', explode(' ', $time->format('i G j n w')));

        if (! isset($this->allowed[0][$minute], $this->allowed[1][$hour], $this->allowed[3][$month])) {
            return false;
        }

        $dayMatches = isset($this->allowed[2][$day]);
        $weekdayMatches = isset($this->allowed[4][$weekday]);

        return $this->restricted[2] && $this->restricted[4] ? $dayMatches || $weekdayMatches : $dayMatches && $weekdayMatches;
    }

    /**
     * The first minute after $time that the expression matches.
     */
    public function next(DateTimeInterface $time): DateTimeImmutable
    {
        $next = DateTimeImmutable::createFromInterface($time)->setTime((int) $time->format('G'), (int) $time->format('i'))->modify('+1 minute');

        // Skip whole days and hours that can't match, then minutes; eight years covers 29 February on a given weekday.
        for ($limit = $next->modify('+8 years'); $next < $limit;) {
            if (! $this->dayMatches($next)) {
                $next = $next->modify('tomorrow');
            } elseif (! isset($this->allowed[1][(int) $next->format('G')])) {
                $next = $next->setTime((int) $next->format('G'), 0)->modify('+1 hour');
            } elseif (! isset($this->allowed[0][(int) $next->format('i')])) {
                $next = $next->modify('+1 minute');
            } else {
                return $next;
            }
        }

        throw new InvalidArgumentException("Cron expression [{$this->expression}] never matches.");
    }

    private function dayMatches(DateTimeInterface $time): bool
    {
        return $this->isDue(DateTimeImmutable::createFromInterface($time)->setTime((int) array_key_first($this->allowed[1]), (int) array_key_first($this->allowed[0])));
    }

    /**
     * @return array<int, true>
     */
    private function parse(string $field, string $name, int $min, int $max): array
    {
        $allowed = [];

        foreach (explode(',', $field) as $part) {
            if (! preg_match('/^(\*|(\d+)(?:-(\d+))?)(?:\/(\d+))?$/', $part, $match)) {
                throw new InvalidArgumentException("Cron expression [{$this->expression}] has an invalid $name: [$part].");
            }

            [$value, $end, $step] = [$match[2] ?? '', $match[3] ?? '', $match[4] ?? ''];

            [$from, $to] = match (true) {
                $match[1] === '*' => [$min, $max],
                $end !== '' => [(int) $value, (int) $end],
                // A single value with a step, such as 5/15, runs from it to the end of the field.
                $step !== '' => [(int) $value, $max],
                default => [(int) $value, (int) $value],
            };
            $step = $step === '' ? 1 : (int) $step;

            if ($from < $min || $to > $max || $from > $to || $step < 1) {
                throw new InvalidArgumentException("Cron expression [{$this->expression}] has a $name out of range: [$part] (allowed $min-$max).");
            }

            for ($value = $from; $value <= $to; $value += $step) {
                $allowed[$value] = true;
            }
        }

        ksort($allowed);

        return $allowed;
    }
}
