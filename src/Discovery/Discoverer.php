<?php

declare(strict_types=1);

namespace Keel\Discovery;

/**
 * Runs every registered discovery over the classes found in the configured directories.
 * With a cache file: in production the cache is used as is; in development it is reused
 * only while the scanned files are unchanged (paths, sizes and modification times).
 */
final class Discoverer
{
    /** @var array<class-string<DiscoveryInterface>, DiscoveryInterface> */
    private array $discoveries = [];

    /** @var array<class-string<DiscoveryInterface>, array<mixed>> */
    private array $initialResults = [];

    /**
     * @param list<string> $directories
     */
    public function __construct(
        private readonly array $directories,
        private readonly ?string $cacheFile = null,
        private readonly bool $checkFreshness = true,
        private readonly ClassScanner $scanner = new ClassScanner(),
    ) {}

    public function add(DiscoveryInterface $discovery): self
    {
        $this->discoveries[$discovery::class] = $discovery;
        unset($this->initialResults[$discovery::class]);

        return $this;
    }

    /**
     * @template T of DiscoveryInterface
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public function get(string $class): DiscoveryInterface
    {
        $discovery = $this->discoveries[$class] ?? throw new \LogicException(sprintf('Discovery "%s" is not registered', $class));
        if (!$discovery instanceof $class) {
            throw new \LogicException(sprintf('Discovery "%s" has an unexpected type', $class));
        }

        return $discovery;
    }

    /**
     * Fills every discovery, from cache when possible. Returns true when the cache was used.
     */
    public function run(): bool
    {
        $previous = $this->initialResults;
        foreach ($this->discoveries as $class => $discovery) {
            $this->initialResults[$class] ??= $discovery->result();
        }
        if ($this->cacheFile !== null && is_file($this->cacheFile)) {
            $cached = self::readCache($this->cacheFile);
            if ($cached !== null) {
                $fresh = true;
                if ($this->checkFreshness) {
                    // stat() only: no file is read unless something changed.
                    $stat = $this->scanner->stat($this->directories);
                    $fresh = $stat['files'] === $cached['files'] && $stat['mtime'] === $cached['mtime'] && $stat['fingerprint'] === ($cached['fingerprint'] ?? null);
                }

                if ($fresh && $this->restore($cached['results'])) {
                    return true;
                }
            }
        }

        $scan = $this->scanner->scan($this->directories);
        foreach ($previous as $class => $initial) {
            $this->discoveries[$class]->restore($initial);
        }
        foreach ($scan['classes'] as $class) {
            $reflection = self::reflect($class);
            if ($reflection === null) {
                continue;
            }
            foreach ($this->discoveries as $discovery) {
                $discovery->discover($reflection);
            }
        }

        if ($this->cacheFile !== null) {
            $this->writeCache($scan['files'], $scan['mtime'], $scan['fingerprint']);
        }

        return false;
    }

    /**
     * Loading a class may fail when its parent or an interface comes from a package that is not
     * installed; such a class cannot carry anything discoverable, so it is skipped.
     *
     * @return \ReflectionClass<object>|null
     */
    private static function reflect(string $class): ?\ReflectionClass
    {
        try {
            if (!class_exists($class) && !interface_exists($class) && !enum_exists($class)) {
                return null;
            }

            return new \ReflectionClass($class);
        } catch (\Throwable) {
            return null;
        }
    }

    public function clearCache(): void
    {
        if ($this->cacheFile !== null && is_file($this->cacheFile)) {
            unlink($this->cacheFile);
        }
    }

    /**
     * @param array<string, mixed> $results
     */
    private function restore(array $results): bool
    {
        $valid = [];
        foreach (array_keys($this->discoveries) as $class) {
            $result = $results[$class] ?? null;
            if (!is_array($result)) {
                return false;
            }
            $valid[$class] = $result;
        }
        foreach ($valid as $class => $result) {
            $this->discoveries[$class]->restore($result);
        }

        return true;
    }

    private function writeCache(int $files, int $mtime, string $fingerprint): void
    {
        assert($this->cacheFile !== null);
        $results = [];
        foreach ($this->discoveries as $class => $discovery) {
            $results[$class] = $discovery->result();
        }

        $directory = dirname($this->cacheFile);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Cannot create directory "%s"', $directory));
        }

        $source = "<?php\n\n// Generated by " . self::class . ". Do not edit.\n\nreturn "
            . var_export(['files' => $files, 'mtime' => $mtime, 'fingerprint' => $fingerprint, 'results' => $results], true) . ";\n";
        $temporary = $directory . '/.' . basename($this->cacheFile) . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (file_put_contents($temporary, $source) !== strlen($source) || !rename($temporary, $this->cacheFile)) {
            @unlink($temporary);
            throw new \RuntimeException(sprintf('Cannot write discovery cache "%s"', $this->cacheFile));
        }
    }

    /**
     * @return array{files: int, mtime: int, fingerprint?: string, results: array<string, mixed>}|null
     */
    private static function readCache(string $file): ?array
    {
        /** @var mixed $data */
        $data = require $file;
        if (!is_array($data) || !is_int($data['files'] ?? null) || !is_int($data['mtime'] ?? null) || !is_array($data['results'] ?? null)) {
            return null;
        }

        /** @var array{files: int, mtime: int, fingerprint?: string, results: array<string, mixed>} $data */
        return $data;
    }
}
