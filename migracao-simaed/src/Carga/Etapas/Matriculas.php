<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Auditoria;
use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Contexto;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;

/**
 * Matrículas (view integracao.matricula) => pmieducar.matricula.
 *
 * - O código da matrícula do SIMAED (id_matricula_simaed no Conecta) fica no
 *   de-para, para a conferência linha a linha.
 * - Situação: matrícula não encerrada fica "em andamento" (3). A encerrada
 *   segue o de-para do motivo de encerramento; motivo sem equivalente é
 *   rejeitado (decisão S6 da SEE). Motivo de cancelamento vira ativo = 0.
 * - Nas situações com saída (transferido, reclassificado, abandono e
 *   falecido), data_cancel recebe a data de encerramento, como faz o
 *   FinalStatusImportService do núcleo. No abandono, o tipo de abandono vem
 *   do de-para abandono_tipo.
 * - ultima_matricula marca a matrícula mais recente de cada aluno entre as
 *   carregadas.
 * - Aluno com mais de uma matrícula regular ativa (fora de AEE e atividade
 *   complementar) é gravado normalmente e ganha um aviso em cada matrícula.
 */
final class Matriculas extends EtapaSimaed
{
    public const array SITUACOES_COM_SAIDA = [4, 5, 6, 15];

    private const int EM_ANDAMENTO = 3;

    private const int ABANDONO = 6;

    public function nome(): string
    {
        return 'matriculas';
    }

    public function entidade(): string
    {
        return 'matricula';
    }

    public function view(): string
    {
        return 'matricula';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());
        Staging::exigir('etapa');
        Contexto::memoria();

        $usuario = Contexto::usuario();
        $linhas = $this->ler();
        $carga->lida(count($linhas));

        $novas = array_filter($linhas, fn ($linha) => $linha->existente === null);
        $ids = array_combine(
            array_map(fn ($linha) => (string) $linha->matricula_id, $novas),
            self::reservar('pmieducar.matricula_cod_matricula_seq', count($novas))
        ) ?: [];

        Auditoria::suspensa(['pmieducar.matricula'], function () use ($carga, $linhas, $ids, $usuario) {
            $agora = now();
            $bloco = [];
            $mapa = [];

            foreach ($linhas as $linha) {
                $id = (string) $linha->matricula_id;
                $motivo = $this->motivoDeRejeicao($linha);

                if ($motivo !== null) {
                    $carga->rejeitar($this->entidade(), $id, $motivo, ['motivo_encerramento' => self::inteiro($linha->motivo_id)]);

                    continue;
                }

                $codigo = $linha->existente !== null ? (int) $linha->existente : $ids[$id];
                $encerrada = self::inteiro($linha->encerrada) === 1;
                $situacao = $encerrada ? (int) $linha->situacao_ieducar : self::EM_ANDAMENTO;
                $cancelada = $encerrada && $situacao === MotivosEncerramento::CANCELADA;

                $bloco[] = [
                    'cod_matricula' => $codigo,
                    'ref_cod_aluno' => (int) $linha->aluno,
                    'ref_ref_cod_escola' => (int) $linha->escola,
                    'ref_ref_cod_serie' => (int) $linha->serie,
                    'ref_cod_curso' => (int) $linha->curso,
                    'ano' => self::inteiro($linha->ano_letivo),
                    'aprovado' => $cancelada ? self::EM_ANDAMENTO : $situacao,
                    'ativo' => $cancelada ? 0 : 1,
                    'data_matricula' => $linha->data_matricula,
                    'data_cancel' => $cancelada || in_array($situacao, self::SITUACOES_COM_SAIDA, true) ? $linha->data_encerramento : null,
                    'ref_cod_abandono_tipo' => $situacao === self::ABANDONO ? self::inteiro($linha->abandono_tipo) : null,
                    'matricula_transferencia' => self::inteiro($linha->veio_transferido) === 1,
                    'ultima_matricula' => (int) $linha->ordem_aluno === 1 ? 1 : 0,
                    'ref_usuario_cad' => $usuario,
                    'data_cadastro' => $agora,
                    'updated_at' => $agora,
                ];
                $mapa[$id] = $codigo;

                if ((int) $linha->ativas_regulares > 1 && !$encerrada && !in_array((int) $linha->tipo_ensino_id, [3, 4], true)) {
                    $carga->avisar($this->entidade(), $id, 'matricula_ativa_duplicada', 'O aluno tem mais de uma matrícula regular ativa no ano.', [
                        'ativas' => (int) $linha->ativas_regulares,
                    ]);
                }

                if (count($bloco) >= (int) config('migracao-simaed.tamanho_lote_gravacao', 1000)) {
                    $this->gravar($bloco);
                    $bloco = [];
                }
            }

            $this->gravar($bloco);
            $carga->gravarLote($this->entidade(), $mapa);
        });
    }

    private function motivoDeRejeicao(object $linha): ?string
    {
        $encerrada = self::inteiro($linha->encerrada) === 1;

        return match (true) {
            $linha->aluno === null => 'Aluno não carregado.',
            $linha->escola === null => 'Escola não carregada.',
            $linha->serie === null => 'Etapa de ensino não carregada.',
            self::inteiro($linha->ano_letivo) === null => 'Matrícula sem ano letivo.',
            $encerrada && $linha->motivo_id === null => 'Matrícula encerrada sem motivo de encerramento.',
            $encerrada && $linha->situacao_ieducar === null => 'Motivo de encerramento sem equivalente no i-Educar: depende de decisão da SEE.',
            default => null,
        };
    }

    /**
     * @param  list<array<string, mixed>>  $bloco
     */
    private function gravar(array $bloco): void
    {
        self::upsert('pmieducar.matricula', $bloco, ['cod_matricula'], [
            'ref_cod_aluno', 'ref_ref_cod_escola', 'ref_ref_cod_serie', 'ref_cod_curso', 'ano', 'aprovado', 'ativo',
            'data_matricula', 'data_cancel', 'ref_cod_abandono_tipo', 'matricula_transferencia', 'ultima_matricula', 'updated_at',
        ]);
    }

    /**
     * Matrículas com os ids do i-Educar já resolvidos pelo de-para.
     *
     * @return list<object>
     */
    private function ler(): array
    {
        return DB::select(<<<'SQL'
            WITH m AS (
                -- Colunas listadas uma a uma: a view tem nomes (como situacao)
                -- que colidiriam com os apelidos abaixo.
                SELECT m.matricula_id, m.aluno_id, m.escola_id, m.etapa_id, m.ano_letivo, m.data_matricula,
                       m.encerrada, m.data_encerramento, m.motivo_id, m.veio_transferido,
                       da.id_ieducar AS aluno,
                       de.id_ieducar AS escola,
                       ds.id_ieducar AS serie,
                       s.ref_cod_curso AS curso,
                       dm.id_ieducar AS situacao_ieducar,
                       dab.id_ieducar AS abandono_tipo,
                       dx.id_ieducar AS existente,
                       et.tipo_ensino_id
                  FROM simaed.matricula m
                  LEFT JOIN acre.de_para_simaed da ON da.entidade = 'aluno' AND da.id_simaed = m.aluno_id
                  LEFT JOIN acre.de_para_simaed de ON de.entidade = 'escola' AND de.id_simaed = m.escola_id
                  LEFT JOIN acre.de_para_simaed ds ON ds.entidade = 'etapa' AND ds.id_simaed = m.etapa_id
                  LEFT JOIN pmieducar.serie s ON s.cod_serie = ds.id_ieducar
                  LEFT JOIN acre.de_para_simaed dm ON dm.entidade = 'motivo_encerramento' AND dm.id_simaed = m.motivo_id
                  LEFT JOIN acre.de_para_simaed dab ON dab.entidade = 'abandono_tipo' AND dab.id_simaed = m.motivo_id
                  LEFT JOIN acre.de_para_simaed dx ON dx.entidade = 'matricula' AND dx.id_simaed = m.matricula_id
                  LEFT JOIN simaed.etapa et ON et.etapa_id = m.etapa_id
            )
            SELECT m.matricula_id, m.ano_letivo, m.data_matricula, m.encerrada, m.data_encerramento, m.motivo_id,
                   m.veio_transferido, m.aluno, m.escola, m.serie, m.curso, m.situacao_ieducar, m.abandono_tipo, m.existente,
                   m.tipo_ensino_id,
                   -- A matrícula rejeitada (encerrada sem situação equivalente) vai
                   -- para o fim, para a marca de última ficar numa gravada.
                   row_number() OVER (
                       PARTITION BY m.aluno
                       ORDER BY (m.encerrada = '1' AND m.situacao_ieducar IS NULL),
                                m.data_matricula DESC NULLS LAST, m.matricula_id::bigint DESC
                   ) AS ordem_aluno,
                   count(*) FILTER (WHERE coalesce(m.encerrada, '0') <> '1' AND coalesce(m.tipo_ensino_id, '') NOT IN ('3', '4'))
                       OVER (PARTITION BY m.aluno, m.ano_letivo) AS ativas_regulares
              FROM m
             ORDER BY m.matricula_id::bigint
        SQL);
    }
}
