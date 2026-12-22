<?php

namespace Acre\MigracaoSimaed\Console;

use Acre\MigracaoSimaed\Conferencia\Conferencia;
use Illuminate\Console\Command;

class ConferirCommand extends Command
{
    protected $signature = 'acre:simaed:conferir';

    protected $description = 'Confere se cada linha da área intermediária foi gravada ou rejeitada com motivo';

    public function handle(Conferencia $conferencia): int
    {
        $linhas = $conferencia->executar();

        $this->table(
            ['Etapa', 'Área intermediária', 'De-para', 'Rejeições', 'Diferença'],
            array_map(fn (array $l) => [
                $l['etapa'],
                $l['staging'] ?? 'não carregada',
                $l['de_para'],
                $l['rejeicoes'],
                $l['diferenca'] ?? '-',
            ], $linhas)
        );

        $divergentes = array_filter($linhas, fn (array $l) => $l['diferenca'] !== null && $l['diferenca'] !== 0);

        return $divergentes === [] ? self::SUCCESS : self::FAILURE;
    }
}
