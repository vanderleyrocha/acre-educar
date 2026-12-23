<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Auditoria;
use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Contexto;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Carga\Ofertas;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Support\Facades\DB;

/**
 * Componentes da turma (view integracao.turma_componente, a "programação
 * pedagógica" do SIMAED) e matriz curricular (programa_componente) =>
 * modules.componente_curricular_turma, componente_curricular_ano_escolar e
 * pmieducar.escola_serie_disciplina.
 *
 * - O componente do SIMAED é um item do programa, com nome próprio, ligado a
 *   uma disciplina. Quando o nome (sem acentos nem pontuação) é o da
 *   disciplina, vai para o componente curricular da disciplina. Quando não é
 *   (Projeto de Vida, Eletiva, trilhas do Novo Ensino Médio, que o SIMAED põe
 *   em disciplinas como "Outras"), vira um componente curricular próprio,
 *   pela chave disciplina + nome, na mesma área da disciplina. O AEE não tem
 *   disciplina e vira um componente da área padrão.
 * - A série é a da etapa do programa, que precisa ser uma das etapas da
 *   turma. Na multisseriada, o componente fica uma vez na turma, com a série
 *   de menor ordem (chave do i-Educar: componente + turma).
 * - Carga horária e horas por falta vêm da matriz (programa_componente). Na
 *   série e na escola, a carga é a da matriz mais usada no ano mais recente;
 *   os anos letivos se somam aos que já estão gravados.
 */
final class ComponentesTurma extends EtapaSimaed
{
    private const string AREA_SEM_DISCIPLINA = 'sem_disciplina';

    public function nome(): string
    {
        return 'componentes_turma';
    }

    public function entidade(): string
    {
        return 'turma_componente';
    }

    public function view(): string
    {
        return 'turma_componente';
    }

    public function executar(Carga $carga): void
    {
        foreach ([$this->view(), 'programa_componente', 'programa_pedagogico', 'turma', 'turma_etapa', 'disciplina'] as $view) {
            Staging::exigir($view);
        }

        Contexto::memoria();
        $dePara = $carga->dePara();
        $turmas = $dePara->mapa('turma');
        $series = $dePara->mapa('etapa');
        $disciplinas = $dePara->mapa('disciplina');
        $componentes = $this->componentesProprios($carga, $disciplinas);

        $dadosTurma = DB::table('pmieducar.turma')
            ->whereIn('cod_turma', DB::table('acre.de_para_simaed')->where('entidade', 'turma')->select('id_ieducar'))
            ->get(['cod_turma', 'ref_ref_cod_escola', 'ano'])
            ->keyBy('cod_turma');
        $ordemSerie = DB::table('pmieducar.serie')->pluck('etapa_curso', 'cod_serie')->all();

        $porTurma = [];
        $porSerie = [];
        $porEscola = [];
        $mapa = [];

        foreach ($this->ler()->cursor() as $linha) {
            $carga->lida();
            $id = (string) $linha->turma_componente_id;
            $turma = $turmas[$linha->turma_id] ?? null;
            $serie = $series[$linha->etapa_id] ?? null;
            $componente = $linha->propria
                ? $componentes[self::chave($linha)] ?? null
                : $disciplinas[$linha->disciplina_id] ?? null;

            $motivo = match (true) {
                $turma === null || !isset($dadosTurma[$turma]) => 'Turma não carregada.',
                !$linha->etapa_da_turma => 'A etapa do programa não é uma das etapas da turma.',
                $serie === null => 'Etapa do programa não carregada.',
                $componente === null => 'Disciplina não carregada.',
                default => null,
            };

            if ($motivo !== null) {
                $carga->rejeitar($this->entidade(), $id, $motivo, ['turma_id' => $linha->turma_id, 'componente' => $linha->componente]);

                continue;
            }

            $escola = (int) $dadosTurma[$turma]->ref_ref_cod_escola;
            $ano = (int) $dadosTurma[$turma]->ano;
            $horas = $linha->carga_horas === null ? null : (float) $linha->carga_horas + ((float) $linha->carga_minutos) / 60;
            $horaFalta = self::decimal($linha->duracao_aula_minutos);
            $horaFalta = $horaFalta === null || $horaFalta <= 0 ? null : round($horaFalta / 60, 4);
            $mapa[$id] = $componente;

            $atual = $porTurma["{$componente}:{$turma}"] ?? null;

            if ($atual === null || ($ordemSerie[$serie] ?? 0) < ($ordemSerie[$atual['ano_escolar_id']] ?? 0)) {
                $porTurma["{$componente}:{$turma}"] = [
                    'componente_curricular_id' => $componente,
                    'turma_id' => $turma,
                    'ano_escolar_id' => $serie,
                    'escola_id' => $escola,
                    'carga_horaria' => $horas,
                ];
            }

            $chaveSerie = "{$componente}:{$serie}";
            $porSerie[$chaveSerie]['anos'][$ano] = true;
            $porSerie[$chaveSerie]['cargas'][$ano][self::chaveCarga($horas, $horaFalta, null)] = ($porSerie[$chaveSerie]['cargas'][$ano][self::chaveCarga($horas, $horaFalta, null)] ?? 0) + 1;

            $chaveEscola = "{$componente}:{$serie}:{$escola}";
            $aulas = self::inteiro($linha->aulas_semanais);
            $porEscola[$chaveEscola]['anos'][$ano] = true;
            $porEscola[$chaveEscola]['cargas'][$ano][self::chaveCarga($horas, $horaFalta, $aulas)] = ($porEscola[$chaveEscola]['cargas'][$ano][self::chaveCarga($horas, $horaFalta, $aulas)] ?? 0) + 1;
        }

        Auditoria::suspensa(['modules.componente_curricular_turma', 'modules.componente_curricular_ano_escolar', 'pmieducar.escola_serie_disciplina'], function () use ($carga, $porTurma, $porSerie, $porEscola, $mapa) {
            $agora = now();

            self::upsert(
                'modules.componente_curricular_turma',
                array_map(fn ($l) => $l + ['docente_vinculado' => 1, 'etapas_especificas' => 0, 'updated_at' => $agora], array_values($porTurma)),
                ['componente_curricular_id', 'turma_id'],
                ['ano_escolar_id', 'escola_id', 'carga_horaria', 'updated_at']
            );

            $this->gravarSeries($porSerie, $agora);
            $this->gravarEscolas($carga, $porEscola, $agora);
            $carga->gravarLote($this->entidade(), $mapa);
        });
    }

    /**
     * Linhas da origem com a matriz, a etapa do programa e o nome normalizado.
     */
    private function ler(): \Illuminate\Database\Query\Builder
    {
        $normalizar = fn (string $coluna) => "trim(regexp_replace(upper(translate(trim({$coluna}), 'áàâãäéèêëíìîïóòôõöúùûüçÁÀÂÃÄÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇ', 'aaaaaeeeeiiiiooooouuuucAAAAAEEEEIIIIOOOOOUUUUC')), '[^A-Z0-9]+', ' ', 'g'))";

        return DB::table(Staging::SCHEMA . '.turma_componente as tc')
            ->leftJoin(Staging::SCHEMA . '.programa_pedagogico as pp', 'pp.programa_id', '=', 'tc.programa_id')
            ->leftJoin(Staging::SCHEMA . '.programa_componente as pc', function ($j) {
                $j->on('pc.programa_id', '=', 'tc.programa_id')->on('pc.componente_id', '=', 'tc.componente_id');
            })
            ->leftJoin(Staging::SCHEMA . '.disciplina as d', 'd.disciplina_id', '=', 'tc.disciplina_id')
            ->orderByRaw('tc.turma_componente_id::bigint')
            ->selectRaw(implode(', ', [
                'tc.turma_componente_id', 'tc.turma_id', 'tc.disciplina_id', 'tc.componente', 'pp.etapa_id',
                'pc.carga_horas', 'pc.carga_minutos', 'pc.aulas_semanais', 'pc.duracao_aula_minutos',
                "EXISTS (SELECT 1 FROM simaed.turma_etapa te WHERE te.turma_id = tc.turma_id AND te.etapa_id = pp.etapa_id) AS etapa_da_turma",
                "{$normalizar('tc.componente')} AS nome_normalizado",
                "(tc.disciplina_id IS NULL OR {$normalizar('tc.componente')} IS DISTINCT FROM {$normalizar('d.nome')}) AS propria",
            ]));
    }

    private static function chave(object $linha): string
    {
        return ($linha->disciplina_id ?? '0') . ':' . $linha->nome_normalizado;
    }

    private static function chaveCarga(?float $carga, ?float $horaFalta, ?int $aulas): string
    {
        return json_encode([$carga, $horaFalta, $aulas]);
    }

    /**
     * Cria (ou atualiza) os componentes curriculares próprios: um por
     * disciplina + nome normalizado, com o nome mais usado.
     *
     * @param  array<string, int>  $disciplinas
     * @return array<string, int>
     */
    private function componentesProprios(Carga $carga, array $disciplinas): array
    {
        $instituicao = Contexto::instituicao();
        $base = DB::table('modules.componente_curricular')->whereIn('id', array_values($disciplinas) ?: [0])->get()->keyBy('id');
        $areaPadrao = null;
        $resultado = [];

        $propostos = DB::query()->fromSub($this->ler()->reorder(), 'l')
            ->where('propria', true)
            ->groupBy('disciplina_id', 'nome_normalizado')
            ->selectRaw('disciplina_id, nome_normalizado, mode() WITHIN GROUP (ORDER BY trim(componente)) AS nome')
            ->get();

        foreach ($propostos as $proposto) {
            $chave = self::chave($proposto);
            $origem = $proposto->disciplina_id === null ? null : $base[$disciplinas[$proposto->disciplina_id] ?? 0] ?? null;

            if ($proposto->disciplina_id !== null && $origem === null) {
                continue;
            }

            $nome = mb_substr(preg_replace('/\s+/u', ' ', trim($proposto->nome)), 0, 500);
            $componente = [
                'instituicao_id' => $instituicao,
                'area_conhecimento_id' => $origem?->area_conhecimento_id ?? ($areaPadrao ??= $this->areaPadrao($instituicao)),
                'nome' => $nome,
                'abreviatura' => mb_substr($nome, 0, 25),
                'tipo_base' => $origem?->tipo_base ?? 1,
                'codigo_educacenso' => $origem?->codigo_educacenso,
                'updated_at' => now(),
            ];

            $id = $carga->dePara()->buscar('componente', $chave);

            if ($id !== null && DB::table('modules.componente_curricular')->where('id', $id)->exists()) {
                DB::table('modules.componente_curricular')->where('id', $id)->update($componente);
            } else {
                $id = (int) DB::table('modules.componente_curricular')->insertGetId($componente);
                $carga->relacionar('componente', $chave, $id);
            }

            $resultado[$chave] = $id;
        }

        return $resultado;
    }

    private function areaPadrao(int $instituicao): int
    {
        $nome = config('migracao-simaed.area_padrao', 'Outras áreas');
        $existente = DB::table('modules.area_conhecimento')->where('instituicao_id', $instituicao)->whereRaw('lower(nome) = lower(?)', [$nome])->value('id');

        return $existente !== null
            ? (int) $existente
            : (int) DB::table('modules.area_conhecimento')->insertGetId(['instituicao_id' => $instituicao, 'nome' => $nome, 'updated_at' => now()]);
    }

    /**
     * A carga mais usada no ano mais recente.
     *
     * @param  array<int, array<string, int>>  $cargas
     * @return array{0: ?float, 1: ?float, 2: ?int}
     */
    private static function cargaDominante(array $cargas): array
    {
        krsort($cargas);
        $doAno = reset($cargas);
        arsort($doAno);

        return json_decode((string) array_key_first($doAno), true);
    }

    /**
     * @param  array<string, array{anos: array<int, true>, cargas: array<int, array<string, int>>}>  $porSerie
     */
    private function gravarSeries(array $porSerie, mixed $agora): void
    {
        $existentes = DB::table('modules.componente_curricular_ano_escolar')
            ->get(['componente_curricular_id', 'ano_escolar_id', 'anos_letivos'])
            ->mapWithKeys(fn ($l) => ["{$l->componente_curricular_id}:{$l->ano_escolar_id}" => Ofertas::lerArray($l->anos_letivos)])
            ->all();

        $linhas = [];

        foreach ($porSerie as $chave => $dados) {
            [$componente, $serie] = array_map('intval', explode(':', $chave));
            [$cargaHoraria, $horaFalta] = self::cargaDominante($dados['cargas']);

            $linhas[] = [
                'componente_curricular_id' => $componente,
                'ano_escolar_id' => $serie,
                'carga_horaria' => $cargaHoraria,
                'hora_falta' => $horaFalta,
                'anos_letivos' => Ofertas::arrayPostgres(Ofertas::normalizar([...($existentes[$chave] ?? []), ...array_keys($dados['anos'])])),
                'updated_at' => $agora,
            ];
        }

        self::upsert('modules.componente_curricular_ano_escolar', $linhas, ['componente_curricular_id', 'ano_escolar_id'], ['carga_horaria', 'hora_falta', 'anos_letivos', 'updated_at']);
    }

    /**
     * @param  array<string, array{anos: array<int, true>, cargas: array<int, array<string, int>>}>  $porEscola
     */
    private function gravarEscolas(Carga $carga, array $porEscola, mixed $agora): void
    {
        $existentes = DB::table('pmieducar.escola_serie_disciplina')
            ->get(['ref_cod_disciplina', 'ref_ref_cod_serie', 'ref_ref_cod_escola', 'anos_letivos'])
            ->mapWithKeys(fn ($l) => ["{$l->ref_cod_disciplina}:{$l->ref_ref_cod_serie}:{$l->ref_ref_cod_escola}" => Ofertas::lerArray($l->anos_letivos)])
            ->all();
        $ofertas = DB::table('pmieducar.escola_serie')->get(['ref_cod_escola', 'ref_cod_serie'])
            ->mapWithKeys(fn ($o) => ["{$o->ref_cod_serie}:{$o->ref_cod_escola}" => true])
            ->all();

        $linhas = [];

        foreach ($porEscola as $chave => $dados) {
            [$componente, $serie, $escola] = array_map('intval', explode(':', $chave));

            if (!isset($ofertas["{$serie}:{$escola}"])) {
                $carga->avisar('escola_serie_disciplina', $chave, 'sem_oferta', 'A escola não oferta a série: o componente ficou só na turma.');

                continue;
            }

            [$cargaHoraria, $horaFalta, $aulas] = self::cargaDominante($dados['cargas']);

            $linhas[] = [
                'ref_cod_disciplina' => $componente,
                'ref_ref_cod_serie' => $serie,
                'ref_ref_cod_escola' => $escola,
                'ativo' => 1,
                'carga_horaria' => $cargaHoraria,
                'hora_falta' => $horaFalta,
                'aulas_por_semana' => $aulas,
                'etapas_especificas' => 0,
                'anos_letivos' => Ofertas::arrayPostgres(Ofertas::normalizar([...($existentes[$chave] ?? []), ...array_keys($dados['anos'])])),
                'updated_at' => $agora,
            ];
        }

        self::upsert('pmieducar.escola_serie_disciplina', $linhas, ['ref_ref_cod_serie', 'ref_ref_cod_escola', 'ref_cod_disciplina'], ['ativo', 'carga_horaria', 'hora_falta', 'aulas_por_semana', 'anos_letivos', 'updated_at']);
    }
}
