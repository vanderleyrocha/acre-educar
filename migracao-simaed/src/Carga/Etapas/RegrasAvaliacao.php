<?php

namespace Acre\MigracaoSimaed\Carga\Etapas;

use Acre\MigracaoSimaed\Carga\Carga;
use Acre\MigracaoSimaed\Carga\Contexto;
use Acre\MigracaoSimaed\Carga\EtapaSimaed;
use Acre\MigracaoSimaed\Staging\Staging;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pacotes de avaliação do SIMAED (views integracao.pacote_avaliacao e
 * divisao_avaliacao) => modules.regra_avaliacao, regra_avaliacao_recuperacao
 * e regra_avaliacao_serie_ano.
 *
 * - Origem: os pacotes usados pelos componentes das matrizes (programa
 *   pedagógico) com vigência num ano que tem turmas na área intermediária.
 * - Cada pacote vira uma regra, com os parâmetros tirados das divisões do seu
 *   critério: as divisões normais são as etapas; cada recuperação parcial
 *   recupera as etapas desde a recuperação anterior (R1 = 1;2, R2 = 3;4) e
 *   substitui a nota menor; a primeira recuperação final (RA, RF, LF) dá a
 *   média de recuperação.
 * - Série e ano: a regra é a do pacote que cobre mais componentes nas matrizes
 *   da etapa naquele ano (no empate, o mais novo). Os outros pacotes da etapa
 *   viram aviso. Série com turmas e sem pacote (educação infantil) recebe a
 *   regra "sem nota".
 *
 * O cálculo do i-Educar não reproduz o do SIMAED (ver README, "Regras de
 * avaliação"): a média final e a situação migram como o SIMAED gravou.
 */
final class RegrasAvaliacao extends EtapaSimaed
{
    private const int NOTA_NENHUMA = 0;

    private const int NOTA_NUMERICA = 1;

    private const int PROGRESSAO_CONTINUADA = 1;

    private const int PROGRESSAO_MEDIA_PRESENCA = 2;

    private const int PRESENCA_POR_COMPONENTE = 2;

    private const int RECUPERACAO_ETAPAS_ESPECIFICAS = 2;

    private const int FORMULA_MEDIA = 1;

    private const int FORMULA_RECUPERACAO = 2;

    /** Chave de-para da regra criada para as séries sem pacote. */
    private const string SEM_PACOTE = 'sem_pacote';

    public function nome(): string
    {
        return 'regras_avaliacao';
    }

    public function entidade(): string
    {
        return 'regra_avaliacao';
    }

    public function view(): string
    {
        return 'pacote_avaliacao';
    }

    public function origem(): Builder
    {
        return DB::table(Staging::SCHEMA . '.pacote_avaliacao')
            ->whereIn('pacote_avaliacao_id', $this->usosDosAnos()->select('pc.pacote_avaliacao_id'));
    }

    public function executar(Carga $carga): void
    {
        foreach (['pacote_avaliacao', 'divisao_avaliacao', 'programa_pedagogico', 'programa_componente', 'turma', 'turma_etapa'] as $view) {
            Staging::exigir($view);
        }

        $instituicao = Contexto::instituicao();
        $formulaMedia = $this->formula($instituicao, 'Média aritmética', 'Se / Et', self::FORMULA_MEDIA);
        $formulaRecuperacao = $this->formula($instituicao, 'Média com recuperação final (SIMAED)', '(Se / Et + Rc) / 2', self::FORMULA_RECUPERACAO);
        $tabela = $this->tabelaNumerica($instituicao);

        $divisoes = DB::table(Staging::SCHEMA . '.divisao_avaliacao')
            ->whereNull('divisao_avaliada_id')
            ->orderByRaw('ordem::int, divisao_id::int')
            ->get()
            ->groupBy('criterio_id');

        $regras = [];

        foreach ($this->origem()->orderByRaw('pacote_avaliacao_id::int')->get() as $pacote) {
            $carga->lida();

            $parametros = $this->parametros($divisoes[$pacote->criterio_id] ?? collect());

            if ($parametros === null) {
                $carga->rejeitar($this->entidade(), (int) $pacote->pacote_avaliacao_id, 'Pacote sem divisões de avaliação no critério.', [
                    'nome' => $pacote->nome,
                    'criterio_id' => $pacote->criterio_id,
                ]);

                continue;
            }

            $regra = $this->regra($carga, (string) $pacote->pacote_avaliacao_id, self::texto($pacote->nome, 50) ?? "Pacote {$pacote->pacote_avaliacao_id}", $parametros, $instituicao, $formulaMedia, $formulaRecuperacao, $tabela);
            $carga->gravar($this->entidade(), (int) $pacote->pacote_avaliacao_id, $regra);
            $regras[$pacote->pacote_avaliacao_id] = $regra;
        }

        $this->seriesEAnos($carga, $regras, $instituicao, $formulaMedia);
    }

    /**
     * Componentes das matrizes com vigência em ano com turmas, e seu pacote.
     */
    private function usosDosAnos(): Builder
    {
        $anos = DB::table(Staging::SCHEMA . '.turma')->distinct()->select('ano_letivo');

        return DB::table(Staging::SCHEMA . '.programa_pedagogico as pp')
            ->join(Staging::SCHEMA . '.programa_componente as pc', 'pc.programa_id', '=', 'pp.programa_id')
            ->whereIn(DB::raw('left(pp.vigencia_inicio, 4)'), $anos)
            ->whereNotNull('pc.pacote_avaliacao_id');
    }

    /**
     * Parâmetros da regra a partir das divisões de nota do critério.
     *
     * @return array<string, mixed>|null
     */
    private function parametros(Collection $divisoes): ?array
    {
        if ($divisoes->isEmpty()) {
            return null;
        }

        $notaMaxima = (float) $divisoes->max(fn ($d) => self::decimal($d->nota_maxima) ?? 0);
        $comNota = $notaMaxima > 0;
        $etapas = 0;
        $pendentes = [];
        $recuperacoes = [];
        $final = null;

        foreach ($divisoes as $divisao) {
            if (self::inteiro($divisao->recuperacao_final) === 1) {
                $final ??= $divisao;
            } elseif (self::inteiro($divisao->recuperacao_parcial) === 1) {
                if ($pendentes !== []) {
                    $recuperacoes[] = ['divisao' => $divisao, 'etapas' => $pendentes];
                }
                $pendentes = [];
            } else {
                $pendentes[] = ++$etapas;
            }
        }

        $media = $this->percentual($recuperacoes[0]['divisao'] ?? null, $notaMaxima) ?? (float) config('migracao-simaed.media_aprovacao', 7);

        return [
            'com_nota' => $comNota,
            'nota_maxima' => $comNota ? (int) round($notaMaxima) : 10,
            'etapas' => $etapas,
            'media' => $comNota ? $media : null,
            'media_recuperacao' => $comNota && $final !== null ? $this->percentual($final, $notaMaxima) : null,
            'recuperacoes' => $comNota ? array_map(fn ($r) => [
                'descricao' => self::texto($r['divisao']->sigla, 25) ?? mb_substr((string) $r['divisao']->nome, 0, 25),
                'etapas_recuperadas' => implode(';', $r['etapas']),
                'media' => $this->percentual($r['divisao'], $notaMaxima) ?? $media,
                'nota_maxima' => self::decimal($r['divisao']->nota_maxima) ?? $notaMaxima,
            ], $recuperacoes) : [],
        ];
    }

    /**
     * Percentual de aprovação da divisão aplicado à nota máxima. Alguns
     * critérios gravam 7 em vez de 70.
     */
    private function percentual(?object $divisao, float $notaMaxima): ?float
    {
        $percentual = $divisao === null ? null : self::decimal($divisao->percentual_aprovacao);

        if ($percentual === null || $percentual <= 0) {
            return null;
        }

        if ($percentual <= 10) {
            $percentual *= 10;
        }

        return round($notaMaxima * $percentual / 100, 3);
    }

    /**
     * @param  array<string, mixed>  $p
     */
    private function regra(Carga $carga, string $chave, string $nome, array $p, int $instituicao, int $formulaMedia, int $formulaRecuperacao, ?int $tabela): int
    {
        $recuperacoes = $p['recuperacoes'];

        $regra = [
            'nome' => $nome,
            'tipo_nota' => $p['com_nota'] ? self::NOTA_NUMERICA : self::NOTA_NENHUMA,
            'tipo_progressao' => $p['com_nota'] ? self::PROGRESSAO_MEDIA_PRESENCA : self::PROGRESSAO_CONTINUADA,
            'tipo_presenca' => self::PRESENCA_POR_COMPONENTE,
            'porcentagem_presenca' => (float) config('migracao-simaed.porcentagem_presenca', 75),
            'media' => $p['media'],
            'media_recuperacao' => $p['media_recuperacao'],
            'formula_media_id' => $formulaMedia,
            'formula_recuperacao_id' => $p['media_recuperacao'] !== null ? $formulaRecuperacao : null,
            'tabela_arredondamento_id' => $p['com_nota'] ? $tabela : null,
            'tipo_recuperacao_paralela' => $recuperacoes !== [] ? self::RECUPERACAO_ETAPAS_ESPECIFICAS : 0,
            'nota_maxima_geral' => $p['nota_maxima'],
            'nota_maxima_exame_final' => $p['nota_maxima'],
            'nota_minima_geral' => 0,
            'qtd_casas_decimais' => 1,
        ];

        $id = $carga->dePara()->buscar($this->entidade(), $chave);

        if ($id !== null && DB::table('modules.regra_avaliacao')->where('id', $id)->exists()) {
            DB::table('modules.regra_avaliacao')->where('id', $id)->update($regra);
        } else {
            $id = (int) DB::table('modules.regra_avaliacao')->insertGetId($regra + ['instituicao_id' => $instituicao]);
        }

        $this->recuperacoes($id, $recuperacoes);

        return $id;
    }

    /**
     * Regrava as recuperações específicas da regra, no lugar, pela ordem.
     *
     * @param  list<array<string, mixed>>  $recuperacoes
     */
    private function recuperacoes(int $regra, array $recuperacoes): void
    {
        $existentes = DB::table('modules.regra_avaliacao_recuperacao')->where('regra_avaliacao_id', $regra)->orderBy('id')->pluck('id')->all();

        foreach ($recuperacoes as $posicao => $recuperacao) {
            $linha = $recuperacao + ['substitui_menor_nota' => true];

            if (isset($existentes[$posicao])) {
                DB::table('modules.regra_avaliacao_recuperacao')->where('id', $existentes[$posicao])->update($linha);
            } else {
                DB::table('modules.regra_avaliacao_recuperacao')->insert($linha + ['regra_avaliacao_id' => $regra]);
            }
        }

        $sobras = array_slice($existentes, count($recuperacoes));

        if ($sobras !== []) {
            DB::table('modules.regra_avaliacao_recuperacao')->whereIn('id', $sobras)->delete();
        }
    }

    /**
     * Liga cada série e ano com turmas à regra do pacote dominante.
     *
     * @param  array<string, int>  $regras  pacote do SIMAED => regra
     */
    private function seriesEAnos(Carga $carga, array $regras, int $instituicao, int $formulaMedia): void
    {
        $series = $carga->dePara()->mapa('etapa');

        $usos = $this->usosDosAnos()
            ->selectRaw('left(pp.vigencia_inicio, 4) AS ano, pp.etapa_id, pc.pacote_avaliacao_id AS pacote, count(*) AS componentes')
            ->groupByRaw('1, 2, 3')
            ->get()
            ->groupBy(fn ($u) => "{$u->etapa_id}:{$u->ano}");

        $comTurmas = DB::table(Staging::SCHEMA . '.turma as t')
            ->join(Staging::SCHEMA . '.turma_etapa as te', 'te.turma_id', '=', 't.turma_id')
            ->distinct()
            ->orderBy('t.ano_letivo')
            ->orderBy('te.etapa_id')
            ->get(['t.ano_letivo as ano', 'te.etapa_id']);

        $semPacote = null;
        $linhas = [];

        foreach ($comTurmas as $par) {
            $serie = $series[$par->etapa_id] ?? null;

            if ($serie === null) {
                continue;
            }

            $chave = "{$par->etapa_id}:{$par->ano}";
            $candidatos = collect($usos[$chave] ?? [])
                ->filter(fn ($u) => isset($regras[$u->pacote]))
                ->sort(fn ($a, $b) => [(int) $b->componentes, (int) $b->pacote] <=> [(int) $a->componentes, (int) $a->pacote])
                ->values();

            if ($candidatos->isEmpty()) {
                $semPacote ??= $this->regraSemPacote($carga, $instituicao, $formulaMedia);
                $regra = $semPacote;
                $carga->avisar('regra_serie_ano', $chave, 'sem_pacote', 'A etapa tem turmas no ano, mas nenhuma matriz com pacote de avaliação: recebeu a regra sem nota.');
            } else {
                $regra = $regras[$candidatos[0]->pacote];

                if ($candidatos->count() > 1) {
                    $carga->avisar('regra_serie_ano', $chave, 'varios_pacotes', 'A etapa usa mais de um pacote no ano: ficou o que cobre mais componentes.', [
                        'pacotes' => $candidatos->map(fn ($u) => ['pacote' => $u->pacote, 'componentes' => (int) $u->componentes])->all(),
                    ]);
                }
            }

            $linhas[] = ['serie_id' => $serie, 'ano_letivo' => (int) $par->ano, 'regra_avaliacao_id' => $regra, 'updated_at' => now()];
            $carga->relacionar('regra_serie_ano', $chave, $regra);
        }

        self::upsert('modules.regra_avaliacao_serie_ano', $linhas, ['serie_id', 'ano_letivo'], ['regra_avaliacao_id', 'updated_at']);
    }

    private function regraSemPacote(Carga $carga, int $instituicao, int $formulaMedia): int
    {
        $regra = [
            'nome' => 'SIMAED - sem nota',
            'tipo_nota' => self::NOTA_NENHUMA,
            'tipo_progressao' => self::PROGRESSAO_CONTINUADA,
            'tipo_presenca' => self::PRESENCA_POR_COMPONENTE,
            'porcentagem_presenca' => (float) config('migracao-simaed.porcentagem_presenca', 75),
            'formula_media_id' => $formulaMedia,
            'tipo_recuperacao_paralela' => 0,
            'qtd_casas_decimais' => 1,
        ];

        $id = $carga->dePara()->buscar('regra_avaliacao_extra', self::SEM_PACOTE);

        if ($id !== null && DB::table('modules.regra_avaliacao')->where('id', $id)->exists()) {
            DB::table('modules.regra_avaliacao')->where('id', $id)->update($regra);
        } else {
            $id = (int) DB::table('modules.regra_avaliacao')->insertGetId($regra + ['instituicao_id' => $instituicao]);
            $carga->relacionar('regra_avaliacao_extra', self::SEM_PACOTE, $id);
        }

        return $id;
    }

    /**
     * Acha a fórmula pelo texto ou cria.
     */
    private function formula(int $instituicao, string $nome, string $formula, int $tipo): int
    {
        $existente = DB::table('modules.formula_media')
            ->where('instituicao_id', $instituicao)
            ->where('tipo_formula', $tipo)
            ->whereRaw("replace(formula_media, ' ', '') = ?", [str_replace(' ', '', $formula)])
            ->orderBy('id')
            ->value('id');

        return $existente !== null ? (int) $existente : (int) DB::table('modules.formula_media')->insertGetId([
            'instituicao_id' => $instituicao,
            'nome' => $nome,
            'formula_media' => $formula,
            'tipo_formula' => $tipo,
        ]);
    }

    /**
     * Tabela de arredondamento numérica da instituição (a primeira); cria uma
     * vazia se não houver.
     */
    private function tabelaNumerica(int $instituicao): int
    {
        $existente = DB::table('modules.tabela_arredondamento')
            ->where('instituicao_id', $instituicao)
            ->where('tipo_nota', self::NOTA_NUMERICA)
            ->orderBy('id')
            ->value('id');

        return $existente !== null ? (int) $existente : (int) DB::table('modules.tabela_arredondamento')->insertGetId([
            'instituicao_id' => $instituicao,
            'nome' => 'Notas numéricas (SIMAED)',
            'tipo_nota' => self::NOTA_NUMERICA,
        ]);
    }
}
