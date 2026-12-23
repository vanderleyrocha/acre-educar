<?php

namespace Acre\MigracaoSimaed\Carga;

use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Base das etapas: por padrão, a origem é a view inteira.
 */
abstract class EtapaSimaed implements Etapa
{
    public function origem(): Builder
    {
        return DB::table(Staging::SCHEMA . '.' . $this->view());
    }

    /**
     * Converte um valor da área intermediária (texto) em inteiro.
     */
    protected static function inteiro(?string $valor): ?int
    {
        $valor = $valor === null ? null : trim($valor);

        return $valor === null || $valor === '' || !is_numeric($valor) ? null : (int) $valor;
    }

    /**
     * Converte um valor da área intermediária (texto) em decimal.
     */
    protected static function decimal(?string $valor): ?float
    {
        $valor = $valor === null ? null : str_replace(',', '.', trim($valor));

        return $valor === null || $valor === '' || !is_numeric($valor) ? null : (float) $valor;
    }

    /**
     * Grava as linhas em blocos de migracao-simaed.tamanho_lote_gravacao.
     *
     * @param  list<array<string, mixed>>  $linhas
     * @param  list<string>  $chave
     * @param  list<string>  $atualizar
     */
    protected static function upsert(string $tabela, array $linhas, array $chave, array $atualizar): void
    {
        foreach (array_chunk($linhas, (int) config('migracao-simaed.tamanho_lote_gravacao', 1000)) as $lote) {
            DB::table($tabela)->upsert($lote, $chave, $atualizar);
        }
    }

    /**
     * Reserva n valores da sequência de uma vez.
     *
     * @return list<int>
     */
    protected static function reservar(string $sequencia, int $quantidade): array
    {
        if ($quantidade === 0) {
            return [];
        }

        return array_map(
            fn ($linha) => (int) $linha->id,
            DB::select('SELECT nextval(?::regclass) AS id FROM generate_series(1, ?)', [$sequencia, $quantidade])
        );
    }

    /**
     * Texto aparado; vazio vira nulo.
     */
    protected static function texto(?string $valor, ?int $limite = null): ?string
    {
        $valor = $valor === null ? null : trim($valor);

        if ($valor === null || $valor === '') {
            return null;
        }

        return $limite === null ? $valor : mb_substr($valor, 0, $limite);
    }
}
