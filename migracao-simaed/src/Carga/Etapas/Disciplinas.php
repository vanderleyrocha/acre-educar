<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Contexto;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;

/**
 * Disciplinas (view integracao.disciplina) => modules.componente_curricular.
 *
 * No SIMAED, a disciplina se chama "área de conhecimento". A área do
 * i-Educar (modules.area_conhecimento) vem do código de disciplina do Censo,
 * pela tabela migracao-simaed.areas (áreas da BNCC).
 */
final class Disciplinas extends EtapaSimaed
{
    public function nome(): string
    {
        return 'disciplinas';
    }

    public function entidade(): string
    {
        return 'disciplina';
    }

    public function view(): string
    {
        return 'disciplina';
    }

    public function executar(Carga $carga): void
    {
        Staging::exigir($this->view());

        $instituicao = Contexto::instituicao();
        $areas = [];

        foreach ($this->origem()->orderByRaw('disciplina_id::int')->get() as $linha) {
            $carga->lida();

            $id = (int) $linha->disciplina_id;
            $codigoCenso = self::inteiro($linha->disciplina_censo_codigo);
            $nomeArea = $this->area($codigoCenso);
            $areas[$nomeArea] ??= $this->areaDeConhecimento($nomeArea, $instituicao);

            $nome = self::texto($linha->nome, 500) ?? "Disciplina {$id}";

            $componente = [
                'instituicao_id' => $instituicao,
                'area_conhecimento_id' => $areas[$nomeArea],
                'nome' => $nome,
                'abreviatura' => self::texto($linha->sigla, 25) ?? mb_substr($nome, 0, 25),
                'tipo_base' => (int) config("migracao-simaed.tipo_base.{$codigoCenso}", 1),
                'codigo_educacenso' => $codigoCenso,
                'updated_at' => now(),
            ];

            $existente = $carga->dePara()->buscar($this->entidade(), $id);

            if ($existente !== null) {
                DB::table('modules.componente_curricular')->where('id', $existente)->update($componente);
            } else {
                $existente = (int) DB::table('modules.componente_curricular')->insertGetId($componente);
            }

            $carga->gravar($this->entidade(), $id, $existente);
        }
    }

    private function area(?int $codigoCenso): string
    {
        foreach (config('migracao-simaed.areas', []) as $area => $codigos) {
            if ($codigoCenso !== null && in_array($codigoCenso, $codigos, true)) {
                return $area;
            }
        }

        return config('migracao-simaed.area_padrao', 'Outras áreas');
    }

    private function areaDeConhecimento(string $nome, int $instituicao): int
    {
        $existente = DB::table('modules.area_conhecimento')
            ->where('instituicao_id', $instituicao)
            ->whereRaw('lower(nome) = lower(?)', [$nome])
            ->value('id');

        return $existente !== null
            ? (int) $existente
            : (int) DB::table('modules.area_conhecimento')->insertGetId([
                'instituicao_id' => $instituicao,
                'nome' => $nome,
                'updated_at' => now(),
            ]);
    }
}
