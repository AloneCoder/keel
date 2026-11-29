<?php

declare(strict_types=1);

namespace Keel\Tests\OpenApi\Fixtures\Other;

use Keel\Http\Attribute\FromBody;
use Keel\Http\Attribute\FromCookie;
use Keel\Http\Attribute\FromHeader;
use Keel\OpenApi\Attribute\Response;
use Keel\Routing\Attribute\Get;
use Keel\Routing\Attribute\Post;
use Keel\Routing\Attribute\Prefix;
use Keel\Tests\OpenApi\Fixtures\Problem;

/**
 * Same short class name and method as Fixtures\TaskController::export(): the default operation
 * ids would collide.
 */
#[Prefix('/legacy')]
final class TaskController
{
    #[Get('/export')]
    public function export(): string
    {
        return '';
    }

    /** @param array<mixed> $rows */
    #[Post('/import')]
    #[Response(400, 'Row rejected', Problem::class)]
    public function import(#[FromBody] array $rows, #[FromHeader('X-Tenant')] int $tenant, #[FromCookie('ui_locale')] ?string $locale = null): void {}
}
