<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Contexto;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Carga\PeriodosLetivos;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Anos letivos das escolas: um por escola e ano com turmas em simaed.turma
 * => pmieducar.escola_ano_letivo e pmieducar.ano_letivo_modulo.
 *
 * As datas dos módulos seguem a convenção de PeriodosLetivos. O ano fica
 * "finalizado" se todos os períodos dele estão encerrados no SIMAED; senão,
 * "em andamento".
 *
 * A chave no de-para é "escola:ano" do SIMAED, e o id do i-Educar é o de
 * pmieducar.escola_ano_letivo.
 */
final class AnosLetivos extends EtapaSimaed
{
    private const int EM_ANDAMENTO = 1;

    private const int FINALIZADO = 2;

    public function nome(): string
    {
        return 'anos_letivos';
    }

    public function entidade(): string
    {
        return 'ano_letivo';
    }

    public function view(): string
    {
        return 'turma';
    }

    public function origem(): Builder
    {
        return DB::query()->fromSub(
            parent::origem()->select('escola_id', 'ano_letivo')->distinct(),
            'escola_ano'
        );
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());
        Staging::exigir('periodo_letivo');

        $usuario = Contexto::usuario();
        $escolas = $carga->dePara()->mapa('escola');
        $periodos = new PeriodosLetivos;

        foreach ($this->origem()->orderByRaw('escola_id::int, ano_letivo::int')->get() as $linha) {
            $carga->lida();

            $chave = "{$linha->escola_id}:{$linha->ano_letivo}";
            $escola = $escolas[$linha->escola_id] ?? null;
            $ano = self::inteiro($linha->ano_letivo);

            if ($escola === null) {
                $carga->rejeitar($this->entidade(), $chave, 'Escola não carregada.');

                continue;
            }

            if ($ano === null || $periodos->principal($linha->escola_id, $linha->ano_letivo) === null) {
                $carga->rejeitar($this->entidade(), $chave, 'Turmas sem período letivo cadastrado.');

                continue;
            }

            $modulos = $periodos->modulosDaEscola($linha->escola_id, $linha->ano_letivo);
            $anoLetivo = $this->anoLetivo($escola, $ano, $this->andamento($linha->escola_id, $linha->ano_letivo), $usuario);

            $this->gravarModulos($anoLetivo, $escola, $ano, $modulos);

            $carga->gravar($this->entidade(), $chave, $anoLetivo);
        }
    }

    private function andamento(string $escolaId, string $ano): int
    {
        $abertos = DB::table('simaed.turma as t')
            ->join('simaed.periodo_letivo as p', 'p.periodo_id', '=', 't.periodo_id')
            ->where('t.escola_id', $escolaId)
            ->where('t.ano_letivo', $ano)
            ->whereRaw("coalesce(p.encerrado, '0') <> '1'")
            ->exists();

        return $abertos ? self::EM_ANDAMENTO : self::FINALIZADO;
    }

    private function anoLetivo(int $escola, int $ano, int $andamento, int $usuario): int
    {
        $existente = DB::table('pmieducar.escola_ano_letivo')->where('ref_cod_escola', $escola)->where('ano', $ano)->value('id');

        if ($existente !== null) {
            DB::table('pmieducar.escola_ano_letivo')->where('id', $existente)->update([
                'andamento' => $andamento,
                'ativo' => 1,
                'updated_at' => now(),
            ]);

            return (int) $existente;
        }

        return (int) DB::table('pmieducar.escola_ano_letivo')->insertGetId([
            'ref_cod_escola' => $escola,
            'ano' => $ano,
            'andamento' => $andamento,
            'ativo' => 1,
            'ref_usuario_cad' => $usuario,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Regrava os módulos do ano: são derivados do SIMAED a cada carga.
     *
     * @param  array{modulo: string, partes: list<array{inicio: string, fim: string, dias: int|null}>}  $modulos
     */
    private function gravarModulos(int $anoLetivo, int $escola, int $ano, array $modulos): void
    {
        $modulo = self::modulo($modulos['modulo']);

        DB::table('pmieducar.ano_letivo_modulo')->where('escola_ano_letivo_id', $anoLetivo)->delete();

        foreach ($modulos['partes'] as $indice => $parte) {
            DB::table('pmieducar.ano_letivo_modulo')->insert([
                'escola_ano_letivo_id' => $anoLetivo,
                'ref_ano' => $ano,
                'ref_ref_cod_escola' => $escola,
                'sequencial' => $indice + 1,
                'ref_cod_modulo' => $modulo,
                'data_inicio' => $parte['inicio'],
                'data_fim' => $parte['fim'],
                'dias_letivos' => $parte['dias'],
            ]);
        }
    }

    /**
     * Id do módulo (pmieducar.modulo) pelo nome, como "Bimestre".
     */
    public static function modulo(string $nome): int
    {
        $id = DB::table('pmieducar.modulo')
            ->where('ref_cod_instituicao', Contexto::instituicao())
            ->where('ativo', 1)
            ->whereRaw('lower(nm_tipo) = lower(?)', [$nome])
            ->value('cod_modulo');

        if ($id === null) {
            throw new RuntimeException("O módulo \"{$nome}\" não existe em pmieducar.modulo. Cadastre-o ou ajuste migracao-simaed.modulo_anual e modulo_semestral.");
        }

        return (int) $id;
    }
}
