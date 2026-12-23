<?php

namespace Acre\MigracaoSimaed\Console;

use Acre\MigracaoSimaed\Conecta\RetratoConecta;
use Illuminate\Console\Command;
use Throwable;

class ConectaRetratoCommand extends Command
{
    protected $signature = 'acre:conecta:retrato
                            {ano : Ano letivo}
                            {--env= : .env do Conecta (padrão: migracao-simaed.env_conecta)}';

    protected $description = 'Copia do Conecta as colunas de controle das matrículas de um ano, para a conferência';

    public function handle(RetratoConecta $retrato): int
    {
        $arquivo = $this->option('env') ?: config('migracao-simaed.env_conecta');

        if (!$arquivo) {
            $this->error('Informe o .env do Conecta com --env ou ACRE_CONECTA_ENV.');

            return self::INVALID;
        }

        try {
            $resultado = $retrato->copiar((int) $this->argument('ano'), $arquivo);
        } catch (Throwable $exception) {
            $this->error(mb_strimwidth($exception->getMessage(), 0, 1000, '…'));

            return self::FAILURE;
        }

        $this->info(sprintf(
            'conecta.matricula: %d matrícula(s) de %d copiada(s) do banco %s (dados até %s).',
            $resultado['linhas'],
            $this->argument('ano'),
            $resultado['banco'],
            $resultado['dados_ate'] ?? 'data desconhecida'
        ));

        return self::SUCCESS;
    }
}
