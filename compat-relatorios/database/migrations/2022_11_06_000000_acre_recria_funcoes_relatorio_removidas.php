<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Recria as funções do schema relatorio que o núcleo removeu em
 * 2026_03_10_181959_remove_relatorio_functions e que o pacote de relatórios
 * (ramo 2.11) ainda usa.
 *
 * A data no nome do arquivo é proposital: a migration precisa rodar antes de
 * 2022_11_06_192000_add_report_view_historic_eja, do pacote de relatórios,
 * que cria uma view que depende de relatorio.prioridade_historico.
 */
return new class extends Migration
{
    /**
     * Função => assinatura, usada para remover no down().
     */
    private const FUNCOES = [
        'get_mae_aluno' => 'integer',
        'get_max_sequencial_matricula' => 'integer',
        'get_media_geral_turma' => 'integer, integer',
        'get_media_turma' => 'integer, integer, integer',
        'get_nacionalidade' => 'numeric',
        'get_nota_exame' => 'integer, integer',
        'get_pai_aluno' => 'integer',
        'get_qtde_alunos' => 'integer, integer',
        'get_total_falta_componente' => 'integer, integer',
        'get_total_geral_falta_componente' => 'integer',
        'prioridade_historico' => 'numeric',
    ];

    public function up(): void
    {
        // O núcleo deixou de criar a extensão em 2026 (commit b33cbca58), mas a
        // view relatorio.view_historico_eja usa relatorio.hstore() e o operador ->.
        DB::unprepared('CREATE EXTENSION IF NOT EXISTS hstore WITH SCHEMA relatorio');

        foreach (array_keys(self::FUNCOES) as $funcao) {
            DB::unprepared(file_get_contents(__DIR__ . "/../sqls/relatorio.{$funcao}.sql"));
        }
    }

    /**
     * A extensão hstore não é removida: outros objetos podem depender dela.
     */
    public function down(): void
    {
        foreach (self::FUNCOES as $funcao => $assinatura) {
            DB::unprepared("DROP FUNCTION IF EXISTS relatorio.{$funcao}({$assinatura})");
        }
    }
};
