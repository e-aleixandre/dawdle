<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;

// Laravel's parallel workers resolve the application from this conventional file.
return Application::configure(basePath: dirname(__DIR__))->withExceptions()->create();
