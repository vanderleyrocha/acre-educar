<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Auditoria;
use Acre\MigracaoSimaed\Carga\Avaliacao\MapasAvaliacao;
use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\ConferePorDestino;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;

/**
 * Notas (view integracao.nota) => modules.nota_aluno e
 * modules.nota_componente_curricular.
 *
 * - Cada nota vai para a matrícula (de-para "matricula"), o componente
 *   (acre.mapa_componente) e a etapa da sua divisão (acre.mapa_divisao).
 * - Bimestre: coluna nota, e o texto em nota_arredondada e nota_original.
 *   Conceito sem nota (1º ano): a sigla do conceito em nota_arredondada.
 * - Recuperação semestral: nota_recuperacao_especifica da última etapa que
 *   ela recupera. Recuperação final: etapa 'Rc'.
 * - O SIMAED guarda as notas em ponto flutuante (1,1 sai como
 *   1.1000000000000001): o valor é arredondado a 4 casas, a precisão de
 *   nota_componente_curricular.nota.
 * - O "Lançamento Final" do 1º ano vem sem divisão (divisão 0) e repete o
 *   conceito do resultado do componente: é rejeitado aqui e entra pela etapa
 *   resultados_componente.
 * - Duas notas para a mesma matrícula, componente e etapa (troca de programa
 *   no meio do ano): fica a mais recente, e a outra é rejeitada.
 *
 * A etapa roda em SQL, sem de-para por linha: a conferência procura cada nota
 * no destino (ConferePorDestino).
 */
final class Notas extends EtapaSimaed implements ConferePorDestino
{
    private const string TEMPORARIA = 'acre_carga_nota';

    public function nome(): string
    {
        return 'notas';
    }

    public function entidade(): string
    {
        return 'nota';
    }

    public function view(): string
    {
        return 'nota';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());
        Staging::exigir('conceito');
        MapasAvaliacao::atualizar();

        $carga->lida($this->origem()->count());
        $this->classificar();

        $rejeitadas = DB::affectingStatement(
            'INSERT INTO acre.carga_rejeicao (carga_id, entidade, id_simaed, motivo, criado_em)
             SELECT ?, ?, nota_id, motivo, now() FROM ' . self::TEMPORARIA . ' WHERE motivo IS NOT NULL',
            [$carga->id, $this->entidade()]
        );
        $carga->registrarRejeicoes($rejeitadas);

        Auditoria::suspensa(['modules.nota_aluno', 'modules.nota_componente_curricular'], function () {
            DB::statement('INSERT INTO modules.nota_aluno (matricula_id)
                SELECT DISTINCT matricula FROM ' . self::TEMPORARIA . ' WHERE motivo IS NULL
                ON CONFLICT (matricula_id) DO NOTHING');

            DB::statement(<<<'SQL'
                INSERT INTO modules.nota_componente_curricular
                    (nota_aluno_id, componente_curricular_id, etapa, nota, nota_arredondada, nota_original, nota_recuperacao_especifica)
                SELECT na.id, t.componente, t.etapa, n.valor, n.texto, n.texto, r.texto
                FROM (SELECT DISTINCT matricula, componente, etapa FROM acre_carga_nota WHERE motivo IS NULL) t
                JOIN modules.nota_aluno na ON na.matricula_id = t.matricula
                LEFT JOIN acre_carga_nota n ON n.motivo IS NULL AND n.tipo IN ('nota', 'final')
                    AND (n.matricula, n.componente, n.etapa) = (t.matricula, t.componente, t.etapa)
                LEFT JOIN acre_carga_nota r ON r.motivo IS NULL AND r.tipo = 'recuperacao'
                    AND (r.matricula, r.componente, r.etapa) = (t.matricula, t.componente, t.etapa)
                ON CONFLICT (nota_aluno_id, componente_curricular_id, etapa) DO UPDATE SET
                    nota = EXCLUDED.nota,
                    nota_arredondada = EXCLUDED.nota_arredondada,
                    nota_original = EXCLUDED.nota_original,
                    nota_recuperacao_especifica = EXCLUDED.nota_recuperacao_especifica
                WHERE (modules.nota_componente_curricular.nota, modules.nota_componente_curricular.nota_arredondada,
                       modules.nota_componente_curricular.nota_original, modules.nota_componente_curricular.nota_recuperacao_especifica)
                      IS DISTINCT FROM (EXCLUDED.nota, EXCLUDED.nota_arredondada, EXCLUDED.nota_original, EXCLUDED.nota_recuperacao_especifica)
                SQL);
        });

        // Depois de milhões de linhas novas, as estatísticas desatualizadas
        // levam o planejador a planos ruins nas etapas seguintes.
        DB::statement('ANALYZE modules.nota_aluno');
        DB::statement('ANALYZE modules.nota_componente_curricular');

        $carga->registrarGravadas((int) DB::table(self::TEMPORARIA)->whereNull('motivo')->count());
    }

    /**
     * Uma linha por nota da origem, com o destino e o motivo da rejeição.
     */
    private function classificar(): void
    {
        $schema = Staging::SCHEMA;

        DB::statement('DROP TABLE IF EXISTS ' . self::TEMPORARIA);
        DB::statement(<<<SQL
            CREATE TEMPORARY TABLE acre_carga_nota AS
            SELECT n.nota_id, mp.id_ieducar::int AS matricula, mc.componente_curricular_id AS componente, md.tipo, md.etapa,
                   round(NULLIF(trim(n.nota), '')::numeric, 4) AS valor,
                   coalesce(trim_scale(round(NULLIF(trim(n.nota), '')::numeric, 4))::text, left(c.sigla, 10)) AS texto,
                   CASE
                       WHEN n.matricula_id IS NULL THEN 'Nota sem matrícula no SIMAED.'
                       WHEN mp.id_ieducar IS NULL THEN 'Matrícula não carregada.'
                       WHEN n.divisao_id = '0' THEN 'Lançamento final sem divisão (1º ano): o conceito entra pelo resultado do componente.'
                       WHEN md.divisao_id IS NULL THEN 'Divisão de avaliação desconhecida.'
                       WHEN md.tipo = 'frequencia' THEN 'Nota em divisão de frequência.'
                       WHEN md.tipo = 'sem_equivalente' THEN 'Divisão sem equivalente no i-Educar (recuperação especial).'
                       WHEN mc.componente_curricular_id IS NULL THEN 'Componente não carregado.'
                   END AS motivo
            FROM {$schema}.nota n
            LEFT JOIN acre.de_para_simaed mp ON mp.entidade = 'matricula' AND mp.id_simaed = n.matricula_id
            LEFT JOIN acre.mapa_divisao md ON md.divisao_id = n.divisao_id
            LEFT JOIN acre.mapa_componente mc ON mc.programa_id = n.programa_id AND mc.componente_id = n.componente_id
            LEFT JOIN {$schema}.conceito c ON c.conceito_id = n.conceito_id
            SQL);

        DB::statement(<<<'SQL'
            UPDATE acre_carga_nota t SET motivo = 'Nota repetida para a mesma matrícula, componente e etapa: ficou a mais recente.'
            FROM (
                SELECT nota_id, row_number() OVER (PARTITION BY matricula, componente, tipo, etapa ORDER BY nota_id::bigint DESC) AS ordem
                FROM acre_carga_nota WHERE motivo IS NULL
            ) d
            WHERE d.nota_id = t.nota_id AND d.ordem > 1
            SQL);

        DB::statement('CREATE INDEX ON ' . self::TEMPORARIA . ' (matricula, componente, etapa) WHERE motivo IS NULL');
        DB::statement('ANALYZE ' . self::TEMPORARIA);
    }

    public function contarGravadas(int $ultimaCarga): int
    {
        $schema = Staging::SCHEMA;

        return (int) DB::selectOne(<<<SQL
            SELECT count(*) AS total
            FROM {$schema}.nota n
            JOIN acre.de_para_simaed mp ON mp.entidade = 'matricula' AND mp.id_simaed = n.matricula_id
            JOIN acre.mapa_divisao md ON md.divisao_id = n.divisao_id
            JOIN acre.mapa_componente mc ON mc.programa_id = n.programa_id AND mc.componente_id = n.componente_id
            JOIN modules.nota_aluno na ON na.matricula_id = mp.id_ieducar
            JOIN modules.nota_componente_curricular d ON d.nota_aluno_id = na.id
                AND d.componente_curricular_id = mc.componente_curricular_id AND d.etapa = md.etapa
            LEFT JOIN {$schema}.conceito c ON c.conceito_id = n.conceito_id
            WHERE CASE md.tipo
                      WHEN 'recuperacao' THEN d.nota_recuperacao_especifica = trim_scale(round(NULLIF(trim(n.nota), '')::numeric, 4))::text
                      ELSE d.nota_arredondada = coalesce(trim_scale(round(NULLIF(trim(n.nota), '')::numeric, 4))::text, left(c.sigla, 10))
                  END
              AND NOT EXISTS (
                  SELECT 1 FROM acre.carga_rejeicao r
                  WHERE r.carga_id = ? AND r.entidade = 'nota' AND r.id_simaed = n.nota_id
              )
            SQL, [$ultimaCarga])->total;
    }
}
