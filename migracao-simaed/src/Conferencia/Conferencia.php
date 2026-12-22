<?php

namespace Acre\MigracaoSimaed\Conferencia;

use Acre\MigracaoSimaed\Carga\DeParaSimaed;
use Acre\MigracaoSimaed\Carga\Etapa;
use Acre\MigracaoSimaed\Carga\ExecutorDeCarga;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;

/**
 * Conferência básica de cada etapa: toda linha da área intermediária precisa
 * terminar gravada (de-para) ou rejeitada com motivo.
 *
 * As conferências contra os snapshots do Conecta (matrículas por escola,
 * rendimento, turmas, fluxo) entram aqui quando as etapas de matrícula
 * existirem. Ver a seção 5.3 do plano.
 */
final class Conferencia
{
    public function __construct(
        private readonly ExecutorDeCarga $executor,
        private readonly DeParaSimaed $dePara,
    ) {}

    /**
     * @return list<array{etapa: string, staging: int|null, de_para: int, rejeicoes: int, diferenca: int|null}>
     */
    public function executar(): array
    {
        return array_map($this->conferirEtapa(...), $this->executor->etapas());
    }

    /**
     * @return array{etapa: string, staging: int|null, de_para: int, rejeicoes: int, diferenca: int|null}
     */
    private function conferirEtapa(Etapa $etapa): array
    {
        $staging = Staging::existe($etapa->view())
            ? DB::table(Staging::SCHEMA . '.' . $etapa->view())->count()
            : null;

        $dePara = $this->dePara->contar($etapa->entidade());

        $ultimaCarga = DB::table('acre.carga_simaed')
            ->where('etapa', $etapa->nome())
            ->where('status', ExecutorDeCarga::CONCLUIDA)
            ->max('id');

        $rejeicoes = $ultimaCarga === null
            ? 0
            : DB::table('acre.carga_rejeicao')->where('carga_id', $ultimaCarga)->count();

        return [
            'etapa' => $etapa->nome(),
            'staging' => $staging,
            'de_para' => $dePara,
            'rejeicoes' => $rejeicoes,
            'diferenca' => $staging === null ? null : $staging - $dePara - $rejeicoes,
        ];
    }
}
