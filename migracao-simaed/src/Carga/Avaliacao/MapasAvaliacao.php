<?php

namespace Acre\MigracaoSimaed\Carga\Avaliacao;

use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Recria acre.mapa_divisao e acre.mapa_componente a partir da área
 * intermediária e do de-para.
 *
 * Divisões de nota de cada critério, na ordem do SIMAED:
 * - nota: divisão normal (bimestre, Nota 1, lançamento anual), etapa '1' a
 *   'n'. Critério com uma só divisão normal (lançamento anual do Novo Ensino
 *   Médio) usa a etapa migracao-simaed.etapa_lancamento_unico;
 * - recuperacao: recuperação parcial, gravada como recuperação específica na
 *   última etapa que recupera (R1 => '2', R2 => '4'), como o i-Educar espera
 *   (Boletim::_calculateNotasRecuperacoesEspecificas);
 * - final: a primeira recuperação final (RA, RF, LF), etapa 'Rc';
 * - sem_equivalente: outras recuperações finais (recuperação especial) e
 *   recuperação parcial sem etapa antes dela.
 *
 * Divisões de frequência (divisao_avaliada_id preenchido) ficam com o tipo
 * frequencia e a etapa da divisão de nota que acompanham.
 *
 * Componentes: a mesma regra de Etapas\ComponentesTurma, aplicada a todos os
 * itens de programa_componente: o item usa o componente da disciplina quando
 * tem o nome dela, ou o componente próprio (de-para "componente").
 */
final class MapasAvaliacao
{
    public static function atualizar(): void
    {
        foreach (['divisao_avaliacao', 'programa_componente', 'disciplina'] as $view) {
            Staging::exigir($view);
        }

        self::divisoes();
        self::componentes();
    }

    private static function divisoes(): void
    {
        $linhas = [];
        $todas = DB::table(Staging::SCHEMA . '.divisao_avaliacao')
            ->orderByRaw('ordem::int, divisao_id::bigint')
            ->get(['divisao_id', 'criterio_id', 'divisao_avaliada_id', 'recuperacao_parcial', 'recuperacao_final']);

        foreach ($todas->whereNull('divisao_avaliada_id')->groupBy('criterio_id') as $criterio => $divisoes) {
            foreach (self::etapasDoCriterio($divisoes) as $divisao => [$tipo, $etapa]) {
                $linhas[$divisao] = ['divisao_id' => $divisao, 'criterio_id' => (string) $criterio, 'tipo' => $tipo, 'etapa' => $etapa];
            }
        }

        foreach ($todas->whereNotNull('divisao_avaliada_id') as $divisao) {
            $avaliada = $linhas[$divisao->divisao_avaliada_id] ?? null;

            $linhas[$divisao->divisao_id] = [
                'divisao_id' => $divisao->divisao_id,
                'criterio_id' => $divisao->criterio_id,
                'tipo' => $avaliada !== null && $avaliada['tipo'] === 'nota' ? 'frequencia' : 'sem_equivalente',
                'etapa' => $avaliada !== null && $avaliada['tipo'] === 'nota' ? $avaliada['etapa'] : null,
            ];
        }

        DB::table('acre.mapa_divisao')->delete();

        foreach (array_chunk(array_values($linhas), 1000) as $lote) {
            DB::table('acre.mapa_divisao')->insert($lote);
        }
    }

    /**
     * @return array<string, array{0: string, 1: ?string}>  divisão => [tipo, etapa]
     */
    private static function etapasDoCriterio(Collection $divisoes): array
    {
        $resultado = [];
        $etapa = 0;
        $pendentes = [];
        $temFinal = false;

        foreach ($divisoes as $divisao) {
            if ((int) $divisao->recuperacao_final === 1) {
                $resultado[$divisao->divisao_id] = $temFinal ? ['sem_equivalente', null] : ['final', 'Rc'];
                $temFinal = true;
            } elseif ((int) $divisao->recuperacao_parcial === 1) {
                $resultado[$divisao->divisao_id] = $pendentes === [] ? ['sem_equivalente', null] : ['recuperacao', (string) end($pendentes)];
                $pendentes = [];
            } else {
                $pendentes[] = ++$etapa;
                $resultado[$divisao->divisao_id] = ['nota', (string) $etapa];
            }
        }

        if ($etapa === 1) {
            $unica = (string) config('migracao-simaed.etapa_lancamento_unico', 4);

            foreach ($resultado as $divisao => [$tipo, $etapaDaDivisao]) {
                if ($etapaDaDivisao === '1') {
                    $resultado[$divisao] = [$tipo, $unica];
                }
            }
        }

        return $resultado;
    }

    private static function componentes(): void
    {
        DB::table('acre.mapa_componente')->delete();

        $proprio = NomeDeComponente::proprioSql('pc.disciplina_id', 'pc.nome', 'd.nome');
        $chave = NomeDeComponente::chaveSql('pc.disciplina_id', 'pc.nome');
        $schema = Staging::SCHEMA;

        DB::statement(<<<SQL
            INSERT INTO acre.mapa_componente (programa_id, componente_id, componente_curricular_id)
            SELECT DISTINCT ON (pc.programa_id, pc.componente_id) pc.programa_id, pc.componente_id,
                   CASE WHEN {$proprio} THEN cp.id_ieducar ELSE cd.id_ieducar END
            FROM {$schema}.programa_componente pc
            LEFT JOIN {$schema}.disciplina d ON d.disciplina_id = pc.disciplina_id
            LEFT JOIN acre.de_para_simaed cd ON cd.entidade = 'disciplina' AND cd.id_simaed = pc.disciplina_id
            LEFT JOIN acre.de_para_simaed cp ON cp.entidade = 'componente' AND cp.id_simaed = {$chave}
            WHERE CASE WHEN {$proprio} THEN cp.id_ieducar ELSE cd.id_ieducar END IS NOT NULL
            ORDER BY pc.programa_id, pc.componente_id
            SQL);
    }
}
