<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Contexto;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;

/**
 * Motivos de encerramento (view integracao.motivo_encerramento).
 *
 * Não cria registros por si: liga cada motivo do SIMAED a uma situação de
 * matrícula do i-Educar (de-para motivo_encerramento), que a etapa de
 * matrículas vai usar. Os motivos de abandono também ganham um tipo de
 * abandono em pmieducar.abandono_tipo (de-para abandono_tipo).
 */
final class MotivosEncerramento extends EtapaSimaed
{
    /**
     * Valor do de-para para "matrícula cancelada" (ativo = 0), que não é uma
     * situação do i-Educar.
     */
    public const int CANCELADA = 0;

    public const int ABANDONO = 6;

    public function nome(): string
    {
        return 'motivos_encerramento';
    }

    public function entidade(): string
    {
        return 'motivo_encerramento';
    }

    public function view(): string
    {
        return 'motivo_encerramento';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());

        /** @var array<int, int> $mapa */
        $mapa = config('migracao-simaed.motivos', []);
        $instituicao = Contexto::instituicao();
        $usuario = Contexto::usuario();

        foreach ($this->origem()->orderByRaw('motivo_id::int')->get() as $linha) {
            $carga->lida();

            $id = (int) $linha->motivo_id;
            $motivo = self::texto($linha->motivo);

            if (!array_key_exists($id, $mapa)) {
                $carga->rejeitar($this->entidade(), $id, 'Motivo sem equivalente definido no i-Educar: depende de decisão da SEE.', [
                    'motivo' => $motivo,
                    'situacao_censo' => self::inteiro($linha->situacao_censo_id),
                ]);

                continue;
            }

            $situacao = (int) $mapa[$id];

            if ($situacao === self::ABANDONO) {
                $carga->relacionar('abandono_tipo', $id, $this->tipoDeAbandono($motivo ?? "Motivo {$id} do SIMAED", $instituicao, $usuario));
            }

            $carga->gravar($this->entidade(), $id, $situacao);
        }
    }

    private function tipoDeAbandono(string $nome, int $instituicao, int $usuario): int
    {
        $existente = DB::table('pmieducar.abandono_tipo')
            ->where('ref_cod_instituicao', $instituicao)
            ->where('ativo', 1)
            ->whereRaw('lower(nome) = lower(?)', [$nome])
            ->value('cod_abandono_tipo');

        if ($existente !== null) {
            return (int) $existente;
        }

        return (int) DB::table('pmieducar.abandono_tipo')->insertGetId([
            'ref_cod_instituicao' => $instituicao,
            'ref_usuario_cad' => $usuario,
            'nome' => $nome,
            'data_cadastro' => now(),
            'ativo' => 1,
        ], 'cod_abandono_tipo');
    }
}
