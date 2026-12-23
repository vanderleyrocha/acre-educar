<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A chave do SIMAED nas tabelas de controle passa de 60 para 255 caracteres:
 * os componentes próprios usam "disciplina:nome normalizado", e há nomes do
 * Novo Ensino Médio com mais de 60 caracteres.
 */
return new class extends Migration
{
    private const array TABELAS = ['acre.de_para_simaed', 'acre.carga_rejeicao', 'acre.carga_aviso'];

    public function up(): void
    {
        foreach (self::TABELAS as $tabela) {
            DB::statement("ALTER TABLE {$tabela} ALTER COLUMN id_simaed TYPE varchar(255)");
        }
    }

    public function down(): void
    {
        foreach (self::TABELAS as $tabela) {
            DB::statement("ALTER TABLE {$tabela} ALTER COLUMN id_simaed TYPE varchar(60)");
        }
    }
};
