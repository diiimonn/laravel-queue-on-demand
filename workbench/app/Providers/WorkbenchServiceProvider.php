<?php

namespace Workbench\App\Providers;

use Illuminate\Support\ServiceProvider;

/**
 * Lets end-to-end tests pass any config to the subprocess as JSON.
 */
class WorkbenchServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $json = getenv('QOD_TEST_CONFIG');

        if (! is_string($json) || $json === '') {
            return;
        }

        foreach ((array) json_decode($json, true) as $key => $value) {
            $this->app['config']->set($key, $value);
        }
    }
}
