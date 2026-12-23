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
 * Faltas (view integracao.falta) => modules.falta_aluno (falta por
 * componente) e modules.falta_componente_curricular.
 *
 * - Cada ficha de faltas vai para a matrícula, o componente e a etapa da sua
 *   divisão: a divisão de frequência leva à etapa da divisão de nota que ela
 *   acompanha (acre.mapa_divisao).
 * - Quantidade: faltas menos faltas abonadas, porque o i-Educar não tem abono
 *   e calcula a frequência pela quantidade gravada.
 * - Duas fichas para a mesma matrícula, componente e etapa: fica a mais
 *   recente, e a outra é rejeitada.
 */
final class Faltas extends EtapaSimaed implements ConferePorDestino
{
    private const int FALTA_POR_COMPONENTE = 2;

    private const string TEMPORARIA = 'acre_carga_falta';

    public function nome(): string
    {
        return 'faltas';
    }

    public function entidade(): string
    {
        return 'falta';
    }

    public function view(): string
    {
        return 'falta';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());
        MapasAvaliacao::atualizar();

        $carga->lida($this->origem()->count());
        $this->classificar();

        $carga->registrarRejeicoes(DB::affectingStatement(
            'INSERT INTO acre.carga_rejeicao (carga_id, entidade, id_simaed, motivo, criado_em)
             SELECT ?, ?, falta_id, motivo, now() FROM ' . self::TEMPORARIA . ' WHERE motivo IS NOT NULL',
            [$carga->id, $this->entidade()]
        ));

        Auditoria::suspensa(['modules.falta_aluno', 'modules.falta_componente_curricular'], function () {
            DB::statement('INSERT INTO modules.falta_aluno (matricula_id, tipo_falta)
                SELECT DISTINCT matricula, ' . self::FALTA_POR_COMPONENTE . ' FROM ' . self::TEMPORARIA . ' WHERE motivo IS NULL
                ON CONFLICT (matricula_id) DO NOTHING');

            DB::statement(<<<'SQL'
                INSERT INTO modules.falta_componente_curricular (falta_aluno_id, componente_curricular_id, etapa, quantidade)
                SELECT fa.id, t.componente, t.etapa, t.quantidade
                FROM acre_carga_falta t
                JOIN modules.falta_aluno fa ON fa.matricula_id = t.matricula
                WHERE t.motivo IS NULL
                ON CONFLICT (falta_aluno_id, componente_curricular_id, etapa) DO UPDATE SET quantidade = EXCLUDED.quantidade
                WHERE modules.falta_componente_curricular.quantidade IS DISTINCT FROM EXCLUDED.quantidade
                SQL);
        });

        DB::statement('ANALYZE modules.falta_aluno');
        DB::statement('ANALYZE modules.falta_componente_curricular');

        $carga->registrarGravadas((int) DB::table(self::TEMPORARIA)->whereNull('motivo')->count());
    }

    private function classificar(): void
    {
        $schema = Staging::SCHEMA;

        DB::statement('DROP TABLE IF EXISTS ' . self::TEMPORARIA);
        DB::statement(<<<SQL
            CREATE TEMPORARY TABLE acre_carga_falta AS
            SELECT f.falta_id, mp.id_ieducar::int AS matricula, mc.componente_curricular_id AS componente, md.etapa,
                   {$this->quantidade('f')} AS quantidade,
                   CASE
                       WHEN f.matricula_id IS NULL THEN 'Falta sem matrícula no SIMAED.'
                       WHEN mp.id_ieducar IS NULL THEN 'Matrícula não carregada.'
                       WHEN md.divisao_id IS NULL THEN 'Divisão de avaliação desconhecida.'
                       WHEN md.etapa IS NULL OR md.tipo NOT IN ('nota', 'frequencia') THEN 'Falta em divisão sem etapa no i-Educar (recuperação).'
                       WHEN mc.componente_curricular_id IS NULL THEN 'Componente não carregado.'
                   END AS motivo
            FROM {$schema}.falta f
            LEFT JOIN acre.de_para_simaed mp ON mp.entidade = 'matricula' AND mp.id_simaed = f.matricula_id
            LEFT JOIN acre.mapa_divisao md ON md.divisao_id = f.divisao_id
            LEFT JOIN acre.mapa_componente mc ON mc.programa_id = f.programa_id AND mc.componente_id = f.componente_id
            SQL);

        DB::statement(<<<'SQL'
            UPDATE acre_carga_falta t SET motivo = 'Falta repetida para a mesma matrícula, componente e etapa: ficou a mais recente.'
            FROM (
                SELECT falta_id, row_number() OVER (PARTITION BY matricula, componente, etapa ORDER BY falta_id::bigint DESC) AS ordem
                FROM acre_carga_falta WHERE motivo IS NULL
            ) d
            WHERE d.falta_id = t.falta_id AND d.ordem > 1
            SQL);
    }

    private function quantidade(string $f): string
    {
        return "greatest(coalesce(NULLIF(trim({$f}.faltas), '')::numeric, 0) - coalesce(NULLIF(trim({$f}.faltas_abonadas), '')::numeric, 0), 0)::int";
    }

    public function contarGravadas(int $ultimaCarga): int
    {
        $schema = Staging::SCHEMA;

        return (int) DB::selectOne(<<<SQL
            SELECT count(*) AS total
            FROM {$schema}.falta f
            JOIN acre.de_para_simaed mp ON mp.entidade = 'matricula' AND mp.id_simaed = f.matricula_id
            JOIN acre.mapa_divisao md ON md.divisao_id = f.divisao_id
            JOIN acre.mapa_componente mc ON mc.programa_id = f.programa_id AND mc.componente_id = f.componente_id
            JOIN modules.falta_aluno fa ON fa.matricula_id = mp.id_ieducar
            JOIN modules.falta_componente_curricular d ON d.falta_aluno_id = fa.id
                AND d.componente_curricular_id = mc.componente_curricular_id AND d.etapa = md.etapa
            WHERE d.quantidade = {$this->quantidade('f')}
              AND NOT EXISTS (
                  SELECT 1 FROM acre.carga_rejeicao r
                  WHERE r.carga_id = ? AND r.entidade = 'falta' AND r.id_simaed = f.falta_id
              )
            SQL, [$ultimaCarga])->total;
    }
}
