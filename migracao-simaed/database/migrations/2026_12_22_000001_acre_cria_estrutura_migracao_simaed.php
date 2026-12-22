<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Estrutura da migração do SIMAED.
 *
 * - schema simaed: área intermediária, com uma tabela por view do SIMAED,
 *   recriada a cada extração. Todas as colunas são texto: a tipagem acontece
 *   na carga, que registra o que não converter.
 * - schema acre: controle das extrações e das cargas, de-para de chaves e
 *   rejeições.
 *
 * Os dois schemas ficam fora da auditoria automática do núcleo, que só cobre
 * cadastro, modules, pmieducar, portal, public e relatorio.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SCHEMA IF NOT EXISTS acre');
        DB::statement('CREATE SCHEMA IF NOT EXISTS simaed');

        Schema::create('acre.extracao_simaed', function (Blueprint $table) {
            $table->id();
            $table->string('view', 63);
            $table->text('arquivo');
            $table->string('status', 20);
            $table->bigInteger('linhas')->nullable();
            $table->text('mensagem')->nullable();
            $table->timestampTz('iniciada_em');
            $table->timestampTz('concluida_em')->nullable();

            $table->index(['view', 'iniciada_em']);
        });

        Schema::create('acre.carga_simaed', function (Blueprint $table) {
            $table->id();
            $table->string('etapa', 60);
            $table->string('status', 20);
            $table->integer('lidas')->default(0);
            $table->integer('gravadas')->default(0);
            $table->integer('rejeitadas')->default(0);
            $table->text('mensagem')->nullable();
            $table->timestampTz('iniciada_em');
            $table->timestampTz('concluida_em')->nullable();

            $table->index(['etapa', 'iniciada_em']);
        });

        Schema::create('acre.de_para_simaed', function (Blueprint $table) {
            $table->string('entidade', 60);
            $table->string('id_simaed', 60);
            $table->bigInteger('id_ieducar');
            $table->foreignId('carga_id')->constrained('acre.carga_simaed');
            $table->timestampTz('atualizado_em');

            $table->primary(['entidade', 'id_simaed']);
            $table->index(['entidade', 'id_ieducar']);
        });

        Schema::create('acre.carga_rejeicao', function (Blueprint $table) {
            $table->id();
            $table->foreignId('carga_id')->constrained('acre.carga_simaed')->cascadeOnDelete();
            $table->string('entidade', 60);
            $table->string('id_simaed', 60);
            $table->text('motivo');
            $table->jsonb('detalhe')->nullable();
            $table->timestampTz('criado_em');

            $table->index(['entidade', 'id_simaed']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acre.carga_rejeicao');
        Schema::dropIfExists('acre.de_para_simaed');
        Schema::dropIfExists('acre.carga_simaed');
        Schema::dropIfExists('acre.extracao_simaed');

        // A área intermediária é descartável. O schema acre fica: outros
        // pacotes também o usam.
        DB::statement('DROP SCHEMA IF EXISTS simaed CASCADE');
    }
};
