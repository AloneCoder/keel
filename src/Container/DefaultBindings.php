<?php

declare(strict_types=1);

namespace Keel\Container;

/**
 * Framework defaults fill gaps in an application's definitions, aliases and prebuilt instances.
 *
 * @internal
 */
final class DefaultBindings
{
    public static function bound(Definitions $definitions, string $id): bool
    {
        return $definitions->definition($id) !== null || isset($definitions->aliases()[$id]) || isset($definitions->instances()[$id]);
    }

    public static function register(Definitions $definitions, string $class, string ...$interfaces): ?Definition
    {
        $target = $definitions->resolveAlias($class);
        $definition = $definitions->definition($target);
        if ($definition === null && $target === $class && !isset($definitions->instances()[$target])) {
            $definition = $definitions->set($class);
        }
        foreach ($interfaces as $interface) {
            if (self::bound($definitions, $interface)) {
                continue;
            }
            if ($definition !== null) {
                $definition->alias($interface);
            } else {
                $definitions->alias($interface, $class);
            }
        }

        return $definition;
    }
}
