<?php

namespace Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Legaci\Schedule\Cron;
use Legaci\Schedule\Scheduled;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CronTest extends TestCase
{
    public static function times(): array
    {
        // 2026-12-20 is a Sunday, the 18th a Friday, and the 21st a Monday.
        return [
            'step, on' => ['*/15 * * * *', '2026-12-21 10:30', true],
            'step, off' => ['*/15 * * * *', '2026-12-21 10:31', false],
            'stepped range, odd hour' => ['0 9-17/2 * * 1-5', '2026-12-21 11:00', true],
            'stepped range, even hour' => ['0 9-17/2 * * 1-5', '2026-12-21 10:00', false],
            'weekday range, Saturday' => ['0 9-17/2 * * 1-5', '2026-12-19 11:00', false],
            'step from a value' => ['5/15 * * * *', '2026-12-21 10:50', true],
            'step from a value, before it' => ['5/15 * * * *', '2026-12-21 10:00', false],
            'list' => ['0,30 * * * *', '2026-12-21 10:30', true],
            'both days restricted, day of month' => ['0 0 13 * 5', '2026-12-13 00:00', true],
            'both days restricted, weekday' => ['0 0 13 * 5', '2026-12-18 00:00', true],
            'both days restricted, neither' => ['0 0 13 * 5', '2026-12-14 00:00', false],
            'only day of month restricted' => ['0 0 13 * *', '2026-12-18 00:00', false],
            'Sunday as 7' => ['0 0 * * 7', '2026-12-20 00:00', true],
            'Sunday as 0' => ['0 0 * * 0', '2026-12-20 00:00', true],
            'month' => ['0 0 1 1 *', '2026-12-01 00:00', false],
        ];
    }

    #[DataProvider('times')]
    public function test_is_due(string $expression, string $time, bool $due): void
    {
        $this->assertSame($due, (new Cron($expression))->isDue(new DateTimeImmutable($time)));
    }

    public static function nexts(): array
    {
        return [
            'same day, later' => ['0 3 * * *', '2026-12-20 02:59:30', '2026-12-20 03:00'],
            'strictly after a due minute' => ['0 3 * * *', '2026-12-20 03:00:00', '2026-12-21 03:00'],
            'next hour' => ['30 * * * *', '2026-12-21 10:31', '2026-12-21 11:30'],
            'into next year' => ['0 0 1 1 *', '2026-12-20 12:00', '2027-01-01 00:00'],
            'next leap day' => ['0 0 29 2 *', '2026-12-20 12:00', '2028-02-29 00:00'],
            'next weekday' => ['15 9 * * 1', '2026-12-20 12:00', '2026-12-21 09:15'],
        ];
    }

    #[DataProvider('nexts')]
    public function test_next(string $expression, string $from, string $next): void
    {
        $this->assertSame($next, (new Cron($expression))->next(new DateTimeImmutable($from))->format('Y-m-d H:i'));
    }

    public function test_invalid_expressions_are_rejected(): void
    {
        foreach (['60 * * * *', '* * *', '5-1 * * * *', '* * 0 * *', '*/0 * * * *', 'a * * * *', '0 0 30 2 *'] as $expression) {
            try {
                (new Cron($expression))->next(new DateTimeImmutable('2026-12-20'));
                $this->fail("[$expression] was accepted.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_scheduled_turns_every_and_at_into_cron(): void
    {
        $this->assertSame('* * * * *', (new Scheduled(every: 'minute'))->cron->expression);
        $this->assertSame('17 * * * *', (new Scheduled(every: 'hour', at: ':17'))->cron->expression);
        $this->assertSame('0 3 * * *', (new Scheduled(every: 'day', at: '03:00'))->cron->expression);
        $this->assertSame('30 6 * * 0', (new Scheduled(every: 'week', at: '06:30'))->cron->expression);
        $this->assertSame('0 0 1 * *', (new Scheduled(every: 'month'))->cron->expression);
        $this->assertSame('*/5 * * * 1-5', (new Scheduled(cron: '*/5 * * * 1-5'))->cron->expression);

        foreach ([fn () => new Scheduled(), fn () => new Scheduled(every: 'day', cron: '* * * * *'), fn () => new Scheduled(every: 'fortnight'), fn () => new Scheduled(every: 'hour', at: '03:00'), fn () => new Scheduled(every: 'day', at: '3pm')] as $make) {
            try {
                $make();
                $this->fail('An invalid #[Scheduled] was accepted.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
