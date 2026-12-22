<?php

/**
 * Funções de apoio dos testes do pacote.
 */

use Acre\MigracaoSimaed\Staging\CarregadorStaging;

if (!function_exists('acreSimaedExtracao')) {
    /**
     * Grava uma extração falsa (<view>.cols e <view>.dat, no formato do bcp) e
     * a carrega na área intermediária.
     *
     * @param  list<string>  $colunas
     * @param  list<list<string|null>>  $linhas  null = NULL, '' = texto vazio
     */
    function acreSimaedExtracao(string $view, array $colunas, array $linhas): void
    {
        static $diretorio = null;
        $diretorio ??= sys_get_temp_dir() . '/acre-simaed-' . bin2hex(random_bytes(4));

        if (!is_dir($diretorio)) {
            mkdir($diretorio);
        }

        file_put_contents("{$diretorio}/{$view}.cols", implode("\n", array_map(fn ($c) => "{$c}\tvarchar", $colunas)) . "\n");

        $dados = '';
        foreach ($linhas as $linha) {
            $dados .= implode("\x1F", array_map(fn ($v) => match ($v) {
                null => '',
                '' => "\0",
                default => (string) $v,
            }, $linha)) . "\x1E";
        }

        file_put_contents("{$diretorio}/{$view}.dat", $dados);

        app(CarregadorStaging::class)->carregar($view, $diretorio);
    }
}
