<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Regionais: as instituições do SIMAED do tipo migracao-simaed.tipo_regional
 * (os 22 núcleos da SEE, um por município) => public.regional_types.
 *
 * O nome da regional é o município; a descrição guarda o nome do SIMAED. A
 * SEE não passa por aqui: ela é a instituição configurada em
 * migracao-simaed.instituicao_id. Prefeituras e a secretaria regional do
 * SIMAED ficam fora da origem desta etapa.
 */
final class Regionais extends EtapaSimaed
{
    public function nome(): string
    {
        return 'regionais';
    }

    public function entidade(): string
    {
        return 'regional';
    }

    public function view(): string
    {
        return 'instituicao';
    }

    public function origem(): Builder
    {
        return parent::origem()->where('tipo', config('migracao-simaed.tipo_regional'));
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());

        foreach ($this->origem()->orderByRaw('instituicao_id::int')->get() as $linha) {
            $carga->lida();

            $id = (int) $linha->instituicao_id;
            $nome = self::texto($linha->municipio, 191) ?? self::texto($linha->nome, 191) ?? "Regional {$id}";
            $descricao = self::texto($linha->nome, 191);

            $regional = $carga->dePara()->buscar($this->entidade(), $id)
                ?? DB::table('public.regional_types')->whereNull('deleted_at')->where('name', $nome)->value('id');

            if ($regional === null) {
                $regional = DB::table('public.regional_types')->insertGetId([
                    'name' => $nome,
                    'description' => $descricao,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                DB::table('public.regional_types')->where('id', $regional)->update([
                    'name' => $nome,
                    'description' => $descricao,
                    'updated_at' => now(),
                ]);
            }

            $carga->gravar($this->entidade(), $id, (int) $regional);
        }
    }
}
