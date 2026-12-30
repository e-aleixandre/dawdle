<?php

declare(strict_types=1);

namespace Acme\Sleeper;

final class Sleeper
{
    public static function nap(): void
    {
        dawdle_tool_nap();
    }

    public static function collect(): int
    {
        return gc_collect_cycles();
    }

    /** Sleep below more vendor frames than Dawdle walks to find the caller. */
    public static function deep(int $frames): void
    {
        $frames > 0 ? self::deep($frames - 1) : dawdle_tool_nap();
    }
}
