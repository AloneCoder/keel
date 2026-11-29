<?php

declare(strict_types=1);

namespace Keel\Redis;

/**
 * Register one in config/redis.php and load RedisProvider to get a shared \Redis connection
 * (ext-redis), a "redis" health check and, per $use, Redis-backed sessions, rate-limit counters
 * and metrics. The cache uses it through CacheConfig(driver: 'redis').
 */
final readonly class RedisConfig
{
    public const array USES = ['sessions', 'counters', 'metrics'];

    /** @var list<string> */
    public array $use;

    /**
     * @param string       $prefix     key prefix shared by everything Keel stores (cache, sessions, counters, metrics)
     * @param bool         $persistent keep the connection across requests of a worker (pconnect)
     * @param list<string> $use        which Keel storages to put on Redis: "sessions", "counters", "metrics"
     */
    public function __construct(
        public string $host = '127.0.0.1',
        public int $port = 6379,
        #[\SensitiveParameter]
        public ?string $auth = null,
        public int $database = 0,
        public string $prefix = 'keel:',
        public float $timeout = 1.0,
        public bool $persistent = true,
        array $use = [],
        public ?string $username = null,
    ) {
        foreach ($use as $name) {
            if (!in_array($name, self::USES, true)) {
                throw new \InvalidArgumentException(sprintf('Unknown Redis use "%s": %s', $name, implode(', ', self::USES)));
            }
        }
        if ($port < 1 || $port > 65535 || $database < 0 || $timeout <= 0) {
            throw new \InvalidArgumentException('Redis needs a port of 1-65535, a database of 0 or more and a positive timeout');
        }
        if ($username !== null && $auth === null) {
            throw new \InvalidArgumentException('Redis ACL authentication needs a password');
        }
        $this->use = array_values(array_unique($use));
    }

    /**
     * From "redis://[user:]password@host:port/database".
     *
     * @param list<string> $use
     */
    public static function fromUrl(#[\SensitiveParameter] string $url, string $prefix = 'keel:', bool $persistent = true, array $use = []): self
    {
        $parts = parse_url($url);
        if ($parts === false || !in_array($parts['scheme'] ?? '', ['redis', 'rediss'], true) || !isset($parts['host'])) {
            throw new \InvalidArgumentException('Expected a redis:// or rediss:// URL with a host');
        }
        $path = $parts['path'] ?? '';
        if (preg_match('~^/?([0-9]*)$~D', $path, $match) !== 1) {
            throw new \InvalidArgumentException('Redis URL path must be a non-negative database number');
        }
        $digits = ltrim($match[1], '0');
        $database = $digits === '' ? 0 : filter_var($digits, \FILTER_VALIDATE_INT);
        if ($database === false) {
            throw new \InvalidArgumentException('Redis database number is too large');
        }
        $password = isset($parts['pass']) ? rawurldecode($parts['pass']) : (isset($parts['user']) ? rawurldecode($parts['user']) : null);
        $username = isset($parts['pass'], $parts['user']) && $parts['user'] !== '' ? rawurldecode($parts['user']) : null;
        $host = ($parts['scheme'] === 'rediss' ? 'tls://' : '') . $parts['host'];

        return new self($host, $parts['port'] ?? 6379, $password, $database, $prefix, persistent: $persistent, use: $use, username: $username);
    }
}
