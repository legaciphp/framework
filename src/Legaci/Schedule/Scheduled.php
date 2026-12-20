<?php

namespace Legaci\Schedule;

use Attribute;
use InvalidArgumentException;

/**
 * When an invokable task runs, in the app's timezone:
 *
 *     #[Scheduled(every: 'day', at: '03:00')]
 *     final class PruneOldExports
 *     {
 *         public function __invoke(Connection $db): void { ... }
 *     }
 *
 * $every is "minute", "hour", "day", "week" (Sundays), or "month" (the
 * 1st). $at is "HH:MM" for a day, week, or month, and ":MM" for an hour.
 * For anything else, give a cron expression instead, as in
 * #[Scheduled(cron: '*\/15 8-18 * * 1-5')].
 *
 * With eachTenant: true, the task runs once for every tenant, acting for
 * it, as Tenancy::run() does.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final class Scheduled
{
    public readonly Cron $cron;

    public function __construct(?string $every = null, ?string $at = null, ?string $cron = null, public bool $eachTenant = false)
    {
        $this->cron = new Cron(match (true) {
            $every !== null && $cron === null => $this->expression($every, $at),
            $cron !== null && $every === null && $at === null => $cron,
            default => throw new InvalidArgumentException('#[Scheduled] takes either every, with an optional at, or cron.'),
        });
    }

    private function expression(string $every, ?string $at): string
    {
        if ($at !== null && ! preg_match('/^(?:(\d{1,2}))?:(\d{2})$/', $at, $match)) {
            throw new InvalidArgumentException("#[Scheduled] at [$at] must be \"HH:MM\", or \":MM\" for every hour.");
        }

        $hour = isset($match[1]) && $match[1] !== '' ? (int) $match[1] : null;
        $minute = isset($match[2]) ? (int) $match[2] : 0;

        if (($every === 'minute' && $at !== null) || ($every === 'hour' && $hour !== null)) {
            throw new InvalidArgumentException("#[Scheduled] every $every takes ".($every === 'minute' ? 'no at.' : 'at as ":MM".'));
        }

        return match ($every) {
            'minute' => '* * * * *',
            'hour' => "$minute * * * *",
            'day' => "$minute ".($hour ?? 0).' * * *',
            'week' => "$minute ".($hour ?? 0).' * * 0',
            'month' => "$minute ".($hour ?? 0).' 1 * *',
            default => throw new InvalidArgumentException("#[Scheduled] every [$every] must be minute, hour, day, week, or month; use cron for anything else."),
        };
    }
}
