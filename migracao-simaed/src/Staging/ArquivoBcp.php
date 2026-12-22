<?php

namespace Acre\MigracaoSimaed\Staging;

use Generator;
use RuntimeException;

/**
 * Lê os arquivos gerados por scripts/extrair-views.ps1.
 *
 * - <view>.cols: uma linha por coluna, "nome<TAB>tipo", na ordem da view.
 * - <view>.dat: saída do bcp em modo caractere UTF-8, com campos separados
 *   por 0x1F e linhas por 0x1E. Assim, quebras de linha e tabulações dentro
 *   dos textos (o conteúdo das aulas, por exemplo) não quebram a leitura.
 *
 * O bcp grava NULL como campo vazio e texto vazio como um caractere 0x00.
 */
final class ArquivoBcp
{
    public const string SEPARADOR_CAMPO = "\x1F";

    public const string SEPARADOR_LINHA = "\x1E";

    /**
     * @return list<array{nome: string, tipo: string}>
     */
    public static function lerColunas(string $arquivo): array
    {
        if (!is_file($arquivo)) {
            throw new RuntimeException("Arquivo de colunas não encontrado: {$arquivo}");
        }

        $colunas = [];

        foreach (file($arquivo, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $linha) {
            $partes = explode("\t", rtrim($linha, "\r"));

            $colunas[] = [
                'nome' => trim($partes[0]),
                'tipo' => trim($partes[1] ?? ''),
            ];
        }

        if ($colunas === []) {
            throw new RuntimeException("Arquivo de colunas vazio: {$arquivo}");
        }

        return $colunas;
    }

    /**
     * Lê as linhas do arquivo de dados sem carregá-lo inteiro na memória.
     *
     * @return Generator<int, list<string|null>> número da linha => valores
     */
    public static function lerLinhas(string $arquivo, int $tamanhoBloco = 1_048_576): Generator
    {
        $handle = @fopen($arquivo, 'rb');

        if ($handle === false) {
            throw new RuntimeException("Arquivo de dados não encontrado: {$arquivo}");
        }

        $numero = 0;
        $resto = '';

        try {
            while (!feof($handle)) {
                $bloco = fread($handle, $tamanhoBloco);

                if ($bloco === false) {
                    throw new RuntimeException("Falha ao ler {$arquivo}");
                }

                $partes = explode(self::SEPARADOR_LINHA, $resto . $bloco);
                $resto = array_pop($partes);

                foreach ($partes as $linha) {
                    yield ++$numero => self::campos($linha);
                }
            }

            $resto = rtrim($resto, "\r\n");

            if ($resto !== '') {
                yield ++$numero => self::campos($resto);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return list<string|null>
     */
    private static function campos(string $linha): array
    {
        return array_map(
            fn (string $valor) => match ($valor) {
                '' => null,
                "\0" => '',
                default => $valor,
            },
            explode(self::SEPARADOR_CAMPO, $linha)
        );
    }
}
