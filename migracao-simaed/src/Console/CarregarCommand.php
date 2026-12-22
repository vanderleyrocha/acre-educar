<?php

namespace Acre\MigracaoSimaed\Console;

use Acre\MigracaoSimaed\Carga\ExecutorDeCarga;
use Acre\MigracaoSimaed\Carga\ResultadoCarga;
use Illuminate\Console\Command;
use InvalidArgumentException;

class CarregarCommand extends Command
{
    protected $signature = 'acre:simaed:carregar
                            {etapas?* : Etapas a rodar (padrão: todas, na ordem configurada)}';

    protected $description = 'Carrega no i-Educar os dados da área intermediária do SIMAED';

    public function handle(ExecutorDeCarga $executor): int
    {
        try {
            $resultados = $executor->executar($this->argument('etapas'));
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::INVALID;
        }

        $this->table(
            ['Carga', 'Etapa', 'Situação', 'Lidas', 'Gravadas', 'Rejeitadas', 'Mensagem'],
            array_map(fn (ResultadoCarga $r) => [
                $r->cargaId, $r->etapa, $r->status, $r->lidas, $r->gravadas, $r->rejeitadas, $r->mensagem,
            ], $resultados)
        );

        foreach ($resultados as $resultado) {
            if ($resultado->falhou()) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }
}
