<?php

namespace Acre\CompatRelatorios;

use Illuminate\Support\ServiceProvider;

class CompatRelatoriosServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        }
    }
}
