<?php

declare(strict_types=1);

namespace Keel\Http\Middleware;

use Keel\Http\Attribute\CacheControl;
use Keel\Routing\RouteMatch;

/**
 * Carries a route's cache policy back to the outer middleware that processes the final response.
 *
 * @internal
 */
final class HttpCacheContext
{
    public function __construct(public HttpCacheConfig $policy) {}

    public static function routePolicy(?RouteMatch $match): ?HttpCacheConfig
    {
        $option = $match?->route->option(CacheControl::KEY);

        return is_array($option) ? HttpCacheConfig::fromArray($option) : null;
    }
}
