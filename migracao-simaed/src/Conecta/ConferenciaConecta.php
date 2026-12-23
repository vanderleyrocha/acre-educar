<?php

namespace Acre\MigracaoSimaed\Conecta;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Confere as matrículas de um ano no i-Educar contra o retrato do Conecta
 * (conecta.matricula) e contra a área intermediária do SIMAED (simaed.matricula).
 *
 * O código da matrícula do SIMAED é o mesmo nos três lugares
 * (id_matricula_simaed no Conecta, matricula_id no SIMAED e id_simaed no
 * de-para), o que permite conferir linha a linha. Tudo aqui são contagens e
 * códigos: nenhum dado pessoal sai da conferência.
 */
final class ConferenciaConecta
{
    /**
     * Situação da matrícula no i-Educar com os nomes que o Conecta usa.
     */
    private const string SITUACAO_IEDUCAR = <<<'SQL'
        CASE WHEN m.ativo = 0 THEN 'Matricula cancelada'
             ELSE CASE m.aprovado
                 WHEN 1 THEN 'Aprovado' WHEN 2 THEN 'Reprovado' WHEN 3 THEN 'Ativa'
                 WHEN 4 THEN 'Transferido' WHEN 5 THEN 'Reclassificado' WHEN 6 THEN 'Desistente'
                 WHEN 13 THEN 'Aprovado pelo conselho' WHEN 15 THEN 'Falecimento'
                 ELSE 'Outra (' || m.aprovado || ')' END
        END
    SQL;

    /**
     * @return array<string, mixed>
     */
    public function executar(int $ano): array
    {
        $retrato = DB::table('acre.retrato_conecta')->where('ano', $ano)->orderByDesc('id')->first();

        if ($retrato === null) {
            throw new RuntimeException("Não há retrato do Conecta de {$ano}. Rode: php artisan acre:conecta:retrato {$ano} --env=<.env do Conecta>");
        }

        return [
            'ano' => $ano,
            'retrato' => $retrato,
            'classificacao' => $this->classificacao($ano),
            'so_no_simaed' => $this->soNoSimaed($ano),
            'so_no_conecta' => $this->soNoConecta($ano),
            'coerencia' => $this->coerencia($ano),
            'situacoes' => $this->situacoes($ano),
            'escolas' => $this->escolas($ano),
        ];
    }

    /**
     * Cada código de matrícula: está nos dois, só no Conecta ou só no SIMAED;
     * e foi carregado, rejeitado ou não carregado.
     *
     * @return list<object{origem: string, carga: string, matriculas: int}>
     */
    private function classificacao(int $ano): array
    {
        return DB::select(<<<'SQL'
            WITH c AS (SELECT id_matricula_simaed AS id FROM conecta.matricula WHERE ano = :ano),
                 s AS (SELECT matricula_id::bigint AS id FROM simaed.matricula WHERE ano_letivo::int = :ano2),
                 r AS (SELECT DISTINCT id_simaed::bigint AS id FROM acre.carga_rejeicao
                        WHERE entidade = 'matricula'
                          AND carga_id = (SELECT max(id) FROM acre.carga_simaed WHERE etapa = 'matriculas' AND status = 'concluida'))
            SELECT CASE WHEN c.id IS NOT NULL AND s.id IS NOT NULL THEN 'nos dois'
                        WHEN c.id IS NOT NULL THEN 'só no Conecta'
                        ELSE 'só no SIMAED' END AS origem,
                   CASE WHEN d.id_simaed IS NOT NULL THEN 'carregada'
                        WHEN r.id IS NOT NULL THEN 'rejeitada'
                        ELSE 'não carregada' END AS carga,
                   count(*) AS matriculas
              FROM c FULL JOIN s USING (id)
              LEFT JOIN acre.de_para_simaed d ON d.entidade = 'matricula' AND d.id_simaed = id::text
              LEFT JOIN r USING (id)
             GROUP BY 1, 2
             ORDER BY 1, 2
        SQL, ['ano' => $ano, 'ano2' => $ano]);
    }

    /**
     * Matrículas do SIMAED que o Conecta não tem, por situação e tipo de ensino.
     *
     * @return list<object>
     */
    private function soNoSimaed(int $ano): array
    {
        return DB::select(<<<'SQL'
            SELECT coalesce(et.tipo_ensino, '(sem etapa)') AS tipo_ensino, coalesce(s.situacao, '(sem situação)') AS situacao, count(*) AS matriculas
              FROM simaed.matricula s
              LEFT JOIN simaed.etapa et ON et.etapa_id = s.etapa_id
             WHERE s.ano_letivo::int = :ano
               AND NOT EXISTS (SELECT 1 FROM conecta.matricula c WHERE c.ano = :ano2 AND c.id_matricula_simaed = s.matricula_id::bigint)
             GROUP BY 1, 2
             ORDER BY 3 DESC
        SQL, ['ano' => $ano, 'ano2' => $ano]);
    }

    /**
     * Matrículas do Conecta que a cópia do SIMAED não tem, por situação e
     * pela data de matrícula em relação à data da cópia.
     *
     * @return list<object>
     */
    private function soNoConecta(int $ano): array
    {
        return DB::select(<<<'SQL'
            SELECT coalesce(c.situacao, '(sem situação)') AS situacao,
                   CASE WHEN c.data_matricula IS NULL THEN '(sem data)'
                        WHEN c.data_matricula >= :copia THEN 'depois da cópia do SIMAED'
                        ELSE 'antes da cópia do SIMAED' END AS quando,
                   count(*) AS matriculas
              FROM conecta.matricula c
             WHERE c.ano = :ano
               AND NOT EXISTS (SELECT 1 FROM simaed.matricula s WHERE s.ano_letivo::int = :ano2 AND s.matricula_id::bigint = c.id_matricula_simaed)
             GROUP BY 1, 2
             ORDER BY 3 DESC
        SQL, ['ano' => $ano, 'ano2' => $ano, 'copia' => config('migracao-simaed.data_copia_simaed')]);
    }

    /**
     * Para as matrículas carregadas que estão no Conecta: a escola, o aluno e
     * a turma no i-Educar são os mesmos do Conecta?
     */
    private function coerencia(int $ano): object
    {
        return DB::selectOne(<<<'SQL'
            WITH base AS (
                SELECT c.censo, c.ra, c.cod_turma, m.cod_matricula, m.ref_ref_cod_escola, m.ref_cod_aluno
                  FROM conecta.matricula c
                  JOIN acre.de_para_simaed d ON d.entidade = 'matricula' AND d.id_simaed = c.id_matricula_simaed::text
                  JOIN pmieducar.matricula m ON m.cod_matricula = d.id_ieducar
                 WHERE c.ano = :ano
            )
            -- Última enturmação por LATERAL + LIMIT 1: usa o índice de
            -- matricula_turma por matrícula. A versão com DISTINCT ON juntando
            -- a CTE (sem estatísticas) passou de 10 minutos com dois anos.
            SELECT count(*) AS matriculas,
                   count(*) FILTER (WHERE ece.cod_escola_inep = b.censo) AS escola_igual,
                   count(*) FILTER (WHERE da.id_ieducar = b.ref_cod_aluno) AS aluno_igual,
                   count(*) FILTER (WHERE b.cod_turma IS NOT NULL) AS com_turma_no_conecta,
                   count(*) FILTER (WHERE b.cod_turma IS NOT NULL AND dt.id_simaed = b.cod_turma::text) AS turma_igual
              FROM base b
              LEFT JOIN modules.educacenso_cod_escola ece ON ece.cod_escola = b.ref_ref_cod_escola
              LEFT JOIN acre.de_para_simaed da ON da.entidade = 'aluno' AND da.id_simaed = b.ra::text
              LEFT JOIN LATERAL (
                    SELECT mt.ref_cod_turma
                      FROM pmieducar.matricula_turma mt
                     WHERE mt.ref_cod_matricula = b.cod_matricula
                     ORDER BY mt.sequencial DESC
                     LIMIT 1
              ) u ON true
              LEFT JOIN acre.de_para_simaed dt ON dt.entidade = 'turma' AND dt.id_ieducar = u.ref_cod_turma
        SQL, ['ano' => $ano]);
    }

    /**
     * Situação no Conecta × situação no i-Educar, para as matrículas carregadas.
     *
     * @return list<object>
     */
    private function situacoes(int $ano): array
    {
        $situacaoIeducar = self::SITUACAO_IEDUCAR;

        return DB::select(<<<SQL
            SELECT coalesce(c.situacao, '(sem situação)') AS conecta, {$situacaoIeducar} AS ieducar, count(*) AS matriculas
              FROM conecta.matricula c
              JOIN acre.de_para_simaed d ON d.entidade = 'matricula' AND d.id_simaed = c.id_matricula_simaed::text
              JOIN pmieducar.matricula m ON m.cod_matricula = d.id_ieducar
             WHERE c.ano = :ano
             GROUP BY 1, 2
             ORDER BY 3 DESC
        SQL, ['ano' => $ano]);
    }

    /**
     * Matrículas por escola (código INEP) no Conecta e no i-Educar.
     *
     * @return array{iguais: int, diferentes: int, maiores_diferencas: list<object>}
     */
    private function escolas(int $ano): array
    {
        $linhas = DB::select(<<<'SQL'
            WITH c AS (SELECT censo, count(*) AS n FROM conecta.matricula WHERE ano = :ano GROUP BY 1),
                 i AS (SELECT ece.cod_escola_inep AS censo, count(*) AS n
                         FROM pmieducar.matricula m
                         JOIN modules.educacenso_cod_escola ece ON ece.cod_escola = m.ref_ref_cod_escola
                        WHERE m.ano = :ano2
                        GROUP BY 1)
            SELECT censo, coalesce(c.n, 0) AS conecta, coalesce(i.n, 0) AS ieducar,
                   coalesce(i.n, 0) - coalesce(c.n, 0) AS diferenca,
                   (SELECT p.nome FROM modules.educacenso_cod_escola e
                      JOIN pmieducar.escola es ON es.cod_escola = e.cod_escola
                      JOIN cadastro.pessoa p ON p.idpes = es.ref_idpes
                     WHERE e.cod_escola_inep = censo LIMIT 1) AS escola
              FROM c FULL JOIN i USING (censo)
             ORDER BY abs(coalesce(i.n, 0) - coalesce(c.n, 0)) DESC, censo
        SQL, ['ano' => $ano, 'ano2' => $ano]);

        $diferentes = array_filter($linhas, fn ($l) => (int) $l->diferenca !== 0);

        return [
            'iguais' => count($linhas) - count($diferentes),
            'diferentes' => count($diferentes),
            'maiores_diferencas' => array_slice(array_values($diferentes), 0, 15),
        ];
    }
}
