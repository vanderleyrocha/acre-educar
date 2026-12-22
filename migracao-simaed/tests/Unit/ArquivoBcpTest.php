<?php

use Acre\MigracaoSimaed\Staging\ArquivoBcp;
use Acre\MigracaoSimaed\Staging\CarregadorStaging;

function arquivoTemporario(string $conteudo): string
{
    $arquivo = tempnam(sys_get_temp_dir(), 'acre-bcp-');
    file_put_contents($arquivo, $conteudo);

    return $arquivo;
}

it('lê nulos, textos vazios e quebras de linha dentro dos campos', function () {
    $arquivo = arquivoTemporario("1\x1Fa\x1F\x1E2\x1F\0\x1Flinha 1\nlinha 2\tfim\x1E");

    // Bloco pequeno para cortar linhas e campos no meio da leitura.
    $linhas = iterator_to_array(ArquivoBcp::lerLinhas($arquivo, 3));

    expect($linhas)->toBe([
        1 => ['1', 'a', null],
        2 => ['2', '', "linha 1\nlinha 2\tfim"],
    ]);
});

it('aceita a última linha sem o separador de linha', function () {
    $arquivo = arquivoTemporario("1\x1Fa\x1E2\x1Fb");

    expect(iterator_to_array(ArquivoBcp::lerLinhas($arquivo)))->toBe([
        1 => ['1', 'a'],
        2 => ['2', 'b'],
    ]);
});

it('lê o arquivo de colunas', function () {
    $arquivo = arquivoTemporario("turno_id\tint\r\nnome\tvarchar\n\n");

    expect(ArquivoBcp::lerColunas($arquivo))->toBe([
        ['nome' => 'turno_id', 'tipo' => 'int'],
        ['nome' => 'nome', 'tipo' => 'varchar'],
    ]);
});

it('escapa valores para o COPY do PostgreSQL', function () {
    expect(CarregadorStaging::paraCopy(null))->toBe('\N')
        ->and(CarregadorStaging::paraCopy(''))->toBe('')
        ->and(CarregadorStaging::paraCopy("a\tb\\c\nd\re"))->toBe('a\tb\\\\c\nd\re');
});
