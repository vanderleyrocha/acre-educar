<?php

namespace Acre\MigracaoSimaed\Console;

use Acre\MigracaoSimaed\Conecta\ConferenciaConecta;
use Acre\MigracaoSimaed\Conecta\RelatorioConferencia;
use Illuminate\Console\Command;
use Throwable;

class ConferirConectaCommand extends Command
{
    protected $signature = 'acre:simaed:conferir-conecta
                            {ano : Ano letivo}
                            {--saida= : Arquivo Markdown para o relatório}';

    protected $description = 'Confere as matrículas carregadas no i-Educar contra o retrato do Conecta e a cópia do SIMAED';

    public function handle(ConferenciaConecta $conferencia): int
    {
        try {
            $resultado = $conferencia->executar((int) $this->argument('ano'));
        } catch (Throwable $exception) {
            $this->error(mb_strimwidth($exception->getMessage(), 0, 1000, '…'));

            return self::FAILURE;
        }

        $relatorio = RelatorioConferencia::markdown($resultado);

        if ($saida = $this->option('saida')) {
            file_put_contents($saida, $relatorio);
            $this->info("Relatório gravado em {$saida}");
        }

        $this->line($relatorio);

        return self::SUCCESS;
    }
}
