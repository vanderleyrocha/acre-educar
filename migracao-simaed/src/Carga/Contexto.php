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

    public static function usuario(): int
    {
        $id = (int) config('migracao-simaed.usuario_id');

        if (!DB::table('pmieducar.usuario')->where('cod_usuario', $id)->exists()) {
            throw new RuntimeException("O usuário {$id} não existe em pmieducar.usuario. Configure ACRE_SIMAED_USUARIO_ID.");
        }

        return $id;
    }
}
