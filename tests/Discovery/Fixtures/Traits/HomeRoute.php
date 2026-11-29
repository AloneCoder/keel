<?php

declare(strict_types=1);

namespace Keel\Tests\Discovery\Fixtures\Traits;

use Keel\Routing\Attribute\Get;

trait HomeRoute
{
    #[Get('/home')]
    public function home(): string
    {
        return 'home';
    }
}
