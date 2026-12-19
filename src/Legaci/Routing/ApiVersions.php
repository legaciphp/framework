<?php

namespace Legaci\Routing;

use Legaci\Config\Repository;
use LogicException;

/**
 * The API versions in config/app.php, oldest first. A version may say when
 * it was deprecated and when it goes away, as dates:
 *
 *     'versions' => [
 *         'v1' => ['deprecated' => '2026-12-01', 'sunset' => '2027-06-30'],
 *         'v2' => [],
 *     ],
 *
 * A plain list, ['v1', 'v2'], works too. With no versions, routes aren't
 * versioned.
 */
final class ApiVersions
{
    public function __construct(private Repository $config)
    {
    }

    /**
     * @return list<string>
     */
    public function all(): array
    {
        $versions = (array) $this->config->get('app.versions', []);

        return array_map('strval', array_is_list($versions) ? $versions : array_keys($versions));
    }

    public function latest(): ?string
    {
        $all = $this->all();

        return $all === [] ? null : end($all);
    }

    /**
     * The versions from $since to $until, both included; null means the
     * first or the last.
     *
     * @return list<string>
     */
    public function between(?string $since, ?string $until): array
    {
        $all = $this->all();
        $position = function (?string $version, int $default) use ($all): int {
            if ($version === null) {
                return $default;
            }

            $index = array_search($version, $all, true);

            return $index === false
                ? throw new LogicException("API version [$version] isn't in app.versions".($all === [] ? ', which is empty.' : ' ('.implode(', ', $all).').'))
                : $index;
        };

        return array_slice($all, $from = $position($since, 0), $position($until, count($all) - 1) - $from + 1);
    }

    /**
     * When $version was deprecated and when it goes away, as timestamps.
     *
     * @return array{deprecated: ?int, sunset: ?int}
     */
    public function lifecycle(string $version): array
    {
        $config = (array) ($this->config->get('app.versions')[$version] ?? []);
        $time = fn (?string $date) => $date === null ? null : (strtotime("$date UTC") ?: throw new LogicException("API version [$version] has a date that isn't one: [$date]."));

        return ['deprecated' => $time($config['deprecated'] ?? null), 'sunset' => $time($config['sunset'] ?? null)];
    }
}
