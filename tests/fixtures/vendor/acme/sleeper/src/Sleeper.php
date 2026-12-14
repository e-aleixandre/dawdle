<?php

declare(strict_types=1);

namespace Acme\Sleeper;

final class Sleeper
{
    public static function nap(): void
    {
        dawdle_tool_nap();
    }
}
