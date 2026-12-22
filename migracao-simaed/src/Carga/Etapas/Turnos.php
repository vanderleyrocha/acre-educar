<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Etapa;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;

/**
 * Turnos (view integracao.turno) => pmieducar.turma_turno.
 *
 * Não cria turnos no i-Educar: liga cada turno do SIMAED a um turno que já
 * existe, pela tabela de equivalência em migracao-simaed.turnos. Turno sem
 * equivalente é rejeitado.
 */
final class Turnos implements Etapa
{
    public function nome(): string
    {
        return 'turnos';
    }

    public function entidade(): string
    {
        return 'turno';
    }

    public function view(): string
    {
        return 'turno';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());

        /** @var array<int, int> $equivalencias */
        $equivalencias = config('migracao-simaed.turnos', []);
        $existentes = DB::table('pmieducar.turma_turno')->pluck('id')->map(fn ($id) => (int) $id)->all();

        $linhas = DB::table(Staging::SCHEMA . '.' . $this->view())
            ->orderByRaw('turno_id::int')
            ->get(['turno_id', 'nome']);

        foreach ($linhas as $linha) {
            $carga->lida();

            $idSimaed = (int) $linha->turno_id;
            $destino = $equivalencias[$idSimaed] ?? null;

            if ($destino === null) {
                $carga->rejeitar($this->entidade(), $idSimaed, 'Turno sem equivalente no i-Educar: depende de decisão da SEE.', [
                    'nome' => $linha->nome,
                ]);

                continue;
            }

            if (!in_array($destino, $existentes, true)) {
                $carga->rejeitar($this->entidade(), $idSimaed, 'O turno de destino não existe em pmieducar.turma_turno.', [
                    'nome' => $linha->nome,
                    'turma_turno_id' => $destino,
                ]);

                continue;
            }

            $carga->gravar($this->entidade(), $idSimaed, $destino);
        }
    }
}
