<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

/**
 * Laravel's parallel runner boots the app in the ParaTest main process with this trait when it
 * exists. Loading tests/bootstrap.php first gives that process its own storage folder too, so its
 * per-token setup never races another run in the project's storage.
 */
trait CreatesApplication
{
    public function createApplication(): Application
    {
        require_once __DIR__.'/bootstrap.php';

        $app = require Application::inferBasePath().'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
