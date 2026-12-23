<?php

namespace Acre\MigracaoSimaed\Carga;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Valores fixos da rede usados pelas etapas: a instituição de destino (a SEE)
 * e o usuário registrado como autor dos cadastros.
 */
final class Contexto
{
    public static function instituicao(): int
    {
        $id = (int) config('migracao-simaed.instituicao_id');

        if (!DB::table('pmieducar.instituicao')->where('cod_instituicao', $id)->exists()) {
            throw new RuntimeException("A instituição {$id} não existe em pmieducar.instituicao. Configure ACRE_SIMAED_INSTITUICAO_ID.");
        }

        return $id;
    }

    /**
     * Eleva o limite de memória do PHP para as etapas em lote, se o limite
     * atual for menor que migracao-simaed.memoria. Nunca reduz.
     */
    public static function memoria(): void
    {
        $desejado = (string) config('migracao-simaed.memoria', '1G');
        $atual = (string) ini_get('memory_limit');

        if ($atual !== '-1' && self::bytes($atual) < self::bytes($desejado)) {
            ini_set('memory_limit', $desejado);
        }
    }

    private static function bytes(string $valor): int
    {
        $numero = (int) $valor;

        return match (strtoupper(substr(trim($valor), -1))) {
            'G' => $numero * 1024 ** 3,
            'M' => $numero * 1024 ** 2,
            'K' => $numero * 1024,
            default => $numero,
        };
    }

    public static function usuario(): int
    {
        $id = (int) config('migracao-simaed.usuario_id');

        if (!DB::table('pmieducar.usuario')->where('cod_usuario', $id)->exists()) {
            throw new RuntimeException("O usuário {$id} não existe em pmieducar.usuario. Configure ACRE_SIMAED_USUARIO_ID.");
        }

        return $id;
    }
}
