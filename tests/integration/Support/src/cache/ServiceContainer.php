<?php

declare(strict_types=1);

namespace Dawdle\Tests\Support;

final class ServiceContainer
{
    public static function loadProxies(string $path): void
    {
        require $path; // site: proxy
    }
}
