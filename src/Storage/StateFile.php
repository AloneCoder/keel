<?php

declare(strict_types=1);

namespace Keel\Storage;

/**
 * Coordinates file cache and session replacements with expiry cleanup.
 *
 * @internal
 */
final class StateFile
{
    public static function publish(string $temporary, string $file): bool
    {
        return self::locked($file, \LOCK_SH, static fn(): bool => @rename($temporary, $file));
    }

    public static function removeIfUnchanged(string $file, string $contents): bool
    {
        return self::locked($file, \LOCK_EX, static fn(): bool => @file_get_contents($file) === $contents && @unlink($file));
    }

    /**
     * Each directory has one stable lock file. Writers share the lock for the rename only.
     * Expiry cleanup holds it exclusively while checking whether the entry still matches.
     *
     * @param \LOCK_SH|\LOCK_EX $mode
     * @param \Closure(): bool $operation
     */
    private static function locked(string $file, int $mode, \Closure $operation): bool
    {
        $lock = @fopen(dirname($file) . '/.keel-state.lock', 'c');
        if ($lock === false) {
            return false;
        }
        try {
            return flock($lock, $mode) && $operation();
        } finally {
            fclose($lock);
        }
    }
}
