<?php

declare(strict_types=1);

namespace Keel\Tests\App\Fixtures\Project\Src;

use Keel\Container\Definitions;
use Keel\Container\ServiceProvider;
use Keel\Event\EventDispatcher;
use Keel\Log\StreamLogger;

final class AppProvider implements ServiceProvider
{
    public function register(Definitions $definitions): void
    {
        $definitions->parameter('greeting.suffix', '!');
        $definitions->set(EventDispatcher::class);
        $definitions->set(StreamLogger::class);
    }
}
