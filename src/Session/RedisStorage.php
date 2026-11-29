<?php

declare(strict_types=1);

namespace Keel\Session;

/**
 * Sessions in Redis as JSON with the ttl as the key's expiry: shared by every worker on every
 * host, expired by Redis itself. RedisProvider registers it for RedisConfig(use: ['sessions']).
 */
final class RedisStorage implements SessionStorageInterface, SessionExpiry
{
    public function __construct(private readonly \Redis $redis, private readonly string $prefix = 'keel:sess:') {}

    public function read(string $id): ?array
    {
        // A signed cookie need not hold an id (one from the cookie storage, say): no such session.
        if (!self::valid($id)) {
            return null;
        }
        $raw = $this->redis->get($this->key($id));
        if (!is_string($raw)) {
            return null;
        }
        $data = json_decode($raw, true);

        /** @var array<string, mixed>|null */
        return is_array($data) ? $data : null;
    }

    public function write(string $id, array $data, int $ttl): void
    {
        $payload = json_encode($data, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES);
        $key = $this->key($id);
        if ($ttl <= 0) {
            $this->redis->del($key);

            return;
        }
        if (!$this->redis->setex($key, $ttl, $payload)) {
            throw new \RuntimeException('Cannot write the session to Redis');
        }
    }

    public function destroy(string $id): void
    {
        if (self::valid($id)) {
            $this->redis->del($this->key($id));
        }
    }

    public function expiresAt(string $id): ?int
    {
        if (!self::valid($id)) {
            return null;
        }
        $ttl = $this->redis->ttl($this->key($id));

        return is_int($ttl) && $ttl >= 0 ? time() + $ttl : null;
    }

    private function key(string $id): string
    {
        if (!self::valid($id)) {
            throw new \InvalidArgumentException('Invalid session id');
        }

        return $this->prefix . $id;
    }

    private static function valid(string $id): bool
    {
        return preg_match('/^[a-f0-9]{40}$/D', $id) === 1;
    }
}
