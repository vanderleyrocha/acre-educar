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
 * Resultado final por componente (view integracao.resultado_componente) =>
 * modules.nota_componente_curricular_media.
 *
 * O i-Educar não reproduz o cálculo do SIMAED (ver README, "Regras de
 * avaliação"). Por isso a média e a situação vão como o SIMAED gravou, e a
 * média fica bloqueada (bloqueada = true), para o boletim não recalculá-la.
 *
 * - Média: VL_NOTA_PROCESSADA; sem ela, a sigla do conceito.
 * - Situação: aprovado (1), aprovado pelo conselho (13) quando há nota do
 *   conselho, reprovado por faltas (14), reprovado (2); sem resultado, em
 *   andamento (3).
 * - Etapa da média: 'Rc' quando o aluno tem recuperação final no componente;
 *   senão, a maior etapa com nota.
 * - Resultado sem matrícula: o SIMAED liga o resultado à matrícula por aluno,
 *   etapa, índice e ano. Em 2024 e 2025, 9% dos resultados não acham
 *   matrícula, quase todos de alunos com matrícula em outra etapa no ano
 *   (troca de etapa) e sem nota processada. São rejeitados.
 * - Matrícula ainda em andamento no SIMAED (a cópia de 2025 é anterior ao
 *   encerramento): o resultado é parcial e é rejeitado, para não ficar como
 *   resultado final bloqueado. As notas e faltas dela continuam gravadas.
 * - Resultado sem nota, conceito nem aprovação (ano ainda não encerrado no
 *   SIMAED) é rejeitado.
 */
final class ResultadosComponente extends EtapaSimaed implements ConferePorDestino
{
    private const string TEMPORARIA = 'acre_carga_resultado';

    public function nome(): string
    {
        return 'resultados_componente';
    }

    public function entidade(): string
    {
        return 'resultado_componente';
    }

    public function view(): string
    {
        return 'resultado_componente';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());
        Staging::exigir('conceito');
        Staging::exigir('matricula');
        MapasAvaliacao::atualizar();

        $carga->lida($this->origem()->count());
        $this->classificar();

        $carga->registrarRejeicoes(DB::affectingStatement(
            'INSERT INTO acre.carga_rejeicao (carga_id, entidade, id_simaed, motivo, criado_em)
             SELECT ?, ?, chave, motivo, now() FROM ' . self::TEMPORARIA . ' WHERE motivo IS NOT NULL',
            [$carga->id, $this->entidade()]
        ));

        Auditoria::suspensa(['modules.nota_aluno', 'modules.nota_componente_curricular_media'], function () {
            DB::statement('INSERT INTO modules.nota_aluno (matricula_id)
                SELECT DISTINCT matricula FROM ' . self::TEMPORARIA . ' WHERE motivo IS NULL
                ON CONFLICT (matricula_id) DO NOTHING');

            // Médias parciais que uma carga anterior gravou para matrículas que
            // ainda estão em andamento no SIMAED.
            DB::statement(<<<'SQL'
                DELETE FROM modules.nota_componente_curricular_media x
                USING acre_carga_resultado t, modules.nota_aluno na
                WHERE t.parcial AND na.matricula_id = t.matricula
                  AND x.nota_aluno_id = na.id AND x.componente_curricular_id = t.componente AND x.bloqueada
                SQL);

            // Etapa da média, num só agrupamento: 'Rc' se houver recuperação
            // final no componente; senão, a maior etapa com nota no
            // componente ou, sem nota nele, na matrícula.
            DB::statement('DROP TABLE IF EXISTS acre_carga_resultado_etapa');
            DB::statement(<<<'SQL'
                CREATE TEMPORARY TABLE acre_carga_resultado_etapa AS
                SELECT x.nota_aluno_id, x.componente_curricular_id,
                       CASE WHEN bool_or(x.etapa = 'Rc') THEN 'Rc' ELSE max(x.etapa) END AS etapa,
                       max(x.etapa) FILTER (WHERE x.etapa <> 'Rc') AS maior_etapa
                FROM modules.nota_componente_curricular x
                JOIN modules.nota_aluno na ON na.id = x.nota_aluno_id
                JOIN (SELECT DISTINCT matricula FROM acre_carga_resultado WHERE motivo IS NULL) t ON t.matricula = na.matricula_id
                GROUP BY 1, 2
                SQL);

            DB::statement(<<<'SQL'
                INSERT INTO modules.nota_componente_curricular_media
                    (nota_aluno_id, componente_curricular_id, media, media_arredondada, etapa, situacao, bloqueada)
                SELECT na.id, t.componente, t.media, t.texto, coalesce(e.etapa, g.maior_etapa, '4'), t.situacao, true
                FROM acre_carga_resultado t
                JOIN modules.nota_aluno na ON na.matricula_id = t.matricula
                LEFT JOIN acre_carga_resultado_etapa e ON e.nota_aluno_id = na.id AND e.componente_curricular_id = t.componente
                LEFT JOIN (
                    SELECT nota_aluno_id, max(maior_etapa) AS maior_etapa FROM acre_carga_resultado_etapa GROUP BY 1
                ) g ON g.nota_aluno_id = na.id
                WHERE t.motivo IS NULL
                ON CONFLICT (nota_aluno_id, componente_curricular_id) DO UPDATE SET
                    media = EXCLUDED.media,
                    media_arredondada = EXCLUDED.media_arredondada,
                    etapa = EXCLUDED.etapa,
                    situacao = EXCLUDED.situacao,
                    bloqueada = true
                WHERE (modules.nota_componente_curricular_media.media, modules.nota_componente_curricular_media.media_arredondada,
                       modules.nota_componente_curricular_media.etapa, modules.nota_componente_curricular_media.situacao,
                       modules.nota_componente_curricular_media.bloqueada)
                      IS DISTINCT FROM (EXCLUDED.media, EXCLUDED.media_arredondada, EXCLUDED.etapa, EXCLUDED.situacao, true)
                SQL);
        });

        DB::statement('ANALYZE modules.nota_componente_curricular_media');

        $carga->registrarGravadas((int) DB::table(self::TEMPORARIA)->whereNull('motivo')->count());
    }

    private function classificar(): void
    {
        $schema = Staging::SCHEMA;

        DB::statement('DROP TABLE IF EXISTS ' . self::TEMPORARIA);
        DB::statement(<<<SQL
            CREATE TEMPORARY TABLE acre_carga_resultado AS
            SELECT {$this->chave('r')} AS chave, r.programa_id, mp.id_ieducar::int AS matricula, mc.componente_curricular_id AS componente,
                   round(NULLIF(trim(r.nota_processada), '')::numeric, 4) AS media,
                   {$this->textoDaMedia('r', 'c')} AS texto,
                   {$this->situacao('r')} AS situacao,
                   coalesce(trim(sm.encerrada), '0') <> '1' AS parcial,
                   CASE
                       WHEN r.matricula_id IS NULL AND am.aluno_id IS NOT NULL
                           THEN 'Resultado sem matrícula na etapa do programa: o aluno tem matrícula em outra etapa no ano.'
                       WHEN r.matricula_id IS NULL THEN 'Resultado sem matrícula no SIMAED.'
                       WHEN mp.id_ieducar IS NULL THEN 'Matrícula não carregada.'
                       WHEN mc.componente_curricular_id IS NULL THEN 'Componente não carregado.'
                       WHEN coalesce(trim(sm.encerrada), '0') <> '1'
                           THEN 'Resultado parcial: a matrícula ainda está em andamento no SIMAED.'
                       WHEN NULLIF(trim(r.nota_processada), '') IS NULL AND r.conceito_id IS NULL AND r.aprovado IS NULL
                           THEN 'Resultado ainda não calculado no SIMAED.'
                   END AS motivo
            FROM {$schema}.resultado_componente r
            LEFT JOIN acre.de_para_simaed mp ON mp.entidade = 'matricula' AND mp.id_simaed = r.matricula_id
            LEFT JOIN {$schema}.matricula sm ON sm.matricula_id = r.matricula_id
            -- Junção, e não EXISTS no CASE: o PostgreSQL não transforma o
            -- EXISTS do CASE em junção e varreria as matrículas a cada linha.
            LEFT JOIN (SELECT DISTINCT aluno_id, ano_letivo FROM {$schema}.matricula) am
                ON r.matricula_id IS NULL AND am.aluno_id = r.aluno_id AND am.ano_letivo = r.ano_letivo
            LEFT JOIN acre.mapa_componente mc ON mc.programa_id = r.programa_id AND mc.componente_id = r.componente_id
            LEFT JOIN {$schema}.conceito c ON c.conceito_id = r.conceito_id
            SQL);

        DB::statement(<<<'SQL'
            UPDATE acre_carga_resultado t SET motivo = 'Resultado repetido para a mesma matrícula e componente: ficou o do programa mais recente.'
            FROM (
                SELECT chave, row_number() OVER (PARTITION BY matricula, componente ORDER BY programa_id::bigint DESC, chave DESC) AS ordem
                FROM acre_carga_resultado WHERE motivo IS NULL
            ) d
            WHERE d.chave = t.chave AND d.ordem > 1
            SQL);

        DB::statement('CREATE INDEX ON ' . self::TEMPORARIA . ' (chave)');
    }

    /**
     * Chave da linha nas rejeições: a view não tem identificador próprio.
     */
    private function chave(string $r): string
    {
        return "coalesce({$r}.matricula_id, 'aluno ' || {$r}.aluno_id) || ':' || {$r}.periodo_id || ':' || {$r}.programa_id || ':' || {$r}.componente_id";
    }

    private function textoDaMedia(string $r, string $c): string
    {
        return "coalesce(trim_scale(round(NULLIF(trim({$r}.nota_processada), '')::numeric, 4))::text, left({$c}.sigla, 10))";
    }

    private function situacao(string $r): string
    {
        return "CASE trim({$r}.aprovado)
                    WHEN '1' THEN CASE WHEN NULLIF(trim({$r}.nota_conselho), '') IS NOT NULL THEN 13 ELSE 1 END
                    WHEN '0' THEN CASE WHEN trim({$r}.aprovado_frequencia) = '0' THEN 14 ELSE 2 END
                    ELSE 3
                END";
    }

    public function contarGravadas(int $ultimaCarga): int
    {
        $schema = Staging::SCHEMA;

        return (int) DB::selectOne(<<<SQL
            SELECT count(*) AS total
            FROM {$schema}.resultado_componente r
            JOIN acre.de_para_simaed mp ON mp.entidade = 'matricula' AND mp.id_simaed = r.matricula_id
            JOIN acre.mapa_componente mc ON mc.programa_id = r.programa_id AND mc.componente_id = r.componente_id
            JOIN modules.nota_aluno na ON na.matricula_id = mp.id_ieducar
            JOIN modules.nota_componente_curricular_media d ON d.nota_aluno_id = na.id AND d.componente_curricular_id = mc.componente_curricular_id
            LEFT JOIN {$schema}.conceito c ON c.conceito_id = r.conceito_id
            WHERE d.media_arredondada IS NOT DISTINCT FROM {$this->textoDaMedia('r', 'c')}
              AND d.situacao = {$this->situacao('r')}
              AND NOT EXISTS (
                  SELECT 1 FROM acre.carga_rejeicao x
                  WHERE x.carga_id = ? AND x.entidade = 'resultado_componente' AND x.id_simaed = {$this->chave('r')}
              )
            SQL, [$ultimaCarga])->total;
    }
}
