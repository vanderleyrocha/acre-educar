<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avisos da carga: linhas gravadas, mas que merecem revisão (por exemplo,
 * cadastros unificados ou CPF descartado por conflito). Diferente de
 * acre.carga_rejeicao, que guarda o que não foi gravado.
 *
 * Como nas rejeições, o detalhe guarda códigos, nunca dados pessoais.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acre.carga_aviso', function (Blueprint $table) {
            $table->id();
            $table->foreignId('carga_id')->constrained('acre.carga_simaed')->cascadeOnDelete();
            $table->string('entidade', 60);
            $table->string('id_simaed', 60);
            $table->string('tipo', 60);
            $table->text('motivo');
            $table->jsonb('detalhe')->nullable();
            $table->timestampTz('criado_em');

            $table->index(['entidade', 'id_simaed']);
            $table->index(['carga_id', 'tipo']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acre.carga_aviso');
    }
};
