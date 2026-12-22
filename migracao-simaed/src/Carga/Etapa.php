<?php

namespace Acre\MigracaoSimaed\Carga;

use Illuminate\Database\Query\Builder;

/**
 * Uma etapa da carga: lê uma view da área intermediária e grava no i-Educar.
 *
 * Regras para toda etapa:
 * - ser idempotente: rodar de novo não duplica nada (use o de-para);
 * - registrar cada linha de origem() como gravada ou rejeitada, com motivo;
 * - nunca apagar dado do i-Educar que não tenha vindo do SIMAED.
 */
interface Etapa
{
    /**
     * Nome usado na linha de comando e em acre.carga_simaed.
     */
    public function nome(): string;

    /**
     * Entidade registrada em acre.de_para_simaed para cada linha gravada.
     */
    public function entidade(): string;

    /**
     * View do SIMAED lida pela etapa (tabela simaed.<view>).
     */
    public function view(): string;

    /**
     * Linhas da área intermediária que a etapa processa. A conferência espera
     * que cada uma termine gravada ou rejeitada.
     */
    public function origem(): Builder;

    public function executar(Carga $carga): void;
}
