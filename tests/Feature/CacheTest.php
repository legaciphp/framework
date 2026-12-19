<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Legaci\Cache\ArrayStore;
use Legaci\Cache\Cache;
use Legaci\Cache\DatabaseStore;
use Legaci\Cache\Store;
use Legaci\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CacheTest extends TestCase
{
    public static function stores(): array
    {
        return [
            'array' => [fn () => new ArrayStore()],
            'database' => [function () {
                $db = new Connection(['driver' => 'sqlite', 'database' => ':memory:']);
                $db->execute('create table cache_entries (name varchar(255) primary key, value text not null, expires_at integer)');

                return new DatabaseStore($db);
            }],
        ];
    }

    #[DataProvider('stores')]
    public function test_values_are_kept_until_they_expire_or_are_forgotten(callable $store): void
    {
        $cache = new Cache($store());
        $date = new DateTimeImmutable('2026-12-19 10:30:00');

        $cache->put('rates', ['eur' => 1.17, 'on' => $date], 60);
        $cache->put('stale', 'old', 0);
        $cache->put('forever', 0);

        $this->assertEquals(['eur' => 1.17, 'on' => $date], $cache->get('rates'));
        $this->assertSame('fallback', $cache->get('stale', 'fallback'), 'A value expires when its time is up.');
        $this->assertSame(0, $cache->get('forever', 'fallback'), 'A falsy value is still a value.');

        $cache->put('rates', 'replaced', 60);
        $this->assertSame('replaced', $cache->get('rates'));

        $cache->forget('rates');
        $this->assertFalse($cache->has('rates'));

        $calls = 0;
        $compute = function () use (&$calls) {
            return ++$calls;
        };
        $this->assertSame([1, 1], [$cache->remember('computed', 60, $compute), $cache->remember('computed', 60, $compute)]);
    }

    #[DataProvider('stores')]
    public function test_counters_count_within_their_window_then_start_again(callable $store): void
    {
        $cache = new Cache($store());

        $this->assertSame([1, 2, 3], [$cache->increment('hits', 60), $cache->increment('hits', 60), $cache->increment('hits', 60)]);
        $this->assertSame(3, $cache->get('hits'));

        // A window of 0 seconds is over at once, so each hit starts a new one.
        $this->assertSame([1, 1], [$cache->increment('burst', 0), $cache->increment('burst', 0)]);

        $cache->put('hits', 10, 0);
        $this->assertSame(1, $cache->increment('hits', 60), 'An expired counter starts again.');
    }
}
