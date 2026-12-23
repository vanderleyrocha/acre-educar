<?php

namespace Acre\MigracaoSimaed\Carga;

/**
 * Etapa de grande volume (notas, faltas, resultados) que não registra um
 * de-para por linha. A conferência conta, no lugar do de-para, as linhas da
 * origem que não foram rejeitadas e cujo valor está gravado no i-Educar.
 */
interface ConferePorDestino
{
    /**
     * Linhas de origem() não rejeitadas na última carga e encontradas no
     * destino com o mesmo valor.
     */
    public function contarGravadas(int $ultimaCarga): int;
}
