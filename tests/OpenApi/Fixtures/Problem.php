<?php

declare(strict_types=1);

namespace Keel\Tests\OpenApi\Fixtures;

final readonly class Problem
{
    public function __construct(public mixed $detail) {}
}
