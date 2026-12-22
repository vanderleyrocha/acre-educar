<?php

namespace Acre\MigracaoSimaed\Carga;

use Illuminate\Support\Facades\DB;

/**
 * Oferta de série e curso por escola (pmieducar.escola_serie e
 * pmieducar.escola_curso), com os anos letivos em que valem.
 *
 * A turma do i-Educar exige a oferta (chave estrangeira de turma para
 * escola_serie), por isso a etapa de turmas também garante as ofertas.
 */
final class Ofertas
{
    /**
     * Cria a oferta de série e de curso ou soma os anos aos que ela já tem.
     *
     * @param  list<int>  $anos
     */
    public static function garantir(int $escola, int $serie, int $curso, array $anos, int $usuario): void
    {
        self::ofertar('pmieducar.escola_serie', ['ref_cod_escola' => $escola, 'ref_cod_serie' => $serie], $anos, $usuario);
        self::ofertar('pmieducar.escola_curso', ['ref_cod_escola' => $escola, 'ref_cod_curso' => $curso], $anos, $usuario);
    }

    /**
     * @param  array<string, int>  $chave
     * @param  list<int>  $anos
     */
    private static function ofertar(string $tabela, array $chave, array $anos, int $usuario): void
    {
        $atual = DB::table($tabela)->where($chave)->first(['anos_letivos']);

        if ($atual === null) {
            DB::table($tabela)->insert($chave + [
                'anos_letivos' => self::arrayPostgres(self::normalizar($anos)),
                'ativo' => 1,
                'ref_usuario_cad' => $usuario,
                'data_cadastro' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        $todos = self::normalizar([...self::lerArray($atual->anos_letivos), ...$anos]);

        DB::table($tabela)->where($chave)->update([
            'anos_letivos' => self::arrayPostgres($todos),
            'ativo' => 1,
            'updated_at' => now(),
        ]);
    }

    /**
     * @return list<int>
     */
    public static function lerArray(?string $valor): array
    {
        return $valor === null
            ? []
            : array_map('intval', array_filter(explode(',', trim($valor, '{}')), 'strlen'));
    }

    /**
     * @param  list<int>  $anos
     * @return list<int>
     */
    private static function normalizar(array $anos): array
    {
        $anos = array_values(array_unique($anos));
        sort($anos);

        return $anos;
    }

    /**
     * @param  list<int>  $valores
     */
    private static function arrayPostgres(array $valores): string
    {
        return '{' . implode(',', $valores) . '}';
    }
}
