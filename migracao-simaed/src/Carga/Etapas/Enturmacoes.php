<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Auditoria;
use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Contexto;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;

/**
 * Enturmações (view integracao.enturmacao) => pmieducar.matricula_turma.
 *
 * - sequencial: ordem das enturmações da matrícula, pela data e pelo código.
 * - Enturmação anterior à última da matrícula (o aluno mudou de turma) fica
 *   ativo = 0 e remanejado = true, com data_exclusao na data do
 *   remanejamento.
 * - Última enturmação: se a matrícula tem situação com saída (transferido,
 *   reclassificado, abandono, falecido), recebe o indicador correspondente,
 *   ativo = 0 e data_exclusao na data de saída, como faz o
 *   FinalStatusImportService do núcleo. Matrícula cancelada: ativo = 0. Nos
 *   demais casos (em andamento, aprovado, reprovado), ativo = 1.
 * - sequencial_fechamento recebe o número do aluno no diário (ordem).
 */
final class Enturmacoes extends EtapaSimaed
{
    private const array INDICADORES = [
        4 => 'transferido',
        5 => 'reclassificado',
        6 => 'abandono',
        15 => 'falecido',
    ];

    public function nome(): string
    {
        return 'enturmacoes';
    }

    public function entidade(): string
    {
        return 'enturmacao';
    }

    public function view(): string
    {
        return 'enturmacao';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());
        Contexto::memoria();

        $usuario = Contexto::usuario();
        $linhas = $this->ler();
        $carga->lida(count($linhas));

        $novas = array_filter($linhas, fn ($linha) => $linha->existente === null && $linha->matricula !== null && $linha->turma !== null);
        $ids = array_combine(
            array_map(fn ($linha) => (string) $linha->enturmacao_id, $novas),
            self::reservar('pmieducar.matricula_turma_id_seq', count($novas))
        ) ?: [];

        Auditoria::suspensa(['pmieducar.matricula_turma'], function () use ($carga, $linhas, $ids, $usuario) {
            $agora = now();
            $bloco = [];
            $mapa = [];

            foreach ($linhas as $linha) {
                $id = (string) $linha->enturmacao_id;

                if ($linha->matricula === null || $linha->turma === null) {
                    $carga->rejeitar($this->entidade(), $id, $linha->matricula === null ? 'Matrícula não carregada.' : 'Turma não carregada.');

                    continue;
                }

                $codigo = $linha->existente !== null ? (int) $linha->existente : $ids[$id];
                $bloco[] = $this->linha($linha, $codigo, $usuario, $agora);
                $mapa[$id] = $codigo;

                if (count($bloco) >= (int) config('migracao-simaed.tamanho_lote_gravacao', 1000)) {
                    $this->gravar($bloco);
                    $bloco = [];
                }
            }

            $this->gravar($bloco);
            $carga->gravarLote($this->entidade(), $mapa);
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function linha(object $linha, int $codigo, int $usuario, mixed $agora): array
    {
        $ultima = (int) $linha->sequencial === (int) $linha->total;
        $situacao = (int) $linha->situacao;
        $indicador = $ultima ? (self::INDICADORES[$situacao] ?? null) : null;

        $ativo = match (true) {
            !$ultima => 0,
            $indicador !== null => 0,
            (int) $linha->matricula_ativa === 0 => 0,
            default => 1,
        };

        $dataExclusao = match (true) {
            !$ultima => $linha->data_remanejamento ?? $linha->proxima_enturmacao,
            $indicador !== null => $linha->data_cancel,
            default => null,
        };

        return [
            'id' => $codigo,
            'ref_cod_matricula' => (int) $linha->matricula,
            'ref_cod_turma' => (int) $linha->turma,
            'sequencial' => (int) $linha->sequencial,
            'sequencial_fechamento' => self::inteiro($linha->ordem) ?? 0,
            'data_enturmacao' => $linha->data_enturmacao ?? $linha->data_matricula,
            'ativo' => $ativo,
            'remanejado' => !$ultima,
            'transferido' => $indicador === 'transferido',
            'reclassificado' => $indicador === 'reclassificado',
            'abandono' => $indicador === 'abandono',
            'falecido' => $indicador === 'falecido',
            'data_exclusao' => $dataExclusao,
            'ref_usuario_cad' => $usuario,
            'data_cadastro' => $agora,
            'updated_at' => $agora,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $bloco
     */
    private function gravar(array $bloco): void
    {
        self::upsert('pmieducar.matricula_turma', $bloco, ['id'], [
            'ref_cod_matricula', 'ref_cod_turma', 'sequencial', 'sequencial_fechamento', 'data_enturmacao', 'ativo',
            'remanejado', 'transferido', 'reclassificado', 'abandono', 'falecido', 'data_exclusao', 'updated_at',
        ]);
    }

    /**
     * Enturmações com os ids do i-Educar e a situação da matrícula já
     * resolvidos.
     *
     * @return list<object>
     */
    private function ler(): array
    {
        return DB::select(<<<'SQL'
            SELECT e.enturmacao_id, e.ordem, e.data_enturmacao::date AS data_enturmacao,
                   e.data_remanejamento::date AS data_remanejamento,
                   dm.id_ieducar AS matricula, dt.id_ieducar AS turma, dx.id_ieducar AS existente,
                   mat.aprovado AS situacao, mat.ativo AS matricula_ativa, mat.data_cancel::date AS data_cancel,
                   mat.data_matricula::date AS data_matricula,
                   row_number() OVER w AS sequencial,
                   count(*) OVER (PARTITION BY e.matricula_id) AS total,
                   lead(e.data_enturmacao::date) OVER w AS proxima_enturmacao
              FROM simaed.enturmacao e
              LEFT JOIN acre.de_para_simaed dm ON dm.entidade = 'matricula' AND dm.id_simaed = e.matricula_id
              LEFT JOIN acre.de_para_simaed dt ON dt.entidade = 'turma' AND dt.id_simaed = e.turma_id
              LEFT JOIN acre.de_para_simaed dx ON dx.entidade = 'enturmacao' AND dx.id_simaed = e.enturmacao_id
              LEFT JOIN pmieducar.matricula mat ON mat.cod_matricula = dm.id_ieducar
            WINDOW w AS (PARTITION BY e.matricula_id ORDER BY e.data_enturmacao::date NULLS FIRST, e.enturmacao_id::bigint)
             ORDER BY e.matricula_id::bigint, e.enturmacao_id::bigint
        SQL);
    }
}
