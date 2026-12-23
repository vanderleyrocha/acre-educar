<?php

namespace Acre\MigracaoSimaed\Carga;

use Illuminate\Support\Facades\DB;

/**
 * Correspondência entre os códigos do SIMAED e os do i-Educar.
 *
 * É a única fonte para saber se um registro do SIMAED já foi carregado. Os
 * códigos do SIMAED são os mesmos do Conecta (id_matricula_simaed, ra,
 * cod_turma), o que permite conferir as cargas linha a linha.
 */
final class DeParaSimaed
{
    public function registrar(string $entidade, string|int $idSimaed, int $idIeducar, int $cargaId): void
    {
        DB::table('acre.de_para_simaed')->upsert(
            [[
                'entidade' => $entidade,
                'id_simaed' => (string) $idSimaed,
                'id_ieducar' => $idIeducar,
                'carga_id' => $cargaId,
                'atualizado_em' => now(),
            ]],
            ['entidade', 'id_simaed'],
            ['id_ieducar', 'carga_id', 'atualizado_em']
        );
    }

    /**
     * Registra muitos de-paras de uma vez.
     *
     * @param  array<string|int, int>  $mapa  id do SIMAED => id do i-Educar
     */
    public function registrarLote(string $entidade, array $mapa, int $cargaId, int $tamanho = 2000): void
    {
        $agora = now();

        foreach (array_chunk($mapa, $tamanho, true) as $lote) {
            $linhas = [];

            foreach ($lote as $idSimaed => $idIeducar) {
                $linhas[] = [
                    'entidade' => $entidade,
                    'id_simaed' => (string) $idSimaed,
                    'id_ieducar' => $idIeducar,
                    'carga_id' => $cargaId,
                    'atualizado_em' => $agora,
                ];
            }

            DB::table('acre.de_para_simaed')->upsert($linhas, ['entidade', 'id_simaed'], ['id_ieducar', 'carga_id', 'atualizado_em']);
        }
    }

    public function buscar(string $entidade, string|int $idSimaed): ?int
    {
        $id = DB::table('acre.de_para_simaed')
            ->where('entidade', $entidade)
            ->where('id_simaed', (string) $idSimaed)
            ->value('id_ieducar');

        return $id === null ? null : (int) $id;
    }

    /**
     * @return array<string, int> id_simaed => id_ieducar
     */
    public function mapa(string $entidade): array
    {
        return DB::table('acre.de_para_simaed')
            ->where('entidade', $entidade)
            ->pluck('id_ieducar', 'id_simaed')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public function contar(string $entidade): int
    {
        return DB::table('acre.de_para_simaed')->where('entidade', $entidade)->count();
    }
}
