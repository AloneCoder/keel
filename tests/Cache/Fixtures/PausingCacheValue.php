<?php

declare(strict_types=1);

namespace Keel\Tests\Cache\Fixtures;

final class PausingCacheValue
{
    public function __wakeup(): void
    {
        \Fiber::suspend();
    }
}
