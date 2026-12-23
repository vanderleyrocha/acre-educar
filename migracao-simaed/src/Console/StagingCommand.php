<?php

namespace Acre\MigracaoSimaed\Console;

use Acre\MigracaoSimaed\Staging\CarregadorStaging;
use Illuminate\Console\Command;
use Throwable;

class StagingCommand extends Command
{
    protected $signature = 'acre:simaed:staging
                            {views* : Views do SIMAED a carregar, por exemplo turno escola}
                            {--dir= : Pasta com os arquivos .cols e .dat (padrão: migracao-simaed.diretorio)}';

    protected $description = 'Carrega views exportadas do SIMAED na área intermediária (schema simaed)';

    public function handle(CarregadorStaging $carregador): int
    {
        $diretorio = rtrim($this->option('dir') ?: config('migracao-simaed.diretorio'), '/\\');
        $falhas = 0;

        foreach ($this->argument('views') as $view) {
            try {
                $linhas = $carregador->carregar($view, $diretorio);
                $this->info("simaed.{$view}: {$linhas} linha(s) carregada(s).");
            } catch (Throwable $exception) {
                $falhas++;
                $this->error("{$view}: " . mb_strimwidth($exception->getMessage(), 0, 1000, '…'));
            }
        }

        return $falhas === 0 ? self::SUCCESS : self::FAILURE;
    }
}
