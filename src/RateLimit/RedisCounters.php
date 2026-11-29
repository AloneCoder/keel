<?php

declare(strict_types=1);

namespace Keel\RateLimit;

/**
 * Counters in Redis: one bucket for every worker on every host. INCR creates the key; the
 * first increment sets its expiry. Fails closed like ApcuCounters: when Redis cannot be
 * reached the result is PHP_INT_MAX and the limit reads as exhausted.
 */
final class RedisCounters implements ReadableCounters
{
    private const string INCREMENT = <<<'LUA'
        local count = redis.call('INCR', KEYS[1])
        if count == 1 or redis.call('TTL', KEYS[1]) == -1 then
            redis.call('EXPIRE', KEYS[1], ARGV[1])
        end
        return count
        LUA;

    public function __construct(private readonly \Redis $redis, private readonly string $prefix = 'keel:rl:') {}

    public function increment(string $key, int $ttl): int
    {
        $name = $this->prefix . $key;
        try {
            $value = $this->redis->eval(self::INCREMENT, [$name, max(1, $ttl)], 1);
        } catch (\RedisException) {
            return \PHP_INT_MAX;
        }

        return is_int($value) ? $value : \PHP_INT_MAX;
    }

    public function current(string $key): int
    {
        try {
            $value = $this->redis->get($this->prefix . $key);
        } catch (\RedisException) {
            return \PHP_INT_MAX;
        }

        return is_numeric($value) ? (int) $value : 0;
    }
}
