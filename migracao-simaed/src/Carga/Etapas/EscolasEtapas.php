<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Contexto;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;

/**
 * Etapas ofertadas por escola (view integracao.escola_etapa) =>
 * pmieducar.escola_serie e pmieducar.escola_curso.
 *
 * Os anos letivos de cada oferta vêm das matrículas carregadas em
 * simaed.matricula (escola + etapa). Sem matrícula, a oferta é gravada sem
 * anos. Os anos já gravados no i-Educar são mantidos (união).
 *
 * A chave no de-para é "escola:etapa" do SIMAED, e o id do i-Educar é a série.
 */
final class EscolasEtapas extends EtapaSimaed
{
    public function nome(): string
    {
        return 'escolas_etapas';
    }

    public function entidade(): string
    {
        return 'escola_etapa';
    }

    public function view(): string
    {
        return 'escola_etapa';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());

        $usuario = Contexto::usuario();
        $escolas = $carga->dePara()->mapa('escola');
        $series = $carga->dePara()->mapa('etapa');
        $cursos = DB::table('pmieducar.serie')->whereIn('cod_serie', array_values($series))->pluck('ref_cod_curso', 'cod_serie');
        $anos = $this->anosPorOferta();

        foreach ($this->origem()->orderByRaw('escola_id::int, etapa_id::int')->get() as $linha) {
            $carga->lida();

            $chave = "{$linha->escola_id}:{$linha->etapa_id}";
            $escola = $escolas[$linha->escola_id] ?? null;
            $serie = $series[$linha->etapa_id] ?? null;

            if ($escola === null) {
                $carga->rejeitar($this->entidade(), $chave, 'Escola não carregada (fora do recorte ou rejeitada na etapa de escolas).');

                continue;
            }

            if ($serie === null) {
                $carga->rejeitar($this->entidade(), $chave, 'Etapa de ensino não carregada.');

                continue;
            }

            $anosDaOferta = $anos[$chave] ?? [];

            $this->ofertar('pmieducar.escola_serie', ['ref_cod_escola' => $escola, 'ref_cod_serie' => $serie], $anosDaOferta, $usuario);
            $this->ofertar('pmieducar.escola_curso', ['ref_cod_escola' => $escola, 'ref_cod_curso' => (int) $cursos[$serie]], $anosDaOferta, $usuario);

            $carga->gravar($this->entidade(), $chave, $serie);
        }
    }

    /**
     * @return array<string, list<int>> "escola:etapa" => anos letivos
     */
    private function anosPorOferta(): array
    {
        if (!Staging::existe('matricula')) {
            return [];
        }

        return DB::table('simaed.matricula')
            ->whereNotNull('ano_letivo')
            ->selectRaw("escola_id || ':' || etapa_id as chave, array_agg(distinct ano_letivo::int order by ano_letivo::int) as anos")
            ->groupBy('escola_id', 'etapa_id')
            ->pluck('anos', 'chave')
            ->map(fn (string $anos) => array_map('intval', array_filter(explode(',', trim($anos, '{}')), 'strlen')))
            ->all();
    }

    /**
     * Cria a oferta ou soma os anos letivos aos que ela já tem.
     *
     * @param  array<string, int>  $chave
     * @param  list<int>  $anos
     */
    private function ofertar(string $tabela, array $chave, array $anos, int $usuario): void
    {
        $atual = DB::table($tabela)->where($chave)->value('anos_letivos');

        if ($atual === null && !DB::table($tabela)->where($chave)->exists()) {
            DB::table($tabela)->insert($chave + [
                'anos_letivos' => self::arrayPostgres($anos),
                'ativo' => 1,
                'ref_usuario_cad' => $usuario,
                'data_cadastro' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        $existentes = $atual === null ? [] : array_map('intval', array_filter(explode(',', trim($atual, '{}')), 'strlen'));
        $todos = array_values(array_unique(array_merge($existentes, $anos)));
        sort($todos);

        DB::table($tabela)->where($chave)->update([
            'anos_letivos' => self::arrayPostgres($todos),
            'ativo' => 1,
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  list<int>  $valores
     */
    private static function arrayPostgres(array $valores): string
    {
        return '{' . implode(',', $valores) . '}';
    }
}
