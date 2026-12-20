<?php

namespace Legaci\Redis;

use LogicException;
use Redis as Client;

/**
 * The app's Redis connection, made with the phpredis extension on first
 * use, from config/redis.php:
 *
 *     'url' => 'redis://:password@127.0.0.1:6379/0',   // rediss:// for TLS
 *     'prefix' => 'myapp:',
 *
 * Every key the cache and queue use starts with the prefix, so several
 * apps can share one Redis. A worker keeps the connection across requests
 * and jobs, and reconnects when Redis dropped it.
 */
final class Redis
{
    private ?Client $client = null;

    /**
     * @param  array{url?: string, prefix?: string, timeout?: float}  $config
     */
    public function __construct(private array $config = [])
    {
    }

    public function client(): Client
    {
        if ($this->client !== null && $this->client->isConnected()) {
            return $this->client;
        }

        if (! extension_loaded('redis')) {
            throw new LogicException('Redis needs the phpredis extension; install it with `pecl install redis`, or your package manager\'s php-redis.');
        }

        $url = $this->config['url'] ?? 'redis://127.0.0.1:6379';
        $parts = parse_url($url);

        if ($parts === false || ! in_array($parts['scheme'] ?? '', ['redis', 'rediss'], true) || ! isset($parts['host'])) {
            throw new LogicException("Redis URL [$url] must look like redis://host:6379, or rediss:// for TLS.");
        }

        $client = new Client();
        $host = ($parts['scheme'] === 'rediss' ? 'tls://' : '').$parts['host'];
        $client->connect($host, $parts['port'] ?? 6379, (float) ($this->config['timeout'] ?? 2.0));

        if (isset($parts['pass'])) {
            $password = urldecode($parts['pass']);
            $client->auth(isset($parts['user']) && $parts['user'] !== '' ? [urldecode($parts['user']), $password] : $password);
        }

        if (($database = (int) ltrim($parts['path'] ?? '', '/')) !== 0) {
            $client->select($database);
        }

        $client->setOption(Client::OPT_PREFIX, (string) ($this->config['prefix'] ?? 'legaci:'));

        return $this->client = $client;
    }
}
