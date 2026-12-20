<?php

namespace Legaci\Config;

use ArrayAccess;

/**
 * Configuration values loaded from config/*.php, read with dot notation:
 * config('app.name') reads the "name" key of config/app.php.
 *
 * @implements ArrayAccess<string, mixed>
 */
class Repository implements ArrayAccess
{
    public function __construct(protected array $items = [])
    {
    }

    public function has(string $key): bool
    {
        $marker = new \stdClass();

        return $this->get($key, $marker) !== $marker;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $value = $this->items;

        foreach (explode('.', $key) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return $default instanceof \Closure ? $default() : $default;
            }

            $value = $value[$segment];
        }

        return $value;
    }

    public function set(string|array $key, mixed $value = null): void
    {
        foreach (is_array($key) ? $key : [$key => $value] as $path => $item) {
            $target = &$this->items;

            foreach (explode('.', $path) as $segment) {
                if (! isset($target[$segment]) || ! is_array($target[$segment])) {
                    $target[$segment] = [];
                }

                $target = &$target[$segment];
            }

            $target = $item;
            unset($target);
        }
    }

    /**
     * Replace every value at once.
     */
    public function replace(array $items): void
    {
        $this->items = $items;
    }

    public function all(): array
    {
        return $this->items;
    }

    public function offsetExists(mixed $offset): bool
    {
        return $this->has($offset);
    }

    public function offsetGet(mixed $offset): mixed
    {
        return $this->get($offset);
    }

    /**
     * @param  string  $offset
     */
    public function offsetSet(mixed $offset, mixed $value): void
    {
        $this->set($offset, $value);
    }

    public function offsetUnset(mixed $offset): void
    {
        $this->set($offset, null);
    }
}
