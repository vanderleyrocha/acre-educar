<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Retrato do Conecta para conferir a migração (seção 5.3 do plano).
 *
 * conecta.matricula guarda, por ano, só as colunas de controle das matrículas
 * do SIMAED que o Conecta tem: códigos, escola, turma, etapa, situação e
 * datas. Nenhum dado pessoal (nome, CPF, nascimento, endereço) é copiado.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SCHEMA IF NOT EXISTS conecta');

        Schema::create('conecta.matricula', function (Blueprint $table) {
            $table->smallInteger('ano');
            $table->bigInteger('id_matricula_simaed');
            $table->bigInteger('ra')->nullable();
            $table->bigInteger('censo')->nullable();
            $table->bigInteger('cod_turma')->nullable();
            $table->text('nivel')->nullable();
            $table->text('modalidade')->nullable();
            $table->text('etapa')->nullable();
            $table->text('tipo_matricula')->nullable();
            $table->text('rede')->nullable();
            $table->text('exclusivo_aee')->nullable();
            $table->text('situacao')->nullable();
            $table->date('data_matricula')->nullable();
            $table->date('data_encerramento')->nullable();

            $table->primary(['ano', 'id_matricula_simaed']);
        });

        Schema::create('acre.retrato_conecta', function (Blueprint $table) {
            $table->id();
            $table->smallInteger('ano');
            $table->string('banco', 100);
            $table->integer('linhas');
            $table->timestampTz('dados_ate')->nullable();
            $table->timestampTz('extraido_em');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acre.retrato_conecta');
        DB::statement('DROP SCHEMA IF EXISTS conecta CASCADE');
    }
};
