<?php

declare(strict_types=1);

// A vendor directory that is not a Composer package: the probe must not name it.
function dawdle_tool_nap(): void
{
    usleep(15_000);
}
