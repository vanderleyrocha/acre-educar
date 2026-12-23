<?php

namespace Acre\MigracaoSimaed\Conecta;

/**
 * Relatório em Markdown da conferência com o Conecta. Só contagens, códigos
 * INEP e nomes de escola.
 */
final class RelatorioConferencia
{
    /**
     * @param  array<string, mixed>  $r  resultado de ConferenciaConecta::executar()
     */
    public static function markdown(array $r): string
    {
        $c = $r['coerencia'];
        $pct = fn (int $parte, int $total) => $total === 0 ? '-' : number_format(100 * $parte / $total, 2, ',', '.') . '%';
        $num = fn ($n) => number_format((int) $n, 0, ',', '.');

        $linhas = [];
        $linhas[] = "# Conferência das matrículas de {$r['ano']}: i-Educar × Conecta × SIMAED";
        $linhas[] = '';
        $linhas[] = sprintf(
            'Retrato do Conecta: banco `%s`, %s matrículas, dados até %s (extraído em %s). Cópia do SIMAED: %s.',
            $r['retrato']->banco,
            $num($r['retrato']->linhas),
            $r['retrato']->dados_ate ?? '-',
            $r['retrato']->extraido_em,
            config('migracao-simaed.data_copia_simaed')
        );
        $porOrigem = fn (string $origem, ?string $carga = null) => array_sum(array_map(
            fn ($l) => (int) $l->matriculas,
            array_filter($r['classificacao'], fn ($l) => $l->origem === $origem && ($carga === null || $l->carga === $carga))
        ));
        $noConecta = $porOrigem('nos dois') + $porOrigem('só no Conecta');
        $carregadasNoConecta = $porOrigem('nos dois', 'carregada');

        $linhas[] = '';
        $linhas[] = '## Resumo';
        $linhas[] = '';
        $linhas[] = sprintf(
            '- Das %s matrículas do Conecta, %s (%s) estão no i-Educar.',
            $num($noConecta),
            $num($carregadasNoConecta),
            $pct($carregadasNoConecta, $noConecta)
        );
        $linhas[] = sprintf(
            '- Dessas, %s têm a mesma escola, %s o mesmo aluno e %s a mesma turma.',
            $pct((int) $c->escola_igual, (int) $c->matriculas),
            $pct((int) $c->aluno_igual, (int) $c->matriculas),
            $pct((int) $c->turma_igual, (int) $c->com_turma_no_conecta)
        );
        $linhas[] = sprintf(
            '- O i-Educar tem ainda %s matrículas da cópia do SIMAED que o Conecta não tem, e %s matrículas do Conecta não estão na cópia do SIMAED.',
            $num($porOrigem('só no SIMAED', 'carregada')),
            $num($porOrigem('só no Conecta'))
        );
        $linhas[] = '- As situações são comparadas abaixo. Diferenças entre "Ativa" no i-Educar e situação final no Conecta vêm da data das cópias: a do SIMAED pode ser anterior ao encerramento do ano.';
        $linhas[] = '';
        $linhas[] = '## Linha a linha (código da matrícula do SIMAED)';
        $linhas[] = '';
        $linhas[] = '| Onde está | Na carga do i-Educar | Matrículas |';
        $linhas[] = '| --- | --- | ---: |';
        foreach ($r['classificacao'] as $l) {
            $linhas[] = "| {$l->origem} | {$l->carga} | {$num($l->matriculas)} |";
        }

        $linhas[] = '';
        $linhas[] = '## Matrículas carregadas que estão no Conecta: mesma escola, aluno e turma?';
        $linhas[] = '';
        $linhas[] = '| Verificação | Iguais | Total | % |';
        $linhas[] = '| --- | ---: | ---: | ---: |';
        $linhas[] = "| Escola (código INEP) | {$num($c->escola_igual)} | {$num($c->matriculas)} | {$pct((int) $c->escola_igual, (int) $c->matriculas)} |";
        $linhas[] = "| Aluno (RA do SIMAED, depois da unificação) | {$num($c->aluno_igual)} | {$num($c->matriculas)} | {$pct((int) $c->aluno_igual, (int) $c->matriculas)} |";
        $linhas[] = "| Turma da última enturmação | {$num($c->turma_igual)} | {$num($c->com_turma_no_conecta)} | {$pct((int) $c->turma_igual, (int) $c->com_turma_no_conecta)} |";

        $linhas[] = '';
        $linhas[] = '## Situação no Conecta × situação no i-Educar (matrículas carregadas)';
        $linhas[] = '';
        $linhas[] = '| Conecta | i-Educar | Matrículas |';
        $linhas[] = '| --- | --- | ---: |';
        foreach ($r['situacoes'] as $l) {
            $linhas[] = "| {$l->conecta} | {$l->ieducar} | {$num($l->matriculas)} |";
        }

        $linhas[] = '';
        $linhas[] = '## Matrículas só no SIMAED, por tipo de ensino e situação';
        $linhas[] = '';
        $linhas[] = '| Tipo de ensino | Situação no SIMAED | Matrículas |';
        $linhas[] = '| --- | --- | ---: |';
        foreach ($r['so_no_simaed'] as $l) {
            $linhas[] = "| {$l->tipo_ensino} | {$l->situacao} | {$num($l->matriculas)} |";
        }

        $linhas[] = '';
        $linhas[] = '## Matrículas só no Conecta, por situação e data de matrícula';
        $linhas[] = '';
        $linhas[] = '| Situação no Conecta | Matrícula feita | Matrículas |';
        $linhas[] = '| --- | --- | ---: |';
        foreach ($r['so_no_conecta'] as $l) {
            $linhas[] = "| {$l->situacao} | {$l->quando} | {$num($l->matriculas)} |";
        }

        $linhas[] = '';
        $linhas[] = '## Matrículas por escola';
        $linhas[] = '';
        $linhas[] = "Escolas com o mesmo número de matrículas: {$num($r['escolas']['iguais'])}. Com número diferente: {$num($r['escolas']['diferentes'])}. As maiores diferenças:";
        $linhas[] = '';
        $linhas[] = '| INEP | Escola | Conecta | i-Educar | Diferença |';
        $linhas[] = '| --- | --- | ---: | ---: | ---: |';
        foreach ($r['escolas']['maiores_diferencas'] as $l) {
            $linhas[] = "| {$l->censo} | {$l->escola} | {$num($l->conecta)} | {$num($l->ieducar)} | {$num($l->diferenca)} |";
        }

        return implode("\n", $linhas) . "\n";
    }
}
