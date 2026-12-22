<?php

use Acre\MigracaoSimaed\Carga\Etapas\Turnos;

return [

    /*
     * Pasta com os arquivos exportados pelo scripts/extrair-views.ps1:
     * <view>.cols (colunas) e <view>.dat (dados do bcp).
     */
    'diretorio' => env('ACRE_SIMAED_DIRETORIO', storage_path('app/simaed')),

    /*
     * Linhas enviadas ao PostgreSQL por COPY de cada vez.
     */
    'tamanho_lote' => (int) env('ACRE_SIMAED_TAMANHO_LOTE', 5000),

    /*
     * Etapas de carga, na ordem em que rodam. A ordem segue o mapeamento do
     * plano (domínios, rede, calendário, currículo, pessoas, turmas,
     * matrículas, diário, resultados, histórico).
     */
    'etapas' => [
        Turnos::class,
    ],

    /*
     * Turno do SIMAED (TB_TURNO.ID_TURNO) => pmieducar.turma_turno.id.
     * Os turnos intermediários do SIMAED (8 e 9) não têm equivalente no
     * i-Educar e ficam rejeitados até a SEE decidir o destino.
     */
    'turnos' => [
        1 => 1, // Manhã => Matutino
        3 => 2, // Tarde => Vespertino
        5 => 3, // Noite => Noturno
        7 => 4, // Integral => Integral
    ],

];
