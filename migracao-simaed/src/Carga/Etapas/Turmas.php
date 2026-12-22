<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Contexto;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Carga\Ofertas;
use Acre\MigracaoSimaed\Carga\PeriodosLetivos;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Turmas (views integracao.turma e turma_etapa) => pmieducar.turma,
 * pmieducar.turma_serie e pmieducar.turma_modulo.
 *
 * - A série principal é a etapa do SIMAED de menor ordem no curso. Com mais
 *   de uma etapa, a turma é multisseriada e todas as séries vão para
 *   turma_serie.
 * - Curso em que a maioria das turmas está em período diferente do período
 *   principal da escola (a EJA semestral) fica "fora do padrão do ano
 *   escolar" (curso.padrao_ano_escolar = 0). Nesses cursos, toda turma ganha
 *   os próprios módulos em turma_modulo, a partir do período dela.
 * - A oferta da série na escola (escola_serie e escola_curso) é garantida
 *   com o ano da turma, porque o i-Educar a exige para gravar a turma.
 * - O tipo de atendimento segue o Censo; os códigos 2 e 3 do SIMAED
 *   (HIPÓTESE: unidade socioeducativa e prisional, como no layout antigo do
 *   Censo) vão para o local de funcionamento diferenciado.
 *
 * Ainda não carrega docentes, itinerário nem código INEP da turma (vazio no
 * SIMAED de 2022 em diante).
 */
final class Turmas extends EtapaSimaed
{
    private const array DIAS = [
        'domingo' => 1, 'segunda' => 2, 'terca' => 3, 'quarta' => 4,
        'quinta' => 5, 'sexta' => 6, 'sabado' => 7,
    ];

    public function nome(): string
    {
        return 'turmas';
    }

    public function entidade(): string
    {
        return 'turma';
    }

    public function view(): string
    {
        return 'turma';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());
        Staging::exigir('turma_etapa');
        Staging::exigir('periodo_letivo');

        $instituicao = Contexto::instituicao();
        $usuario = Contexto::usuario();
        $dePara = $carga->dePara();
        $escolas = $dePara->mapa('escola');
        $turnos = $dePara->mapa('turno');
        $etapas = $dePara->mapa('etapa');
        $series = DB::table('pmieducar.serie')->whereIn('cod_serie', array_values($etapas))
            ->get(['cod_serie', 'ref_cod_curso', 'etapa_curso', 'etapa_educacenso'])->keyBy('cod_serie');
        $etapasPorTurma = DB::table('simaed.turma_etapa')->get(['turma_id', 'etapa_id'])->groupBy('turma_id');
        $tipoTurma = $this->tipoDeTurma($instituicao);
        $periodos = new PeriodosLetivos;

        /** @var array<int, list<array{turma: int, periodo: object, propria: bool}>> $turmasPorCurso */
        $turmasPorCurso = [];

        foreach ($this->origem()->orderByRaw('turma_id::int')->get() as $linha) {
            $carga->lida();

            $id = (int) $linha->turma_id;
            $escola = $escolas[$linha->escola_id] ?? null;
            $seriesDaTurma = collect($etapasPorTurma[$linha->turma_id] ?? [])
                ->map(fn ($e) => $series[$etapas[$e->etapa_id] ?? 0] ?? null)
                ->filter()
                ->sortBy('etapa_curso')
                ->values();
            $periodo = $periodos->periodo((string) $linha->periodo_id);

            $motivo = match (true) {
                $escola === null => 'Escola não carregada.',
                !isset($etapasPorTurma[$linha->turma_id]) => 'Turma sem etapa de ensino no SIMAED.',
                $seriesDaTurma->isEmpty() => 'Nenhuma etapa da turma foi carregada.',
                $periodo === null => 'Turma sem período letivo cadastrado.',
                default => null,
            };

            if ($motivo !== null) {
                $carga->rejeitar($this->entidade(), $id, $motivo, ['ano' => self::inteiro($linha->ano_letivo)]);

                continue;
            }

            // A turma exige a oferta da série na escola (chave estrangeira).
            foreach ($seriesDaTurma as $serie) {
                Ofertas::garantir($escola, (int) $serie->cod_serie, (int) $serie->ref_cod_curso, [(int) $linha->ano_letivo], $usuario);
            }

            $principal = $seriesDaTurma->first();
            $turma = $this->gravarTurma($linha, $dePara->buscar($this->entidade(), $id), $escola, $principal, $seriesDaTurma->count() > 1, $turnos, $tipoTurma, $instituicao, $usuario);

            $this->gravarSeries($turma, $escola, $seriesDaTurma->count() > 1 ? $seriesDaTurma->pluck('cod_serie')->all() : []);

            $principalDaEscola = $periodos->principal($linha->escola_id, $linha->ano_letivo);
            $turmasPorCurso[(int) $principal->ref_cod_curso][] = [
                'turma' => $turma,
                'periodo' => $periodo,
                'propria' => $principalDaEscola !== null && $principalDaEscola->periodo_id !== $periodo->periodo_id,
            ];

            $carga->gravar($this->entidade(), $id, $turma);
        }

        $this->modulosDasTurmas($turmasPorCurso, $periodos);
    }

    /**
     * @param  array<string, int>  $turnos
     */
    private function gravarTurma(object $linha, ?int $existente, int $escola, object $serie, bool $multisseriada, array $turnos, int $tipoTurma, int $instituicao, int $usuario): int
    {
        $atendimento = self::inteiro($linha->tipo_atendimento_codigo) ?? 0;
        $localDiferenciado = config("migracao-simaed.local_funcionamento_por_atendimento.{$atendimento}");

        $dados = [
            'nm_turma' => self::texto($linha->nome, 255) ?? "Turma {$linha->turma_id}",
            'ref_ref_cod_escola' => $escola,
            'ref_ref_cod_serie' => (int) $serie->cod_serie,
            'ref_cod_curso' => (int) $serie->ref_cod_curso,
            'ref_cod_instituicao' => $instituicao,
            'ano' => self::inteiro($linha->ano_letivo),
            'max_aluno' => self::inteiro($linha->capacidade) ?? 0,
            'multiseriada' => $multisseriada ? 1 : 0,
            'turma_turno_id' => $turnos[$linha->turno_id] ?? null,
            'ref_cod_turma_tipo' => $tipoTurma,
            'hora_inicial' => self::texto($linha->hora_inicio),
            'hora_final' => self::texto($linha->hora_fim),
            'tipo_atendimento' => '{' . ($localDiferenciado === null ? $atendimento : 0) . '}',
            'local_funcionamento_diferenciado' => $localDiferenciado,
            'dias_semana' => '{' . implode(',', array_keys(array_filter(
                array_map(fn ($coluna) => self::inteiro($linha->{$coluna}) === 1, array_flip(self::DIAS))
            ))) . '}',
            'etapa_educacenso' => $serie->etapa_educacenso,
            'tipo_boletim' => (int) config('migracao-simaed.tipo_boletim'),
            'visivel' => true,
            'ativo' => 1,
            'updated_at' => now(),
        ];

        if ($existente !== null) {
            DB::table('pmieducar.turma')->where('cod_turma', $existente)->update($dados);

            return $existente;
        }

        return (int) DB::table('pmieducar.turma')->insertGetId($dados + [
            'ref_usuario_cad' => $usuario,
            'data_cadastro' => now(),
        ], 'cod_turma');
    }

    /**
     * Regrava as séries da turma multisseriada.
     *
     * @param  list<int>  $series  vazio = turma de uma série só
     */
    private function gravarSeries(int $turma, int $escola, array $series): void
    {
        DB::table('pmieducar.turma_serie')->where('turma_id', $turma)->delete();

        foreach ($series as $serie) {
            DB::table('pmieducar.turma_serie')->insert([
                'turma_id' => $turma,
                'escola_id' => $escola,
                'serie_id' => $serie,
                'boletim_id' => (int) config('migracao-simaed.tipo_boletim'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /**
     * Curso em que a maioria das turmas (migracao-simaed.proporcao_turmas_proprias)
     * tem período próprio deixa de seguir o ano letivo da escola, e todas as
     * turmas dele ganham módulos próprios. Nos demais, as poucas turmas em
     * período próprio seguem o calendário da escola.
     *
     * A decisão é refeita a cada carga: um curso que volta ao padrão perde os
     * módulos de turma que uma carga anterior gravou.
     *
     * @param  array<int, list<array{turma: int, periodo: object, propria: bool}>>  $turmasPorCurso
     */
    private function modulosDasTurmas(array $turmasPorCurso, PeriodosLetivos $periodos): void
    {
        $proporcao = (float) config('migracao-simaed.proporcao_turmas_proprias', 0.5);

        foreach ($turmasPorCurso as $curso => $turmas) {
            $proprias = count(array_filter($turmas, fn ($t) => $t['propria']));
            $foraDoPadrao = $proprias > count($turmas) * $proporcao;

            DB::table('pmieducar.curso')->where('cod_curso', $curso)->update(['padrao_ano_escolar' => $foraDoPadrao ? 0 : 1]);

            foreach ($turmas as ['turma' => $turma, 'periodo' => $periodo]) {
                DB::table('pmieducar.turma_modulo')->where('ref_cod_turma', $turma)->delete();

                if (!$foraDoPadrao) {
                    continue;
                }

                $modulos = $periodos->modulosDoPeriodo($periodo);
                $modulo = AnosLetivos::modulo($modulos['modulo']);

                foreach ($modulos['partes'] as $indice => $parte) {
                    DB::table('pmieducar.turma_modulo')->insert([
                        'ref_cod_turma' => $turma,
                        'ref_cod_modulo' => $modulo,
                        'sequencial' => $indice + 1,
                        'data_inicio' => $parte['inicio'],
                        'data_fim' => $parte['fim'],
                        'dias_letivos' => $parte['dias'],
                    ]);
                }
            }
        }
    }

    private function tipoDeTurma(int $instituicao): int
    {
        $nome = (string) config('migracao-simaed.tipo_turma');

        $id = DB::table('pmieducar.turma_tipo')
            ->where('ativo', 1)
            ->where(fn ($q) => $q->where('ref_cod_instituicao', $instituicao)->orWhereNull('ref_cod_instituicao'))
            ->whereRaw('lower(nm_tipo) = lower(?)', [$nome])
            ->value('cod_turma_tipo');

        if ($id === null) {
            throw new RuntimeException("O tipo de turma \"{$nome}\" não existe em pmieducar.turma_tipo. Cadastre-o ou ajuste migracao-simaed.tipo_turma.");
        }

        return (int) $id;
    }
}
