<?php

namespace Acre\MigracaoSimaed\Carga;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Regras de calendário a partir dos períodos letivos do SIMAED.
 *
 * O SIMAED guarda o período letivo (início, fim e dias letivos), mas não as
 * datas dos bimestres. Por convenção (decisão S7 do plano), o período é
 * dividido em partes de duração igual, e os dias letivos, em partes iguais.
 */
final class PeriodosLetivos
{
    /**
     * @var array<string, list<object>> "escola:ano" => períodos usados pelas turmas
     */
    private array $periodosPorEscolaAno;

    /**
     * @var Collection<string, object> periodo_id => período
     */
    private Collection $periodos;

    public function __construct()
    {
        // Período sem data de início ou de fim não serve para o calendário.
        $this->periodos = DB::table('simaed.periodo_letivo')
            ->whereNotNull('data_inicio')
            ->whereNotNull('data_termino')
            ->get()
            ->keyBy('periodo_id');

        $this->periodosPorEscolaAno = DB::table('simaed.turma')
            ->select('escola_id', 'ano_letivo', 'periodo_id')
            ->distinct()
            ->get()
            ->groupBy(fn ($linha) => "{$linha->escola_id}:{$linha->ano_letivo}")
            ->map(fn (Collection $linhas) => $linhas
                ->map(fn ($linha) => $this->periodos[$linha->periodo_id] ?? null)
                ->filter()
                ->sortBy('data_inicio')
                ->values()
                ->all())
            ->all();
    }

    public function periodo(string $periodoId): ?object
    {
        return $this->periodos[$periodoId] ?? null;
    }

    /**
     * Período que define o ano letivo da escola: o mais longo entre os
     * usados pelas turmas dela.
     */
    public function principal(string $escolaId, string $ano): ?object
    {
        $periodos = $this->periodosPorEscolaAno["{$escolaId}:{$ano}"] ?? [];

        return collect($periodos)->sortByDesc(fn ($periodo) => self::duracao($periodo))->first();
    }

    /**
     * Módulos do ano letivo da escola.
     *
     * - período principal anual (pelo menos migracao-simaed.dias_periodo_anual
     *   dias corridos): dividido em migracao-simaed.etapas_periodo_anual partes;
     * - só períodos curtos (semestres): cada período é um módulo.
     *
     * @return array{modulo: string, partes: list<array{inicio: string, fim: string, dias: int|null}>}
     */
    public function modulosDaEscola(string $escolaId, string $ano): array
    {
        $principal = $this->principal($escolaId, $ano);

        if ($principal === null) {
            throw new RuntimeException("A escola {$escolaId} não tem período letivo em {$ano}.");
        }

        if ($this->anual($principal)) {
            return [
                'modulo' => config('migracao-simaed.modulo_anual'),
                'partes' => self::dividir($principal, (int) config('migracao-simaed.etapas_periodo_anual')),
            ];
        }

        return [
            'modulo' => config('migracao-simaed.modulo_semestral'),
            'partes' => array_map(
                fn ($periodo) => self::dividir($periodo, 1)[0],
                $this->periodosPorEscolaAno["{$escolaId}:{$ano}"]
            ),
        ];
    }

    /**
     * Módulos de uma turma com período próprio.
     *
     * @return array{modulo: string, partes: list<array{inicio: string, fim: string, dias: int|null}>}
     */
    public function modulosDoPeriodo(object $periodo): array
    {
        return $this->anual($periodo)
            ? ['modulo' => config('migracao-simaed.modulo_anual'), 'partes' => self::dividir($periodo, (int) config('migracao-simaed.etapas_periodo_anual'))]
            : ['modulo' => config('migracao-simaed.modulo_semestral'), 'partes' => self::dividir($periodo, (int) config('migracao-simaed.etapas_periodo_semestral'))];
    }

    public function anual(object $periodo): bool
    {
        return self::duracao($periodo) >= (int) config('migracao-simaed.dias_periodo_anual');
    }

    /**
     * Divide o período em partes de duração igual. Os dias letivos são
     * repartidos igualmente, com o resto na última parte.
     *
     * @return list<array{inicio: string, fim: string, dias: int|null}>
     */
    public static function dividir(object $periodo, int $partes): array
    {
        $inicio = CarbonImmutable::parse($periodo->data_inicio);
        $fim = CarbonImmutable::parse($periodo->data_termino);
        $total = (int) $inicio->diffInDays($fim) + 1;
        $dias = is_numeric($periodo->dias_letivos ?? null) ? (int) $periodo->dias_letivos : null;

        $resultado = [];

        for ($i = 0; $i < $partes; $i++) {
            $de = $inicio->addDays(intdiv($total * $i, $partes));
            $ate = $i === $partes - 1 ? $fim : $inicio->addDays(intdiv($total * ($i + 1), $partes) - 1);

            $resultado[] = [
                'inicio' => $de->toDateString(),
                'fim' => $ate->toDateString(),
                'dias' => $dias === null ? null : intdiv($dias, $partes) + ($i === $partes - 1 ? $dias % $partes : 0),
            ];
        }

        return $resultado;
    }

    private static function duracao(object $periodo): int
    {
        return (int) CarbonImmutable::parse($periodo->data_inicio)->diffInDays(CarbonImmutable::parse($periodo->data_termino)) + 1;
    }
}
