<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mapas usados pelas etapas de notas, faltas e resultados, recriados a cada
 * carga (ver Acre\MigracaoSimaed\Carga\Avaliacao\MapasAvaliacao):
 *
 * - acre.mapa_divisao: divisão de avaliação do SIMAED => tipo (nota,
 *   recuperacao, final, frequencia ou sem_equivalente) e etapa do i-Educar
 *   ('1' a '4' ou 'Rc');
 * - acre.mapa_componente: item do programa pedagógico do SIMAED => componente
 *   curricular do i-Educar.
 *
 * Com eles, as etapas gravam e conferem milhões de linhas em SQL, sem um
 * de-para por linha.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('acre.mapa_divisao', function (Blueprint $table) {
            $table->string('divisao_id', 20)->primary();
            $table->string('criterio_id', 20);
            $table->string('tipo', 20);
            $table->string('etapa', 2)->nullable();
        });

        Schema::create('acre.mapa_componente', function (Blueprint $table) {
            $table->string('programa_id', 20);
            $table->string('componente_id', 20);
            $table->integer('componente_curricular_id');

            $table->primary(['programa_id', 'componente_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('acre.mapa_componente');
        Schema::dropIfExists('acre.mapa_divisao');
    }
};
