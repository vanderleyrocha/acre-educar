<?php

namespace Acre\MigracaoSimaed;

use Acre\MigracaoSimaed\Console\CarregarCommand;
use Acre\MigracaoSimaed\Console\ConectaRetratoCommand;
use Acre\MigracaoSimaed\Console\ConferirCommand;
use Acre\MigracaoSimaed\Console\ConferirConectaCommand;
use Acre\MigracaoSimaed\Console\StagingCommand;
use Acre\MigracaoSimaed\Staging\CarregadorStaging;
use Illuminate\Support\ServiceProvider;

class MigracaoSimaedServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/migracao-simaed.php', 'migracao-simaed');

        $this->app->bind(CarregadorStaging::class, fn () => new CarregadorStaging(
            (int) config('migracao-simaed.tamanho_lote', 5000)
        ));
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

            $this->commands([
                StagingCommand::class,
                CarregarCommand::class,
                ConferirCommand::class,
                ConectaRetratoCommand::class,
                ConferirConectaCommand::class,
            ]);
        }
    }
}
